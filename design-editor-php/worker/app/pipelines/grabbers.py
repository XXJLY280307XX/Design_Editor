import os
import numpy as np
from PIL import Image
from . import ai_hooks as ai

# UNIT-01: ten extraction presets -> CLIPSeg prompts
GRABBER_PRESETS = {
    "logo": ["logo", "brand logo", "emblem"],
    "sponsor_logos": ["sponsor logo", "advertisement logo"],
    "text": ["text", "lettering", "words"],
    "player_name": ["player name text on back of jersey"],
    "number": ["jersey number", "large number"],
    "badge": ["crest", "badge", "patch"],
    "collar": ["collar", "neckline"],
    "sleeves": ["sleeve", "sleeve cuff"],
    "pattern": ["graphic pattern", "stripes", "geometric design"],
    "stripes": ["stripe", "side stripe", "panel stripe"],
}


def _extract(img, mask):
    """Keep only masked pixels, transparent elsewhere, cropped to content."""
    out = img.copy()
    a = np.minimum(np.array(img.getchannel("A")), mask)
    out.putalpha(Image.fromarray(a))
    bbox = out.getchannel("A").getbbox()
    return out.crop(bbox) if bbox else out


def grabber(out_dir, input_path, params, rel):
    preset = params.get("preset", "logo")
    targets = GRABBER_PRESETS[preset]
    img = ai.load_rgba(input_path)
    mask = ai.prompt_mask(img, targets)
    res = _extract(img, mask)
    p = os.path.join(out_dir, f"grab_{preset}.png")
    res.save(p)
    return {"files": [{"name": os.path.basename(p), "path": rel(p), "kind": "image"}], "meta": {"preset": preset}}


def xtract(out_dir, input_path, params, rel):
    img = ai.load_rgba(input_path)
    res = ai.remove_bg(img)
    p = os.path.join(out_dir, "xtract.png")
    res.save(p)
    return {"files": [{"name": "xtract.png", "path": rel(p), "kind": "image"}], "meta": {}}


def custom_grabber(out_dir, input_path, params, rel):
    """UNIT-04: erase + inpaint everything described in the prompt (<=1000 chars)."""
    prompt = params["prompt"]
    img = ai.load_rgba(input_path)
    targets = ai.split_targets(prompt)
    mask = ai.prompt_mask(img, targets or [prompt[:100]])
    if mask.max() == 0:
        raise ValueError("Nothing matching the prompt was found in the image.")
    res = ai.inpaint(img, mask)
    p = os.path.join(out_dir, "custom_grabber.png")
    res.save(p)
    return {"files": [{"name": "custom_grabber.png", "path": rel(p), "kind": "image"}],
            "meta": {"targets": targets, "masked_pct": round(float((mask > 0).mean()) * 100, 2)}}
