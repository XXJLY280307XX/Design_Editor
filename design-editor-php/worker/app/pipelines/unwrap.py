"""Convert 3D mockup -> flat rectangular print panels (front, and back if a second image is supplied)."""
import os
import cv2
import numpy as np
from PIL import Image
from . import ai_hooks as ai
from ..config import safe_data_path

STRIP = ["player name", "jersey number", "logo", "sponsor logo", "crest", "badge", "text"]


def _order_quad(pts):
    pts = pts.reshape(4, 2).astype(np.float32)
    s, d = pts.sum(1), np.diff(pts, axis=1).ravel()
    return np.array([pts[s.argmin()], pts[d.argmin()], pts[s.argmax()], pts[d.argmax()]], np.float32)


def _panel(img: Image.Image, out_w: int = 3000) -> Image.Image:
    cut = ai.remove_bg(img)
    alpha = np.array(cut.getchannel("A"))
    # 1) strip names / numbers / logos, then inpaint garment fabric
    mask = ai.prompt_mask(cut, STRIP, allow_heuristic=True) & (alpha > 128).astype(np.uint8) * 255
    clean = ai.inpaint(cut, mask.astype(np.uint8), grow=9)
    # 2) rectify garment silhouette to a rectangle
    cnts, _ = cv2.findContours((alpha > 128).astype(np.uint8), cv2.RETR_EXTERNAL, cv2.CHAIN_APPROX_SIMPLE)
    if not cnts:
        raise ValueError("No garment found in image.")
    c = max(cnts, key=cv2.contourArea)
    quad = _order_quad(cv2.boxPoints(cv2.minAreaRect(c)))
    wq = max(np.linalg.norm(quad[0] - quad[1]), np.linalg.norm(quad[3] - quad[2]))
    hq = max(np.linalg.norm(quad[0] - quad[3]), np.linalg.norm(quad[1] - quad[2]))
    out_h = int(out_w * hq / wq)
    M = cv2.getPerspectiveTransform(quad, np.float32([[0, 0], [out_w, 0], [out_w, out_h], [0, out_h]]))
    warped = cv2.warpPerspective(np.array(clean), M, (out_w, out_h), flags=cv2.INTER_CUBIC)
    # flatten onto white: a print panel is opaque rectangular artwork
    bg = Image.new("RGBA", (out_w, out_h), (255, 255, 255, 255))
    return Image.alpha_composite(bg, Image.fromarray(warped)).convert("RGB")


def unwrap(out_dir, input_path, params, rel):
    files = []
    front = _panel(ai.load_rgba(input_path))
    p = os.path.join(out_dir, "panel_front.png"); front.save(p, dpi=(300, 300))
    files.append({"name": "panel_front.png", "path": rel(p), "kind": "image"})
    back_rel = params.get("back_path")
    if back_rel:
        back = _panel(ai.load_rgba(safe_data_path(back_rel)))
        p = os.path.join(out_dir, "panel_back.png"); back.save(p, dpi=(300, 300))
        files.append({"name": "panel_back.png", "path": rel(p), "kind": "image"})
    return {"files": files, "meta": {"panels": len(files)}}
