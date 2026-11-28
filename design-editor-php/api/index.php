<?php
declare(strict_types=1);

require __DIR__ . '/../src/config.php';
foreach (['Db', 'Http', 'Auth', 'Units', 'Storage', 'Jobs'] as $c) { require __DIR__ . "/../src/$c.php"; }

set_exception_handler(function (Throwable $e) {
    if ($e instanceof HttpError) { Http::json(['error' => $e->getMessage()], $e->status); }
    error_log((string)$e);
    Http::json(['error' => 'Something went wrong on our side. Try again.'], 500);
});

$method  = $_SERVER['REQUEST_METHOD'];
$apiBase = rtrim(dirname($_SERVER['SCRIPT_NAME']), '/');                 // e.g. /design-editor-php/api
$path    = (string)parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (str_starts_with($path, $apiBase)) { $path = substr($path, strlen($apiBase)); }
$path    = '/' . trim($path, '/');

function origin(): string {
    $proto = (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https' || ($_SERVER['HTTPS'] ?? '') === 'on') ? 'https' : 'http';
    return $proto . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost');
}
/** Turns "files/…" into a URL that works from any install folder. */
function file_url(string $rel, bool $full = false): string {
    global $apiBase;
    return ($full ? origin() : '') . $apiBase . '/' . $rel;
}
function credits(int $uid): int { return (int)Db::one('SELECT credits FROM users WHERE id=?', [$uid])['credits']; }

// ---------- public ----------
if ($method === 'GET' && $path === '/units') { Http::json(Units::catalog()); }

if ($method === 'POST' && $path === '/auth/register') {
    Http::rateLimit('reg:' . Http::ip(), 10, 3600);
    $b = Http::body();
    $email = strtolower(trim((string)($b['email'] ?? '')));
    $pw = (string)($b['password'] ?? '');
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190) { throw new HttpError(400, 'Enter a valid email address'); }
    if (strlen($pw) < 8) { throw new HttpError(400, 'Password needs at least 8 characters'); }
    $grant = (int)env('SIGNUP_CREDITS', '100');
    $hash = password_hash($pw, PASSWORD_BCRYPT, ['cost' => 11]);
    try {
        $uid = Db::tx(function (PDO $pdo) use ($email, $hash, $grant) {
            $pdo->prepare('INSERT INTO users (email,password_hash,credits) VALUES (?,?,?)')->execute([$email, $hash, $grant]);
            $uid = (int)$pdo->lastInsertId();
            $pdo->prepare('INSERT INTO credit_transactions (user_id,kind,delta,balance_after,note) VALUES (?,?,?,?,?)')
                ->execute([$uid, 'grant', $grant, $grant, 'Welcome credits']);
            $pdo->prepare('INSERT INTO workspaces (user_id) VALUES (?)')->execute([$uid]);
            return $uid;
        });
    } catch (PDOException $e) {
        if ($e->getCode() === '23000') { throw new HttpError(409, 'That email is already registered'); }
        throw $e;
    }
    Http::json(['ok' => true, 'token' => Auth::setCookie($uid)], 201);
}

if ($method === 'POST' && $path === '/auth/login') {
    Http::rateLimit('login:' . Http::ip(), 10, 60);
    $b = Http::body();
    $u = Db::one('SELECT id,password_hash FROM users WHERE email=?', [strtolower(trim((string)($b['email'] ?? '')))]);
    // hash a dummy password when the email is unknown so timing does not reveal registered emails
    $hash = $u['password_hash'] ?? password_hash('dummy-password', PASSWORD_BCRYPT, ['cost' => 11]);
    if (!password_verify((string)($b['password'] ?? ''), $hash) || !$u) { throw new HttpError(401, 'Email or password is incorrect'); }
    Http::json(['ok' => true, 'token' => Auth::setCookie((int)$u['id'])]);
}

if ($method === 'POST' && $path === '/auth/logout') { Auth::clearCookie(); Http::json(['ok' => true]); }

// signed file downloads (used by <img>, canvas and desktop plugins)
if ($method === 'GET' && str_starts_with($path, '/files/')) {
    $rel = rawurldecode(substr($path, 7));
    $abs = Storage::verify($rel, (int)($_GET['exp'] ?? 0), (string)($_GET['sig'] ?? '')) ? Storage::resolve($rel) : null;
    if ($abs === null) { http_response_code(403); echo 'Link expired or invalid'; exit; }
    $types = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'webp' => 'image/webp', 'svg' => 'image/svg+xml',
              'ttf' => 'font/ttf', 'psd' => 'image/vnd.adobe.photoshop'];
    $ext = strtolower(pathinfo($abs, PATHINFO_EXTENSION));
    header('Content-Type: ' . ($types[$ext] ?? 'application/octet-stream'));
    header('Content-Length: ' . filesize($abs));
    header('X-Content-Type-Options: nosniff');
    header("Content-Security-Policy: sandbox; default-src 'none'");
    header('Cache-Control: private, max-age=3600');
    $asAttachment = !in_array($ext, ['png', 'jpg', 'webp'], true);
    header('Content-Disposition: ' . ($asAttachment ? 'attachment' : 'inline') . '; filename="' . basename($abs) . '"');
    readfile($abs);
    exit;
}

