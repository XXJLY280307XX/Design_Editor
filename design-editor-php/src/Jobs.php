<?php
declare(strict_types=1);

final class Jobs {
    private static function uuid(): string {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }

    /**
     * Atomic: lock user row -> check balance -> debit -> create job -> ledger entry, one transaction.
     * Then hand off to the Python worker; if that fails the credits are refunded.
     */
    public static function create(int $uid, string $unit, array $params, string $inputPath, string $source): array {
        $units = Units::all();
        if (!isset($units[$unit]) || !$units[$unit]['server']) { throw new HttpError(400, 'Unknown or browser-only unit'); }
        if ($source === 'plugin' && !$units[$unit]['plugin']) { throw new HttpError(403, 'This unit is not available to plugins'); }
        Http::rateLimit("job:$uid", 30, 60);

        $params = Units::normalize($unit, $params);
        foreach ([$inputPath, $params['template_path'] ?? null, $params['back_path'] ?? null] as $p) {
            if ($p === null) { continue; }
            if (!str_starts_with($p, "uploads/$uid/") || str_contains($p, '..') || Storage::resolve($p) === null) {
                throw new HttpError(403, 'File not found for this account');
            }
        }
        $cost = Units::cost($unit, $params);
        $id   = self::uuid();

        $balance = Db::tx(function (PDO $pdo) use ($uid, $unit, $params, $inputPath, $source, $cost, $id, $units) {
            $st = $pdo->prepare('SELECT credits FROM users WHERE id=? FOR UPDATE');
            $st->execute([$uid]);
            $u = $st->fetch();
            if (!$u) { throw new HttpError(401, 'Unknown user'); }
            if ((int)$u['credits'] < $cost) {
                throw new HttpError(402, "Not enough credits: this needs $cost and you have {$u['credits']}.");
            }
            $after = (int)$u['credits'] - $cost;
            $pdo->prepare('UPDATE users SET credits=? WHERE id=?')->execute([$after, $uid]);
            $pdo->prepare('INSERT INTO ai_jobs (id,user_id,unit,params,cost,source,input_path) VALUES (?,?,?,?,?,?,?)')
                ->execute([$id, $uid, $unit, json_encode($params), $cost, $source, $inputPath]);
            $pdo->prepare('INSERT INTO credit_transactions (user_id,job_id,kind,delta,balance_after,note) VALUES (?,?,?,?,?,?)')
                ->execute([$uid, $id, 'debit', -$cost, $after, $units[$unit]['label'] . " ($source)"]);
            return $after;
        });

        if (!self::dispatch($id)) {
            self::failAndRefund($id, 'Could not start the AI worker. Check setup.php');
            throw new HttpError(503, 'The AI worker is unavailable. Your credits were refunded.');
        }
        return ['job_id' => $id, 'cost' => $cost, 'balance' => $balance];
    }

    private static function dispatch(string $id): bool {
        return env('WORKER_MODE', 'cli') === 'http' ? self::dispatchHttp($id) : self::dispatchCli($id);
    }

    /** Default for XAMPP/Windows: start `python worker/run_job.py <id>` in the background. No Redis needed. */
    private static function dispatchCli(string $id): bool {
        $script = app_root() . '/worker/run_job.py';
        if (!is_file($script) || !preg_match('/^[0-9a-f-]{36}$/', $id)) { return false; }
        $win = DIRECTORY_SEPARATOR === '\\';
        $py  = env('PYTHON_BIN', $win ? 'python' : 'python3');
        foreach (['DB_HOST' => '127.0.0.1', 'DB_USER' => 'root', 'DB_PASSWORD' => '', 'DB_NAME' => 'design_editor'] as $k => $d) { putenv("$k=" . env($k, $d)); }
        putenv('STORAGE_DIR=' . storage_dir());
        $log = storage_dir() . '/worker.log';
        if ($win) {
            $cmd = 'start /B "" cmd /c ""' . $py . '" "' . $script . '" ' . $id . ' >> "' . $log . '" 2>&1"';
        } else {
            $cmd = escapeshellarg($py) . ' ' . escapeshellarg($script) . ' ' . $id . ' >> ' . escapeshellarg($log) . ' 2>&1 &';
        }
        $h = @popen($cmd, 'r');
        if ($h === false) { return false; }
        pclose($h);
        return true;
    }

