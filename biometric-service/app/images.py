import io

import numpy as np
from PIL import Image

from app.errors import BadInput

MAX_PIXELS = 12_000_000


def decode_gray(image: bytes) -> np.ndarray:
    try:
        img = Image.open(io.BytesIO(image))
    except Exception as exc:
        raise BadInput("not an image") from exc
    if img.width * img.height > MAX_PIXELS:
        raise BadInput("image too large")
    try:
        img.load()
        return np.array(img.convert("L"))
    except Exception as exc:
        raise BadInput("not an image") from exc
