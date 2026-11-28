<?php
declare(strict_types=1);

final class HttpError extends RuntimeException {
    public function __construct(public int $status, string $msg) { parent::__construct($msg); }
}

final class Http {
    public static function json(mixed $data, int $status = 200): never {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }

    public static function body(): array {
        $raw = file_get_contents('php://input') ?: '';
        if ($raw === '') { return []; }
        $d = json_decode($raw, true);
        if (!is_array($d)) { throw new HttpError(400, 'Request body must be JSON'); }
        return $d;
    }

    public static function ip(): string { return $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'; }

    /** Fixed-window limiter backed by MariaDB. Throws 429 when exceeded. */
    public static function rateLimit(string $bucket, int $max, int $windowSec): void {
        $win = intdiv(time(), $windowSec) * $windowSec;
        Db::run('INSERT INTO rate_limits (bucket, window_start, hits) VALUES (?,?,1)
                 ON DUPLICATE KEY UPDATE hits = hits + 1', [$bucket, $win]);
        $row = Db::one('SELECT hits FROM rate_limits WHERE bucket=? AND window_start=?', [$bucket, $win]);
        if ($row && (int)$row['hits'] > $max) { throw new HttpError(429, 'Too many requests. Try again in a minute.'); }
        if (random_int(1, 200) === 1) { Db::run('DELETE FROM rate_limits WHERE window_start < ?', [time() - 7200]); }
    }
}
