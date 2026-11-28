"""Run one job: python worker/run_job.py <job_id>. Started in the background by PHP (no Redis/Celery needed)."""
import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from app.runner import process  # noqa: E402

if __name__ == "__main__":
    if len(sys.argv) != 2:
        sys.exit("usage: run_job.py <job_id>")
    process(sys.argv[1])
