#!/usr/bin/env python3
from __future__ import annotations

HELP = """Measure false accept / false reject rates of the desk identity check on a labelled dataset.

INPUT   A folder in the simulation layout (see storage/simulation/README.md):
            <data>/fingerprint/<person_id>/<position>__<sample>.<ext>
            <data>/iris/<person_id>/<position>__<sample>.<ext>
        The folder names and file names are the labels.

OUTPUT  One CSV: a row per threshold for fingerprint and for iris, and a row per threshold pair
        for the AND rule used at the desk. Only totals are written, never per-image values.

TRIALS  genuine   two different images of the same person and the same finger or eye
        impostor  images of the same finger or eye position from two different people
        AND       every genuine finger trial combined with every genuine iris trial of the same
                  person (impostor: of the same pair of people). Needs person ids present in
                  both modalities. If your dataset pairs separate fingerprint and iris sets, these
                  are VIRTUAL people, and the AND rows assume the two modalities are independent.

        Images that fail the quality gate are counted as rejected and take no part in comparisons.
        Images named poor-* are left out of comparisons and counted separately.

RUN     It needs the matching engines, so run it in the biometric-service image:

          mkdir -p storage/app/private/biometric-eval
          docker compose run --rm \\
            -v "$PWD/storage/simulation:/data:ro" -v "$PWD/scripts:/scripts:ro" \\
            -v "$PWD/storage/app/private/biometric-eval:/out" \\
            biometric-service python /scripts/biometric_eval.py /data --out /out/eval.csv

        On Linux add  --user "$(id -u)"  after "run" so the result can be written.

READING THE RESULT
        far  = accepted impostor trials / impostor trials
        frr  = rejected genuine trials / genuine trials
        *_95_upper is a 95 % upper confidence bound (Wilson). With few trials it stays high even
        when no error was seen. It treats trials as independent, which they are not (the same
        images are reused, and AND trials are combinations), so the real uncertainty is larger.
"""

import argparse
import csv
import math
import os
import re
import sys
import tempfile
from collections import defaultdict
from itertools import combinations
from pathlib import Path
from typing import NamedTuple

FINGERS = [f"{hand}_{finger}" for hand in ("right", "left")
           for finger in ("thumb", "index", "middle", "ring", "little")]
POSITIONS = {"fingerprint": FINGERS, "iris": ["left", "right"]}
CONFIGURED = {"fingerprint": 40.0, "iris": 0.35}
CONFIGURED_MIN_QUALITY = 50
DEFAULT_THRESHOLDS = {
    "fingerprint": [20.0, 30.0, 40.0, 50.0, 60.0, 80.0, 100.0],
    "iris": [0.28, 0.30, 0.32, 0.35, 0.37, 0.40],
}
ENOUGH_GENUINE, ENOUGH_IMPOSTOR = 100, 1000

FILE_NAME = re.compile(r"([a-z_]+?)__([A-Za-z0-9][A-Za-z0-9-]{0,63})\.(?:png|jpe?g|bmp|tiff?)", re.IGNORECASE)
PERSON_ID = re.compile(r"[A-Za-z0-9][A-Za-z0-9_-]{0,63}")
COLUMNS = ["modality", "fingerprint_threshold", "iris_threshold", "configured",
           "genuine_trials", "false_rejects", "frr", "frr_95_upper",
           "impostor_trials", "false_accepts", "far", "far_95_upper",
           "images", "images_rejected", "poor_images", "poor_images_rejected"]


class EvalError(Exception):
    pass


class Image(NamedTuple):
    modality: str
    person: str
    position: str
    sample: str
    path: Path

    @property
    def poor(self) -> bool:
        return self.sample.startswith("poor")


def discover(root: Path, max_persons: int | None = None) -> list[Image]:
    if not root.is_dir():
        raise EvalError(f"not a folder: {root}")
    people = sorted({p.name for m in POSITIONS for p in (root / m).glob("*")
                     if p.is_dir() and PERSON_ID.fullmatch(p.name)})
    if max_persons is not None:
        people = people[:max_persons]
    images = []
    for modality, positions in POSITIONS.items():
        for person in people:
            for path in sorted((root / modality / person).glob("*")):
                match = FILE_NAME.fullmatch(path.name)
                if match and match.group(1) in positions and path.is_file():
                    images.append(Image(modality, person, match.group(1), match.group(2), path))
    if not images:
        raise EvalError(f"no labelled images under {root} (expected the simulation layout)")
    return images


