import os
import threading
from pathlib import Path

import pytest

SECRET = "test-secret-" + "x" * 32
os.environ["BIOMETRIC_SHARED_SECRET"] = SECRET

SAMPLES = Path(os.environ.get("BIOMETRIC_TEST_SAMPLES", "/samples"))


def _sample(*parts: str) -> bytes:
    path = SAMPLES.joinpath(*parts)
    if not path.is_file():
        pytest.fail(
            f"missing sample image {path}. Run biometric-spike/fetch-samples.sh and mount "
            "biometric-spike/samples at /samples (see biometric-service/README.md)."
        )
    return path.read_bytes()


@pytest.fixture(scope="session")
def secret() -> str:
    return SECRET


@pytest.fixture(scope="session")
def engines():
    from app.fingerprint import SafisEngine
    from app.iris_engine import IrisEngine

    fp = SafisEngine()
    iris = IrisEngine()
    yield fp, iris
    fp.close()


@pytest.fixture(scope="session")
def base_url(engines):
    from app.server import make_server

    fp, iris = engines
    server = make_server(SECRET.encode(), fp, iris, "127.0.0.1", 0)
    thread = threading.Thread(target=server.serve_forever, daemon=True)
    thread.start()
    host, port = server.server_address[:2]
    yield f"http://{host}:{port}"
    server.shutdown()
    server.server_close()


@pytest.fixture(scope="session")
def fp_samples():
    return {
        "probe": _sample("fingerprint", "probe.png"),
        "genuine": _sample("fingerprint", "genuine.png"),
        "impostor": _sample("fingerprint", "impostor.png"),
    }


@pytest.fixture(scope="session")
def iris_sample():
    return _sample("iris", "eye.png")
