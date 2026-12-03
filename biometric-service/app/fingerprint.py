import base64
import os
import subprocess
import threading


class EngineRejected(Exception):
    pass


class EngineFailure(Exception):
    pass


_JAVA = os.environ.get("BIOMETRIC_JAVA", "java")
_CLASSPATH = os.environ.get(
    "BIOMETRIC_JAVA_CP", "/opt/biometric/java/classes:/opt/biometric/java/lib/*"
)


class SafisEngine:
    def __init__(self) -> None:
        self._lock = threading.Lock()
        self._proc: subprocess.Popen | None = None
        with self._lock:
            self._start()

    def _start(self) -> None:
        self._proc = subprocess.Popen(
            [_JAVA, "-cp", _CLASSPATH, "SafisWorker"],
            stdin=subprocess.PIPE,
            stdout=subprocess.PIPE,
            stderr=subprocess.DEVNULL,
        )

    def _call(self, request: str) -> str:
        with self._lock:
            if self._proc is None or self._proc.poll() is not None:
                self._start()
            try:
                self._proc.stdin.write((request + "\n").encode("ascii"))
                self._proc.stdin.flush()
                response = self._proc.stdout.readline().decode("ascii").strip()
            except (BrokenPipeError, OSError) as exc:
                raise EngineFailure("worker unavailable") from exc
        if not response:
            raise EngineFailure("worker returned nothing")
        return response

    @staticmethod
    def _parse(response: str) -> str:
        status, _, payload = response.partition(" ")
        if status == "OK":
            return payload
        if status == "ERR":
            raise EngineRejected("engine rejected input")
        raise EngineFailure("unexpected worker response")

    def template(self, image: bytes) -> bytes:
        payload = self._parse(self._call("TEMPLATE " + base64.b64encode(image).decode("ascii")))
        return base64.b64decode(payload)

    def compare(self, probe: bytes, candidate: bytes) -> float:
        request = "COMPARE {} {}".format(
            base64.b64encode(probe).decode("ascii"),
            base64.b64encode(candidate).decode("ascii"),
        )
        return float(self._parse(self._call(request)))

    def close(self) -> None:
        with self._lock:
            if self._proc is not None and self._proc.poll() is None:
                self._proc.stdin.close()
                self._proc.wait(timeout=5)