class ServiceEngines:
    def __init__(self, min_quality: int):
        sys.path.insert(0, os.environ.get("BIOMETRIC_APP_ROOT", "/opt/biometric"))
        os.environ.setdefault("MPLCONFIGDIR", os.path.join(tempfile.gettempdir(), "matplotlib"))
        try:
            from app import fp_quality
            from app.errors import BadInput, Rejected
            from app.fingerprint import EngineRejected, SafisEngine
            from app.images import decode_gray
            from app.iris_engine import IrisEngine
        except ImportError as exc:
            raise EvalError(f"matching engines not available ({exc.name}): run this inside the "
                            "biometric-service image, see --help") from exc
        self._quality, self._decode = fp_quality, decode_gray
        self._unusable = (BadInput, Rejected, EngineRejected)
        self._min_quality = min_quality
        self._fingerprint, self._iris = SafisEngine(), IrisEngine()

    def template(self, image: Image, data: bytes):
        try:
            if image.modality == "iris":
                return self._iris.template(data, eye_side=image.position)
            template = self._fingerprint.template(data)
            return template if self._quality.score(self._decode(data)) >= self._min_quality else None
        except self._unusable:
            return None

    def compare(self, modality: str, probe, candidate) -> float:
        engine = self._iris if modality == "iris" else self._fingerprint
        return engine.compare(probe, candidate)


def accepts(modality: str, value: float, threshold: float) -> bool:
    return value <= threshold if modality == "iris" else value >= threshold


def wilson_upper(errors: int, trials: int, z: float = 1.959964) -> float:
    p = errors / trials
    spread = z * math.sqrt(p * (1 - p) / trials + z * z / (4 * trials * trials))
    return min(1.0, (p + z * z / (2 * trials) + spread) / (1 + z * z / trials))


def extract(images: list[Image], engines, progress=None):
    templates = {m: defaultdict(list) for m in POSITIONS}
    counts = {m: {"images": 0, "images_rejected": 0, "poor_images": 0, "poor_images_rejected": 0}
              for m in POSITIONS}
    for number, image in enumerate(images, start=1):
        template = engines.template(image, image.path.read_bytes())
        kind = "poor_images" if image.poor else "images"
        counts[image.modality][kind] += 1
        if template is None:
            counts[image.modality][f"{kind}_rejected"] += 1
        elif not image.poor:
            templates[image.modality][(image.person, image.position)].append(template)
        if progress and number % 50 == 0:
            progress(f"templates: {number}/{len(images)}")
    return templates, counts


def compare_all(modality: str, templates, engines, max_impostors: int | None, progress=None):
    genuine, impostor = defaultdict(list), defaultdict(list)
    by_position = defaultdict(list)
    for (person, position), items in sorted(templates.items()):
        by_position[position].append((person, items))
        for a, b in combinations(items, 2):
            genuine[(person, person)].append(engines.compare(modality, a, b))

    done = 0
    pairs = [(first, second) for people in by_position.values() for first, second in combinations(people, 2)]
    total = sum(len(a[1]) * len(b[1]) for a, b in pairs)
    step = 1 if not max_impostors or total <= max_impostors else math.ceil(total / max_impostors)
    index = 0
    for (person_a, items_a), (person_b, items_b) in pairs:
        for a in items_a:
            for b in items_b:
                if index % step == 0:
                    impostor[(person_a, person_b)].append(engines.compare(modality, a, b))
                    done += 1
                    if progress and done % 1000 == 0:
                        progress(f"{modality}: {done} impostor comparisons")
                index += 1
    return genuine, impostor


def rate_cells(genuine_trials, genuine_accepted, impostor_trials, impostor_accepted) -> dict:
    cells = {"genuine_trials": genuine_trials, "impostor_trials": impostor_trials}
    for name, trials, errors, prefix in (
        ("false_rejects", genuine_trials, genuine_trials - genuine_accepted, "frr"),
        ("false_accepts", impostor_trials, impostor_accepted, "far"),
    ):
        cells[name] = errors if trials else ""
        cells[prefix] = f"{errors / trials:.6f}" if trials else ""
        cells[f"{prefix}_95_upper"] = f"{wilson_upper(errors, trials):.6f}" if trials else ""
    return cells


def single_rows(modality: str, thresholds, genuine, impostor, counts) -> list[dict]:
    rows = []
    for threshold in thresholds:
        totals = []
        for trials in (genuine, impostor):
            values = [v for group in trials.values() for v in group]
            totals += [len(values), sum(accepts(modality, v, threshold) for v in values)]
        key = "iris_threshold" if modality == "iris" else "fingerprint_threshold"
        rows.append({"modality": modality, key: threshold,
                     "configured": "yes" if math.isclose(threshold, CONFIGURED[modality]) else "",
                     **rate_cells(*totals), **counts})
    return rows


def and_rows(fp_thresholds, iris_thresholds, fingerprint, iris) -> list[dict]:
    rows = []
    for fp_t in fp_thresholds:
        for iris_t in iris_thresholds:
            totals = []
            for index in (0, 1):
                trials = accepted = 0
                for pair in fingerprint[index].keys() & iris[index].keys():
                    fp_values, iris_values = fingerprint[index][pair], iris[index][pair]
                    trials += len(fp_values) * len(iris_values)
                    accepted += (sum(accepts("fingerprint", v, fp_t) for v in fp_values)
                                 * sum(accepts("iris", v, iris_t) for v in iris_values))
                totals += [trials, accepted]
            if totals[0] or totals[2]:
                configured = math.isclose(fp_t, CONFIGURED["fingerprint"]) and math.isclose(iris_t, CONFIGURED["iris"])
                rows.append({"modality": "and", "fingerprint_threshold": fp_t, "iris_threshold": iris_t,
                             "configured": "yes" if configured else "", **rate_cells(*totals)})
    return rows