    /** Optional: FastAPI + Celery + Redis worker (see worker/app/main.py). */
    private static function dispatchHttp(string $id): bool {
        $ch = curl_init(rtrim(env('PYTHON_URL', 'http://127.0.0.1:8000'), '/') . '/internal/jobs');
        curl_setopt_array($ch, [
            CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8, CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Internal-Token: ' . env('INTERNAL_TOKEN')],
            CURLOPT_POSTFIELDS => json_encode(['job_id' => $id]),
        ]);
        curl_exec($ch);
        $ok = curl_getinfo($ch, CURLINFO_HTTP_CODE) === 200;
        curl_close($ch);
        return $ok;
    }

    /** Idempotent: credits go back once, guarded by ai_jobs.refunded under a row lock. */
    public static function failAndRefund(string $id, string $error): void {
        Db::tx(function (PDO $pdo) use ($id, $error) {
            $st = $pdo->prepare('SELECT user_id,cost,refunded,status FROM ai_jobs WHERE id=? FOR UPDATE');
            $st->execute([$id]);
            $j = $st->fetch();
            if (!$j || $j['status'] === 'done') { return; }      // finished in the meantime: nothing to refund
            if (!(int)$j['refunded'] && (int)$j['cost'] > 0) {
                $st = $pdo->prepare('SELECT credits FROM users WHERE id=? FOR UPDATE');
                $st->execute([$j['user_id']]);
                $after = (int)$st->fetch()['credits'] + (int)$j['cost'];
                $pdo->prepare('UPDATE users SET credits=? WHERE id=?')->execute([$after, $j['user_id']]);
                $pdo->prepare('INSERT INTO credit_transactions (user_id,job_id,kind,delta,balance_after,note) VALUES (?,?,?,?,?,?)')
                    ->execute([$j['user_id'], $id, 'refund', $j['cost'], $after, 'Refund: ' . mb_substr($error, 0, 150)]);
            }
            $pdo->prepare("UPDATE ai_jobs SET status='failed', error=?, refunded=1, finished_at=NOW() WHERE id=? AND status <> 'done'")
                ->execute([mb_substr($error, 0, 590), $id]);
        });
    }

    /** Fails + refunds jobs whose worker died (stuck queued/processing). */
    public static function reapStale(?int $uid = null): int {
        $grace = env('WORKER_MODE', 'cli') === 'cli'
            ? " OR (status='queued' AND created_at < (NOW() - INTERVAL " . QUEUED_GRACE_SECONDS . ' SECOND))' : '';
        $sql = "SELECT id FROM ai_jobs WHERE status IN ('queued','processing') AND (created_at < (NOW() - INTERVAL "
             . STALE_JOB_SECONDS . " SECOND)$grace)";
        $args = [];
        if ($uid !== null) { $sql .= ' AND user_id=?'; $args[] = $uid; }
        $rows = Db::all($sql, $args);
        foreach ($rows as $r) { self::failAndRefund($r['id'], 'The AI worker did not finish. Check setup.php and storage/worker.log'); }
        return count($rows);
    }

    public static function get(int $uid, string $id): array {
        self::reapStale($uid);
        $j = Db::one('SELECT * FROM ai_jobs WHERE id=? AND user_id=?', [$id, $uid]);
        if (!$j) { throw new HttpError(404, 'Job not found'); }
        $out = $j['output'] ? json_decode($j['output'], true) : [];
        $files = [];
        foreach ($out['files'] ?? [] as $f) {
            $files[] = ['name' => $f['name'], 'kind' => $f['kind'], 'hex' => $f['hex'] ?? null, 'url' => Storage::signedUrl($f['path'])];
        }
        return ['id' => $j['id'], 'unit' => $j['unit'], 'status' => $j['status'], 'cost' => (int)$j['cost'],
                'error' => $j['error'], 'refunded' => (bool)$j['refunded'], 'files' => $files, 'meta' => $out['meta'] ?? new stdClass()];
    }
}
