import os
import cv2
import numpy as np
from PIL import Image


def _quantize(rgba: np.ndarray, k: int):
    h, w = rgba.shape[:2]
    rgb = rgba[..., :3].reshape(-1, 3).astype(np.float32)
    opaque = rgba[..., 3].reshape(-1) > 10
    sample = rgb[opaque]
    if len(sample) == 0:
        raise ValueError("Image is fully transparent.")
    if len(sample) > 200_000:
        sample = sample[np.random.default_rng(1).choice(len(sample), 200_000, replace=False)]
    k = max(1, min(k, len(np.unique(sample, axis=0))))
    _, _, centers = cv2.kmeans(sample, k, None, (cv2.TERM_CRITERIA_EPS + cv2.TERM_CRITERIA_MAX_ITER, 30, 0.5),
                               3, cv2.KMEANS_PP_CENTERS)
    labels = np.empty(len(rgb), np.uint8)
    for i in range(0, len(rgb), 1_000_000):          # chunked nearest-centre assignment
        d = ((rgb[i:i + 1_000_000, None, :] - centers[None]) ** 2).sum(-1)
        labels[i:i + 1_000_000] = d.argmin(1)
    labels = labels.reshape(h, w)
    labels = cv2.medianBlur(labels, 5)                # removes single-pixel speckle between regions
    return labels, centers.astype(np.uint8), opaque.reshape(h, w)


def convert2layer(out_dir, input_path, params, rel):
    k = int(params.get("layers", 6))
    from .ai_hooks import load_rgba
    img = load_rgba(input_path)
    arr = np.array(img)
    labels, centers, opaque = _quantize(arr, k)
    layers = []
    for i, c in enumerate(centers):
        m = (labels == i) & opaque
        if m.sum() < 16:
            continue
        layer = np.zeros_like(arr)
        layer[m, :3] = c
        layer[m, 3] = arr[m, 3]
        layers.append((int(m.sum()), c, Image.fromarray(layer)))
    layers.sort(key=lambda t: -t[0])                  # biggest area at the bottom of the stack
    files, named = [], []
    for n, (_, c, im) in enumerate(layers, 1):
        name = f"Layer {n} #{c[0]:02X}{c[1]:02X}{c[2]:02X}"
        p = os.path.join(out_dir, f"layer_{n:02d}.png")
        im.save(p)
        files.append({"name": os.path.basename(p), "path": rel(p), "kind": "layer",
                      "hex": f"#{c[0]:02X}{c[1]:02X}{c[2]:02X}"})
        named.append((name, im))
    psd_path = os.path.join(out_dir, "layers.psd")
    _write_psd(psd_path, img.size, named)
    files.append({"name": "layers.psd", "path": rel(psd_path), "kind": "psd"})
    return {"files": files, "meta": {"layer_count": len(named)}}


def _write_psd(path, size, named):
    from psd_tools import PSDImage
    psd = PSDImage.new("RGB", size, color=(255, 255, 255))
    for name, im in named:
        psd.create_pixel_layer(im, name=name, top=0, left=0)
    psd.save(path)