def evaluate(images, engines, fp_thresholds, iris_thresholds, max_impostors=None, progress=None) -> list[dict]:
    templates, counts = extract(images, engines, progress)
    thresholds = {"fingerprint": sorted(set(fp_thresholds)), "iris": sorted(set(iris_thresholds))}
    values, rows = {}, []
    for modality in POSITIONS:
        if not counts[modality]["images"] and not counts[modality]["poor_images"]:
            continue
        values[modality] = compare_all(modality, templates[modality], engines, max_impostors, progress)
        rows += single_rows(modality, thresholds[modality], *values[modality], counts[modality])
    if len(values) == 2:
        rows += and_rows(thresholds["fingerprint"], thresholds["iris"], values["fingerprint"], values["iris"])
    return rows


def warnings(rows: list[dict]) -> list[str]:
    found = []
    for modality in ("fingerprint", "iris", "and"):
        of_kind = [r for r in rows if r["modality"] == modality]
        if not of_kind:
            found.append(f"{modality}: no rows (no data" + (", or no person has both modalities)" if modality == "and" else ")"))
            continue
        genuine, impostor = of_kind[0]["genuine_trials"], of_kind[0]["impostor_trials"]
        if genuine < ENOUGH_GENUINE or impostor < ENOUGH_IMPOSTOR:
            found.append(f"{modality}: only {genuine} genuine and {impostor} impostor trials. "
                         "TOO FEW: these rates are not meaningful.")
    return found


def write_csv(rows: list[dict], handle) -> None:
    writer = csv.DictWriter(handle, fieldnames=COLUMNS, restval="", lineterminator="\n")
    writer.writeheader()
    writer.writerows(rows)


def thresholds_list(text: str) -> list[float]:
    try:
        values = [float(v) for v in text.split(",") if v.strip()]
    except ValueError as exc:
        raise argparse.ArgumentTypeError("use numbers separated by commas") from exc
    if not values or not all(math.isfinite(v) and v >= 0 for v in values):
        raise argparse.ArgumentTypeError("thresholds must be non-negative numbers")
    return values


def build_parser() -> argparse.ArgumentParser:
    parser = argparse.ArgumentParser(description=HELP, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("data", help="folder in the simulation layout")
    parser.add_argument("--out", default="biometric_eval.csv", help="CSV file, or - for standard output")
    parser.add_argument("--fp-thresholds", type=thresholds_list, default=DEFAULT_THRESHOLDS["fingerprint"],
                        help="SourceAFIS similarity thresholds, comma separated")
    parser.add_argument("--iris-thresholds", type=thresholds_list, default=DEFAULT_THRESHOLDS["iris"],
                        help="iris Hamming distance thresholds, comma separated")
    parser.add_argument("--min-quality", type=int, default=CONFIGURED_MIN_QUALITY,
                        help=f"fingerprint quality gate, 0-100 (default {CONFIGURED_MIN_QUALITY}; 0 turns it off)")
    parser.add_argument("--max-persons", type=int, help="use only the first N people")
    parser.add_argument("--max-impostors", type=int, default=100_000,
                        help="most impostor comparisons per modality (default 100000; 0 = all)")
    return parser


def main(argv=None, engines=None) -> int:
    args = build_parser().parse_args(argv)
    say = lambda message: print(message, file=sys.stderr, flush=True)
    try:
        if args.max_persons is not None and args.max_persons < 1:
            raise EvalError("--max-persons must be at least 1")
        images = discover(Path(args.data), args.max_persons)
        say(f"{len(images)} images from {len({i.person for i in images})} people")
        rows = evaluate(images, engines or ServiceEngines(args.min_quality),
                        args.fp_thresholds, args.iris_thresholds, args.max_impostors or None, say)
        if args.out == "-":
            write_csv(rows, sys.stdout)
        else:
            with open(args.out, "w", newline="", encoding="utf-8") as handle:
                write_csv(rows, handle)
    except (EvalError, OSError) as error:
        say(f"error: {error}")
        return 1

    for row in (r for r in rows if r["configured"] == "yes"):
        say(f"configured {row['modality']:11s} FRR {row['frr'] or 'n/a'} ({row['genuine_trials']} genuine)  "
            f"FAR {row['far'] or 'n/a'} ({row['impostor_trials']} impostor)")
    for message in warnings(rows):
        say(f"WARNING {message}")
    say(f"wrote {len(rows)} rows" + ("" if args.out == "-" else f" to {args.out}"))
    return 0


if __name__ == "__main__":
    sys.exit(main())
