<?php
require_once '../includes/config.php';
require_once 'includes/auth.php';
require_once __DIR__ . '/../includes/ecosystem.php';

if (!isset($conn) || !($conn instanceof mysqli)) {
    die('Database connection not found.');
}

$conn->set_charset('utf8mb4');
eco_ensure_schema($conn);
eco_register_admin_pages($conn);
require_page_access($conn, 'community');

$post_id = (int)($_GET['post'] ?? 0);
$post = null;
$replies = [];
if ($post_id > 0) {
    $stmt = $conn->prepare('SELECT * FROM eco_community_posts WHERE id = ? LIMIT 1');
    $stmt->bind_param('i', $post_id);
    $stmt->execute();
    $post = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if ($post) {
        $stmt = $conn->prepare('SELECT * FROM eco_community_replies WHERE post_id = ? ORDER BY created_at ASC, id ASC');
        $stmt->bind_param('i', $post_id);
        $stmt->execute();
        $replies = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
    }
}

$posts = [];
if (!$post) {
    $res = $conn->query("
        SELECT p.*,
               (SELECT COUNT(*) FROM eco_community_replies r WHERE r.post_id = p.id) AS reply_count,
               (SELECT COUNT(*) FROM eco_community_replies r WHERE r.post_id = p.id AND r.status = 'hidden') AS hidden_replies
        FROM eco_community_posts p
        ORDER BY p.is_pinned DESC, p.last_activity_at DESC
        LIMIT 300
    ");
    $posts = $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
}

$stats = $conn->query("
    SELECT
        (SELECT COUNT(*) FROM eco_community_posts) AS posts,
        (SELECT COUNT(*) FROM eco_community_replies) AS replies,
        (SELECT COUNT(DISTINCT venture_id) FROM eco_community_posts WHERE venture_id IS NOT NULL) AS ventures,
        (SELECT COUNT(*) FROM eco_community_posts WHERE created_at > NOW() - INTERVAL 7 DAY) AS week
")->fetch_assoc();

$site_name = get_setting($conn, 'site_name', 'EdTech Fellowship');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<?php require_once __DIR__ . '/../includes/favicon.php'; ?>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1.0">
<title>Community - <?= h($site_name) ?> Admin</title>
<link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css">
<link rel="stylesheet" href="assets/css/admin.css">
<style>
.cm-actions { display:flex; gap:6px; flex-wrap:wrap; }
.cm-actions form { margin:0; }
.cm-muted { color:var(--text-muted); font-size:.8rem; }
.cm-body { white-space:pre-line; line-height:1.6; }
.cm-reply { border-top:1px solid var(--border); padding:14px 0; }
.cm-reply.is-hidden { opacity:.55; }
.cm-post { padding:20px; }
</style>
</head>
<body>

<?php include 'includes/sidebar.php'; ?>

<div class="admin-main" id="adminMain">
<header class="admin-topbar">
    <div class="topbar-left"><div class="topbar-breadcrumb"><a href="./">Dashboard</a> › <?php if ($post): ?><a href="community">Community</a> › <strong>Discussion</strong><?php else: ?><strong>Community</strong><?php endif; ?></div></div>
    <div class="topbar-right"><div class="admin-avatar"><div class="avatar-circle"><?= h(strtoupper(substr($ADMIN['full_name'] ?? 'A', 0, 1))) ?></div></div></div>
</header>

<div class="admin-content">
<?php show_flash('community'); ?>

<?php if ($post): ?>

<div class="card cm-post">
    <div class="cm-muted">
        <?= h($post['author_name']) ?><?= $post['admin_id'] ? ' (staff)' : '' ?> · <?= h($post['topic']) ?> · <?= h(date('j M Y, H:i', strtotime($post['created_at']))) ?>
        <?php if ($post['status'] === 'hidden'): ?> · <span class="badge badge-gray">Hidden</span><?php endif; ?>
        <?php if ((int)$post['is_pinned'] === 1): ?> · <span class="badge badge-orange">Pinned</span><?php endif; ?>
    </div>
    <h2><?= h($post['title']) ?></h2>
    <div class="cm-body"><?= h($post['body']) ?></div>

    <div class="cm-actions" style="margin-top:14px" data-action-menu>
        <form method="POST" action="includes/process-community.php"><input type="hidden" name="action" value="toggle_pin"><input type="hidden" name="post_id" value="<?= (int)$post['id'] ?>"><input type="hidden" name="stay" value="1"><button class="btn btn-secondary btn-sm" type="submit"><i class="fa fa-thumbtack"></i> <?= (int)$post['is_pinned'] === 1 ? 'Unpin' : 'Pin' ?></button></form>
        <form method="POST" action="includes/process-community.php"><input type="hidden" name="action" value="toggle_visibility"><input type="hidden" name="post_id" value="<?= (int)$post['id'] ?>"><input type="hidden" name="stay" value="1"><button class="btn btn-secondary btn-sm" type="submit"><i class="fa fa-eye-slash"></i> <?= $post['status'] === 'visible' ? 'Hide' : 'Unhide' ?></button></form>
        <form method="POST" action="includes/process-community.php" onsubmit="return confirm('Delete this discussion and all replies?')"><input type="hidden" name="action" value="delete_post"><input type="hidden" name="post_id" value="<?= (int)$post['id'] ?>"><button class="btn btn-danger btn-sm" type="submit"><i class="fa fa-trash"></i> Delete</button></form>
    </div>

    <h3 style="margin-top:22px"><?= count($replies) ?> repl<?= count($replies) === 1 ? 'y' : 'ies' ?></h3>
    <?php foreach ($replies as $r): ?>
        <div class="cm-reply <?= $r['status'] === 'hidden' ? 'is-hidden' : '' ?>">
            <div class="cm-muted"><?= h($r['author_name']) ?><?= $r['admin_id'] ? ' (staff)' : '' ?> · <?= h(date('j M Y, H:i', strtotime($r['created_at']))) ?><?= $r['status'] === 'hidden' ? ' · Hidden' : '' ?></div>
            <div class="cm-body"><?= h($r['body']) ?></div>
            <div class="cm-actions" style="margin-top:6px" data-action-menu>
                <form method="POST" action="includes/process-community.php"><input type="hidden" name="action" value="toggle_reply"><input type="hidden" name="post_id" value="<?= (int)$post['id'] ?>"><input type="hidden" name="reply_id" value="<?= (int)$r['id'] ?>"><button class="btn btn-secondary btn-sm" type="submit"><?= $r['status'] === 'visible' ? 'Hide' : 'Unhide' ?></button></form>
                <form method="POST" action="includes/process-community.php" onsubmit="return confirm('Delete this reply?')"><input type="hidden" name="action" value="delete_reply"><input type="hidden" name="post_id" value="<?= (int)$post['id'] ?>"><input type="hidden" name="reply_id" value="<?= (int)$r['id'] ?>"><button class="btn btn-danger btn-sm" type="submit">Delete</button></form>
            </div>
        </div>
    <?php endforeach; ?>

    <form method="POST" action="includes/process-community.php" style="margin-top:16px">
        <input type="hidden" name="action" value="staff_reply">
        <input type="hidden" name="post_id" value="<?= (int)$post['id'] ?>">
        <div class="form-group"><label>Reply as programme team</label><textarea placeholder="Give enough detail for others to reply" name="body" class="form-control" rows="4" required></textarea></div>
        <button class="btn btn-primary" type="submit"><i class="fa fa-reply"></i> Post reply</button>
    </form>
</div>

<?php else: ?>

<div class="stats-grid">
    <div class="stat-card"><div class="stat-icon teal"><i class="fa fa-comments"></i></div><div><div class="stat-val"><?= (int)$stats['posts'] ?></div><div class="stat-label">Discussions</div></div></div>
    <div class="stat-card"><div class="stat-icon blue"><i class="fa fa-reply"></i></div><div><div class="stat-val"><?= (int)$stats['replies'] ?></div><div class="stat-label">Replies</div></div></div>
    <div class="stat-card"><div class="stat-icon green"><i class="fa fa-rocket"></i></div><div><div class="stat-val"><?= (int)$stats['ventures'] ?></div><div class="stat-label">Ventures posting</div></div></div>
    <div class="stat-card"><div class="stat-icon orange"><i class="fa fa-calendar-week"></i></div><div><div class="stat-val"><?= (int)$stats['week'] ?></div><div class="stat-label">New this week</div></div></div>
</div>

<div class="page-header">
    <div>
        <h1 class="page-title">Community</h1>
        <p class="page-subtitle">Moderate the venture discussion board and post announcements.</p>
    </div>
    <button type="button" class="btn btn-primary" onclick="document.getElementById('cmModal').classList.add('open')"><i class="fa fa-bullhorn"></i> New announcement</button>
</div>

<div class="card"><div class="table-wrap">
<table>
    <thead><tr><th>Discussion</th><th>Author</th><th>Topic</th><th>Replies</th><th>Last activity</th><th>Status</th><th>Actions</th></tr></thead>
    <tbody>
    <?php if (!$posts): ?><tr><td colspan="7"><div class="empty-state"><i class="fa fa-comments"></i><h3>No discussions yet</h3></div></td></tr><?php endif; ?>
    <?php foreach ($posts as $p): ?>
        <tr>
            <td><a href="?post=<?= (int)$p['id'] ?>"><strong><?= h($p['title']) ?></strong></a><?php if ((int)$p['is_pinned'] === 1): ?> <i class="fa fa-thumbtack" title="Pinned"></i><?php endif; ?><div class="cm-muted"><?= h(eco_excerpt($p['body'], 90)) ?></div></td>
            <td><?= h($p['author_name']) ?><?= $p['admin_id'] ? ' <span class="cm-muted">(staff)</span>' : '' ?></td>
            <td><?= h($p['topic']) ?></td>
            <td><?= (int)$p['reply_count'] ?><?= (int)$p['hidden_replies'] > 0 ? ' <span class="cm-muted">(' . (int)$p['hidden_replies'] . ' hidden)</span>' : '' ?></td>
            <td><?= h(date('j M Y', strtotime($p['last_activity_at']))) ?></td>
            <td><span class="badge <?= $p['status'] === 'visible' ? 'badge-success' : 'badge-gray' ?>"><?= h(ucfirst($p['status'])) ?></span></td>
            <td>
                <div class="cm-actions">
                    <form method="POST" action="includes/process-community.php"><input type="hidden" name="action" value="toggle_pin"><input type="hidden" name="post_id" value="<?= (int)$p['id'] ?>"><button class="btn btn-secondary btn-sm" type="submit" title="<?= (int)$p['is_pinned'] === 1 ? 'Unpin' : 'Pin' ?>"><i class="fa fa-thumbtack"></i></button></form>
                    <form method="POST" action="includes/process-community.php"><input type="hidden" name="action" value="toggle_visibility"><input type="hidden" name="post_id" value="<?= (int)$p['id'] ?>"><button class="btn btn-secondary btn-sm" type="submit" title="<?= $p['status'] === 'visible' ? 'Hide' : 'Unhide' ?>"><i class="fa <?= $p['status'] === 'visible' ? 'fa-eye-slash' : 'fa-eye' ?>"></i></button></form>
                    <form method="POST" action="includes/process-community.php" onsubmit="return confirm('Delete this discussion and all replies?')"><input type="hidden" name="action" value="delete_post"><input type="hidden" name="post_id" value="<?= (int)$p['id'] ?>"><button class="btn btn-danger btn-sm" type="submit" title="Delete"><i class="fa fa-trash"></i></button></form>
                </div>
            </td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
</div></div>

<div class="modal-overlay" id="cmModal">
<div class="modal">
    <div class="modal-header"><h2 class="modal-title">New announcement</h2><button type="button" class="modal-close" onclick="document.getElementById('cmModal').classList.remove('open')">×</button></div>
    <form method="POST" action="includes/process-community.php">
        <input type="hidden" name="action" value="staff_post">
        <div class="modal-body"><div class="form-grid">
            <div class="form-group"><label>Topic</label><select name="topic" class="form-control"><?php foreach (ECO_COMMUNITY_TOPICS as $t): ?><option value="<?= h($t) ?>"><?= h($t) ?></option><?php endforeach; ?></select></div>
            <div class="form-group"><label>Title <span class="req">*</span></label><input placeholder="e.g. How do you price for schools?" type="text" name="title" class="form-control" maxlength="200" required></div>
            <div class="form-group"><label>Details <span class="req">*</span></label><textarea placeholder="Give enough detail for others to reply" name="body" class="form-control" rows="6" required></textarea></div>
            <div class="form-group"><label><input type="checkbox" name="is_pinned" value="1" checked> Pin to the top</label></div>
        </div></div>
        <div class="modal-footer"><button type="button" class="btn btn-secondary" onclick="document.getElementById('cmModal').classList.remove('open')">Cancel</button><button type="submit" class="btn btn-primary"><i class="fa fa-paper-plane"></i> Post</button></div>
    </form>
</div>
</div>

<?php endif; ?>
</div>
</div>

<script>
document.getElementById('sidebarToggle')?.addEventListener('click', () => {
    document.getElementById('adminSidebar')?.classList.toggle('collapsed');
    document.getElementById('adminMain')?.classList.toggle('collapsed');
});
</script>
</body>
</html>
