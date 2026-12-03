import threading

from iris import IRISPipeline
from iris.io.dataclasses import IRImage, IrisTemplate
from iris.nodes.matcher.hamming_distance_matcher import HammingDistanceMatcher

from app.errors import BadInput, Rejected
from app.images import decode_gray

_SERIAL_KEYS = ("iris_codes", "mask_codes", "iris_code_version")


class IrisEngine:
    def __init__(self) -> None:
        self._lock = threading.Lock()
        self._pipeline = IRISPipeline()
        self._matcher = HammingDistanceMatcher()

    def template(self, image: bytes, eye_side: str = "left") -> dict:
        gray = decode_gray(image)
        with self._lock:
            out = self._pipeline.run(IRImage(img_data=gray, image_name="upload", eye_side=eye_side))
        if out["error"] is not None or out["iris_template"] is None:
            raise Rejected("no iris template could be extracted")
        return out["iris_template"].serialize()

    @staticmethod
    def _to_template(serialized: dict) -> IrisTemplate:
        if not isinstance(serialized, dict) or set(serialized) != set(_SERIAL_KEYS):
            raise BadInput("malformed iris template")
        if not all(isinstance(serialized[k], str) for k in _SERIAL_KEYS):
            raise BadInput("malformed iris template")
        try:
            return IrisTemplate.deserialize(serialized)
        except Exception as exc:
            raise BadInput("malformed iris template") from exc

    def compare(self, probe: dict, candidate: dict) -> float:
        a = self._to_template(probe)
        b = self._to_template(candidate)
        with self._lock:
            return float(self._matcher.run(template_probe=a, template_gallery=b))
