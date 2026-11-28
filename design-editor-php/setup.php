<?php
// One-page installer + health check. Localhost only. Delete this file before going public.
declare(strict_types=1);
require __DIR__ . '/src/config.php';
if (!in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)) { http_response_code(403); exit('setup.php only runs on localhost.'); }

$msg = '';
$cfgFile = __DIR__ . '/config.local.php';
$win = DIRECTORY_SEPARATOR === '\\';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $act = $_POST['action'] ?? '';
    if ($act === 'config' && !is_file($cfgFile)) {
        $r = fn() => bin2hex(random_bytes(32));
        $code = "<?php\nreturn " . var_export([
            'DB_HOST' => '127.0.0.1', 'DB_USER' => 'root', 'DB_PASSWORD' => '', 'DB_NAME' => 'design_editor',
            'JWT_SECRET' => $r(), 'FILE_SIGNING_SECRET' => $r(), 'INTERNAL_TOKEN' => $r(),
            'SIGNUP_CREDITS' => '100', 'WORKER_MODE' => 'cli', 'PYTHON_BIN' => $win ? 'python' : 'python3',
        ], true) . ";\n";
        $msg = file_put_contents($cfgFile, $code) ? 'Created config.local.php with fresh secrets. Edit DB_USER / DB_PASSWORD there if your MariaDB is not the XAMPP default.' : 'Could not write config.local.php (folder not writable).';
    }
    if ($act === 'db' && is_file($cfgFile)) {
        try {
            $pdo = new PDO('mysql:host=' . env('DB_HOST', '127.0.0.1') . ';charset=utf8mb4', env('DB_USER', 'root'), env('DB_PASSWORD', ''), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $pdo->exec((string)file_get_contents(__DIR__ . '/schema.sql'));
            $msg = 'Database and tables are ready.';
        } catch (Throwable $e) { $msg = 'Database import failed: ' . $e->getMessage(); }
    }
}

$checks = [];
$add = function (string $name, bool $ok, string $help = '') use (&$checks) { $checks[] = [$name, $ok, $help]; };

$add('PHP 8.1 or newer (you have ' . PHP_VERSION . ')', PHP_VERSION_ID >= 80100);
foreach (['pdo_mysql', 'curl', 'mbstring'] as $ext) { $add("PHP extension $ext", extension_loaded($ext), "Enable extension=$ext in php.ini and restart Apache."); }
$add('Apache mod_rewrite active (needed for /api)', !function_exists('apache_get_modules') || in_array('mod_rewrite', apache_get_modules(), true), 'Uncomment LoadModule rewrite_module in httpd.conf and set AllowOverride All for htdocs.');
$add('config.local.php exists', is_file($cfgFile), 'Press "Create config" below.');

$dbOk = false;
if (is_file($cfgFile)) {
    try {
        $pdo = new PDO('mysql:host=' . env('DB_HOST', '127.0.0.1') . ';dbname=' . env('DB_NAME', 'design_editor') . ';charset=utf8mb4', env('DB_USER', 'root'), env('DB_PASSWORD', ''), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->query('SELECT 1 FROM ai_jobs LIMIT 1'); $dbOk = true;
    } catch (Throwable $e) { $dbHelp = 'Start MariaDB in XAMPP, then press "Create database". (' . $e->getMessage() . ')'; }
}
$add('Database and tables reachable', $dbOk, $dbHelp ?? 'Create config first.');

$dir = storage_dir();
@mkdir($dir . '/uploads', 0775, true); @mkdir($dir . '/outputs', 0775, true);
$add('storage/ folder writable', is_dir($dir) && is_writable($dir), 'Give your Windows user write access to the storage folder.');

$py = is_file($cfgFile) ? env('PYTHON_BIN', $win ? 'python' : 'python3') : ($win ? 'python' : 'python3');
exec(escapeshellarg($py) . ' --version 2>&1', $o, $code);
$add('Python found (' . trim(implode(' ', $o)) . ')', $code === 0, 'Install Python 3.10+ from python.org (tick "Add to PATH") or set PYTHON_BIN in config.local.php.');
$core = ['PIL' => 'pillow', 'numpy' => 'numpy', 'cv2' => 'opencv-python-headless', 'pymysql' => 'pymysql', 'fontTools' => 'fonttools', 'vtracer' => 'vtracer', 'psd_tools' => 'psd-tools'];
if ($code === 0) {
    $missing = [];
    foreach ($core as $mod => $pkg) { $o2 = []; exec(escapeshellarg($py) . ' -c ' . escapeshellarg("import $mod") . ' 2>&1', $o2, $c2); if ($c2 !== 0) { $missing[] = $pkg; } }
    $add('Python packages installed', !$missing, 'Run: ' . $py . ' -m pip install -r worker/requirements.txt   (missing: ' . implode(', ', $missing) . ')');
    $o3 = []; exec(escapeshellarg($py) . ' -c ' . escapeshellarg('import transformers, torch') . ' 2>&1', $o3, $c3);
    $add('Optional AI models (CLIPSeg) for Grabber / Custom Grabber', $c3 === 0, 'Optional: pip install torch transformers "rembg[cpu]" simple-lama-inpainting');
}
$h = fn($s) => htmlspecialchars($s, ENT_QUOTES);
?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Design Editor setup</title><link rel="stylesheet" href="assets/app.css"></head>
<body><main class="setup">
<h1>Design Editor setup</h1>
<?php if ($msg): ?><p class="card"><?= $h($msg) ?></p><?php endif; ?>
<ul class="checks">
<?php foreach ($checks as [$name, $ok, $help]): ?>
  <li class="<?= $ok ? 'ok' : 'bad' ?>"><b><?= $ok ? 'Ready' : 'Fix' ?>:</b> <?= $h($name) ?><?php if (!$ok && $help): ?><br><span class="mute small"><?= $h($help) ?></span><?php endif; ?></li>
<?php endforeach; ?>
</ul>
<form method="post" class="row">
  <?php if (!is_file($cfgFile)): ?><button class="btn primary" name="action" value="config">Create config</button><?php endif; ?>
  <?php if (is_file($cfgFile)): ?><button class="btn primary" name="action" value="db">Create database</button><?php endif; ?>
  <a class="btn ghost" href="./">Open Design Editor</a>
</form>
<p class="mute small">Delete setup.php when you are done. It only runs on localhost.</p>
</main></body></html>
