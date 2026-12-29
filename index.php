<?php
// Portfolio tracker: entry point. Checks the setup, handles actions, then shows a page.
error_reporting(E_ALL);
ini_set('display_errors', '0');
foreach (['helpers', 'Engine', 'Importers', 'CryptoCom', 'Coinbase', 'Store', 'Backup', 'Prices', 'Staking', 'Activity', 'Demo', 'App', 'views', 'SelfAssessment'] as $f) require __DIR__ . "/lib/$f.php";
$config = require __DIR__ . '/config.php';

header("Content-Security-Policy: default-src 'none'; style-src 'self' 'unsafe-inline'; script-src 'self'; img-src 'self' data:; connect-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');

$host = strtolower(preg_replace('/:\d+$/', '', $_SERVER['HTTP_HOST'] ?? ''));
if (($config['local_only'] && !in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1', '::ffff:127.0.0.1'], true)) || !in_array($host, $config['hosts'], true)) {
    http_response_code(403);
    exit('This tracker only opens on the computer it runs on, at http://localhost. See config.php to change that.');
}

// Tailscale Serve adds the visitor's sign-in name and removes any they send themselves. Visits from outside your network have none.
if ($config['users'] && !in_array(strtolower($_SERVER['HTTP_TAILSCALE_USER_LOGIN'] ?? ''), array_map('strtolower', $config['users']), true)) {
    http_response_code(403);
    exit('This tracker only opens for its owner, over Tailscale.');
}
if ($config['moved_to'] !== '') {
    echo page('Moved', '<section class="card"><div class="card-head"><h2>Your tracker has moved</h2></div><p>It now runs at <a href="' . e($config['moved_to']) . '">' . e($config['moved_to']) . '</a>. This copy is closed so your records stay in one place.</p></section>');
    exit;
}

$problems = [];
if (PHP_VERSION_ID < 70400) $problems[] = 'This needs PHP 7.4 or newer. You have ' . PHP_VERSION . '. Update XAMPP.';
foreach (['pdo_sqlite', 'curl', 'openssl', 'iconv'] as $x) if (!extension_loaded($x)) $problems[] = "Turn on the $x extension: in the XAMPP Control Panel click Config next to Apache, open php.ini, remove the ; in front of extension=$x, then restart Apache.";
if (!is_writable(dirname($config['database']))) $problems[] = "The folder " . dirname($config['database']) . " doesn't exist or can't be written to.";
if ($problems) { http_response_code(500); echo page('Setup', '<section class="card"><div class="card-head"><h2>Almost there</h2></div><ul class="stack">' . implode('', array_map(function ($p) { return '<li>' . e($p) . '</li>'; }, $problems)) . '</ul></section>'); exit; }

session_name('portfolio');
session_set_cookie_params(['httponly' => true, 'secure' => ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https', 'samesite' => 'Strict', 'path' => rtrim(dirname($_SERVER['SCRIPT_NAME']), '/\\') . '/']);
session_start();
if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));

try {
    (new App(new Store($config['database'], $config['reported_years']), new Backup($config)))->handle();
} catch (Throwable $e) {
    error_log('portfolio: ' . $e);
    http_response_code(500);
    if (($_POST['do'] ?? '') === 'sync') { header('Content-Type: application/json'); echo json_encode(['done' => true, 'error' => 'Something went wrong. Details are in the Apache error log.']); }
    else echo page('Error', '<section class="card"><h2>Something went wrong</h2><p class="muted">Nothing was changed. The details are in the Apache error log (XAMPP Control Panel, Logs). <a href="index.php">Go back</a></p></section>');
}
