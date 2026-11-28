from .grabbers import grabber, xtract, custom_grabber
from .convert2layer import convert2layer
from .vectorizer import vectorize
from .upscaler import upscale
from .fontgen import generate_font
from .unwrap import unwrap
from .mockup import mockup

HANDLERS = {
    "unwrap": unwrap,
    "grabber": grabber,
    "xtract": xtract,
    "custom_grabber": custom_grabber,
    "convert2layer": convert2layer,
    "upscale": upscale,
    "vectorize": vectorize,
    "fontgen": generate_font,
    "mockup": mockup,
}
