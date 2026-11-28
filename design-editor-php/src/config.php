<?php
declare(strict_types=1);

const MAX_UPLOAD_BYTES  = 30 * 1024 * 1024;
const MAX_PIXELS        = 100_000_000;
const MAX_LAYERS        = 12;
const MAX_PROMPT        = 1000;
const STALE_JOB_SECONDS = 1800;   // queued/processing longer than this is failed + refunded
const QUEUED_GRACE_SECONDS = 90;  // CLI mode: a job that never started is failed + refunded after this

function app_root(): string { return dirname(__DIR__); }

/** Settings come from environment variables first, then config.local.php (created by setup.php). */
function env(string $k, ?string $default = null): string {
    static $local = null;
    if ($local === null) {
        $f = app_root() . '/config.local.php';
        $local = is_file($f) ? (array)(require $f) : [];
    }
    $v = getenv($k);
    if ($v === false || $v === '') { $v = $local[$k] ?? null; }
    if ($v === null || $v === '') {
        if ($default === null) { throw new RuntimeException("Missing setting $k. Open setup.php to create config.local.php."); }
        return $default;
    }
    return (string)$v;
}

function storage_dir(): string { return rtrim(env('STORAGE_DIR', app_root() . '/storage'), '/\\'); }
