"""
Model hooks. Each function tries the real model (lazy-loaded, optional install)
and falls back to a classical OpenCV approach so the stack runs without GPUs.
"""
import os
import re
import numpy as np
import cv2
from PIL import Image
from ..config import REALESRGAN_WEIGHTS

_cache: dict = {}


MAX_PIXELS = 100_000_000
Image.MAX_IMAGE_PIXELS = MAX_PIXELS


def load_rgba(path: str) -> Image.Image:
    img = Image.open(path)
    if img.width * img.height > MAX_PIXELS:
        raise ValueError("Image is larger than 100 megapixels")
    return img.convert("RGBA")


# ---------- background removal ----------
def remove_bg(img: Image.Image) -> Image.Image:
    try:
        from rembg import remove, new_session
        if "rembg" not in _cache:
            _cache["rembg"] = new_session("isnet-general-use")
        return remove(img, session=_cache["rembg"]).convert("RGBA")
    except ImportError:
        return _grabcut_cutout(img)


def _grabcut_cutout(img: Image.Image) -> Image.Image:
    rgb = cv2.cvtColor(np.array(img.convert("RGB")), cv2.COLOR_RGB2BGR)
    h, w = rgb.shape[:2]
    mask = np.zeros((h, w), np.uint8)
    rect = (int(w * 0.02), int(h * 0.02), int(w * 0.96), int(h * 0.96))
    bgd, fgd = np.zeros((1, 65), np.float64), np.zeros((1, 65), np.float64)
    cv2.grabCut(rgb, mask, rect, bgd, fgd, 4, cv2.GC_INIT_WITH_RECT)
    alpha = np.where((mask == 1) | (mask == 3), 255, 0).astype(np.uint8)
    alpha = cv2.GaussianBlur(alpha, (0, 0), 1.2)
    out = img.convert("RGBA")
    out.putalpha(Image.fromarray(alpha))
    return out


# ---------- text-prompt segmentation (CLIPSeg) ----------
def split_targets(text: str, limit: int = 12) -> list[str]:
    parts = [p.strip() for p in re.split(r"[\n,;]+", text or "") if p.strip()]
    return parts[:limit]


def prompt_mask(img: Image.Image, targets: list[str], thresh: float = 0.4, allow_heuristic: bool = False) -> np.ndarray:
    """Union mask (uint8 0/255, image-sized) for the given object descriptions."""
    w, h = img.size
    try:
        import torch
        from transformers import CLIPSegProcessor, CLIPSegForImageSegmentation
        if "clipseg" not in _cache:
            name = "CIDAS/clipseg-rd64-refined"
            _cache["clipseg"] = (CLIPSegProcessor.from_pretrained(name),
                                 CLIPSegForImageSegmentation.from_pretrained(name).eval())
        proc, model = _cache["clipseg"]
        rgb = img.convert("RGB")
        inputs = proc(text=targets, images=[rgb] * len(targets), padding=True, return_tensors="pt")
        with torch.no_grad():
            logits = model(**inputs).logits
        probs = torch.sigmoid(logits).reshape(len(targets), *logits.shape[-2:]).numpy()
        union = np.zeros((h, w), np.uint8)
        for p in probs:
            m = cv2.resize(p, (w, h), interpolation=cv2.INTER_CUBIC)
            union |= (m > thresh).astype(np.uint8) * 255
        return union
    except ImportError:
        if allow_heuristic:
            return _heuristic_mask(img, targets)
        raise RuntimeError("Text-guided selection needs the CLIPSeg model. Build the worker with INSTALL_AI=1.")


def _heuristic_mask(img: Image.Image, targets: list[str]) -> np.ndarray:
    """No-model fallback: detects high-contrast small blobs (text/numbers/logos) on the garment."""
    gray = cv2.cvtColor(np.array(img.convert("RGB")), cv2.COLOR_RGB2GRAY)
    edges = cv2.Canny(gray, 80, 200)
    edges = cv2.dilate(edges, np.ones((7, 7), np.uint8), iterations=2)
    n, lab, stats, _ = cv2.connectedComponentsWithStats(edges)
    mask = np.zeros_like(gray)
    area = gray.size
    for i in range(1, n):
        if area * 0.0004 < stats[i, cv2.CC_STAT_AREA] < area * 0.08:
            mask[lab == i] = 255
    return mask


# ---------- inpainting ----------
def inpaint(img: Image.Image, mask: np.ndarray, grow: int = 6) -> Image.Image:
    if grow:
        mask = cv2.dilate(mask, np.ones((grow, grow), np.uint8))
    alpha = img.getchannel("A")
    rgb = img.convert("RGB")
    try:
        from simple_lama_inpainting import SimpleLama
        if "lama" not in _cache:
            _cache["lama"] = SimpleLama()
        res = _cache["lama"](rgb, Image.fromarray(mask)).convert("RGB")
        if res.size != rgb.size:
            res = res.crop((0, 0, rgb.width, rgb.height))
    except ImportError:
        bgr = cv2.cvtColor(np.array(rgb), cv2.COLOR_RGB2BGR)
        res = Image.fromarray(cv2.cvtColor(cv2.inpaint(bgr, mask, 5, cv2.INPAINT_TELEA), cv2.COLOR_BGR2RGB))
    out = res.convert("RGBA")
    out.putalpha(alpha)
    return out


# ---------- super-resolution ----------
def _esrgan():
    if "esrgan" in _cache:
        return _cache["esrgan"]
    try:
        from realesrgan import RealESRGANer
        from basicsr.archs.rrdbnet_arch import RRDBNet
        if not os.path.exists(REALESRGAN_WEIGHTS):
            raise FileNotFoundError(REALESRGAN_WEIGHTS)
        net = RRDBNet(num_in_ch=3, num_out_ch=3, num_feat=64, num_block=23, num_grow_ch=32, scale=4)
        _cache["esrgan"] = RealESRGANer(scale=4, model_path=REALESRGAN_WEIGHTS, model=net,
                                        tile=512, tile_pad=10, pre_pad=0, half=False)
    except (ImportError, FileNotFoundError):
        _cache["esrgan"] = None
    return _cache["esrgan"]


def upscale_to(img: Image.Image, target_long_edge: int) -> tuple[Image.Image, str]:
    """Returns (image, engine). Real-ESRGAN x4 passes, then Lanczos to the exact tier size."""
    w, h = img.size
    scale = target_long_edge / max(w, h)
    rgb = img.convert("RGB")
    alpha = img.getchannel("A")
    engine = "lanczos+unsharp"
    model = _esrgan()
    cur = rgb
    if model is not None and scale > 1:
        engine = "realesrgan-x4plus"
        while max(cur.size) < target_long_edge:
            bgr = cv2.cvtColor(np.array(cur), cv2.COLOR_RGB2BGR)
            out, _ = model.enhance(bgr, outscale=4)
            cur = Image.fromarray(cv2.cvtColor(out, cv2.COLOR_BGR2RGB))
    nw, nh = round(w * scale), round(h * scale)
    cur = cur.resize((nw, nh), Image.LANCZOS)
    if engine != "realesrgan-x4plus":
        cur = Image.fromarray(_unsharp(np.array(cur)))
    out = cur.convert("RGBA")
    out.putalpha(alpha.resize((nw, nh), Image.LANCZOS))
    return out, engine


def _unsharp(arr: np.ndarray) -> np.ndarray:
    blur = cv2.GaussianBlur(arr, (0, 0), 1.6)
    return cv2.addWeighted(arr, 1.5, blur, -0.5, 0)
