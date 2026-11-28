import os

_WORKER = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
DATA_DIR = os.getenv("STORAGE_DIR", os.path.join(os.path.dirname(_WORKER), "storage"))
REDIS_URL = os.getenv("REDIS_URL", "redis://localhost:6379/0")
INTERNAL_TOKEN = os.getenv("INTERNAL_TOKEN", "dev-internal")
DB = dict(
    host=os.getenv("DB_HOST", "127.0.0.1"),
    user=os.getenv("DB_USER", "root"),
    password=os.getenv("DB_PASSWORD", ""),
    database=os.getenv("DB_NAME", "design_editor"),
    charset="utf8mb4",
    autocommit=False,
)
REALESRGAN_WEIGHTS = os.getenv("REALESRGAN_WEIGHTS", os.path.join(_WORKER, "models", "RealESRGAN_x4plus.pth"))


def safe_data_path(rel: str) -> str:
    """Resolve a storage-relative path; refuses anything escaping DATA_DIR."""
    root = os.path.realpath(DATA_DIR)
    p = os.path.realpath(os.path.join(root, rel))
    if p != root and not p.startswith(root + os.sep):
        raise ValueError("Path escapes storage directory")
    return p
