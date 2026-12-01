<?php
declare(strict_types=1);

/* Venture portal: reply to / delete comments on the venture's own files. */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/doc-comments.php';

if (!isset($conn) || !($conn instanceof mysqli)) {
    die('Database connection not found.');
}

$conn->set_charset('utf8mb4');

$venture_id = (int)($_SESSION['venture_id'] ?? 0);
if ($venture_id <= 0) {
    header('Location: ../login');
    exit;
}

dc_ensure_schema($conn);

$document_id = (int)($_POST['document_id'] ?? 0);
$folder_id = (int)($_POST['folder'] ?? 0);
$doc = $_SERVER['REQUEST_METHOD'] === 'POST' ? dc_find_document($conn, $document_id, $venture_id) : null;

$back = static function (string $msg, string $type, ?callable $after = null) use ($doc, $folder_id): void {
    $_SESSION['vp_flash_msg'] = $msg;
    $_SESSION['vp_flash_type'] = $type;
    $qs = ['tab' => 'vault'];
    if ($folder_id > 0) {
        $qs['folder'] = $folder_id;
    }
    if ($doc) {
        $qs['comments'] = (int)$doc['id'];
    }
    header('Location: ../documents?' . http_build_query($qs));
    if ($after) {
        dc_finish_response();
        ignore_user_abort(true);
        $after();
    }
    exit;
};

if (!$doc) {
    $back('That file could not be found.', 'error');
}

$author = [
    'type' => 'venture',
    'id'   => $venture_id,
    'name' => trim((string)($_SESSION['venture_name'] ?? '')) ?: 'Venture team',
];
$action = (string)($_POST['action'] ?? '');

if ($action === 'add_doc_comment') {
    $parent = (int)($_POST['parent_id'] ?? 0);
    $body = (string)($_POST['body'] ?? '');
    $err = dc_add($conn, $doc, $parent, $author, $body);
    if ($err !== '') {
        $back($err, 'error');
    }
    $back('Comment posted.', 'success',
        static fn() => dc_notify($conn, $doc, $author, $body, $parent > 0));
}

if ($action === 'delete_doc_comment') {
    $err = dc_delete($conn, (int)($_POST['comment_id'] ?? 0), $venture_id, $author, false);
    $back($err === '' ? 'Comment deleted.' : $err, $err === '' ? 'success' : 'error');
}

$back('Unknown action.', 'error');
