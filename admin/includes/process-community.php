<?php
require_once '../../includes/config.php';
require_once 'auth.php';
require_once __DIR__ . '/../../includes/ecosystem.php';

if (!isset($conn) || !($conn instanceof mysqli)) {
    die('Database connection not found.');
}

$conn->set_charset('utf8mb4');
require_page_access($conn, 'community');
eco_ensure_schema($conn);

function cm_redirect(string $msg, string $type = 'success', int $post = 0): void
{
    flash('community', $msg, $type);
    header('Location: ../community' . ($post > 0 ? '?post=' . $post : ''));
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ../community');
    exit;
}

$action  = (string)($_POST['action'] ?? '');
$post_id = (int)($_POST['post_id'] ?? 0);
$adminId = (int)($ADMIN['id'] ?? 0);
$author  = trim((string)($ADMIN['full_name'] ?? '')) ?: 'Programme team';
$stay    = (int)($_POST['stay'] ?? 0) === 1 ? $post_id : 0;

if ($action === 'toggle_pin' || $action === 'toggle_visibility') {
    $sql = $action === 'toggle_pin'
        ? 'UPDATE eco_community_posts SET is_pinned = 1 - is_pinned WHERE id = ?'
        : "UPDATE eco_community_posts SET status = IF(status = 'visible', 'hidden', 'visible') WHERE id = ?";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param('i', $post_id);
    $ok = $stmt->execute();
    $stmt->close();
    cm_redirect($ok ? 'Discussion updated.' : 'Update failed.', $ok ? 'success' : 'error', $stay);
}

if ($action === 'delete_post') {
    $stmt = $conn->prepare('DELETE FROM eco_community_posts WHERE id = ? LIMIT 1');
    $stmt->bind_param('i', $post_id);
    $ok = $stmt->execute();
    $stmt->close();
    if ($ok) {
        $d = $conn->prepare('DELETE FROM eco_community_replies WHERE post_id = ?');
        $d->bind_param('i', $post_id);
        $d->execute();
        $d->close();
    }
    cm_redirect($ok ? 'Discussion deleted.' : 'Delete failed.', $ok ? 'success' : 'error');
}

if ($action === 'toggle_reply') {
    $reply_id = (int)($_POST['reply_id'] ?? 0);
    $stmt = $conn->prepare("UPDATE eco_community_replies SET status = IF(status = 'visible', 'hidden', 'visible') WHERE id = ?");
    $stmt->bind_param('i', $reply_id);
    $ok = $stmt->execute();
    $stmt->close();
    cm_redirect($ok ? 'Reply updated.' : 'Update failed.', $ok ? 'success' : 'error', $post_id);
}

if ($action === 'delete_reply') {
    $reply_id = (int)($_POST['reply_id'] ?? 0);
    $stmt = $conn->prepare('DELETE FROM eco_community_replies WHERE id = ? LIMIT 1');
    $stmt->bind_param('i', $reply_id);
    $ok = $stmt->execute();
    $stmt->close();
    cm_redirect($ok ? 'Reply deleted.' : 'Delete failed.', $ok ? 'success' : 'error', $post_id);
}

if ($action === 'staff_post') {
    $topic = in_array($_POST['topic'] ?? '', ECO_COMMUNITY_TOPICS, true) ? (string)$_POST['topic'] : 'General';
    $title = mb_substr(trim((string)($_POST['title'] ?? '')), 0, 200);
    $body  = trim((string)($_POST['body'] ?? ''));
    $pin   = isset($_POST['is_pinned']) ? 1 : 0;
    if ($title === '' || $body === '') {
        cm_redirect('Title and details are required.', 'error');
    }
    $stmt = $conn->prepare('INSERT INTO eco_community_posts (admin_id, author_name, topic, title, body, is_pinned, last_activity_at) VALUES (?,?,?,?,?,?,NOW())');
    $stmt->bind_param('issssi', $adminId, $author, $topic, $title, $body, $pin);
    $ok = $stmt->execute();
    $newId = (int)$conn->insert_id;
    $stmt->close();
    cm_redirect($ok ? 'Announcement posted.' : 'Could not post.', $ok ? 'success' : 'error', $ok ? $newId : 0);
}

if ($action === 'staff_reply') {
    $body = trim((string)($_POST['body'] ?? ''));
    if ($body === '') {
        cm_redirect('Write a reply.', 'error', $post_id);
    }
    $stmt = $conn->prepare('INSERT INTO eco_community_replies (post_id, admin_id, author_name, body) VALUES (?,?,?,?)');
    $stmt->bind_param('iiss', $post_id, $adminId, $author, $body);
    $ok = $stmt->execute();
    $stmt->close();
    if ($ok) {
        $u = $conn->prepare('UPDATE eco_community_posts SET last_activity_at = NOW() WHERE id = ?');
        $u->bind_param('i', $post_id);
        $u->execute();
        $u->close();
    }
    cm_redirect($ok ? 'Reply posted.' : 'Could not post reply.', $ok ? 'success' : 'error', $post_id);
}

cm_redirect('Unknown action.', 'error');
