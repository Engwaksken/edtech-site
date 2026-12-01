<?php
declare(strict_types=1);

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/ventures-documents-lib.php';

if (!isset($conn) || !($conn instanceof mysqli)) {
    die('Database connection not found.');
}

$conn->set_charset('utf8mb4');
vdl_require_access($conn);
dc_ensure_schema($conn);

$document_id = (int)($_POST['document_id'] ?? 0);
$folder_id = (int)($_POST['folder'] ?? 0);
$doc = $_SERVER['REQUEST_METHOD'] === 'POST' ? dc_find_document($conn, $document_id) : null;

// Mentors may only comment on ventures assigned to them.
if ($doc && !vdl_can_view_venture($conn, (int)$doc['venture_id'])) {
    $doc = null;
}

// Redirect back to the file; optionally run $after (e.g. emails) once the browser has its response.
$back = static function (string $msg, string $type, ?callable $after = null) use ($doc, $folder_id): void {
    flash('ventures_documents', $msg, $type);
    $qs = [];
    if ($doc) {
        $qs['venture'] = (int)$doc['venture_id'];
        if ($folder_id > 0) {
            $qs['folder'] = $folder_id;
        }
        $qs['doc'] = (int)$doc['id'];
    }
    header('Location: ../ventures-documents' . ($qs ? '?' . http_build_query($qs) : '') . ($doc ? '#comments' : ''));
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

$author = vdl_author();
$action = (string)($_POST['action'] ?? '');

if ($action === 'add_doc_comment') {
    $parent = (int)($_POST['parent_id'] ?? 0);
    $body = (string)($_POST['body'] ?? '');
    $err = dc_add($conn, $doc, $parent, $author, $body);
    if ($err !== '') {
        $back($err, 'error');
    }
    $email = (string)($ADMIN['email'] ?? $_SESSION['admin_email'] ?? '');
    $back('Comment posted.', 'success',
        static fn() => dc_notify($conn, $doc, $author, $body, $parent > 0, $email));
}

if ($action === 'delete_doc_comment') {
    $err = dc_delete($conn, (int)($_POST['comment_id'] ?? 0), (int)$doc['venture_id'], $author, ms_can_manage());
    $back($err === '' ? 'Comment deleted.' : $err, $err === '' ? 'success' : 'error');
}

$back('Unknown action.', 'error');
