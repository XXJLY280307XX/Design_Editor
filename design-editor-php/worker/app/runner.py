import logging
import os
import traceback
from . import db
from .config import DATA_DIR
from .pipelines import HANDLERS

log = logging.getLogger(__name__)


def process(job_id: str) -> None:
    """Claim the job, run its pipeline, store output. Any failure fails the job and refunds the credits."""
    job = db.claim_job(job_id)
    if not job:
        return
    try:
        out_dir = os.path.join(DATA_DIR, "outputs", job_id)
        os.makedirs(out_dir, exist_ok=True)
        result = HANDLERS[job["unit"]](
            out_dir=out_dir,
            input_path=os.path.join(DATA_DIR, job["input_path"]),
            params=job["params"],
            rel=lambda p: os.path.relpath(p, DATA_DIR).replace(os.sep, "/"),
        )
        db.complete_job(job_id, result)
    except BaseException as e:  # includes MemoryError; always refund
        log.error("job %s failed\n%s", job_id, traceback.format_exc())
        db.fail_and_refund(job_id, f"{type(e).__name__}: {e}")
