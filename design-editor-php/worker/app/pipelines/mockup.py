"""AI Mockups: perspective-warp a 2D print panel onto a garment template, multiply fabric shading."""
import os
import cv2
import numpy as np
from PIL import Image
from . import ai_hooks as ai
from ..config import safe_data_path


def mockup(out_dir, input_path, params, rel):
    panel = np.array(Image.open(input_path).convert("RGB"))
    tpl_img = ai.load_rgba(safe_data_path(params["template_path"]))
    tpl = np.array(tpl_img.convert("RGB")).astype(np.float32)
    h, w = tpl.shape[:2]
    quad = params.get("quad") or [[w * .30, h * .24], [w * .70, h * .24], [w * .70, h * .62], [w * .30, h * .62]]
    dst = np.float32(quad)
    ph, pw = panel.shape[:2]
    M = cv2.getPerspectiveTransform(np.float32([[0, 0], [pw, 0], [pw, ph], [0, ph]]), dst)
    warped = cv2.warpPerspective(panel, M, (w, h), flags=cv2.INTER_CUBIC).astype(np.float32)
    region = cv2.warpPerspective(np.full((ph, pw), 255, np.uint8), M, (w, h))
    garment = np.array(ai.remove_bg(tpl_img).getchannel("A"))
    mask = (cv2.GaussianBlur(np.minimum(region, garment), (0, 0), 1.0).astype(np.float32) / 255.0)[..., None]
    # fabric shading = template luminance normalised so brightest cloth ~ 1.0
    lum = cv2.cvtColor(tpl.astype(np.uint8), cv2.COLOR_RGB2GRAY).astype(np.float32)
    ref = np.percentile(lum[garment > 128], 95) if (garment > 128).any() else 255.0
    shade = np.clip(lum / max(ref, 1), 0, 1.15)[..., None]
    printed = np.clip(warped * shade, 0, 255)                  # multiply blend
    out = tpl * (1 - mask) + printed * mask
    p = os.path.join(out_dir, "mockup.png")
    Image.fromarray(out.astype(np.uint8)).save(p)
    return {"files": [{"name": "mockup.png", "path": rel(p), "kind": "image"}], "meta": {}}
