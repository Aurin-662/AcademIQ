import base64
import binascii
import hmac
import json
import os
import sys
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from urllib.parse import parse_qs, urlsplit

from app import fp_quality
from app.errors import BadInput, Rejected
from app.fingerprint import EngineFailure, EngineRejected, SafisEngine
from app.images import decode_gray
from app.iris_engine import IrisEngine

MIN_SECRET_LENGTH = 32
MAX_IMAGE_BYTES = int(os.environ.get("BIOMETRIC_MAX_IMAGE_BYTES", 8 * 1024 * 1024))
MAX_JSON_BYTES = int(os.environ.get("BIOMETRIC_MAX_JSON_BYTES", 1024 * 1024))
SECRET_HEADER = "X-Biometric-Secret"


def _b64decode_strict(value: object) -> bytes:
    if not isinstance(value, str):
        raise BadInput("expected base64 string")
    try:
        return base64.b64decode(value, validate=True)
    except (binascii.Error, ValueError) as exc:
        raise BadInput("invalid base64") from exc


class _TooLarge(Exception):
    pass


def make_server(secret: bytes, fingerprint: SafisEngine, iris: IrisEngine, host: str, port: int):
    class Handler(BaseHTTPRequestHandler):
        server_version = "biometric"
        sys_version = ""
        protocol_version = "HTTP/1.1"

        def log_message(self, format, *args):
            return

        def _send(self, status: int, payload: dict) -> None:
            body = json.dumps(payload).encode("utf-8")
            self.send_response(status)
            self.send_header("Content-Type", "application/json")
            self.send_header("Content-Length", str(len(body)))
            self.send_header("Cache-Control", "no-store")
            self.end_headers()
            self.wfile.write(body)

        def _error(self, status: int, code: str) -> None:
            self._send(status, {"error": code})

        def _authorised(self) -> bool:
            supplied = self.headers.get(SECRET_HEADER, "").encode("utf-8")
            return hmac.compare_digest(supplied, secret)

        def _body(self, limit: int) -> bytes:
            length = self.headers.get("Content-Length")
            if length is None or not length.isdigit():
                raise BadInput("content-length required")
            size = int(length)
            if size > limit:
                raise _TooLarge()
            return self.rfile.read(size)

        def _json_body(self) -> dict:
            try:
                data = json.loads(self._body(MAX_JSON_BYTES).decode("utf-8"))
            except (UnicodeDecodeError, json.JSONDecodeError) as exc:
                raise BadInput("invalid json") from exc
            if not isinstance(data, dict):
                raise BadInput("expected a json object")
            return data

        def do_GET(self):
            if urlsplit(self.path).path == "/healthz":
                return self._send(200, {"status": "ok"})
            return self._error(404, "not_found")

        def do_POST(self):
            if not self._authorised():
                self.close_connection = True
                return self._error(401, "unauthorised")
            route = urlsplit(self.path)
            try:
                if route.path == "/fp/template":
                    return self._fp_template()
                if route.path == "/fp/compare":
                    return self._fp_compare()
                if route.path == "/iris/template":
                    return self._iris_template(route.query)
                if route.path == "/iris/compare":
                    return self._iris_compare()
                return self._error(404, "not_found")
            except _TooLarge:
                self.close_connection = True
                return self._error(413, "payload_too_large")
            except BadInput as exc:
                return self._error(400, str(exc).replace(" ", "_"))
            except (Rejected, EngineRejected):
                return self._error(422, "extraction_failed")
            except EngineFailure:
                return self._error(503, "engine_unavailable")
            except Exception as exc:
                sys.stderr.write(f"internal error: {type(exc).__name__}\n")
                return self._error(500, "internal")

        def _fp_template(self):
            image = self._body(MAX_IMAGE_BYTES)
            template = fingerprint.template(image)
            quality = fp_quality.score(decode_gray(image))
            return self._send(200, {"template": base64.b64encode(template).decode("ascii"), "quality": quality})

        def _fp_compare(self):
            data = self._json_body()
            probe = _b64decode_strict(data.get("probe"))
            candidate = _b64decode_strict(data.get("candidate"))
            return self._send(200, {"score": fingerprint.compare(probe, candidate)})

        def _iris_template(self, query: str):
            eye = parse_qs(query).get("eye", ["left"])[0]
            if eye not in ("left", "right"):
                raise BadInput("eye must be left or right")
            image = self._body(MAX_IMAGE_BYTES)
            return self._send(200, {"template": iris.template(image, eye_side=eye)})

        def _iris_compare(self):
            data = self._json_body()
            distance = iris.compare(data.get("probe"), data.get("candidate"))
            return self._send(200, {"distance": distance})

    server = ThreadingHTTPServer((host, port), Handler)
    server.daemon_threads = True
    return server


def main() -> None:
    secret = os.environ.get("BIOMETRIC_SHARED_SECRET", "")
    if len(secret) < MIN_SECRET_LENGTH:
        sys.stderr.write(
            f"refusing to start: BIOMETRIC_SHARED_SECRET must be set to at least {MIN_SECRET_LENGTH} characters\n"
        )
        sys.exit(1)

    fingerprint_engine = SafisEngine()
    iris_engine = IrisEngine()
    server = make_server(secret.encode("utf-8"), fingerprint_engine, iris_engine, "0.0.0.0", 8080)
    print("biometric-service listening on 8080", flush=True)
    try:
        server.serve_forever()
    finally:
        fingerprint_engine.close()


if __name__ == "__main__":
    main()
