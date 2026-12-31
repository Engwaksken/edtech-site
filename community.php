<?php
require_once 'includes/config.php';
require_once 'includes/ecosystem.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
if (empty($_SESSION['venture_id'])) {
    header('Location: login');
    exit;
}

$conn->set_charset('utf8mb4');
eco_ensure_schema($conn);

$page_title  = 'Community';
$current_nav = 'community';
$venture_id  = (int)$_SESSION['venture_id'];

$cssVer = @filemtime(__DIR__ . '/assets/css/ecosystem.css') ?: 1;
$portal_extra_head = '<link rel="stylesheet" href="' . eco_h((defined('SITE_URL') ? rtrim(SITE_URL, '/') : '') . '/assets/css/ecosystem.css?v=' . $cssVer) . '">';

$post_id = (int)($_GET['post'] ?? 0);
$topic   = in_array($_GET['topic'] ?? '', ECO_COMMUNITY_TOPICS, true) ? (string)$_GET['topic'] : '';
$q       = trim((string)($_GET['q'] ?? ''));
$page    = max(1, (int)($_GET['page'] ?? 1));
$per     = 20;

function eco_letter(string $name): string
{
    return strtoupper(mb_substr(trim($name) ?: '?', 0, 1));
}

$post = null;
$replies = [];
if ($post_id > 0) {
    $stmt = $conn->prepare("SELECT * FROM eco_community_posts WHERE id = ? AND status = 'visible' LIMIT 1");
    $stmt->bind_param('i', $post_id);
    $stmt->execute();
    $post = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if ($post) {
        $stmt = $conn->prepare("SELECT * FROM eco_community_replies WHERE post_id = ? AND status = 'visible' ORDER BY created_at ASC, id ASC");
        $stmt->bind_param('i', $post_id);
        $stmt->execute();
        $replies = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
    }
}

