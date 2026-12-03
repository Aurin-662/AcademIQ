import contextlib
import csv
import io
import re
import sys
import tempfile
import unittest
from pathlib import Path

SCRIPTS = Path(__file__).resolve().parent.parent
sys.path.insert(0, str(SCRIPTS))
import biometric_eval as ev


class FakeEngines:
    def __init__(self):
        self.compared = 0

    def template(self, image, data):
        if data.startswith(b"BAD"):
            return None
        identity, noise = data.decode().split()
        return identity, float(noise)

    def compare(self, modality, probe, candidate):
        self.compared += 1
        same = probe[0] == candidate[0]
        if modality == "fingerprint":
            return 100 - abs(probe[1] - candidate[1]) if same else probe[1] + candidate[1]
        return abs(probe[1] - candidate[1]) / 100 if same else 0.5 - (probe[1] + candidate[1]) / 100


class EvalTest(unittest.TestCase):
    def setUp(self):
        self._tmp = tempfile.TemporaryDirectory()
        self.root = Path(self._tmp.name) / "data"

    def tearDown(self):
        self._tmp.cleanup()

    def add(self, modality, person, name, content):
        path = self.root / modality / person / f"{name}.png"
        path.parent.mkdir(parents=True, exist_ok=True)
        path.write_text(content)

    def two_people(self):
        for modality, position in (("fingerprint", "right_index"), ("iris", "left")):
            for person, noises in (("p1", (0, 10)), ("p2", (20, 45))):
                for sample, noise in enumerate(noises, start=1):
                    self.add(modality, person, f"{position}__0{sample}", f"{modality}-{person} {noise}")

    def rows(self, fp=(40,), iris=(0.35,), **kwargs):
        return ev.evaluate(ev.discover(self.root), FakeEngines(), list(fp), list(iris), **kwargs)

    def pick(self, rows, modality, fp=None, iris=None):
        found = [r for r in rows if r["modality"] == modality
                 and (fp is None or r.get("fingerprint_threshold") == fp)
                 and (iris is None or r.get("iris_threshold") == iris)]
        self.assertEqual(1, len(found), found)
        return found[0]

    def test_fingerprint_rates_at_several_thresholds(self):
        self.two_people()
        rows = self.rows(fp=(40, 80, 95))
        expected = {40: (0, 2), 80: (1, 0), 95: (2, 0)}
        for threshold, (rejects, accepts) in expected.items():
            row = self.pick(rows, "fingerprint", fp=threshold)
            self.assertEqual((2, rejects, 4, accepts), (row["genuine_trials"], row["false_rejects"],
                                                        row["impostor_trials"], row["false_accepts"]))
            self.assertEqual(f"{rejects / 2:.6f}", row["frr"])
            self.assertEqual(f"{accepts / 4:.6f}", row["far"])

    def test_iris_distance_is_accepted_at_or_below_the_threshold(self):
        self.two_people()
        rows = self.rows(iris=(0.05, 0.10, 0.25))
        self.assertEqual((2, 1), (self.pick(rows, "iris", iris=0.05)["false_rejects"], self.pick(rows, "iris", iris=0.10)["false_rejects"]))
        self.assertEqual(0, self.pick(rows, "iris", iris=0.25)["false_rejects"])
        self.assertEqual(3, self.pick(rows, "iris", iris=0.25)["false_accepts"])

    def test_and_rule_needs_both_and_matches_a_brute_force_count(self):
        self.two_people()
        row = self.pick(self.rows(fp=(40,), iris=(0.25,)), "and", fp=40, iris=0.25)
        self.assertEqual((2, 0, 16), (row["genuine_trials"], row["false_rejects"], row["impostor_trials"]))
        fingers, eyes = [20, 45, 30, 55], [0.30, 0.05, 0.20, -0.05]
        brute = sum(f >= 40 and e <= 0.25 for f in fingers for e in eyes)
        self.assertEqual(brute, row["false_accepts"])
        self.assertEqual("", row.get("images", ""))

        strict = self.pick(self.rows(fp=(80,), iris=(0.25,)), "and", fp=80)
        self.assertEqual((1, 0), (strict["false_rejects"], strict["false_accepts"]))

    def test_no_and_rows_without_people_in_both_modalities(self):
        self.add("fingerprint", "a", "right_index__01", "x 1")
        self.add("iris", "b", "left__01", "y 1")
        rows = self.rows()
        self.assertNotIn("and", {r["modality"] for r in rows})
        self.assertEqual("", self.pick(rows, "fingerprint")["frr"])
        self.assertTrue(any("both modalities" in w for w in ev.warnings(rows)))

    def test_rejected_and_poor_images_are_counted_and_not_compared(self):
        self.two_people()
        self.add("fingerprint", "p1", "right_index__03", "BAD")
        self.add("fingerprint", "p1", "right_index__poor-blur", "BAD")
        self.add("fingerprint", "p1", "right_index__poor-slip", "fingerprint-p1 3")
        row = self.pick(self.rows(), "fingerprint")
        self.assertEqual((5, 1, 2, 1), (row["images"], row["images_rejected"], row["poor_images"], row["poor_images_rejected"]))
        self.assertEqual((2, 4), (row["genuine_trials"], row["impostor_trials"]))

    def test_different_positions_are_never_compared(self):
        self.add("fingerprint", "a", "right_index__01", "a 1")
        self.add("fingerprint", "a", "left_index__01", "a 1")
        self.add("fingerprint", "b", "right_thumb__01", "b 1")
        row = self.pick(self.rows(), "fingerprint")
        self.assertEqual((0, 0), (row["genuine_trials"], row["impostor_trials"]))

    def test_impostor_cap_and_person_limit(self):
        self.two_people()
        row = self.pick(self.rows(max_impostors=2), "fingerprint")
        self.assertEqual((2, 2), (row["genuine_trials"], row["impostor_trials"]))
        self.assertEqual({"p1"}, {i.person for i in ev.discover(self.root, max_persons=1)})

    def test_wilson_upper_bound(self):
        self.assertAlmostEqual(0.0370, ev.wilson_upper(0, 100), places=3)
        self.assertGreater(ev.wilson_upper(0, 10), 0.25)
        self.assertEqual(1.0, ev.wilson_upper(5, 5))

    def run_main(self, *args, engines=None):
        out, err = io.StringIO(), io.StringIO()
        with contextlib.redirect_stdout(out), contextlib.redirect_stderr(err):
            code = ev.main([str(self.root), *args], engines=engines or FakeEngines())
        return code, out.getvalue(), err.getvalue()

    def test_writes_a_csv_with_totals_only_and_warns_about_small_data(self):
        self.two_people()
        target = Path(self._tmp.name) / "result.csv"

        code, _, err = self.run_main("--out", str(target))

        self.assertEqual(0, code, err)
        rows = list(csv.DictReader(target.read_text().splitlines()))
        self.assertEqual(ev.COLUMNS, list(rows[0]))
        self.assertEqual(7 + 6 + 7 * 6, len(rows))
        configured = [r for r in rows if r["configured"] == "yes"]
        self.assertEqual(["fingerprint", "iris", "and"], [r["modality"] for r in configured])
        self.assertIn("TOO FEW", err)
        self.assertNotIn("p1", target.read_text())

    def test_stdout_output_is_clean_csv(self):
        self.two_people()
        code, out, _ = self.run_main("--out", "-", "--fp-thresholds", "40", "--iris-thresholds", "0.35")
        self.assertEqual(0, code)
        self.assertEqual(["fingerprint", "iris", "and"], [r["modality"] for r in csv.DictReader(out.splitlines())])

    def test_errors_are_reported(self):
        self.assertEqual(1, self.run_main()[0])
        with self.assertRaises(SystemExit), contextlib.redirect_stderr(io.StringIO()):
            ev.build_parser().parse_args(["x", "--fp-thresholds", "abc"])

    def test_defaults_match_the_application_config(self):
        config = (SCRIPTS.parent / "config" / "academiq.php").read_text(encoding="utf-8")
        number = lambda key: float(re.search(rf"'{key}' => ([0-9.]+)", config).group(1))
        self.assertEqual(ev.CONFIGURED["fingerprint"], number("fingerprint_min_score"))
        self.assertEqual(ev.CONFIGURED["iris"], number("iris_max_distance"))
        self.assertEqual(ev.CONFIGURED_MIN_QUALITY, number("min_fingerprint_quality"))
        self.assertIn(ev.CONFIGURED["fingerprint"], ev.DEFAULT_THRESHOLDS["fingerprint"])
        self.assertIn(ev.CONFIGURED["iris"], ev.DEFAULT_THRESHOLDS["iris"])


if __name__ == "__main__":
    unittest.main()
