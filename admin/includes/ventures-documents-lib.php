<?php
declare(strict_types=1);

/*
 * Access and setup for the Ventures Documents library
 * (admin/ventures-documents.php). Requires admin/includes/auth.php.
 */

require_once __DIR__ . '/../../includes/doc-comments.php';
require_once __DIR__ . '/venture-doc-folders.php';

const VDL_PAGE_KEY = 'ventures_documents';

/** Every mentor and programme manager can open the library; other roles need the page permission. */
function vdl_can_access(mysqli $conn): bool
{
    return ms_is_mentor() || ms_can_manage() || admin_has_permission($conn, VDL_PAGE_KEY);
}

function vdl_require_access(mysqli $conn): void
{
    if (!vdl_can_access($conn)) {
        http_response_code(403);
        echo '<h2 style="font-family:Arial;margin:40px">Access denied</h2>';
        echo '<p style="font-family:Arial;margin:40px">Your role is not allowed to access this page.</p>';
        exit;
    }
}

/** The signed-in admin user as a comment author. */
function vdl_author(): array
{
    global $ADMIN;
    $name = trim((string)($ADMIN['full_name'] ?? $_SESSION['admin_name'] ?? ''));
    return [
        'type' => ms_is_mentor() ? 'mentor' : 'staff',
        'id'   => (int)($_SESSION['admin_id'] ?? 0),
        'name' => $name !== '' ? $name : (ms_is_mentor() ? 'Mentor' : 'Programme team'),
    ];
}

/** Add the page to the admin sidebar once, next to Ventures, visible to mentors. */
function vdl_register_page(mysqli $conn): void
{
    if (!empty($_SESSION['vdl_page_registered'])) {
        return;
    }

    try {
        $chk = $conn->prepare('SELECT 1 FROM admin_pages WHERE page_key = ? LIMIT 1');
        if (!$chk) {
            return;
        }
        $key = VDL_PAGE_KEY;
        $chk->bind_param('s', $key);
        $chk->execute();
        $exists = $chk->get_result()->num_rows > 0;
        $chk->close();

        if (!$exists) {
            $ref = $conn->query("SELECT group_name, section_order, sort_order FROM admin_pages WHERE page_url IN ('ventures','ventures.php') LIMIT 1");
            $refRow = $ref ? ($ref->fetch_assoc() ?: []) : [];
            $group = (string)($refRow['group_name'] ?? 'Ventures');
            $section = (int)($refRow['section_order'] ?? 990);
            $sort = (int)($refRow['sort_order'] ?? 100) + 1;

            $title = 'Ventures Documents';
            $url = 'ventures-documents';
            $icon = 'fa-folder-open';
            $ins = $conn->prepare('INSERT INTO admin_pages (page_key, page_title, page_url, group_name, icon, sort_order, section_order, is_active) VALUES (?,?,?,?,?,?,?,1)');
            if ($ins) {
                $ins->bind_param('sssssii', $key, $title, $url, $group, $icon, $sort, $section);
                $ins->execute();
                $ins->close();
            }

            // Give the menu entry to every role that can see Ventures or Mentor Sessions (mentors).
            $perm = $conn->prepare("
                INSERT IGNORE INTO role_permissions (role_key, page_key, page_title, page_url, can_access)
                SELECT DISTINCT rp.role_key, ?, ?, ?, 1
                FROM role_permissions rp
                JOIN admin_pages ap ON ap.page_key = rp.page_key
                WHERE rp.can_access = 1
                  AND ap.page_url IN ('ventures','ventures.php','mentor-sessions','mentor-sessions.php')
            ");
            if ($perm) {
                $perm->bind_param('sss', $key, $title, $url);
                $perm->execute();
                $perm->close();
            }
            $mentor = $conn->prepare("INSERT IGNORE INTO role_permissions (role_key, page_key, page_title, page_url, can_access) VALUES ('mentor', ?, ?, ?, 1)");
            if ($mentor) {
                $mentor->bind_param('sss', $key, $title, $url);
                $mentor->execute();
                $mentor->close();
            }
        }
        $_SESSION['vdl_page_registered'] = true;
    } catch (Throwable $e) {
        error_log('Ventures Documents page registration failed: ' . $e->getMessage());
    }
}

/**
 * Mentors only see ventures assigned to them (directly or through their cohort).
 * Programme managers and other permitted staff see every venture.
 */
function vdl_is_scoped(): bool
{
    return ms_is_mentor() && !ms_can_manage();
}

/** Venture ids the current mentor may open, or null when not limited. */
function vdl_allowed_venture_ids(mysqli $conn): ?array
{
    static $cache = null;
    if (!vdl_is_scoped()) {
        return null;
    }
    if ($cache === null) {
        $cache = dc_mentor_venture_ids($conn, ms_mentor_record_id($conn));
    }
    return $cache;
}

function vdl_can_view_venture(mysqli $conn, int $venture_id): bool
{
    $allowed = vdl_allowed_venture_ids($conn);
    return $allowed === null || in_array($venture_id, $allowed, true);
}

function vdl_deny_venture(): void
{
    http_response_code(403);
    echo '<h2 style="font-family:Arial;margin:40px">Access denied</h2>';
    echo '<p style="font-family:Arial;margin:40px">You can only open documents of ventures assigned to you.</p>';
    exit;
}
