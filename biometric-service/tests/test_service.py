import base64
import json
import os
import subprocess
import sys
import tempfile
import urllib.error
import urllib.request
from pathlib import Path

import numpy as np
import pytest
from PIL import Image, ImageFilter
import io

import app.server as server_module


def call(base, path, body=b"", secret=None, headers=None, method="POST"):
    req_headers = dict(headers or {})
    if secret is not None:
        req_headers["X-Biometric-Secret"] = secret
    if method == "POST":
        req_headers.setdefault("Content-Type", "application/octet-stream")
        req_headers.setdefault("Content-Length", str(len(body)))
    req = urllib.request.Request(base + path, data=body if method == "POST" else None,
                                 headers=req_headers, method=method)
    try:
        with urllib.request.urlopen(req, timeout=60) as resp:
            return resp.status, json.loads(resp.read() or b"{}")
    except urllib.error.HTTPError as err:
        raw = err.read()
        return err.code, json.loads(raw) if raw else {}


def json_post(base, path, payload, secret):
    return call(base, path, json.dumps(payload).encode(), secret=secret,
                headers={"Content-Type": "application/json"})


def b64(data: bytes) -> str:
    return base64.b64encode(data).decode("ascii")


def snapshot(dirs):
    seen = set()
    for d in dirs:
        for root, _, files in os.walk(d):
            for f in files:
                seen.add(os.path.join(root, f))
    return seen


def test_healthz_needs_no_secret(base_url):
    status, body = call(base_url, "/healthz", method="GET")
    assert status == 200 and body == {"status": "ok"}


@pytest.mark.parametrize("path", ["/fp/template", "/iris/template", "/fp/compare", "/iris/compare"])
@pytest.mark.parametrize("secret", [None, "wrong-secret-that-is-long-enough-0000"])
def test_every_post_requires_the_shared_secret(base_url, engines, monkeypatch, path, secret):
    fp, iris = engines

    def must_not_run(*a, **k):
        raise AssertionError("engine reached without a valid secret")

    monkeypatch.setattr(fp, "template", must_not_run)
    monkeypatch.setattr(fp, "compare", must_not_run)
    monkeypatch.setattr(iris, "template", must_not_run)
    monkeypatch.setattr(iris, "compare", must_not_run)
    status, body = call(base_url, path, b"{}", secret=secret,
                        headers={"Content-Type": "application/json"})
    assert status == 401
    assert body == {"error": "unauthorised"}


def test_unknown_route_is_404(base_url, secret):
    status, _ = call(base_url, "/nope", b"", secret=secret)
    assert status == 404


def test_fp_template_and_compare_rank_genuine_above_impostor(base_url, secret, fp_samples):
    status, body = call(base_url, "/fp/template", fp_samples["probe"], secret=secret)
    assert status == 200
    probe = body["template"]
    _, g = call(base_url, "/fp/template", fp_samples["genuine"], secret=secret)
    _, i = call(base_url, "/fp/template", fp_samples["impostor"], secret=secret)

    status, genuine = json_post(base_url, "/fp/compare", {"probe": probe, "candidate": g["template"]}, secret)
    assert status == 200
    status, impostor = json_post(base_url, "/fp/compare", {"probe": probe, "candidate": i["template"]}, secret)
    assert status == 200
    assert genuine["score"] > impostor["score"]


def test_fp_template_rejects_non_image_without_echo(base_url, secret):
    marker = b"NOT-AN-IMAGE-MARKER-123"
    status, body = call(base_url, "/fp/template", marker, secret=secret)
    assert status == 422
    assert body == {"error": "extraction_failed"}
    assert b"MARKER" not in json.dumps(body).encode()


def test_fp_compare_rejects_bad_base64(base_url, secret):
    status, body = json_post(base_url, "/fp/compare", {"probe": "!!!", "candidate": "!!!"}, secret)
    assert status == 400
    assert body["error"] == "invalid_base64"


def test_iris_self_match_is_closer_than_mirrored_image(base_url, secret, iris_sample):
    status, body = call(base_url, "/iris/template?eye=left", iris_sample, secret=secret)
    assert status == 200
    probe = body["template"]
    assert set(probe) == {"iris_codes", "mask_codes", "iris_code_version"}

    arr = np.array(Image.open(io.BytesIO(iris_sample)).convert("L"))
    buf = io.BytesIO()
    Image.fromarray(np.fliplr(arr).copy()).save(buf, format="PNG")
    _, mirror = call(base_url, "/iris/template", buf.getvalue(), secret=secret)

    _, self_cmp = json_post(base_url, "/iris/compare", {"probe": probe, "candidate": probe}, secret)
    _, mirror_cmp = json_post(base_url, "/iris/compare", {"probe": probe, "candidate": mirror["template"]}, secret)
    assert self_cmp["distance"] < 0.05
    assert mirror_cmp["distance"] > self_cmp["distance"]


