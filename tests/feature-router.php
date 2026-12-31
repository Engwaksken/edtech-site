<?php
declare(strict_types=1);
// Router for tests/feature-check.php: real pages and handlers, loopback only.
if (getenv('EDTECH_STAGING') !== '1' || ($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1') {
    http_response_code(404);
    exit;
}
$root = str_replace('\\', '/', dirname(__DIR__));
$path = (string)parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path === '/__test/session') {
    require $root . '/includes/config.php';
    if (!empty($_GET['admin'])) {
        $_SESSION['admin_id'] = (int)$_GET['admin'];
    }
    if (!empty($_GET['venture'])) {
        $_SESSION['venture_id'] = (int)$_GET['venture'];
        $_SESSION['venture_login'] = true;
    }
    echo '<!doctype html><html><head><title>t</title></head><body><form method="POST" action="/x"><button>Go</button></form></body></html>';
    return true;
}
if (!str_ends_with($path, '.php') && is_file($root . $path)) {
    return false;
}
$file = str_ends_with($path, '.php') ? $path : rtrim($path, '/') . '.php';
if (!preg_match('~^/(admin/(includes/)?)?[a-z_\-]+\.php$|^/includes/process-[a-z\-]+\.php$~', $file) || !is_file($root . $file)) {
    http_response_code(404);
    return true;
}
$_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'] = $file;
$_SERVER['SCRIPT_FILENAME'] = $root . $file;
chdir(dirname($root . $file));
require $root . $file;
return true;
