#!/usr/bin/env python3
from __future__ import annotations

HELP = """Arrange a downloaded biometric dataset into AcademiQ's simulation layout.

    <out>/<modality>/<person_id>/<position>__<sample>.<ext>

Source files are only read and copied, never moved or changed. Datasets are NOT part of this
repository: download them yourself and follow their terms.

WHERE TO GET DATA (terms checked 2026-11-29; read them again before downloading)

  socofing  Fingerprint. https://www.kaggle.com/ruizgara/socofing
            Paper: https://arxiv.org/abs/1807.10609. Noncommercial, not-for-profit research only
            (CC BY-NC-SA 4.0). 600 subjects, 10 fingers. One real image per finger; the other
            images of a finger are synthetic alterations (Altered/Altered-Easy|Medium|Hard), so
            "genuine" comparisons on this set are not independent captures.

  fvc       Fingerprint. FVC2002 "set B" (for example DB1_B: 10 fingers, 8 impressions each,
            files named 101_1.tif), from the BioLab, University of Bologna
            (http://bias.csr.unibo.it/fvc2002/). The official terms were NOT verified when this
            was written: check them on the download page. Several real impressions per finger.
            It labels fingers, not people, so this script groups fingers into virtual people.

  casia     Iris (near infrared). CASIA-IrisV4, Interval or Thousand subset.
            https://hycasia.github.io/dataset/casia-irisv4 (downloads via biometrics.idealtest.org).
            "Released for research and educational purposes"; do not redistribute; publications
            must acknowledge it.

  manifest  Any other dataset: a CSV with the header  file,person_id,position,sample
            ("file" is relative to --source). Requires --modality.

  demo      NOT a dataset. Builds two stand-in people, demo-001 and demo-002, from the sample
            images that biometric-spike/fetch-samples.sh downloads (needs Pillow). Use it to try
            the screens: enrol demo-001 with the "01" images, then check with "02" (genuine),
            with demo-002 (impostor), or with a "poor" image. Several images are mirrored or
            rotated copies, so this shows that the flow works and says NOTHING about accuracy.

PERSON IDS
  People are numbered <prefix>-001, <prefix>-002, ... in sorted source order. Preparing a
  fingerprint set and an iris set with the same prefix gives people who have both. Those are
  VIRTUAL people: the fingerprint and the iris come from different real individuals.

POOR QUALITY
  --make-poor (needs Pillow) adds degraded copies named <position>__poor-blur.png and
  <position>__poor-partial.png, made from the first image of each finger or eye.

EXAMPLES
  sh biometric-spike/fetch-samples.sh && python scripts/prepare_simulation_data.py demo
  python scripts/prepare_simulation_data.py socofing --source ~/Downloads/SOCOFing --limit-persons 20 --make-poor
  python scripts/prepare_simulation_data.py casia --source ~/Downloads/CASIA-Iris-Interval --limit-persons 20 --make-poor
"""

import argparse
import csv
import re
import shutil
import sys
from collections import defaultdict
from pathlib import Path
from typing import NamedTuple

FINGERS = [f"{hand}_{finger}" for hand in ("right", "left")
           for finger in ("thumb", "index", "middle", "ring", "little")]
POSITIONS = {"fingerprint": FINGERS, "iris": ["left", "right"]}
EXTENSIONS = {".png", ".jpg", ".jpeg", ".bmp", ".tif", ".tiff"}
PERSON_ID = re.compile(r"[A-Za-z0-9][A-Za-z0-9_-]{0,63}")
SAMPLE = re.compile(r"[A-Za-z0-9][A-Za-z0-9-]{0,63}")
FVC_FINGER_ORDER = ["right_index", "left_index", "right_thumb", "left_thumb", "right_middle",
                    "left_middle", "right_ring", "left_ring", "right_little", "left_little"]

