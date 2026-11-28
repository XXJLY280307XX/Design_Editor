import os
import vtracer
from PIL import Image


def vectorize(out_dir, input_path, params, rel):
    # vtracer reads files directly; flatten alpha onto transparent-safe PNG first
    src = os.path.join(out_dir, "_src.png")
    img = Image.open(input_path).convert("RGBA")
    if max(img.size) > 4096:                           # keep tracing time bounded
        img.thumbnail((4096, 4096), Image.LANCZOS)
    img.save(src)
    svg = os.path.join(out_dir, "vector.svg")
    vtracer.convert_image_to_svg_py(
        src, svg,
        colormode="color", hierarchical="stacked", mode="spline",
        filter_speckle=4, color_precision=int(params.get("color_precision", 6)),
        layer_difference=16, corner_threshold=60, length_threshold=4.0,
        max_iterations=10, splice_threshold=45, path_precision=3,
    )
    os.remove(src)
    return {"files": [{"name": "vector.svg", "path": rel(svg), "kind": "svg"}], "meta": {}}