// ---------- desktop plugin API (API key) ----------
if ($path === '/v1/plugin/balance' && $method === 'GET') {
    $uid = Auth::requireApiKey();
    $u = Db::one('SELECT email,credits FROM users WHERE id=?', [$uid]);
    $costs = [];
    foreach (Units::all() as $k => $d) {
        if ($d['plugin']) { $costs[$k] = $d['cost'][0] === 'flat' ? $d['cost'][1] : $d['cost']; }
    }
    Http::json(['email' => $u['email'], 'credits' => (int)$u['credits'], 'costs' => $costs, 'api_version' => 'v1']);
}

if ($path === '/v1/plugin/jobs' && $method === 'POST') {
    $uid = Auth::requireApiKey();
    $unit = (string)($_POST['unit'] ?? '');
    if (!(Units::all()[$unit]['plugin'] ?? false)) { throw new HttpError(400, 'unit must be one of: xtract, upscale, convert2layer, vectorize'); }
    $params = json_decode((string)($_POST['params'] ?? '{}'), true);
    if (!is_array($params)) { throw new HttpError(400, 'params must be valid JSON'); }
    if (!isset($_FILES['file'])) { throw new HttpError(400, "Send the image as multipart field 'file'"); }
    $r = Jobs::create($uid, $unit, $params, Storage::saveUpload($uid, $_FILES['file']), 'plugin');
    $r['status_url'] = "/api/v1/plugin/jobs/{$r['job_id']}";
    Http::json($r, 202);
}

if ($method === 'GET' && preg_match('#^/v1/plugin/jobs/([0-9a-f-]{36})$#', $path, $m)) {
    $j = Jobs::get(Auth::requireApiKey(), $m[1]);
    foreach ($j['files'] as &$f) { $f['url'] = file_url($f['url'], true); }
    Http::json($j);
}

// ---------- dashboard API (session cookie / Bearer JWT) ----------
if ($path === '/me' && $method === 'GET') {
    $uid = Auth::requireUser();
    Jobs::reapStale($uid);                       // refund jobs whose worker never finished
    $u = Db::one('SELECT email,credits FROM users WHERE id=?', [$uid]);
    $ledger = Db::all('SELECT kind,delta,balance_after,note,created_at FROM credit_transactions WHERE user_id=? ORDER BY id DESC LIMIT 15', [$uid]);
    Http::json(['email' => $u['email'], 'credits' => (int)$u['credits'], 'ledger' => $ledger]);
}

if ($path === '/upload' && $method === 'POST') {
    $uid = Auth::requireUser();
    Http::rateLimit("upload:$uid", 60, 60);
    if (!isset($_FILES['file'])) { throw new HttpError(400, "Attach an image as 'file'"); }
    $rel = Storage::saveUpload($uid, $_FILES['file']);
    Http::json(['path' => $rel, 'url' => file_url(Storage::signedUrl($rel, 86400))], 201);
}

if ($path === '/jobs' && $method === 'POST') {
    $uid = Auth::requireUser();
    $b = Http::body();
    $r = Jobs::create($uid, (string)($b['unit'] ?? ''), (array)($b['params'] ?? []), (string)($b['inputPath'] ?? ''), 'web');
    Http::json($r, 202);
}

if ($method === 'GET' && preg_match('#^/jobs/([0-9a-f-]{36})$#', $path, $m)) {
    $uid = Auth::requireUser();
    $j = Jobs::get($uid, $m[1]);
    foreach ($j['files'] as &$f) { $f['url'] = file_url($f['url']); }
    Http::json($j + ['balance' => credits($uid)]);
}

if ($path === '/keys') {
    $uid = Auth::requireUser();
    if ($method === 'GET') {
        Http::json(Db::all('SELECT id,label,prefix,last_used_at,created_at FROM api_keys WHERE user_id=? AND revoked_at IS NULL ORDER BY id DESC', [$uid]));
    }
    if ($method === 'POST') {
        $label = mb_substr(trim((string)(Http::body()['label'] ?? 'Desktop plugin')), 0, 80) ?: 'Desktop plugin';
        $key = Auth::newApiKey();                          // returned once; only the hash is stored
        Db::run('INSERT INTO api_keys (user_id,label,prefix,key_hash) VALUES (?,?,?,?)', [$uid, $label, substr($key, 0, 10), Auth::hashKey($key)]);
        Http::json(['key' => $key], 201);
    }
    if ($method === 'DELETE') {
        Db::run('UPDATE api_keys SET revoked_at=NOW() WHERE id=? AND user_id=?', [(int)($_GET['id'] ?? 0), $uid]);
        Http::json(['ok' => true]);
    }
}

throw new HttpError(404, 'Not found');
