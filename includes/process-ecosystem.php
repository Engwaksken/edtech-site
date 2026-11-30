<?php
/**
 * Venture-portal actions for the expert directory and the community board.
 * CSRF is enforced for every POST by includes/config.php.
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/ecosystem.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$base = defined('SITE_URL') ? rtrim((string)SITE_URL, '/') : '';
$venture_id = (int)($_SESSION['venture_id'] ?? 0);

if ($venture_id <= 0) {
    header('Location: ' . $base . '/login');
    exit;
}

$conn->set_charset('utf8mb4');
eco_ensure_schema($conn);

function eco_back(string $page, string $msg, string $type = 'success'): void
{
    $_SESSION['vp_flash_msg'] = $msg;
    $_SESSION['vp_flash_type'] = $type;
    $base = defined('SITE_URL') ? rtrim((string)SITE_URL, '/') : '';
    header('Location: ' . $base . '/' . ltrim($page, '/'));
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    eco_back('experts', 'Invalid request.', 'error');
}

$stmt = $conn->prepare('SELECT id, name FROM ventures WHERE id = ? LIMIT 1');
$stmt->bind_param('i', $venture_id);
$stmt->execute();
$venture = $stmt->get_result()->fetch_assoc();
$stmt->close();
if (!$venture) {
    eco_back('login', 'Please sign in again.', 'error');
}
$venture_name = trim((string)$venture['name']) ?: 'Venture';

$action = (string)($_POST['action'] ?? '');

/* ------------------------------------------------------------------
   Expert directory
   ------------------------------------------------------------------ */

if ($action === 'request_expert') {
    $mentor_id = (int)($_POST['mentor_id'] ?? 0);
    $topic     = array_key_exists($_POST['topic'] ?? '', ECO_EXPERTISE) ? (string)$_POST['topic'] : '';
    $mode      = in_array($_POST['preferred_mode'] ?? '', ['virtual', 'in_person', 'phone', 'any'], true) ? (string)$_POST['preferred_mode'] : 'any';
    $message   = trim((string)($_POST['message'] ?? ''));

    if ($message === '' || mb_strlen($message) > 2000) {
        eco_back('experts', 'Describe what you need help with (up to 2,000 characters).', 'error');
    }

    $stmt = $conn->prepare("SELECT id, full_name FROM mentors WHERE id = ? AND status = 'active' AND directory_visible = 1 LIMIT 1");
    $stmt->bind_param('i', $mentor_id);
    $stmt->execute();
    $mentor = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$mentor) {
        eco_back('experts', 'That expert is not available in the directory.', 'error');
    }

    $stmt = $conn->prepare("SELECT id FROM eco_expert_requests WHERE venture_id = ? AND mentor_id = ? AND status = 'pending' LIMIT 1");
    $stmt->bind_param('ii', $venture_id, $mentor_id);
    $stmt->execute();
    $dup = $stmt->get_result()->num_rows > 0;
    $stmt->close();
    if ($dup) {
        eco_back('experts?view=requests', 'You already have a pending request with ' . $mentor['full_name'] . '.', 'info');
    }

    $stmt = $conn->prepare('INSERT INTO eco_expert_requests (venture_id, mentor_id, topic, message, preferred_mode) VALUES (?,?,?,?,?)');
    $stmt->bind_param('iisss', $venture_id, $mentor_id, $topic, $message, $mode);
    $ok = $stmt->execute();
    $newRequestId = (int)$stmt->insert_id;
    $stmt->close();

    if ($ok && $newRequestId > 0) {
        eco_notify_new_request($conn, $newRequestId);
    }

    eco_back(
        'experts?view=requests',
        $ok ? 'Request sent to ' . $mentor['full_name'] . '. You will get an email when they respond.' : 'Could not send your request. Please try again.',
        $ok ? 'success' : 'error'
    );
}

if ($action === 'cancel_expert_request') {
    $id = (int)($_POST['request_id'] ?? 0);
    $stmt = $conn->prepare("DELETE FROM eco_expert_requests WHERE id = ? AND venture_id = ? AND status = 'pending' LIMIT 1");
    $stmt->bind_param('ii', $id, $venture_id);
    $stmt->execute();
    $ok = $stmt->affected_rows > 0;
    $stmt->close();
    eco_back('experts?view=requests', $ok ? 'Request cancelled.' : 'Only pending requests can be cancelled.', $ok ? 'success' : 'error');
}

/* ------------------------------------------------------------------
   Community board
   ------------------------------------------------------------------ */

