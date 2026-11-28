# Design Editor (HTML + CSS + PHP, Python AI worker)

Runs directly in XAMPP. No Docker, Node or Redis needed.

## Install (Windows + XAMPP)
1. Unzip so the folder is `C:\xampp\htdocs\design-editor-php\` (the `index.html` must sit directly in it).
2. In XAMPP start **Apache** and **MySQL (MariaDB)**.
3. Install **Python 3.10+** from python.org (tick "Add python.exe to PATH"), then in a terminal:
   `cd C:\xampp\htdocs\design-editor-php\worker` and `pip install -r requirements.txt`
4. Open **http://localhost/design-editor-php/setup.php**. Press **Create config**, then **Create database**.
   Every line should say Ready. Fix any line that says Fix (each shows what to do).
5. Open **http://localhost/design-editor-php/**, create an account (100 free credits) and start.
6. Delete `setup.php` when finished.

Optional real AI (Grabber and Custom Grabber need it): `pip install torch transformers "rembg[cpu]" simple-lama-inpainting`
Optional Real-ESRGAN: `pip install realesrgan` and put `RealESRGAN_x4plus.pth` in `worker\models\`.
The first AI run downloads model files, so it needs internet once.

## Folders
```
index.html  assets/     the web app (HTML, CSS, JS)
api/index.php           REST API (dashboard + /api/v1/plugin/*)
src/                    PHP classes: Db, Auth, Units (prices), Storage, Jobs (credit ledger)
worker/                 Python pipelines, started by PHP per job (worker/run_job.py)
storage/                uploads + outputs (blocked from the browser)
schema.sql  setup.php   database + installer/health check
```

## Credits
Xtract 15 · Custom Grabber 15 · Convert2layer 3/layer · Change Color 0 · Font Generator 18 · Upscaler 2K/4K/8K 5/10/20* ·
Grabber 10* · 3D→2D 20* · Vectorizer 5* · AI Mockups 5*  (* my placeholders; edit `src/Units.php`)
A job debits credits in one `FOR UPDATE` transaction. If the worker fails or never starts, the credits are refunded once.

## Plugin API (header `X-API-Key: dk_…`; create keys in the app)
GET `api/v1/plugin/balance` · POST `api/v1/plugin/jobs` (multipart: file, unit, params) · GET `api/v1/plugin/jobs/{id}`

## Troubleshooting
- Blank/404 on `/api/...`: enable `mod_rewrite` and set `AllowOverride All` for htdocs. setup.php reports this.
- Job fails right away: read `storage/worker.log`.
- Never exposed: `src/`, `worker/`, `storage/` are blocked by `.htaccess`.
