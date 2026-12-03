# biometric-service

Matching engines for the desk identity check (Phase 1). Internal only.

- **Fingerprint:** SourceAFIS for Java 3.18.1 (Apache-2.0), run as a Java worker process.
- **Iris:** open-iris 1.11.2 (MIT), run in process.
- **CPU only.** No scanner hardware is involved. Capture happens elsewhere (Phase 2).

## Network and access

- Attached only to the `biometric` Docker network, which is `internal: true`. It has no route
  outside the host and publishes no ports.
- The `app` container is also attached to `biometric` so it can call this service. The app keeps
  its default network, so its existing connectivity is unchanged.
- Every POST endpoint needs the header `X-Biometric-Secret: <BIOMETRIC_SHARED_SECRET>`. The
  secret is compared in constant time, and the check happens before the body is read.
- The service refuses to start if the secret is missing or shorter than 32 characters.

## API

| Method | Path | Body | Success response |
|---|---|---|---|
| GET | `/healthz` | none (no secret needed) | `200 {"status":"ok"}` |
| POST | `/fp/template` | raw image bytes (PNG, BMP, etc.) | `200 {"template": "<base64>", "quality": 0-100}` |
| POST | `/fp/compare` | `{"probe": "<base64>", "candidate": "<base64>"}` | `200 {"score": <float>}`, higher = more similar |
| POST | `/iris/template?eye=left\|right` | raw image bytes (grayscale IR eye image) | `200 {"template": {"iris_codes","mask_codes","iris_code_version"}}` |
| POST | `/iris/compare` | `{"probe": {...template}, "candidate": {...template}}` | `200 {"distance": <float>}`, lower = more similar |

Errors are fixed codes, never echoed input:

| Status | `error` | Meaning |
|---|---|---|
| 400 | `invalid_base64`, `not_an_image`, `malformed_iris_template`, `eye_must_be_left_or_right` | Bad request body |
| 401 | `unauthorised` | Missing or wrong secret |
| 404 | `not_found` | Unknown route |
| 413 | `payload_too_large` | Image over `BIOMETRIC_MAX_IMAGE_BYTES` (default 8 MB) |
| 422 | `extraction_failed` | Engine ran but could not use the input (no face/finger/iris found) |
| 500 | `internal` | Unexpected error; only the exception type is written to stderr |
| 503 | `engine_unavailable` | Fingerprint worker unavailable |

## Fingerprint quality (provisional)

SourceAFIS accepts almost any image: blank or blurred captures give a template that scores about
zero. `/fp/template` therefore also returns `quality` (0-100) from `app/fp_quality.py`, and the
app rejects captures below `academiq.biometric.min_fingerprint_quality`.

This is a home-made heuristic (contrast and ridge direction per block), **not NIST NFIQ 2**. It was
calibrated on three sample prints only: usable images scored 84-97 and degraded ones 0-33. It
assumes about 500 dpi. Validate or replace it before any real use. open-iris rejects poor iris
images itself.

## Privacy rules

- Images and templates are processed in memory. The code never opens a file for writing.
  The test suite checks that requests create no new files in the temp or working directories.
- Request lines, headers and bodies are never logged. The HTTP server's logging is disabled.
- The SourceAFIS worker's stderr is discarded, so engine diagnostics cannot reach container logs.
- Responses are sent with `Cache-Control: no-store`.
- Only the Laravel app, through the internal network and the secret, can call the service.
  Similarity scores are returned to the app only. The app never shows them to employers (Phase 4).

## Build and runtime details

- Multi-stage Dockerfile. Stage 1 compiles `java/SafisWorker.java` against pinned jars.
  Stage 2 is `python:3.10-slim-bookworm` with a JRE.
- The open-iris segmentation model (`iris_semseg_upp_scse_mobilenetv2.onnx`, from HuggingFace)
  is downloaded at build time into the package's `assets/` folder. Its SHA-256 is printed in the
  build log. At run time `HF_HUB_OFFLINE=1`, so the service makes no network calls.
- Runs as a non-root user (uid 10001). Compose sets a read-only root filesystem, a `/tmp` tmpfs,
  `no-new-privileges`, all capabilities dropped, and a 2 GB memory limit.
- `INSTALL_TESTS=1` (the default) also installs pytest. Set `BIOMETRIC_INSTALL_TESTS=0` in `.env`
  for a production image without test tooling.

## Run the tests

The tests use the real engines and the sample images from Phase 0.

```sh
sh biometric-spike/fetch-samples.sh     # downloads the sample images (not committed)
docker compose build biometric-service
docker compose run --rm -v "$PWD/biometric-spike/samples:/samples:ro" biometric-service \
  python -m pytest -q -p no:cacheprovider tests
```

The tests start the real HTTP server on a random local port and cover: health, the secret on each
endpoint (with a check that no engine runs without it), genuine-vs-impostor ranking for fingerprint,
self-vs-mirror distance for iris, malformed and oversized input, no disk writes, no console output,
refusal to start with a weak secret, and worker restart after a crash.

## Known limitations (carried into later phases)

- **Secret rotation** requires restarting the container. There is no key rollover.
- **Untrusted template input.** `/fp/compare` and `/iris/compare` accept templates from the caller.
  The only caller is the authenticated app, but a compromised app could feed crafted templates to
  the parsers. Parser hardening is a follow-up.
- **Single worker per engine.** Requests on the same engine are serialised. Throughput is fine for
  desk use, not for bulk processing.
- **Model provenance.** The build prints the iris model hash but does not enforce a HuggingFace
  revision. The reviewed hash is recorded in `docs/SECURITY.md`; compare it after a rebuild.
- **No liveness detection.** The service matches whatever image it receives. See `docs/SECURITY.md`.
