from celery import Celery
from .config import REDIS_URL

celery = Celery("design_editor", broker=REDIS_URL, backend=REDIS_URL, include=["app.tasks"])
celery.conf.update(
    task_acks_late=True,
    worker_prefetch_multiplier=1,
    task_time_limit=60 * 20,
    task_track_started=True,
)
