from .celery_app import celery
from .runner import process


@celery.task(name="run_job")
def run_job(job_id: str):
    process(job_id)
