import cv2
import numpy as np

BLOCK = 16
MIN_CONTRAST = 9.0
MIN_COHERENCE = 0.55
FULL_AREA_BLOCKS = 200


def _block_sum(a: np.ndarray) -> np.ndarray:
    h, w = a.shape[0] // BLOCK, a.shape[1] // BLOCK
    return a[: h * BLOCK, : w * BLOCK].reshape(h, BLOCK, w, BLOCK).sum(axis=(1, 3))


def score(gray: np.ndarray) -> int:
    if gray.shape[0] < BLOCK or gray.shape[1] < BLOCK:
        return 0
    img = gray.astype(np.float32)
    band = cv2.GaussianBlur(img, (0, 0), 1.0) - cv2.GaussianBlur(img, (0, 0), 4.0)

    gx = cv2.Sobel(band, cv2.CV_32F, 1, 0, ksize=3)
    gy = cv2.Sobel(band, cv2.CV_32F, 0, 1, ksize=3)
    gxx, gyy, gxy = _block_sum(gx * gx), _block_sum(gy * gy), _block_sum(gx * gy)
    coherence = np.sqrt((gxx - gyy) ** 2 + 4 * gxy ** 2) / (gxx + gyy + 1e-6)

    n = BLOCK * BLOCK
    mean = _block_sum(band) / n
    contrast = np.sqrt(np.maximum(_block_sum(band * band) / n - mean ** 2, 0))

    foreground = contrast >= MIN_CONTRAST
    good = foreground & (coherence >= MIN_COHERENCE)
    area = min(1.0, good.sum() / FULL_AREA_BLOCKS)
    purity = good.sum() / max(int(foreground.sum()), 1)
    return int(round(100 * area * purity))
