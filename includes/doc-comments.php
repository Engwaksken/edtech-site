<?php
declare(strict_types=1);

/*
 * Venture document comments.
 *
 * One shared thread per document. Comments are keyed by the document's
 * doc_group so a thread carries over when the venture uploads a new
 * version; each comment also records which version it was written on.
 *
 * Mentors and staff comment from admin/ventures-documents.php, ventures
 * read and reply from documents.php. Everyone with access to a venture's
 * files sees the same thread.
 */

const DC_MAX_LENGTH = 5000;

if (!function_exists('dc_h')) {
    function dc_h($v): string
    {
        return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
    }
}

function dc_ensure_schema(mysqli $conn): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    $conn->query("
        CREATE TABLE IF NOT EXISTS venture_document_comments (
            id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            venture_id      INT UNSIGNED NOT NULL,
            doc_key         VARCHAR(191) NOT NULL,
            document_id     INT UNSIGNED NOT NULL,
            version_number  INT UNSIGNED NULL,
            parent_id       INT UNSIGNED NULL,
            author_type     ENUM('mentor','staff','venture') NOT NULL,
            author_id       INT UNSIGNED NOT NULL DEFAULT 0,
            author_name     VARCHAR(190) NOT NULL DEFAULT '',
            body            TEXT NOT NULL,
            created_at      TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            KEY idx_doc (venture_id, doc_key),
            KEY idx_parent (parent_id),
            KEY idx_created (created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    // When each reader last looked at a venture's comments (drives "new" badges).
    $conn->query("
        CREATE TABLE IF NOT EXISTS venture_document_comment_seen (
            viewer_type  ENUM('admin','venture') NOT NULL,
            viewer_id    INT UNSIGNED NOT NULL,
            venture_id   INT UNSIGNED NOT NULL,
            seen_at      DATETIME NOT NULL,
            PRIMARY KEY (viewer_type, viewer_id, venture_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
}

/* ------------------------------------------------------------
   "NEW COMMENT" TRACKING
   Viewer = ('admin', admin_users.id) for mentors/staff,
            ('venture', ventures.id) for the venture team.
   A viewer's own comments never count as new.
------------------------------------------------------------ */

/** SQL condition (on alias c) excluding the viewer's own comments. */
function dc_not_own_sql(string $viewer_type): string
{
    return $viewer_type === 'venture'
        ? "c.author_type <> 'venture'"
        : "NOT (c.author_type IN ('mentor','staff') AND c.author_id = ?)";
}

/** New comment counts per venture for an admin viewer: [venture_id => n]. */
function dc_unseen_by_venture(mysqli $conn, int $admin_id): array
{
    $stmt = $conn->prepare("
        SELECT c.venture_id, COUNT(*) AS n
        FROM venture_document_comments c
        LEFT JOIN venture_document_comment_seen s
               ON s.viewer_type = 'admin' AND s.viewer_id = ? AND s.venture_id = c.venture_id
        WHERE (s.seen_at IS NULL OR c.created_at > s.seen_at)
          AND " . dc_not_own_sql('admin') . "
        GROUP BY c.venture_id
    ");
    $stmt->bind_param('ii', $admin_id, $admin_id);
    $stmt->execute();
    $out = [];
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
        $out[(int)$r['venture_id']] = (int)$r['n'];
    }
    $stmt->close();
    return $out;
}

/** New comment counts per doc_key within one venture for a viewer: [doc_key => n]. */
function dc_unseen_by_doc(mysqli $conn, string $viewer_type, int $viewer_id, int $venture_id): array
{
    $sql = "
        SELECT c.doc_key, COUNT(*) AS n
        FROM venture_document_comments c
        LEFT JOIN venture_document_comment_seen s
               ON s.viewer_type = ? AND s.viewer_id = ? AND s.venture_id = c.venture_id
        WHERE c.venture_id = ?
          AND (s.seen_at IS NULL OR c.created_at > s.seen_at)
          AND " . dc_not_own_sql($viewer_type) . "
        GROUP BY c.doc_key
    ";
    $stmt = $conn->prepare($sql);
    if ($viewer_type === 'venture') {
        $stmt->bind_param('sii', $viewer_type, $viewer_id, $venture_id);
    } else {
        $stmt->bind_param('siii', $viewer_type, $viewer_id, $venture_id, $viewer_id);
    }
    $stmt->execute();
    $out = [];
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
        $out[(string)$r['doc_key']] = (int)$r['n'];
    }
    $stmt->close();
    return $out;
}

function dc_mark_seen(mysqli $conn, string $viewer_type, int $viewer_id, int $venture_id): void
{
    if ($viewer_id <= 0 || $venture_id <= 0) {
        return;
    }
    $stmt = $conn->prepare('
        INSERT INTO venture_document_comment_seen (viewer_type, viewer_id, venture_id, seen_at)
        VALUES (?, ?, ?, NOW())
        ON DUPLICATE KEY UPDATE seen_at = NOW()
    ');
    $stmt->bind_param('sii', $viewer_type, $viewer_id, $venture_id);
    $stmt->execute();
    $stmt->close();
}

/* ------------------------------------------------------------
   MENTOR ↔ VENTURE ASSIGNMENTS
   A mentor is assigned to a venture directly, or to the venture's
   whole cohort (mentor_assignments.venture_id IS NULL).
------------------------------------------------------------ */

/** Venture ids assigned to a mentor record. */
function dc_mentor_venture_ids(mysqli $conn, int $mentor_id): array
{
    if ($mentor_id <= 0) {
        return [];
    }
    $stmt = $conn->prepare('
        SELECT DISTINCT v.id
        FROM mentor_assignments ma
        JOIN ventures v ON (ma.venture_id IS NOT NULL AND v.id = ma.venture_id)
                        OR (ma.venture_id IS NULL AND v.cohort_id = ma.cohort_id)
        WHERE ma.mentor_id = ?
    ');
    if (!$stmt) {
        return [];
    }
    $stmt->bind_param('i', $mentor_id);
    $stmt->execute();
    $ids = array_map('intval', array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'id'));
    $stmt->close();
    return $ids;
}

/** Active mentors assigned to a venture: [['email' => ..., 'full_name' => ...], ...] */
function dc_venture_mentors(mysqli $conn, int $venture_id): array
{
    $stmt = $conn->prepare("
        SELECT DISTINCT m.email, m.full_name
        FROM mentor_assignments ma
        JOIN ventures v ON v.id = ?
        JOIN mentors m ON m.id = ma.mentor_id
        WHERE ((ma.venture_id IS NOT NULL AND ma.venture_id = v.id)
            OR (ma.venture_id IS NULL AND ma.cohort_id = v.cohort_id))
          AND m.status = 'active'
    ");
    if (!$stmt) {
        return [];
    }
    $stmt->bind_param('i', $venture_id);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

/* ------------------------------------------------------------
   EMAIL NOTIFICATIONS
------------------------------------------------------------ */

/**
 * Work out who to email about a new comment:
 *  - the venture (ventures.email), unless the venture wrote it;
 *  - every mentor assigned to the venture;
 *  - mentors / staff who already took part in this file's thread.
 * The author is never emailed about their own comment.
 * Returns [email => ['name' => ..., 'audience' => 'venture'|'reviewer']].
 */
function dc_notification_recipients(mysqli $conn, array $doc, array $author, string $author_email = ''): array
{
    $venture_id = (int)$doc['venture_id'];
    $out = [];
    $add = static function (string $email, string $name, string $audience) use (&$out): void {
        $email = strtolower(trim($email));
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) && !isset($out[$email])) {
            $out[$email] = ['name' => $name, 'audience' => $audience];
        }
    };

    $st = $conn->prepare('SELECT name, email FROM ventures WHERE id = ? LIMIT 1');
    $st->bind_param('i', $venture_id);
    $st->execute();
    $venture = $st->get_result()->fetch_assoc() ?: [];
    $st->close();

    if (($author['type'] ?? '') !== 'venture') {
        $add((string)($venture['email'] ?? ''), (string)($venture['name'] ?? ''), 'venture');
    }

    foreach (dc_venture_mentors($conn, $venture_id) as $m) {
        $add((string)$m['email'], (string)$m['full_name'], 'reviewer');
    }

    // Reviewers already in this file's thread.
    $key = dc_doc_key($doc);
    $st = $conn->prepare("
        SELECT DISTINCT u.email, u.full_name
        FROM venture_document_comments c
        JOIN admin_users u ON u.id = c.author_id
        WHERE c.venture_id = ? AND c.doc_key = ? AND c.author_type IN ('mentor','staff')
    ");
    if ($st) {
        $st->bind_param('is', $venture_id, $key);
        $st->execute();
        foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $u) {
            $add((string)$u['email'], (string)$u['full_name'], 'reviewer');
        }
        $st->close();
    }

    unset($out[strtolower(trim($author_email))]);
    if (($author['type'] ?? '') === 'venture') {
        unset($out[strtolower(trim((string)($venture['email'] ?? '')))]);
    }
    return $out;
}

/** Email everyone involved about a new comment. Failures are logged, never shown. */
function dc_notify(mysqli $conn, array $doc, array $author, string $body, bool $is_reply, string $author_email = ''): void
{
    try {
        $recipients = dc_notification_recipients($conn, $doc, $author, $author_email);
        if (!$recipients) {
            return;
        }
        if (!function_exists('sendEmail')) {
            require_once __DIR__ . '/mail-function.php';
        }
        if (!function_exists('sendEmail')) {
            return;
        }

        $st = $conn->prepare('SELECT name FROM ventures WHERE id = ? LIMIT 1');
        $vid = (int)$doc['venture_id'];
        $st->bind_param('i', $vid);
        $st->execute();
        $ventureName = (string)($st->get_result()->fetch_assoc()['name'] ?? 'the venture');
        $st->close();

        $site = defined('SITE_URL') ? rtrim((string)SITE_URL, '/') : '';
        $docName = (string)($doc['doc_name'] ?? 'a file');
        $who = (string)($author['name'] ?? 'Someone') . ' (' . dc_role_label((string)($author['type'] ?? '')) . ')';
        $verb = $is_reply ? 'replied to a comment on' : 'commented on';
        $excerpt = mb_strimwidth(trim($body), 0, 600, '…');

        $links = [
            'venture'  => $site . '/documents?tab=vault' . (!empty($doc['folder_id']) ? '&folder=' . (int)$doc['folder_id'] : '') . '&comments=' . (int)$doc['id'],
            'reviewer' => $site . '/admin/ventures-documents?venture=' . $vid . (!empty($doc['folder_id']) ? '&folder=' . (int)$doc['folder_id'] : '') . '&doc=' . (int)$doc['id'] . '#comments',
        ];

        $subject = 'New comment on ' . $docName . ' (' . $ventureName . ')';

        foreach ($recipients as $email => $info) {
            $link = $links[$info['audience']];
            $hello = $info['name'] !== '' ? $info['name'] : 'there';
            $content = '<h3>New comment on ' . dc_h($docName) . '</h3>'
                . '<p>Hello ' . dc_h($hello) . ',</p>'
                . '<p><strong>' . dc_h($who) . '</strong> ' . $verb . ' <strong>' . dc_h($docName) . '</strong>'
                . ($info['audience'] === 'reviewer' ? ' in ' . dc_h($ventureName) . '’s documents' : '') . ':</p>'
                . '<div class="info-box"><p>' . nl2br(dc_h($excerpt)) . '</p></div>'
                . '<p><a href="' . dc_h($link) . '">Open the file and reply</a></p>';
            $html = function_exists('email_wrapper') ? email_wrapper($content) : $content;
            $alt = "Hello {$hello},\n\n{$who} {$verb} \"{$docName}\" ({$ventureName}):\n\n{$excerpt}\n\nOpen the file and reply: {$link}\n";
            $result = sendEmail($email, $subject, $html, $alt);
            if ($result !== true) {
                error_log('Document comment email to ' . $email . ' failed: ' . (is_string($result) ? $result : 'unknown error'));
            }
        }
    } catch (Throwable $e) {
        error_log('Document comment notification failed: ' . $e->getMessage());
    }
}

/** Finish the HTTP response (redirect) first, so sending email never slows the user down. */
function dc_finish_response(): void
{
    // Release the session lock so the redirected page (and its flash message) loads immediately.
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
    } elseif (function_exists('litespeed_finish_request')) {
        litespeed_finish_request();
    }
}

/** Thread key for a document row: its version group, or its own id for legacy rows. */
function dc_doc_key(array $doc): string
{
    $group = trim((string)($doc['doc_group'] ?? ''));
    return $group !== '' ? mb_substr($group, 0, 191) : 'doc-' . (int)($doc['id'] ?? 0);
}

/** Load a document that belongs to the venture, or null. */
function dc_find_document(mysqli $conn, int $document_id, ?int $venture_id = null): ?array
{
    if ($document_id <= 0) {
        return null;
    }
    if ($venture_id !== null) {
        $stmt = $conn->prepare('SELECT * FROM venture_documents WHERE id = ? AND venture_id = ? LIMIT 1');
        $stmt->bind_param('ii', $document_id, $venture_id);
    } else {
        $stmt = $conn->prepare('SELECT * FROM venture_documents WHERE id = ? LIMIT 1');
        $stmt->bind_param('i', $document_id);
    }
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

/** Comment counts per doc_key for one venture. */
function dc_counts(mysqli $conn, int $venture_id): array
{
    $stmt = $conn->prepare('SELECT doc_key, COUNT(*) AS c FROM venture_document_comments WHERE venture_id = ? GROUP BY doc_key');
    $stmt->bind_param('i', $venture_id);
    $stmt->execute();
    $out = [];
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
        $out[(string)$r['doc_key']] = (int)$r['c'];
    }
    $stmt->close();
    return $out;
}

/** Comments for one document, oldest first, replies nested under their parent. */
function dc_thread(mysqli $conn, int $venture_id, string $doc_key): array
{
    $stmt = $conn->prepare('
        SELECT * FROM venture_document_comments
        WHERE venture_id = ? AND doc_key = ?
        ORDER BY created_at ASC, id ASC
    ');
    $stmt->bind_param('is', $venture_id, $doc_key);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    $top = [];
    $replies = [];
    foreach ($rows as $r) {
        $r['replies'] = [];
        if (!empty($r['parent_id'])) {
            $replies[(int)$r['parent_id']][] = $r;
        } else {
            $top[(int)$r['id']] = $r;
        }
    }
    foreach ($replies as $parentId => $list) {
        if (isset($top[$parentId])) {
            $top[$parentId]['replies'] = $list;
        } else {
            // Parent was deleted: keep the replies visible as top-level comments.
            foreach ($list as $orphan) {
                $top[(int)$orphan['id']] = $orphan;
            }
        }
    }
    uasort($top, static fn($a, $b) => [$a['created_at'], (int)$a['id']] <=> [$b['created_at'], (int)$b['id']]);
    return array_values($top);
}

/**
 * Add a comment. Returns '' on success or an error message.
 * $author = ['type' => mentor|staff|venture, 'id' => int, 'name' => string]
 */
function dc_add(mysqli $conn, array $doc, int $parent_id, array $author, string $body): string
{
    $body = trim(str_replace("\r\n", "\n", $body));
    if ($body === '') {
        return 'Please write a comment before posting.';
    }
    if (mb_strlen($body) > DC_MAX_LENGTH) {
        return 'Comments can be at most ' . DC_MAX_LENGTH . ' characters.';
    }
    if (!in_array($author['type'] ?? '', ['mentor', 'staff', 'venture'], true)) {
        return 'You cannot comment on this file.';
    }

    $venture_id = (int)$doc['venture_id'];
    $doc_key = dc_doc_key($doc);

    if ($parent_id > 0) {
        // Replies attach to a top-level comment on the same document.
        $chk = $conn->prepare('SELECT id, parent_id FROM venture_document_comments WHERE id = ? AND venture_id = ? AND doc_key = ? LIMIT 1');
        $chk->bind_param('iis', $parent_id, $venture_id, $doc_key);
        $chk->execute();
        $parent = $chk->get_result()->fetch_assoc();
        $chk->close();
        if (!$parent) {
            return 'The comment you replied to no longer exists.';
        }
        if (!empty($parent['parent_id'])) {
            $parent_id = (int)$parent['parent_id'];
        }
    }

    $document_id = (int)$doc['id'];
    $version = isset($doc['version_number']) ? (int)$doc['version_number'] : null;
    $parent = $parent_id > 0 ? $parent_id : null;
    $type = (string)$author['type'];
    $authorId = (int)($author['id'] ?? 0);
    $name = mb_substr(trim((string)($author['name'] ?? '')), 0, 190);
    if ($name === '') {
        $name = $type === 'venture' ? 'Venture team' : ($type === 'mentor' ? 'Mentor' : 'Programme team');
    }

    $stmt = $conn->prepare('
        INSERT INTO venture_document_comments
            (venture_id, doc_key, document_id, version_number, parent_id, author_type, author_id, author_name, body)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
    ');
    $stmt->bind_param('isiiisiss', $venture_id, $doc_key, $document_id, $version, $parent, $type, $authorId, $name, $body);
    $ok = $stmt->execute();
    $stmt->close();

    return $ok ? '' : 'The comment could not be saved. Please try again.';
}

/** Can this author delete the comment? Authors delete their own; moderators delete any. */
function dc_can_delete(array $comment, array $author, bool $can_moderate): bool
{
    if ($can_moderate) {
        return true;
    }
    return (string)$comment['author_type'] === (string)($author['type'] ?? '')
        && (int)$comment['author_id'] === (int)($author['id'] ?? -1)
        && (int)$comment['author_id'] > 0;
}

/** Delete a comment (and its replies). Returns '' on success or an error message. */
function dc_delete(mysqli $conn, int $comment_id, int $venture_id, array $author, bool $can_moderate): string
{
    $stmt = $conn->prepare('SELECT * FROM venture_document_comments WHERE id = ? AND venture_id = ? LIMIT 1');
    $stmt->bind_param('ii', $comment_id, $venture_id);
    $stmt->execute();
    $comment = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$comment) {
        return 'That comment no longer exists.';
    }
    if (!dc_can_delete($comment, $author, $can_moderate)) {
        return 'You can only delete your own comments.';
    }

    $del = $conn->prepare('DELETE FROM venture_document_comments WHERE venture_id = ? AND (id = ? OR parent_id = ?)');
    $del->bind_param('iii', $venture_id, $comment_id, $comment_id);
    $ok = $del->execute();
    $del->close();

    return $ok ? '' : 'The comment could not be deleted.';
}

/** Recent comments across ventures (optionally limited to $venture_ids) for the library home page. */
function dc_recent(mysqli $conn, int $limit = 8, ?array $venture_ids = null): array
{
    $limit = max(1, min(50, $limit));
    if ($venture_ids !== null && !$venture_ids) {
        return [];
    }
    $where = $venture_ids !== null
        ? 'WHERE c.venture_id IN (' . implode(',', array_map('intval', $venture_ids)) . ')'
        : '';
    $res = $conn->query("
        SELECT c.*, v.name AS venture_name, d.doc_name, d.folder_id
        FROM venture_document_comments c
        JOIN ventures v ON v.id = c.venture_id
        LEFT JOIN venture_documents d ON d.id = c.document_id
        {$where}
        ORDER BY c.created_at DESC, c.id DESC
        LIMIT {$limit}
    ");
    return $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
}

function dc_role_label(string $type): string
{
    return match ($type) {
        'mentor'  => 'Mentor',
        'staff'   => 'Programme team',
        'venture' => 'Venture',
        default   => '',
    };
}

function dc_initials(string $name): string
{
    $parts = preg_split('/\s+/', trim($name)) ?: [];
    $out = '';
    foreach (array_slice($parts, 0, 2) as $p) {
        $out .= mb_strtoupper(mb_substr($p, 0, 1));
    }
    return $out !== '' ? $out : '?';
}

function dc_time(string $ts): string
{
    $t = strtotime($ts);
    if (!$t) {
        return '';
    }
    $diff = time() - $t;
    if ($diff < 60) {
        return 'just now';
    }
    if ($diff < 3600) {
        $m = intdiv($diff, 60);
        return $m . ' min ago';
    }
    if ($diff < 86400) {
        $hr = intdiv($diff, 3600);
        return $hr . ' hr' . ($hr === 1 ? '' : 's') . ' ago';
    }
    return date('j M Y, H:i', $t);
}

/**
 * Render a document's comment thread with reply and delete forms.
 *
 * $opts:
 *   action        form action URL
 *   hidden        extra hidden fields [name => value] posted with every form
 *   author        current author ['type','id','name']
 *   can_moderate  bool
 *   doc_id        the document id being commented on
 *   current_version int|null  latest version number of the document
 */
function dc_render_thread(array $thread, array $opts): void
{
    $action = (string)$opts['action'];
    $hidden = (array)($opts['hidden'] ?? []);
    $author = (array)$opts['author'];
    $canModerate = !empty($opts['can_moderate']);
    $docId = (int)$opts['doc_id'];
    $currentVersion = isset($opts['current_version']) ? (int)$opts['current_version'] : null;
    $uid = 'dc' . $docId;

    $hiddenHtml = '<input type="hidden" name="document_id" value="' . $docId . '">';
    foreach ($hidden as $k => $v) {
        $hiddenHtml .= '<input type="hidden" name="' . dc_h($k) . '" value="' . dc_h($v) . '">';
    }

    $total = 0;
    foreach ($thread as $c) {
        $total += 1 + count($c['replies']);
    }

    echo '<section class="dc-thread" aria-labelledby="' . $uid . '-title">';
    echo '<h3 class="dc-title" id="' . $uid . '-title"><i class="fa fa-comments" aria-hidden="true"></i> Comments <span class="dc-count">' . $total . '</span></h3>';

    // New comment form first, so it is reachable without scrolling a long thread.
    echo '<form method="POST" action="' . dc_h($action) . '" class="dc-form">';
    echo '<input type="hidden" name="action" value="add_doc_comment">' . $hiddenHtml;
    echo '<label for="' . $uid . '-new" class="dc-label">Add a comment as <strong>' . dc_h($author['name'] ?? '') . '</strong></label>';
    echo '<textarea id="' . $uid . '-new" name="body" rows="3" maxlength="' . DC_MAX_LENGTH . '" required placeholder="Share feedback on this file…"></textarea>';
    echo '<div class="dc-form-actions"><button type="submit" class="btn btn-primary btn-sm"><i class="fa fa-paper-plane" aria-hidden="true"></i> Post comment</button></div>';
    echo '</form>';

    if (!$thread) {
        echo '<p class="dc-empty">No comments yet. Be the first to give feedback on this file.</p>';
        echo '</section>';
        return;
    }

    echo '<ol class="dc-list">';
    foreach ($thread as $c) {
        echo '<li class="dc-item">';
        dc_render_comment($c, $action, $hiddenHtml, $author, $canModerate, $currentVersion);

        if ($c['replies']) {
            echo '<ol class="dc-replies">';
            foreach ($c['replies'] as $r) {
                echo '<li class="dc-item">';
                dc_render_comment($r, $action, $hiddenHtml, $author, $canModerate, $currentVersion);
                echo '</li>';
            }
            echo '</ol>';
        }

        $rid = $uid . '-r' . (int)$c['id'];
        echo '<details class="dc-reply"><summary><i class="fa fa-reply" aria-hidden="true"></i> Reply</summary>';
        echo '<form method="POST" action="' . dc_h($action) . '" class="dc-form">';
        echo '<input type="hidden" name="action" value="add_doc_comment">' . $hiddenHtml;
        echo '<input type="hidden" name="parent_id" value="' . (int)$c['id'] . '">';
        echo '<label for="' . $rid . '" class="dc-label">Reply to ' . dc_h($c['author_name']) . '</label>';
        echo '<textarea placeholder="Write your reply" id="' . $rid . '" name="body" rows="2" maxlength="' . DC_MAX_LENGTH . '" required></textarea>';
        echo '<div class="dc-form-actions"><button type="submit" class="btn btn-primary btn-sm">Post reply</button></div>';
        echo '</form></details>';

        echo '</li>';
    }
    echo '</ol></section>';
}

function dc_render_comment(array $c, string $action, string $hiddenHtml, array $author, bool $canModerate, ?int $currentVersion): void
{
    $type = (string)$c['author_type'];
    echo '<article class="dc-comment">';
    echo '<div class="dc-avatar dc-avatar-' . dc_h($type) . '" aria-hidden="true">' . dc_h(dc_initials((string)$c['author_name'])) . '</div>';
    echo '<div class="dc-main"><div class="dc-head">';
    echo '<strong class="dc-author">' . dc_h($c['author_name']) . '</strong>';
    echo '<span class="dc-role dc-role-' . dc_h($type) . '">' . dc_h(dc_role_label($type)) . '</span>';
    echo '<time class="dc-time" datetime="' . dc_h(date('c', strtotime((string)$c['created_at']) ?: time())) . '">' . dc_h(dc_time((string)$c['created_at'])) . '</time>';
    if (!empty($c['version_number']) && $currentVersion !== null && (int)$c['version_number'] !== $currentVersion) {
        echo '<span class="dc-version" title="Written on an earlier version of this file">on v' . (int)$c['version_number'] . '</span>';
    }
    echo '</div>';
    echo '<div class="dc-body">' . nl2br(dc_h($c['body'])) . '</div>';

    if (dc_can_delete($c, $author, $canModerate)) {
        echo '<form method="POST" action="' . dc_h($action) . '" class="dc-delete" onsubmit="return confirm(\'Delete this comment' . (empty($c['parent_id']) ? ' and its replies' : '') . '?\')">';
        echo '<input type="hidden" name="action" value="delete_doc_comment">' . $hiddenHtml;
        echo '<input type="hidden" name="comment_id" value="' . (int)$c['id'] . '">';
        echo '<button type="submit" class="dc-link-btn"><i class="fa fa-trash" aria-hidden="true"></i> Delete</button></form>';
    }
    echo '</div></article>';
}

/** Styles shared by the admin library and the venture portal. */
function dc_styles(): void
{
    ?>
<style>
.dc-thread{display:flex;flex-direction:column;gap:14px}
.dc-title{display:flex;align-items:center;gap:8px;font-size:15px;font-weight:700;margin:0}
.dc-count{display:inline-grid;place-items:center;min-width:22px;height:22px;padding:0 6px;border-radius:11px;background:#eef2f7;color:#334155;font-size:12px}
.dc-form{display:flex;flex-direction:column;gap:6px;margin:0}
.dc-label{font-size:12.5px;color:#475569}
.dc-form textarea{width:100%;box-sizing:border-box;padding:10px 12px;border:1px solid #cbd5e1;border-radius:8px;font:inherit;font-size:14px;line-height:1.5;resize:vertical;background:#fff;color:#0f172a}
.dc-form textarea:focus{outline:2px solid #2563eb;outline-offset:1px;border-color:#2563eb}
.dc-form-actions{display:flex;justify-content:flex-end}
.dc-empty{margin:0;padding:14px;border:1px dashed #cbd5e1;border-radius:8px;color:#64748b;font-size:13.5px;text-align:center}
.dc-list,.dc-replies{list-style:none;margin:0;padding:0;display:flex;flex-direction:column;gap:12px}
.dc-replies{margin:10px 0 0 22px;padding-left:14px;border-left:2px solid #e2e8f0}
.dc-item{margin:0}
.dc-comment{display:flex;gap:10px;align-items:flex-start}
.dc-avatar{flex:0 0 34px;width:34px;height:34px;border-radius:50%;display:grid;place-items:center;font-size:12px;font-weight:700;color:#fff;background:#475569}
.dc-avatar-mentor{background:#2F7B6B}
.dc-avatar-staff{background:#1d4ed8}
.dc-avatar-venture{background:#c2410c}
.dc-main{flex:1;min-width:0;background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:10px 12px}
.dc-head{display:flex;flex-wrap:wrap;align-items:center;gap:6px 8px;font-size:12.5px}
.dc-author{font-size:13.5px;color:#0f172a}
.dc-role{padding:1px 8px;border-radius:999px;font-size:11px;font-weight:600;background:#e2e8f0;color:#334155}
.dc-role-mentor{background:#e8f5f2;color:#1f5a4e}
.dc-role-staff{background:#dbeafe;color:#1e3a8a}
.dc-role-venture{background:#ffedd5;color:#9a3412}
.dc-time{color:#64748b}
.dc-version{color:#92400e;background:#fef3c7;border-radius:999px;padding:1px 8px;font-size:11px}
.dc-body{margin-top:6px;font-size:14px;line-height:1.6;color:#1e293b;overflow-wrap:anywhere}
.dc-delete{margin:6px 0 0}
.dc-link-btn{background:none;border:0;padding:0;color:#b91c1c;font-size:12px;cursor:pointer}
.dc-link-btn:hover,.dc-link-btn:focus-visible{text-decoration:underline}
.dc-reply{margin:8px 0 0 44px}
.dc-reply summary{cursor:pointer;font-size:12.5px;font-weight:600;color:#1d4ed8;width:max-content;list-style:none}
.dc-reply summary::-webkit-details-marker{display:none}
.dc-reply summary:focus-visible{outline:2px solid #2563eb;outline-offset:2px;border-radius:4px}
.dc-reply[open] summary{margin-bottom:6px}
.dc-badge{display:inline-flex;align-items:center;gap:4px;padding:2px 8px;border-radius:999px;background:#eef2f7;color:#334155;font-size:12px;font-weight:600;white-space:nowrap}
.dc-badge.has{background:#dbeafe;color:#1e3a8a}
</style>
    <?php
}
