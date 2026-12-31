<?php
declare(strict_types=1);

/*
 * Static check of admin access control; needs no database.
 * Every admin script must load auth.php (which runs the page permission gate)
 * and every script name in the access rules must exist.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$root = dirname(__DIR__);
require_once $root . '/admin/includes/page-access.php';

$failures = [];
$fail = static function (string $message) use (&$failures): void {
    $failures[] = $message;
};

// Reached before sign-in is complete, so they cannot require it.
$public = ['login', 'logout', 'verify-otp', 'error', 'includes/process-login', 'includes/process-login-view', 'includes/process-otp'];
// Load auth.php through the handler they include first.
$viaHandler = ['index' => 'includes/process-dashboard', 'site-settings' => 'includes/process-site-settings'];
$loadsAuth = "~^[^/*#\n]*\b(?:require|include)(?:_once)?\b[^;]*auth\.php~m";

$scripts = [];
foreach (array_merge(glob($root . '/admin/*.php'), glob($root . '/admin/includes/*.php')) as $file) {
    $scripts[substr(str_replace('\\', '/', $file), strlen(str_replace('\\', '/', $root)) + 7, -4)] = (string)file_get_contents($file);
}

foreach ($scripts as $name => $source) {
    $isHandler = !str_starts_with($name, 'includes/')
        || preg_match('~process|export-|google-~', $name) === 1;
    if (!$isHandler || in_array($name, $public, true)) {
        continue;
    }
    $check = isset($viaHandler[$name]) && str_contains($source, basename($viaHandler[$name]) . '.php')
        ? $scripts[$viaHandler[$name]]
        : $source;
    if (!preg_match($loadsAuth, $check)) {
        $fail("{$name} does not load admin/includes/auth.php");
    }
    $rule = admin_access_rule($name);
    if ($rule !== null && str_starts_with($name, 'includes/') && $rule['pages'] === [$name]) {
        $fail("{$name} has no access rule in page-access.php");
    }
}

$listed = array_merge(ADMIN_ACCESS_OWN_RULE, array_keys(ADMIN_ACCESS_SUB_PAGES), array_keys(ADMIN_ACCESS_HANDLERS), array_keys(ADMIN_ACCESS_MENTORING));
foreach ($listed as $name) {
    if (!isset($scripts[$name])) {
        $fail("page-access.php lists missing script {$name}");
    }
}
foreach (array_count_values($listed) as $name => $count) {
    if ($count > 1) {
        $fail("page-access.php lists {$name} more than once");
    }
}

if (admin_access_slug('admin/bulk_emails.php?tab=1') !== 'bulk-emails') {
    $fail('Page names must ignore folder, extension, query and underscores');
}
if (admin_access_rule('includes/process-ventures', 'delete_doc')['mentors'] || !admin_access_rule('includes/process-ventures', 'view')['mentors']) {
    $fail('Mentors may read venture files but not change them');
}
if (admin_access_rule('includes/process-mentors', 'delete')['mentors'] || !admin_access_rule('includes/process-mentors', 'reply_message')['mentors']) {
    $fail('Mentors may use messaging but not manage mentor records');
}
if (admin_access_rule('a-future-page')['pages'] !== ['a-future-page']) {
    $fail('Unknown pages must require their own permission');
}

foreach ($failures as $message) {
    echo "FAIL: {$message}\n";
}
echo $failures ? "Access checks failed.\n" : 'All access checks passed (' . count($scripts) . " admin files).\n";
exit($failures ? 1 : 0);