if ($action === 'community_post') {
    $topic = in_array($_POST['topic'] ?? '', ECO_COMMUNITY_TOPICS, true) ? (string)$_POST['topic'] : 'General';
    $title = trim((string)($_POST['title'] ?? ''));
    $body  = trim((string)($_POST['body'] ?? ''));

    if ($title === '' || mb_strlen($title) > 200) {
        eco_back('community', 'Add a title of up to 200 characters.', 'error');
    }
    if ($body === '' || mb_strlen($body) > 5000) {
        eco_back('community', 'Write your post (up to 5,000 characters).', 'error');
    }

    $stmt = $conn->prepare('SELECT COUNT(*) FROM eco_community_posts WHERE venture_id = ? AND created_at > (NOW() - INTERVAL 1 HOUR)');
    $stmt->bind_param('i', $venture_id);
    $stmt->execute();
    $recent = (int)$stmt->get_result()->fetch_row()[0];
    $stmt->close();
    if ($recent >= 5) {
        eco_back('community', 'You have posted a lot in the last hour. Please try again later.', 'error');
    }

    $stmt = $conn->prepare('INSERT INTO eco_community_posts (venture_id, author_name, topic, title, body, last_activity_at) VALUES (?,?,?,?,?,NOW())');
    $stmt->bind_param('issss', $venture_id, $venture_name, $topic, $title, $body);
    $ok = $stmt->execute();
    $newId = (int)$conn->insert_id;
    $stmt->close();

    eco_back($ok ? 'community?post=' . $newId : 'community', $ok ? 'Your post is live.' : 'Could not publish your post.', $ok ? 'success' : 'error');
}

if ($action === 'community_reply') {
    $post_id = (int)($_POST['post_id'] ?? 0);
    $body    = trim((string)($_POST['body'] ?? ''));

    if ($body === '' || mb_strlen($body) > 3000) {
        eco_back('community?post=' . $post_id, 'Write a reply of up to 3,000 characters.', 'error');
    }

    $stmt = $conn->prepare("SELECT id FROM eco_community_posts WHERE id = ? AND status = 'visible' LIMIT 1");
    $stmt->bind_param('i', $post_id);
    $stmt->execute();
    $exists = $stmt->get_result()->num_rows > 0;
    $stmt->close();
    if (!$exists) {
        eco_back('community', 'That discussion is no longer available.', 'error');
    }

    $stmt = $conn->prepare('SELECT COUNT(*) FROM eco_community_replies WHERE venture_id = ? AND created_at > (NOW() - INTERVAL 10 MINUTE)');
    $stmt->bind_param('i', $venture_id);
    $stmt->execute();
    $recent = (int)$stmt->get_result()->fetch_row()[0];
    $stmt->close();
    if ($recent >= 15) {
        eco_back('community?post=' . $post_id, 'You are replying very quickly. Please wait a few minutes.', 'error');
    }

    $stmt = $conn->prepare('INSERT INTO eco_community_replies (post_id, venture_id, author_name, body) VALUES (?,?,?,?)');
    $stmt->bind_param('iiss', $post_id, $venture_id, $venture_name, $body);
    $ok = $stmt->execute();
    $stmt->close();

    if ($ok) {
        $u = $conn->prepare('UPDATE eco_community_posts SET last_activity_at = NOW() WHERE id = ?');
        $u->bind_param('i', $post_id);
        $u->execute();
        $u->close();
    }

    eco_back('community?post=' . $post_id . '#replies', $ok ? 'Reply posted.' : 'Could not post your reply.', $ok ? 'success' : 'error');
}

if ($action === 'community_delete_post') {
    $post_id = (int)($_POST['post_id'] ?? 0);
    $stmt = $conn->prepare('DELETE FROM eco_community_posts WHERE id = ? AND venture_id = ? LIMIT 1');
    $stmt->bind_param('ii', $post_id, $venture_id);
    $stmt->execute();
    $ok = $stmt->affected_rows > 0;
    $stmt->close();
    if ($ok) {
        $d = $conn->prepare('DELETE FROM eco_community_replies WHERE post_id = ?');
        $d->bind_param('i', $post_id);
        $d->execute();
        $d->close();
    }
    eco_back('community', $ok ? 'Post deleted.' : 'You can only delete your own posts.', $ok ? 'success' : 'error');
}

if ($action === 'community_delete_reply') {
    $reply_id = (int)($_POST['reply_id'] ?? 0);
    $post_id  = (int)($_POST['post_id'] ?? 0);
    $stmt = $conn->prepare('DELETE FROM eco_community_replies WHERE id = ? AND venture_id = ? LIMIT 1');
    $stmt->bind_param('ii', $reply_id, $venture_id);
    $stmt->execute();
    $ok = $stmt->affected_rows > 0;
    $stmt->close();
    eco_back('community?post=' . $post_id . '#replies', $ok ? 'Reply deleted.' : 'You can only delete your own replies.', $ok ? 'success' : 'error');
}

eco_back('dashboard', 'Unknown action.', 'error');
