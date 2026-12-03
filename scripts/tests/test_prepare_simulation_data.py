import contextlib
import io
import sys
import tempfile
import unittest
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent.parent))
import prepare_simulation_data as prep

try:
    from PIL import Image
except ImportError:
    Image = None


class PrepareTest(unittest.TestCase):
    def setUp(self):
        self._tmp = tempfile.TemporaryDirectory()
        self.tmp = Path(self._tmp.name)
        self.source = self.tmp / "dataset"
        self.out = self.tmp / "simulation"
        self.source.mkdir()

    def tearDown(self):
        self._tmp.cleanup()

    def add(self, relative: str, content: bytes = None) -> Path:
        path = self.source / relative
        path.parent.mkdir(parents=True, exist_ok=True)
        path.write_bytes(content if content is not None else relative.encode())
        return path

    def run_script(self, *args):
        out, err = io.StringIO(), io.StringIO()
        with contextlib.redirect_stdout(out), contextlib.redirect_stderr(err):
            code = prep.main([*args, "--source", str(self.source), "--out", str(self.out)])
        return code, out.getvalue(), err.getvalue()

    def produced(self):
        return sorted(p.relative_to(self.out).as_posix() for p in self.out.rglob("*") if p.is_file())

    def test_socofing_real_and_altered_images(self):
        self.add("Real/1__M_Left_index_finger.BMP")
        self.add("Real/1__M_Right_thumb_finger.BMP")
        self.add("Real/10__F_Left_little_finger.BMP")
        self.add("Real/2_F_Right_index_finger.bmp")
        self.add("Altered/Altered-Easy/1__M_Left_index_finger_CR.BMP")
        self.add("Altered/Altered-Hard/1__M_Left_index_finger_Zcut.BMP")
        self.add("Real/notes.txt")

        code, out, err = self.run_script("socofing")

        self.assertEqual(0, code, err)
        self.assertEqual([
            "fingerprint/sim-001/left_index__easy-cr.bmp",
            "fingerprint/sim-001/left_index__hard-zcut.bmp",
            "fingerprint/sim-001/left_index__real.bmp",
            "fingerprint/sim-001/right_thumb__real.bmp",
            "fingerprint/sim-002/right_index__real.bmp",
            "fingerprint/sim-003/left_little__real.bmp",
        ], self.produced())
        self.assertEqual(b"Real/1__M_Left_index_finger.BMP",
                         (self.out / "fingerprint/sim-001/left_index__real.bmp").read_bytes())
        self.assertIn("prepared 3 people: 6 images copied", out)

    def test_fvc_fingers_are_grouped_into_virtual_people(self):
        for finger in (101, 102, 103, 104):
            for impression in (1, 2):
                self.add(f"{finger}_{impression}.tif")

        code, _, err = self.run_script("fvc")

        self.assertEqual(0, code, err)
        self.assertEqual([
            "fingerprint/sim-001/left_index__01.tif", "fingerprint/sim-001/left_index__02.tif",
            "fingerprint/sim-001/right_index__01.tif", "fingerprint/sim-001/right_index__02.tif",
            "fingerprint/sim-002/left_index__01.tif", "fingerprint/sim-002/left_index__02.tif",
            "fingerprint/sim-002/right_index__01.tif", "fingerprint/sim-002/right_index__02.tif",
        ], self.produced())

    def test_fvc_refuses_to_mix_databases(self):
        self.add("DB1_B/101_1.tif")
        self.add("DB2_B/101_1.tif")
        code, _, err = self.run_script("fvc")
        self.assertEqual(1, code)
        self.assertIn("several FVC databases", err)
        self.assertFalse(self.out.exists())

    def test_casia_interval_and_thousand_names(self):
        self.add("001/L/S1001L01.jpg")
        self.add("001/R/S1001R01.jpg")
        self.add("002/L/S5002L07.jpg")

        code, _, err = self.run_script("casia")

        self.assertEqual(0, code, err)
        self.assertEqual([
            "iris/sim-001/left__01.jpg",
            "iris/sim-001/right__01.jpg",
            "iris/sim-002/left__07.jpg",
        ], self.produced())

    def test_limit_persons(self):
        for subject in ("001", "002", "003"):
            self.add(f"S1{subject}L01.jpg")
        code, _, err = self.run_script("casia", "--limit-persons", "2")
        self.assertEqual(0, code, err)
        self.assertEqual(["iris/sim-001/left__01.jpg", "iris/sim-002/left__01.jpg"], self.produced())

    def test_existing_people_need_force_and_force_replaces_them(self):
        self.add("S1001L01.jpg")
        self.assertEqual(0, self.run_script("casia")[0])
        stale = self.out / "iris/sim-001/right__stale.jpg"
        stale.write_bytes(b"old")

        code, _, err = self.run_script("casia")
        self.assertEqual(1, code)
        self.assertIn("--force", err)
        self.assertTrue(stale.exists())

        self.assertEqual(0, self.run_script("casia", "--force")[0])
        self.assertEqual(["iris/sim-001/left__01.jpg"], self.produced())

    def test_source_files_are_left_untouched(self):
        original = self.add("S1001L01.jpg", b"original-bytes")
        self.run_script("casia")
        self.assertEqual(b"original-bytes", original.read_bytes())

    def manifest(self, *rows):
        path = self.tmp / "manifest.csv"
        path.write_text("\n".join(["file,person_id,position,sample", *rows]), encoding="utf-8")
        return str(path)

    def test_manifest_keeps_its_own_person_ids(self):
        self.add("a.png")
        manifest = self.manifest("a.png,alice,right_index,first")
        code, _, err = self.run_script("manifest", "--modality", "fingerprint", "--manifest", manifest)
        self.assertEqual(0, code, err)
        self.assertEqual(["fingerprint/alice/right_index__first.png"], self.produced())

    def test_manifest_rejects_unsafe_rows(self):
        self.add("a.png")
        (self.tmp / "outside.png").write_bytes(b"x")
        bad_rows = {
            "../outside.png,alice,left,1": "inside --source",
            "a.png,../alice,left,1": "invalid person_id",
            "a.png,alice,nose,1": "position must be",
            "a.png,alice,left,has_underscore": "sample may contain",
        }
        for row, message in bad_rows.items():
            code, _, err = self.run_script("manifest", "--modality", "iris", "--manifest", self.manifest(row))
            self.assertEqual(1, code, row)
            self.assertIn(message, err)
        self.assertFalse(self.out.exists())

    def test_two_images_for_one_slot_are_refused(self):
        self.add("x/S1001L01.jpg")
        self.add("y/S1001L01.jpg")
        code, _, err = self.run_script("casia")
        self.assertEqual(1, code)
        self.assertIn("two source images", err)
        self.assertFalse(self.out.exists())

    def test_empty_source_is_an_error(self):
        code, _, err = self.run_script("casia")
        self.assertEqual(1, code)
        self.assertIn("no matching images", err)

    @unittest.skipIf(Image is None, "Pillow not installed")
    def test_make_poor_creates_degraded_copies_per_position(self):
        for name in ("S1001L01.png", "S1001L02.png", "S1001R01.png"):
            buffer = io.BytesIO()
            image = Image.new("L", (120, 90), 0)
            image.paste(255, (40, 30, 80, 60))
            image.save(buffer, format="PNG")
            self.add(name, buffer.getvalue())

        code, out, err = self.run_script("casia", "--make-poor")

        self.assertEqual(0, code, err)
        self.assertIn("4 poor-quality images made", out)
        names = [n for n in self.produced() if "poor" in n]
        self.assertEqual([
            "iris/sim-001/left__poor-blur.png", "iris/sim-001/left__poor-partial.png",
            "iris/sim-001/right__poor-blur.png", "iris/sim-001/right__poor-partial.png",
        ], names)
        original = (self.out / "iris/sim-001/left__01.png").read_bytes()
        self.assertNotEqual(original, (self.out / "iris/sim-001/left__poor-blur.png").read_bytes())


    @unittest.skipIf(Image is None, "Pillow not installed")
    def test_demo_builds_two_people_with_both_modalities(self):
        for name in ("fingerprint/probe.png", "fingerprint/genuine.png", "fingerprint/impostor.png", "iris/eye.png"):
            image = Image.new("L", (96, 96), 200)
            image.paste(0, (10, 20, 40, 70))
            path = self.source / name
            path.parent.mkdir(parents=True, exist_ok=True)
            image.save(path)

        code, out, err = self.run_script("demo")

        self.assertEqual(0, code, err)
        self.assertIn("prepared 2 people: 12 images copied", out)
        names = self.produced()
        for expected in ("fingerprint/demo-001/right_index__02.png", "fingerprint/demo-001/left_index__poor-blur.png",
                         "iris/demo-001/right__02.png", "iris/demo-002/left__01.png", "iris/demo-002/right__poor-partial.png"):
            self.assertIn(expected, names)
        self.assertEqual(1, self.run_script("demo")[0])
        self.assertEqual(0, self.run_script("demo", "--force")[0])

    def test_demo_without_samples_says_how_to_get_them(self):
        code, _, err = self.run_script("demo")
        self.assertEqual(1, code)
        self.assertIn("fetch-samples.sh", err if Image is not None else "fetch-samples.sh")

if __name__ == "__main__":
    unittest.main()