SOCOFING_NAME = re.compile(
    r"(\d+)_{1,2}[MF]_(Left|Right)_(little|ring|middle|index|thumb)_finger(?:_(Obl|CR|Zcut))?\.bmp",
    re.IGNORECASE)
FVC_NAME = re.compile(r"(\d+)_(\d+)\.(?:tif|tiff|bmp|png)", re.IGNORECASE)
CASIA_NAME = re.compile(r"S\d(\d{3})([LR])(\d{2})\.(?:jpg|jpeg|bmp|png)", re.IGNORECASE)


class Item(NamedTuple):
    source: Path
    subject: str
    position: str
    sample: str


class PrepareError(Exception):
    pass


def natural_key(text: str):
    return [int(p) if p.isdigit() else p.lower() for p in re.split(r"(\d+)", text)]


def files_under(source: Path):
    return sorted((p for p in source.rglob("*") if p.is_file() and p.suffix.lower() in EXTENSIONS),
                  key=lambda p: natural_key(p.as_posix()))


def read_socofing(source: Path):
    for path in files_under(source):
        m = SOCOFING_NAME.fullmatch(path.name)
        if not m:
            continue
        subject, hand, finger, alteration = m.groups()
        sample = "real"
        if alteration:
            level = next((lv for lv in ("easy", "medium", "hard")
                          if f"altered-{lv}" in path.parent.name.lower()), None)
            if level is None:
                continue
            sample = f"{level}-{alteration.lower()}"
        yield Item(path, str(int(subject)), f"{hand.lower()}_{finger.lower()}", sample)