$posts = [];
$total = 0;
if (!$post) {
    $where = "p.status = 'visible'";
    $types = '';
    $params = [];
    if ($topic !== '') {
        $where .= ' AND p.topic = ?';
        $types .= 's';
        $params[] = $topic;
    }
    if ($q !== '') {
        $where .= ' AND (p.title LIKE ? OR p.body LIKE ? OR p.author_name LIKE ?)';
        $like = '%' . $q . '%';
        $types .= 'sss';
        array_push($params, $like, $like, $like);
    }

    $stmt = $conn->prepare("SELECT COUNT(*) FROM eco_community_posts p WHERE $where");
    if ($types !== '') {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    $total = (int)$stmt->get_result()->fetch_row()[0];
    $stmt->close();

    $offset = ($page - 1) * $per;
    $stmt = $conn->prepare("
        SELECT p.*,
               (SELECT COUNT(*) FROM eco_community_replies r WHERE r.post_id = p.id AND r.status = 'visible') AS reply_count
        FROM eco_community_posts p
        WHERE $where
        ORDER BY p.is_pinned DESC, p.last_activity_at DESC
        LIMIT $per OFFSET $offset
    ");
    if ($types !== '') {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    $posts = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
}
$pages = max(1, (int)ceil($total / $per));

include 'layout.php';
?>

<?php if ($post): ?>

<p><a href="community" class="btn btn-outline btn-sm"><i class="fa fa-arrow-left"></i> All discussions</a></p>

<div class="card">
    <div class="eco-post">
        <div class="eco-byline">
            <span class="eco-avatar <?= $post['admin_id'] ? 'staff' : '' ?>" aria-hidden="true"><?= eco_h(eco_letter($post['author_name'])) ?></span>
            <strong><?= eco_h($post['author_name']) ?></strong>
            <?php if ($post['admin_id']): ?><span class="eco-tag">Programme team</span><?php endif; ?>
            <span>· <?= eco_h(eco_time_ago($post['created_at'])) ?></span>
            <span class="eco-tag"><?= eco_h($post['topic']) ?></span>
            <?php if ((int)$post['is_pinned'] === 1): ?><span class="eco-pin"><i class="fa fa-thumbtack"></i> Pinned</span><?php endif; ?>
        </div>
        <h2><?= eco_h($post['title']) ?></h2>
        <div class="eco-post-body"><?= eco_h($post['body']) ?></div>
        <?php if ((int)$post['venture_id'] === $venture_id): ?>
            <form class="eco-inline-form" method="POST" action="includes/process-ecosystem.php" onsubmit="return confirm('Delete this discussion and all replies?')">
                <input type="hidden" name="action" value="community_delete_post">
                <input type="hidden" name="post_id" value="<?= (int)$post['id'] ?>">
                <button type="submit" class="eco-link-btn"><i class="fa fa-trash"></i> Delete post</button>
            </form>
        <?php endif; ?>
    </div>

    <div id="replies">
        <?php foreach ($replies as $r): ?>
            <div class="eco-reply">
                <span class="eco-avatar <?= $r['admin_id'] ? 'staff' : '' ?>" aria-hidden="true"><?= eco_h(eco_letter($r['author_name'])) ?></span>
                <div class="eco-reply-body">
                    <div class="eco-byline">
                        <strong><?= eco_h($r['author_name']) ?></strong>
                        <?php if ($r['admin_id']): ?><span class="eco-tag">Programme team</span><?php endif; ?>
                        <span>· <?= eco_h(eco_time_ago($r['created_at'])) ?></span>
                        <?php if ((int)$r['venture_id'] === $venture_id): ?>
                            <form class="eco-inline-form" method="POST" action="includes/process-ecosystem.php" onsubmit="return confirm('Delete this reply?')">
                                <input type="hidden" name="action" value="community_delete_reply">
                                <input type="hidden" name="reply_id" value="<?= (int)$r['id'] ?>">
                                <input type="hidden" name="post_id" value="<?= (int)$post['id'] ?>">
                                <button type="submit" class="eco-link-btn">Delete</button>
                            </form>
                        <?php endif; ?>
                    </div>
                    <p><?= eco_h($r['body']) ?></p>
                </div>
            </div>
        <?php endforeach; ?>

        <div class="eco-reply">
            <form method="POST" action="includes/process-ecosystem.php" class="eco-reply-body">
                <input type="hidden" name="action" value="community_reply">
                <input type="hidden" name="post_id" value="<?= (int)$post['id'] ?>">
                <div class="form-group">
                    <label class="form-label" for="ecoReply">Your reply</label>
                    <textarea id="ecoReply" name="body" class="form-control" rows="4" maxlength="3000" required placeholder="Share what worked for you, a contact, or a resource…"></textarea>
                </div>
                <button type="submit" class="btn btn-primary"><i class="fa fa-reply"></i> Post reply</button>
            </form>
        </div>
    </div>
</div>

<?php else: ?>

<div class="eco-head">
    <div>
        <h2>Community</h2>
        <p>Ask questions, share what is working and find partners across fellowship ventures. Posts are visible to all fellowship ventures and the programme team.</p>
    </div>
    <button type="button" class="btn btn-primary" id="ecoNewPostBtn"><i class="fa fa-plus"></i> Start a discussion</button>
</div>

<form class="eco-toolbar" method="GET" action="community" role="search">
    <div class="form-group grow">
        <label class="form-label" for="ecoCq">Search discussions</label>
        <input placeholder="Search by title or keyword" id="ecoCq" type="search" name="q" class="form-control" value="<?= eco_h($q) ?>">
    </div>
    <div class="form-group">
        <label class="form-label" for="ecoCt">Topic</label>
        <select id="ecoCt" name="topic" class="form-control">
            <option value="">All topics</option>
            <?php foreach (ECO_COMMUNITY_TOPICS as $t): ?><option value="<?= eco_h($t) ?>" <?= $topic === $t ? 'selected' : '' ?>><?= eco_h($t) ?></option><?php endforeach; ?>
        </select>
    </div>
    <div class="eco-toolbar-actions">
        <button type="submit" class="btn btn-primary"><i class="fa fa-filter"></i> Filter</button>
        <?php if ($q !== '' || $topic !== ''): ?><a href="community" class="btn btn-outline">Clear</a><?php endif; ?>
    </div>
</form>

<div class="card">
    <?php if (!$posts): ?>
        <div class="empty-state"><i class="fa fa-comments"></i><p><?= $q !== '' || $topic !== '' ? 'No discussions match.' : 'No discussions yet. Start the first one.' ?></p></div>
    <?php endif; ?>
    <?php foreach ($posts as $p): ?>
        <a class="eco-thread" href="community?post=<?= (int)$p['id'] ?>">
            <span class="eco-avatar <?= $p['admin_id'] ? 'staff' : '' ?>" aria-hidden="true"><?= eco_h(eco_letter($p['author_name'])) ?></span>
            <div class="eco-thread-main">
                <h4><?php if ((int)$p['is_pinned'] === 1): ?><span class="eco-pin"><i class="fa fa-thumbtack"></i></span> <?php endif; ?><?= eco_h($p['title']) ?></h4>
                <p><?= eco_h(eco_excerpt($p['body'], 140)) ?></p>
                <div class="eco-byline"><span><?= eco_h($p['author_name']) ?></span><span>· <?= eco_h($p['topic']) ?></span><span>· active <?= eco_h(eco_time_ago($p['last_activity_at'])) ?></span></div>
            </div>
            <div class="eco-replies"><b><?= (int)$p['reply_count'] ?></b><span>repl<?= (int)$p['reply_count'] === 1 ? 'y' : 'ies' ?></span></div>
        </a>
    <?php endforeach; ?>
</div>

<?php if ($pages > 1): ?>
    <div class="filter-chips eco-gap-top">
        <?php for ($i = 1; $i <= $pages; $i++): ?>
            <a class="filter-chip <?= $i === $page ? 'active' : '' ?>" href="community?<?= eco_h(http_build_query(array_filter(['topic' => $topic, 'q' => $q, 'page' => $i]))) ?>"><?= $i ?></a>
        <?php endfor; ?>
    </div>
<?php endif; ?>

<div class="vp-modal-overlay" id="ecoPostModal">
    <div class="vp-modal" role="dialog" aria-modal="true" aria-labelledby="ecoPostTitle">
        <div class="vp-modal-header">
            <div class="vp-modal-title" id="ecoPostTitle">Start a discussion</div>
            <button type="button" class="vp-modal-close" data-close aria-label="Close">&times;</button>
        </div>
        <form method="POST" action="includes/process-ecosystem.php">
            <input type="hidden" name="action" value="community_post">
            <div class="vp-modal-body">
                <div class="form-group">
                    <label class="form-label" for="ecoPT">Topic</label>
                    <select id="ecoPT" name="topic" class="form-control">
                        <?php foreach (ECO_COMMUNITY_TOPICS as $t): ?><option value="<?= eco_h($t) ?>" <?= $topic === $t ? 'selected' : '' ?>><?= eco_h($t) ?></option><?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label class="form-label" for="ecoPTitle">Title <span class="req">*</span></label>
                    <input placeholder="e.g. How do you price for schools?" id="ecoPTitle" type="text" name="title" class="form-control" maxlength="200" required>
                </div>
                <div class="form-group">
                    <label class="form-label" for="ecoPBody">Details <span class="req">*</span></label>
                    <textarea placeholder="Give enough detail for others to reply" id="ecoPBody" name="body" class="form-control" rows="6" maxlength="5000" required></textarea>
                    <span class="form-hint">Do not share learner personal data or confidential financials.</span>
                </div>
            </div>
            <div class="vp-modal-footer">
                <button type="button" class="btn btn-outline" data-close>Cancel</button>
                <button type="submit" class="btn btn-primary"><i class="fa fa-paper-plane"></i> Post</button>
            </div>
        </form>
    </div>
</div>

<script>
(function () {
    const modal = document.getElementById('ecoPostModal');
    const close = () => modal.classList.remove('open');
    document.getElementById('ecoNewPostBtn').addEventListener('click', () => {
        modal.classList.add('open');
        document.getElementById('ecoPTitle').focus();
    });
    modal.querySelectorAll('[data-close]').forEach(b => b.addEventListener('click', close));
    modal.addEventListener('click', e => { if (e.target === modal) close(); });
    document.addEventListener('keydown', e => { if (e.key === 'Escape') close(); });
})();
</script>

<?php endif; ?>

<?php if ($post_id > 0 && !$post): ?>
    <div class="card"><div class="empty-state"><p>That discussion is no longer available. <a href="community">Back to Community</a>.</p></div></div>
<?php endif; ?>
