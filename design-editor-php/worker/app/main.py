from fastapi import FastAPI, Header, HTTPException
from pydantic import BaseModel
from .config import INTERNAL_TOKEN
from .tasks import run_job

app = FastAPI(title="Design Editor AI Worker API")


class Dispatch(BaseModel):
    job_id: str


@app.get("/health")
def health():
    return {"ok": True}


@app.post("/internal/jobs")
def dispatch(body: Dispatch, x_internal_token: str = Header(default="")):
    """Called by Next.js AFTER credits were debited and the job row exists."""
    if x_internal_token != INTERNAL_TOKEN:
        raise HTTPException(401, "bad token")
    run_job.delay(body.job_id)
    return {"queued": True}
