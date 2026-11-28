import os
from PIL import Image
from . import ai_hooks as ai

TIERS = {"2k": 2048, "4k": 3840, "8k": 7680}   # long-edge pixels


def upscale(out_dir, input_path, params, rel):
    tier = params.get("tier", "2k")
    img = ai.load_rgba(input_path)
    res, engine = ai.upscale_to(img, TIERS[tier])
    p = os.path.join(out_dir, f"upscaled_{tier}.png")
    res.save(p, dpi=(300, 300), compress_level=3)
    return {"files": [{"name": os.path.basename(p), "path": rel(p), "kind": "image"}],
            "meta": {"tier": tier, "engine": engine, "size": list(res.size)}}
