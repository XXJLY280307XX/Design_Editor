"""Job state + atomic refund. Mirrors the Node-side ledger rules."""
import json
import pymysql
from pymysql.cursors import DictCursor
from .config import DB


def conn():
    return pymysql.connect(cursorclass=DictCursor, **DB)


def claim_job(job_id: str):
    """queued -> processing, exactly once (safe against Celery redelivery)."""
    c = conn()
    try:
        with c.cursor() as cur:
            cur.execute("SELECT * FROM ai_jobs WHERE id=%s FOR UPDATE", (job_id,))
            job = cur.fetchone()
            if not job or job["status"] != "queued":
                c.rollback()
                return None
            cur.execute("UPDATE ai_jobs SET status='processing' WHERE id=%s", (job_id,))
        c.commit()
        job["params"] = json.loads(job["params"]) if job["params"] else {}
        return job
    finally:
        c.close()


def complete_job(job_id: str, output: dict):
    c = conn()
    try:
        with c.cursor() as cur:
            # Only a still-processing job may complete: a job the reaper already failed+refunded stays failed.
            cur.execute(
                "UPDATE ai_jobs SET status='done', output=%s, finished_at=NOW() WHERE id=%s AND status='processing'",
                (json.dumps(output), job_id),
            )
        c.commit()
    finally:
        c.close()


def fail_and_refund(job_id: str, error: str):
    """Marks the job failed and returns the credits – once, inside one transaction."""
    c = conn()
    try:
        with c.cursor() as cur:
            cur.execute("SELECT user_id, cost, refunded FROM ai_jobs WHERE id=%s FOR UPDATE", (job_id,))
            job = cur.fetchone()
            if not job:
                c.rollback()
                return
            if not job["refunded"] and job["cost"] > 0:
                cur.execute("SELECT credits FROM users WHERE id=%s FOR UPDATE", (job["user_id"],))
                bal = cur.fetchone()["credits"] + job["cost"]
                cur.execute("UPDATE users SET credits=%s WHERE id=%s", (bal, job["user_id"]))
                cur.execute(
                    "INSERT INTO credit_transactions (user_id, job_id, kind, delta, balance_after, note) "
                    "VALUES (%s,%s,'refund',%s,%s,%s)",
                    (job["user_id"], job_id, job["cost"], bal, "Worker failure refund"),
                )
            cur.execute(
                "UPDATE ai_jobs SET status='failed', error=%s, refunded=1, finished_at=NOW() WHERE id=%s",
                (error[:590], job_id),
            )
        c.commit()
    except Exception:
        c.rollback()
        raise
    finally:
        c.close()