def test_iris_rejects_bad_eye_and_non_image(base_url, secret, iris_sample):
    status, body = call(base_url, "/iris/template?eye=middle", iris_sample, secret=secret)
    assert status == 400 and body["error"] == "eye_must_be_left_or_right"
    status, body = call(base_url, "/iris/template", b"garbage-bytes-xyz", secret=secret)
    assert status == 400 and body["error"] == "not_an_image"


@pytest.mark.parametrize("bad", [
    {"probe": "x", "candidate": "y"},
    {"probe": {"iris_codes": 1, "mask_codes": "a", "iris_code_version": "v"}, "candidate": {}},
    {"probe": {"iris_codes": "AAAA", "mask_codes": "AAAA", "iris_code_version": "v", "extra": 1}, "candidate": {}},
])
def test_iris_compare_rejects_malformed_templates(base_url, secret, bad):
    status, body = json_post(base_url, "/iris/compare", bad, secret)
    assert status == 400
    assert body["error"] == "malformed_iris_template"


def test_oversized_image_is_refused_before_reading(base_url, secret, monkeypatch):
    monkeypatch.setattr(server_module, "MAX_IMAGE_BYTES", 1000)
    status, body = call(base_url, "/fp/template", b"x" * 5000, secret=secret)
    assert status == 413 and body == {"error": "payload_too_large"}


def test_requests_write_nothing_to_disk(base_url, secret, fp_samples, iris_sample):
    dirs = [tempfile.gettempdir(), os.getcwd()]
    before = snapshot(dirs)
    call(base_url, "/fp/template", fp_samples["probe"], secret=secret)
    call(base_url, "/iris/template", iris_sample, secret=secret)
    call(base_url, "/fp/template", b"junk", secret=secret)
    after = snapshot(dirs)
    assert after - before == set()


def test_requests_produce_no_console_output(base_url, secret, fp_samples, capfd):
    capfd.readouterr()
    call(base_url, "/fp/template", fp_samples["probe"], secret=secret)
    call(base_url, "/fp/template", b"NOT-AN-IMAGE-MARKER", secret=secret)
    call(base_url, "/fp/template", b"x", secret="bad")
    out, err = capfd.readouterr()
    assert out == "" and err == ""


def test_refuses_to_start_without_a_strong_secret():
    env = {k: v for k, v in os.environ.items() if k != "BIOMETRIC_SHARED_SECRET"}
    env["BIOMETRIC_SHARED_SECRET"] = "short"
    root = Path(__file__).resolve().parent.parent
    result = subprocess.run([sys.executable, "-m", "app.server"], cwd=root, env=env,
                            capture_output=True, timeout=60)
    assert result.returncode == 1
    assert b"BIOMETRIC_SHARED_SECRET" in result.stderr


def test_fingerprint_worker_restarts_after_a_crash(engines, fp_samples):
    fp, _ = engines
    first = fp.template(fp_samples["probe"])
    fp._proc.kill()
    fp._proc.wait()
    again = fp.template(fp_samples["probe"])
    assert len(again) > 0 and len(first) > 0


MIN_QUALITY = 50


def _png(img) -> bytes:
    buf = io.BytesIO()
    img.save(buf, format="PNG")
    return buf.getvalue()


@pytest.mark.parametrize("name", ["probe", "genuine", "impostor"])
def test_usable_prints_pass_the_quality_threshold(base_url, secret, fp_samples, name):
    _, body = call(base_url, "/fp/template", fp_samples[name], secret=secret)
    assert body["quality"] >= MIN_QUALITY


@pytest.mark.parametrize("kind", ["blank", "noise", "blur3", "blur8", "lowres", "partial"])
def test_degraded_prints_fall_below_the_quality_threshold(base_url, secret, fp_samples, kind):
    img = Image.open(io.BytesIO(fp_samples["probe"])).convert("L")
    w, h = img.size
    if kind == "blank":
        bad = Image.new("L", (w, h), 255)
    elif kind == "noise":
        bad = Image.fromarray(np.random.default_rng(1).integers(0, 256, (h, w), dtype=np.uint8))
    elif kind.startswith("blur"):
        bad = img.filter(ImageFilter.GaussianBlur(int(kind[4:])))
    elif kind == "lowres":
        bad = img.resize((w // 6, h // 6)).resize((w, h))
    else:
        bad = Image.new("L", (w, h), 255)
        bad.paste(img.crop((w // 3, h // 3, 2 * w // 3, 2 * h // 3)), (w // 3, h // 3))
    status, body = call(base_url, "/fp/template", _png(bad), secret=secret)
    assert status == 200
    assert body["quality"] < MIN_QUALITY