def read_fvc(source: Path, fingers_per_person: int):
    if not 1 <= fingers_per_person <= len(FVC_FINGER_ORDER):
        raise PrepareError("--fingers-per-person must be between 1 and 10")
    matches = [(p, m) for p in files_under(source) if (m := FVC_NAME.fullmatch(p.name))]
    if len({p.parent for p, _ in matches}) > 1:
        raise PrepareError("--source holds several FVC databases (finger numbers repeat); "
                           "point it at one folder, for example DB1_B")
    fingers = sorted({int(m.group(1)) for _, m in matches})
    for path, m in matches:
        index = fingers.index(int(m.group(1)))
        yield Item(path, str(index // fingers_per_person),
                   FVC_FINGER_ORDER[index % fingers_per_person], f"{int(m.group(2)):02d}")


def read_casia(source: Path):
    for path in files_under(source):
        m = CASIA_NAME.fullmatch(path.name)
        if m:
            subject, eye, number = m.groups()
            yield Item(path, subject, "left" if eye.upper() == "L" else "right", number)


def read_manifest(source: Path, manifest: Path, modality: str):
    root = source.resolve()
    with manifest.open(newline="", encoding="utf-8-sig") as handle:
        reader = csv.DictReader(handle)
        if reader.fieldnames is None or not {"file", "person_id", "position", "sample"} <= set(reader.fieldnames):
            raise PrepareError("manifest needs the header: file,person_id,position,sample")
        for line, row in enumerate(reader, start=2):
            path = (root / row["file"]).resolve()
            if not path.is_relative_to(root) or not path.is_file():
                raise PrepareError(f"manifest line {line}: file not found inside --source")
            if path.suffix.lower() not in EXTENSIONS:
                raise PrepareError(f"manifest line {line}: unsupported image type")
            if row["position"] not in POSITIONS[modality]:
                raise PrepareError(f"manifest line {line}: position must be one of {', '.join(POSITIONS[modality])}")
            if not PERSON_ID.fullmatch(row["person_id"] or ""):
                raise PrepareError(f"manifest line {line}: invalid person_id")
            if not SAMPLE.fullmatch(row["sample"] or ""):
                raise PrepareError(f"manifest line {line}: sample may contain only letters, digits and '-'")
            yield Item(path, row["person_id"], row["position"], row["sample"])


def plan(items, prefix: str | None, limit: int | None):
    people = defaultdict(list)
    for item in items:
        people[item.subject].append(item)
    if not people:
        raise PrepareError("no matching images found: check --source and the dataset type")

    ordered = sorted(people, key=natural_key)
    if limit is not None:
        ordered = ordered[:limit]

    destinations: dict[tuple[str, str], Path] = {}
    for number, subject in enumerate(ordered, start=1):
        person = subject if prefix is None else f"{prefix}-{number:03d}"
        for item in people[subject]:
            key = (person, f"{item.position}__{item.sample}")
            if key in destinations:
                raise PrepareError(f"two source images map to {person}/{key[1]} "
                                   f"({destinations[key].name} and {item.source.name})")
            destinations[key] = item.source
    return {f"{person}/{stem}{src.suffix.lower()}": src for (person, stem), src in destinations.items()}


def make_poor(target_dir: Path, written: list[Path]) -> int:
    try:
        from PIL import Image, ImageFilter
    except ImportError as exc:
        raise PrepareError("--make-poor needs Pillow: pip install pillow") from exc

    first: dict[tuple[Path, str], Path] = {}
    for path in sorted(written, key=lambda p: natural_key(p.as_posix())):
        position, sample = path.stem.split("__", 1)
        if not sample.startswith("poor"):
            first.setdefault((path.parent, position), path)

    count = 0
    for (folder, position), path in first.items():
        with Image.open(path) as image:
            gray = image.convert("L")
        width, height = gray.size
        blurred = gray.filter(ImageFilter.GaussianBlur(max(4, min(width, height) // 50)))
        partial = Image.new("L", gray.size, 255)
        partial.paste(gray.crop((0, 0, width // 3, height // 3)), (0, 0))
        for name, result in (("poor-blur", blurred), ("poor-partial", partial)):
            result.save(folder / f"{position}__{name}.png")
            count += 1
    return count


def demo_images(source: Path):
    try:
        from PIL import Image, ImageEnhance, ImageOps
    except ImportError as exc:
        raise PrepareError("demo needs Pillow: pip install pillow") from exc

    def load(relative: str):
        path = source / relative
        if not path.is_file():
            raise PrepareError(f"sample image missing: {path} (run biometric-spike/fetch-samples.sh)")
        with Image.open(path) as image:
            return image.convert("L")

    def again(image, degrees: float):
        turned = image.rotate(degrees, resample=Image.BILINEAR, fillcolor=int(image.getpixel((2, 2))))
        return ImageEnhance.Brightness(turned).enhance(0.93)

    print_a = load("fingerprint/probe.png")
    print_a_again = load("fingerprint/genuine.png")
    print_b = load("fingerprint/impostor.png")
    eye = load("iris/eye.png")
    mirrored_eye = ImageOps.mirror(eye)
    fp, iris, one, two = "fingerprint", "iris", "demo-001", "demo-002"
    return {
        (fp, one, "right_index__01"): print_a,
        (fp, one, "right_index__02"): print_a_again,
        (fp, one, "left_index__01"): print_b,
        (fp, one, "left_index__02"): again(print_b, 6),
        (fp, two, "right_index__01"): ImageOps.mirror(print_a),
        (fp, two, "left_index__01"): ImageOps.mirror(print_b),
        (iris, one, "left__01"): eye,
        (iris, one, "left__02"): again(eye, 2),
        (iris, one, "right__01"): mirrored_eye,
        (iris, one, "right__02"): again(mirrored_eye, 2),
        (iris, two, "left__01"): mirrored_eye,
        (iris, two, "right__01"): eye,
    }


def prepare_demo(args) -> tuple[int, int, int]:
    default = Path(__file__).resolve().parent.parent / "biometric-spike" / "samples"
    images = demo_images(Path(args.source).expanduser() if args.source else default)
    out = Path(args.out).expanduser()
    folders = {out / modality / person for modality, person, _ in images}
    existing = sorted(f for f in folders if f.exists())
    if existing and not args.force:
        raise PrepareError(f"demo people already exist (for example {existing[0]}). Use --force to replace them.")
    for folder in existing:
        shutil.rmtree(folder)

    written = defaultdict(list)
    for (modality, person, name), image in images.items():
        destination = out / modality / person / f"{name}.png"
        destination.parent.mkdir(parents=True, exist_ok=True)
        image.save(destination)
        written[modality].append(destination)
    poor = sum(make_poor(out / modality, paths) for modality, paths in written.items())
    return len({person for _, person, _ in images}), len(images), poor


def prepare(args) -> tuple[int, int, int]:
    if args.dataset == "demo":
        return prepare_demo(args)
    if not args.source:
        raise PrepareError("--source is required for this dataset")
    source = Path(args.source).expanduser()
    if not source.is_dir():
        raise PrepareError(f"--source is not a folder: {source}")
    if args.limit_persons is not None and args.limit_persons < 1:
        raise PrepareError("--limit-persons must be at least 1")
    if not PERSON_ID.fullmatch(args.prefix):
        raise PrepareError("--prefix may contain only letters, digits, '-' and '_'")

    prefix: str | None = args.prefix
    if args.dataset == "manifest":
        if not args.modality or not args.manifest:
            raise PrepareError("manifest needs --modality and --manifest")
        modality, prefix = args.modality, None
        items = read_manifest(source, Path(args.manifest).expanduser(), modality)
    else:
        modality = "iris" if args.dataset == "casia" else "fingerprint"
        if args.dataset == "socofing":
            items = read_socofing(source)
        elif args.dataset == "fvc":
            items = read_fvc(source, args.fingers_per_person)
        else:
            items = read_casia(source)

    files = plan(items, prefix, args.limit_persons)
    target = Path(args.out).expanduser() / modality

    existing = {Path(name).parts[0] for name in files if (target / Path(name).parts[0]).exists()}
    if existing and not args.force:
        raise PrepareError(f"{len(existing)} person folder(s) already exist in {target} "
                           f"(for example {sorted(existing)[0]}). Use --force to replace them.")
    for person in existing:
        shutil.rmtree(target / person)

    written = []
    for name, src in files.items():
        destination = target / name
        destination.parent.mkdir(parents=True, exist_ok=True)
        shutil.copyfile(src, destination)
        written.append(destination)

    poor = make_poor(target, written) if args.make_poor else 0
    people = len({Path(name).parts[0] for name in files})
    return people, len(written), poor


def build_parser() -> argparse.ArgumentParser:
    default_out = Path(__file__).resolve().parent.parent / "storage" / "simulation"
    parser = argparse.ArgumentParser(description=HELP, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("dataset", choices=["socofing", "fvc", "casia", "manifest", "demo"])
    parser.add_argument("--source", help="folder of the downloaded dataset (demo: defaults to biometric-spike/samples)")
    parser.add_argument("--out", default=str(default_out), help="simulation root (default: storage/simulation)")
    parser.add_argument("--prefix", default="sim", help="person id prefix (default: sim)")
    parser.add_argument("--limit-persons", type=int, default=20, help="how many people to copy (default: 20)")
    parser.add_argument("--fingers-per-person", type=int, default=2, help="fvc only (default: 2)")
    parser.add_argument("--modality", choices=sorted(POSITIONS), help="manifest only")
    parser.add_argument("--manifest", help="manifest only: path to the CSV")
    parser.add_argument("--make-poor", action="store_true", help="also create poor-quality images (needs Pillow)")
    parser.add_argument("--force", action="store_true", help="replace person folders that already exist")
    return parser


def main(argv=None) -> int:
    args = build_parser().parse_args(argv)
    try:
        people, copied, poor = prepare(args)
    except (PrepareError, OSError) as error:
        print(f"error: {error}", file=sys.stderr)
        return 1
    print(f"prepared {people} people: {copied} images copied, {poor} poor-quality images made")
    return 0


if __name__ == "__main__":
    sys.exit(main())
