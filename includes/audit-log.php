<?php
declare(strict_types=1);

/**
 * Audit trail and sign-in limits.
 *
 *  - audit_log:      who did what in the admin area, and when
 *  - login_attempts: recent failed sign-ins, used to slow password guessing
 *
 * Tables are created on first use; the same schema is kept as a reviewed
 * migration in admin/database/2026_12_31_audit_recommendations.sql.
 *
 * Submitted values are never stored, only the names of the submitted fields,
 * so passwords and personal data do not end up in the log.
 */

if (defined('AUDIT_LOG_LOADED')) {
    return;
}
define('AUDIT_LOG_LOADED', true);

/** Failed sign-ins allowed within LOGIN_LIMIT_MINUTES. */
const LOGIN_LIMIT_MINUTES = 15;
const LOGIN_LIMIT_ACCOUNT_ADDRESS = 5;  // one account from one address
const LOGIN_LIMIT_ACCOUNT = 20;         // one account from any address
const LOGIN_LIMIT_ADDRESS = 30;         // one address, any account (offices share one)

/** Creating a table commits an open transaction, so this must run before one starts. */
function audit_ensure_schema(mysqli $conn): bool
{
    if (!empty($_SESSION['audit_schema_v1'])) {
        return true;
    }
    try {
        $conn->query("
            CREATE TABLE IF NOT EXISTS audit_log (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                user_id INT UNSIGNED NULL,
                user_name VARCHAR(190) NOT NULL DEFAULT '',
                user_role VARCHAR(60) NOT NULL DEFAULT '',
                action VARCHAR(120) NOT NULL,
                area VARCHAR(120) NOT NULL DEFAULT '',
                record_id BIGINT UNSIGNED NULL,
                details VARCHAR(1000) NOT NULL DEFAULT '',
                result ENUM('submitted','ok','error') NOT NULL DEFAULT 'ok',
                ip_address VARCHAR(45) NOT NULL DEFAULT '',
                KEY idx_audit_created (created_at),
                KEY idx_audit_user (user_id, created_at),
                KEY idx_audit_area (area, record_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION['audit_schema_v1'] = 1;
        }
        return true;
    } catch (Throwable $e) {
        error_log('audit_ensure_schema failed: ' . $e->getMessage());
        return false;
    }
}

function audit_client_ip(): string
{
    // The web server faces the internet directly; forwarded headers can be faked.
    return substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
}

/** Add one line to the audit log. Never throws. Returns the new row id, or 0. */
function audit_write(mysqli $conn, int $userId, string $action, string $area = '', int $recordId = 0, string $details = '', string $result = 'ok', string $userName = '', string $userRole = ''): int
{
    try {
        $userName = mb_substr($userName !== '' ? $userName : (string)($_SESSION['admin_name'] ?? ''), 0, 190);
        $userRole = mb_substr($userRole !== '' ? $userRole : (string)($_SESSION['admin_role'] ?? ''), 0, 60);
        $action   = mb_substr($action, 0, 120);
        $area     = mb_substr($area, 0, 120);
        $details  = mb_substr($details, 0, 1000);
        $uid      = $userId > 0 ? $userId : null;
        $rid      = $recordId > 0 ? $recordId : null;
        $ip       = audit_client_ip();
        $stmt = $conn->prepare('INSERT INTO audit_log (created_at, user_id, user_name, user_role, action, area, record_id, details, result, ip_address) VALUES (NOW(),?,?,?,?,?,?,?,?,?)');
        if (!$stmt) {
            return 0;
        }
        $stmt->bind_param('issssisss', $uid, $userName, $userRole, $action, $area, $rid, $details, $result, $ip);
        $stmt->execute();
        $id = (int)$stmt->insert_id;
        $stmt->close();
        return $id;
    } catch (Throwable $e) {
        error_log('audit_write failed: ' . $e->getMessage());
        return 0;
    }
}

if (!function_exists('log_action')) {
    /** Descriptive entry written by the milestone and field visit handlers. */
    function log_action($userId, $action, $table = '', $recordId = 0, $details = ''): void
    {
        global $conn;
        if ($conn instanceof mysqli) {
            audit_write($conn, (int)$userId, (string)$action, (string)$table, (int)$recordId, (string)$details);
        }
    }
}

/** Record id and field names of the current POST, without any submitted values. */
function audit_describe_post(array $post): array
{
    $record = 0;
    foreach (['id', 'record_id'] as $key) {
        if (isset($post[$key]) && is_scalar($post[$key]) && ctype_digit((string)$post[$key])) {
            $record = (int)$post[$key];
            break;
        }
    }
    if ($record === 0) {
        foreach ($post as $key => $value) {
            if (str_ends_with((string)$key, '_id') && is_scalar($value) && ctype_digit((string)$value) && (int)$value > 0) {
                $record = (int)$value;
                break;
            }
        }
    }
    $fields = array_filter(array_map('strval', array_keys($post)), static fn($k) => $k !== 'action' && stripos($k, 'csrf') === false);
    return [$record, $fields ? 'Fields: ' . implode(', ', $fields) : ''];
}

/** True when the handler left an error message for the user. */
function audit_error_reported(array $before): bool
{
    $hasError = static function ($value) use (&$hasError): bool {
        if (!is_array($value)) {
            return false;
        }
        $type = $value['type'] ?? '';
        if (is_string($type) && in_array(strtolower($type), ['error', 'danger'], true)) {
            return true;
        }
        foreach ($value as $child) {
            if ($hasError($child)) {
                return true;
            }
        }
        return false;
    };
    foreach ($_SESSION ?? [] as $key => $value) {
        if (preg_match('~flash|message|error|alert~i', (string)$key) && ($before[$key] ?? null) !== $value) {
            if ($hasError($value) || (is_string($value) && $value !== '' && stripos((string)$key, 'error') !== false)) {
                return true;
            }
        }
    }
    return false;
}

/**
 * Log the current admin form submission. Called by admin/includes/auth.php, so
 * every handler is covered, including ones added later. The entry is written
 * before the handler runs and its result is filled in when the request ends.
 */
function audit_log_request(mysqli $conn): void
{
    audit_ensure_schema($conn);
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        return;
    }
    $script = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
    $script = (string)preg_replace('~^.*/admin/|\.php$~i', '', $script);
    $area   = (string)preg_replace('~^includes/~', '', $script);
    $action = $_POST['action'] ?? '';
    $action = is_string($action) && $action !== '' ? ucfirst(str_replace(['_', '-'], ' ', $action)) : 'Submit form';
    [$record, $details] = audit_describe_post($_POST);

    $id = audit_write($conn, (int)($_SESSION['admin_id'] ?? 0), $action, $area, $record, $details, 'submitted');
    if ($id === 0) {
        return;
    }
    $before = $_SESSION ?? [];
    register_shutdown_function(static function () use ($conn, $id, $before): void {
        try {
            // Anything still open here is discarded when the request ends anyway.
            $conn->rollback();
            $fatal  = error_get_last();
            $failed = http_response_code() >= 400
                || ($fatal && in_array($fatal['type'], [E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true))
                || audit_error_reported($before);
            $result = $failed ? 'error' : 'ok';
            $stmt = $conn->prepare('UPDATE audit_log SET result = ? WHERE id = ?');
            $stmt->bind_param('si', $result, $id);
            $stmt->execute();
            $stmt->close();
        } catch (Throwable $e) {
            error_log('audit result not saved: ' . $e->getMessage()); // Stays "submitted".
        }
    });
}

/* --------------------------------------------------------------------------
   Sign-in limits
   -------------------------------------------------------------------------- */

function login_guard_key(string $area, string $account): string
{
    return hash('sha256', $area . '|' . mb_strtolower(trim($account)));
}

/**
 * Call after the account lookup and before checking the password. Returns a
 * message when the sign-in must be refused, or '' when it may continue. The
 * attempt counts as failed until login_guard_passed() is called.
 *
 * $account is the account id when it exists, so a username and an email
 * address share one count, and otherwise whatever was typed (stored hashed).
 */
function login_guard_begin(mysqli $conn, string $area, string $account): string
{
    $key = login_guard_key($area, $account);
    $ip  = audit_client_ip();
    try {
        $conn->query("
            CREATE TABLE IF NOT EXISTS login_attempts (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                account_key CHAR(64) NOT NULL,
                ip_address VARCHAR(45) NOT NULL DEFAULT '',
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                KEY idx_login_account (account_key, created_at),
                KEY idx_login_ip (ip_address, created_at),
                KEY idx_login_created (created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
        $conn->query('DELETE FROM login_attempts WHERE created_at < NOW() - INTERVAL 1 DAY LIMIT 500');

        // Count this attempt first so parallel requests cannot slip past the limit.
        $stmt = $conn->prepare('INSERT INTO login_attempts (account_key, ip_address, created_at) VALUES (?, ?, NOW())');
        $stmt->bind_param('ss', $key, $ip);
        $stmt->execute();
        $attempt = (int)$stmt->insert_id;
        $stmt->close();

        $window = LOGIN_LIMIT_MINUTES;
        $stmt = $conn->prepare("
            SELECT COALESCE(SUM(account_key = ? AND ip_address = ?), 0) AS pair,
                   COALESCE(SUM(account_key = ?), 0) AS account,
                   COALESCE(SUM(ip_address = ?), 0) AS address
            FROM login_attempts
            WHERE created_at > NOW() - INTERVAL {$window} MINUTE AND id < ? AND (account_key = ? OR ip_address = ?)
        ");
        $stmt->bind_param('ssssiss', $key, $ip, $key, $ip, $attempt, $key, $ip);
        $stmt->execute();
        $n = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if ((int)$n['pair'] < LOGIN_LIMIT_ACCOUNT_ADDRESS && (int)$n['account'] < LOGIN_LIMIT_ACCOUNT && (int)$n['address'] < LOGIN_LIMIT_ADDRESS) {
            return '';
        }

        // Refused attempts are not counted, so the wait ends LOGIN_LIMIT_MINUTES after the last real try.
        $stmt = $conn->prepare('DELETE FROM login_attempts WHERE id = ?');
        $stmt->bind_param('i', $attempt);
        $stmt->execute();
        $stmt->close();

        if (audit_ensure_schema($conn)) {
            audit_write($conn, 0, 'Sign-in blocked', $area . ' sign-in', 0, 'Too many wrong passwords', 'error', 'Not signed in', '-');
        }
        return 'Too many sign-in attempts. Please wait ' . LOGIN_LIMIT_MINUTES . ' minutes and try again.';
    } catch (Throwable $e) {
        // A database problem here must not lock everyone out.
        error_log('login_guard_begin failed: ' . $e->getMessage());
        return '';
    }
}

/** The password was correct: forget this account's failures from this address. */
function login_guard_passed(mysqli $conn, string $area, string $account): void
{
    try {
        $key = login_guard_key($area, $account);
        $ip  = audit_client_ip();
        $stmt = $conn->prepare('DELETE FROM login_attempts WHERE account_key = ? AND ip_address = ?');
        $stmt->bind_param('ss', $key, $ip);
        $stmt->execute();
        $stmt->close();
    } catch (Throwable $e) {
        error_log('login_guard_passed failed: ' . $e->getMessage());
    }
}
