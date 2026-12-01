<?php
require_once '../includes/config.php';
require_once 'includes/auth.php';
require_once 'includes/ventures-documents-lib.php';

if (!isset($conn) || !($conn instanceof mysqli)) {
    die('Database connection not found.');
}

$conn->set_charset('utf8mb4');
vdl_register_page($conn);
vdl_require_access($conn);
ven_ensure_document_folders($conn);
dc_ensure_schema($conn);

$is_mentor   = ms_is_mentor();
$can_manage  = ms_can_manage();
$author      = vdl_author();
$my_ids      = $is_mentor ? vdl_my_venture_ids($conn) : [];
$only_mine   = $is_mentor && ($_GET['mine'] ?? '') === '1';
$search      = trim(mb_substr((string)($_GET['q'] ?? ''), 0, 120));

/* ------------------------------------------------------------
   VENTURE LIBRARY (left navigation + home tiles)
------------------------------------------------------------ */
$ventures = [];
$res = $conn->query("
    SELECT v.id, v.name, v.status, c.name AS cohort_name,
           (SELECT COUNT(*) FROM venture_documents d WHERE d.venture_id = v.id AND d.is_latest = 1) AS doc_count,
           (SELECT MAX(d.uploaded_at) FROM venture_documents d WHERE d.venture_id = v.id) AS last_upload,
           (SELECT COUNT(*) FROM venture_document_comments dc WHERE dc.venture_id = v.id) AS comment_count
    FROM ventures v
    LEFT JOIN cohorts c ON c.id = v.cohort_id
    ORDER BY v.name ASC
");
if ($res) {
    foreach ($res->fetch_all(MYSQLI_ASSOC) as $v) {
        if ($only_mine && !in_array((int)$v['id'], $my_ids, true)) {
            continue;
        }
        $ventures[(int)$v['id']] = $v;
    }
}

/* ------------------------------------------------------------
   CURRENT LOCATION
------------------------------------------------------------ */
$venture_id = (int)($_GET['venture'] ?? 0);
$venture = null;
if ($venture_id > 0) {
    $st = $conn->prepare('SELECT v.*, c.name AS cohort_name FROM ventures v LEFT JOIN cohorts c ON c.id = v.cohort_id WHERE v.id = ? LIMIT 1');
    $st->bind_param('i', $venture_id);
    $st->execute();
    $venture = $st->get_result()->fetch_assoc() ?: null;
    $st->close();
    if (!$venture) {
        $venture_id = 0;
    }
}

$folder_id = (int)($_GET['folder'] ?? 0);
if ($venture && $folder_id > 0) {
    $st = $conn->prepare('SELECT id FROM venture_document_folders WHERE id = ? AND venture_id = ? LIMIT 1');
    $st->bind_param('ii', $folder_id, $venture_id);
    $st->execute();
    if (!$st->get_result()->fetch_assoc()) {
        $folder_id = 0;
    }
    $st->close();
} else {
    $folder_id = 0;
}
$breadcrumb = ($venture && $folder_id > 0) ? ven_folder_breadcrumb($conn, $venture_id, $folder_id) : [];

/* ------------------------------------------------------------
   FOLDERS + FILES OF THE CURRENT FOLDER
------------------------------------------------------------ */
$folders = [];
$files = [];
$comment_counts = [];

if ($venture) {
    $folder_sql = "
        SELECT f.*,
               (SELECT COUNT(*) FROM venture_document_folders sf WHERE sf.parent_id = f.id) AS subfolder_count,
               (SELECT COUNT(*) FROM venture_documents dd WHERE dd.folder_id = f.id AND dd.is_latest = 1) AS doc_count
        FROM venture_document_folders f
        WHERE f.venture_id = ? AND " . ($folder_id > 0 ? 'f.parent_id = ?' : '(f.parent_id IS NULL OR f.parent_id = 0)') . "
        ORDER BY f.folder_name ASC
    ";
    $st = $conn->prepare($folder_sql);
    if ($folder_id > 0) {
        $st->bind_param('ii', $venture_id, $folder_id);
    } else {
        $st->bind_param('i', $venture_id);
    }
    $st->execute();
    $folders = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();

    $file_sql = "
        SELECT d.*
        FROM venture_documents d
        WHERE d.venture_id = ? AND d.is_latest = 1 AND " . ($folder_id > 0 ? 'd.folder_id = ?' : '(d.folder_id IS NULL OR d.folder_id = 0)') . "
        ORDER BY d.doc_name ASC
    ";
    $st = $conn->prepare($file_sql);
    if ($folder_id > 0) {
        $st->bind_param('ii', $venture_id, $folder_id);
    } else {
        $st->bind_param('i', $venture_id);
    }
    $st->execute();
    $files = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();

    $comment_counts = dc_counts($conn, $venture_id);
}

/* ------------------------------------------------------------
   SEARCH ACROSS ALL VENTURES
------------------------------------------------------------ */
$search_results = [];
if ($search !== '') {
    $like = '%' . $search . '%';
    $st = $conn->prepare("
        SELECT d.*, v.name AS venture_name, f.folder_name
        FROM venture_documents d
        JOIN ventures v ON v.id = d.venture_id
        LEFT JOIN venture_document_folders f ON f.id = d.folder_id
        WHERE d.is_latest = 1 AND (d.doc_name LIKE ? OR v.name LIKE ? OR d.description LIKE ?)
        ORDER BY d.uploaded_at DESC
        LIMIT 100
    ");
    $st->bind_param('sss', $like, $like, $like);
    $st->execute();
    foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
        if ($only_mine && !in_array((int)$r['venture_id'], $my_ids, true)) {
            continue;
        }
        $search_results[] = $r;
    }
    $st->close();
}

/* ------------------------------------------------------------
   SELECTED FILE (details pane + comments)
------------------------------------------------------------ */
$selected = null;
$thread = [];
$selected_versions = 1;
$doc_param = (int)($_GET['doc'] ?? 0);
if ($venture && $doc_param > 0) {
    $selected = dc_find_document($conn, $doc_param, $venture_id);
    if ($selected) {
        $thread = dc_thread($conn, $venture_id, dc_doc_key($selected));
        if (!empty($selected['doc_group'])) {
            $st = $conn->prepare('SELECT COUNT(*) AS c FROM venture_documents WHERE venture_id = ? AND doc_group = ?');
            $grp = (string)$selected['doc_group'];
            $st->bind_param('is', $venture_id, $grp);
            $st->execute();
            $selected_versions = (int)($st->get_result()->fetch_assoc()['c'] ?? 1);
            $st->close();
        }
    }
}

$recent = (!$venture && $search === '') ? dc_recent($conn, 8) : [];

/* ------------------------------------------------------------
   VIEW HELPERS
------------------------------------------------------------ */
function vdl_url(array $params): string
{
    $base = [];
    if (($_GET['mine'] ?? '') === '1') {
        $base['mine'] = '1';
    }
    $params = array_filter(array_merge($base, $params), static fn($v) => $v !== null && $v !== '' && $v !== 0);
    return 'ventures-documents' . ($params ? '?' . http_build_query($params) : '');
}

function vdl_file_meta(array $doc): array
{
    $ext = strtolower(trim((string)($doc['file_ext'] ?? '')));
    if ($ext === '') {
        $ext = strtolower((string)pathinfo((string)($doc['file_path'] ?? ''), PATHINFO_EXTENSION));
    }
    $map = [
        'pdf'  => ['fa-file-pdf', '#dc2626', 'PDF'],
        'doc'  => ['fa-file-word', '#2563eb', 'Word'],  'docx' => ['fa-file-word', '#2563eb', 'Word'],
        'odt'  => ['fa-file-word', '#2563eb', 'Document'], 'rtf' => ['fa-file-alt', '#475569', 'Rich text'],
        'xls'  => ['fa-file-excel', '#15803d', 'Excel'], 'xlsx' => ['fa-file-excel', '#15803d', 'Excel'],
        'csv'  => ['fa-file-csv', '#15803d', 'CSV'],     'ods'  => ['fa-file-excel', '#15803d', 'Spreadsheet'],
        'ppt'  => ['fa-file-powerpoint', '#c2410c', 'PowerPoint'], 'pptx' => ['fa-file-powerpoint', '#c2410c', 'PowerPoint'],
        'odp'  => ['fa-file-powerpoint', '#c2410c', 'Presentation'],
        'jpg'  => ['fa-file-image', '#7c3aed', 'Image'], 'jpeg' => ['fa-file-image', '#7c3aed', 'Image'],
        'png'  => ['fa-file-image', '#7c3aed', 'Image'], 'gif'  => ['fa-file-image', '#7c3aed', 'Image'],
        'webp' => ['fa-file-image', '#7c3aed', 'Image'],
        'mp4'  => ['fa-file-video', '#b45309', 'Video'], 'mov'  => ['fa-file-video', '#b45309', 'Video'],
        'zip'  => ['fa-file-archive', '#475569', 'Archive'],
        'txt'  => ['fa-file-alt', '#475569', 'Text'],
    ];
    return $map[$ext] ?? ['fa-file', '#475569', $ext !== '' ? strtoupper($ext) : 'File'];
}

function vdl_bytes($bytes): string
{
    $b = (int)$bytes;
    if ($b <= 0) {
        return '—';
    }
    if ($b < 1024) {
        return $b . ' B';
    }
    if ($b < 1048576) {
        return round($b / 1024, 1) . ' KB';
    }
    return round($b / 1048576, 1) . ' MB';
}

function vdl_date(?string $ts): string
{
    $t = $ts ? strtotime($ts) : false;
    return $t ? date('j M Y', $t) : '—';
}

function vdl_status(array $doc): string
{
    $s = strtolower((string)($doc['approval_status'] ?? ''));
    return match ($s) {
        'approved' => '<span class="badge badge-success">Approved</span>',
        'rejected' => '<span class="badge badge-danger">Rejected</span>',
        'pending'  => '<span class="badge badge-warning">Pending review</span>',
        default    => '<span class="badge badge-gray">Submitted</span>',
    };
}

$site_name = get_setting($conn, 'site_name', 'EdTech Fellowship');
$page_title = $venture ? $venture['name'] : 'Ventures Documents';
?>
<!DOCTYPE html>
<html lang="en">
<head>
<?php require_once __DIR__ . '/../includes/favicon.php'; ?>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1.0">
<title><?= h($page_title) ?> - Ventures Documents - <?= h($site_name) ?> Admin</title>
<link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css">
<link rel="stylesheet" href="assets/css/admin.css">
<?php dc_styles(); ?>
<style>
.vdl-skip{position:absolute;left:-9999px}
.vdl-skip:focus{left:16px;top:12px;z-index:1000;background:#fff;padding:8px 12px;border-radius:6px;box-shadow:var(--shadow)}
.vdl-shell{display:grid;grid-template-columns:260px minmax(0,1fr);gap:16px;align-items:start}
.vdl-shell.has-details{grid-template-columns:260px minmax(0,1fr) 400px}
.vdl-pane{background:var(--white);border:1px solid var(--border);border-radius:var(--radius);box-shadow:var(--shadow)}
.vdl-nav{position:sticky;top:calc(var(--topbar-h) + 12px);max-height:calc(100vh - var(--topbar-h) - 32px);display:flex;flex-direction:column}
.vdl-nav-head{padding:14px 14px 10px;border-bottom:1px solid var(--border)}
.vdl-nav-head h2{font-size:.8rem;text-transform:uppercase;letter-spacing:.06em;color:var(--text-muted);margin:0 0 8px}
.vdl-scope{display:flex;gap:4px;margin-top:8px}
.vdl-scope a{flex:1;text-align:center;font-size:.78rem;font-weight:600;padding:5px 6px;border-radius:6px;border:1px solid var(--border);color:var(--text);text-decoration:none}
.vdl-scope a[aria-current="true"]{background:var(--teal);border-color:var(--teal);color:#fff}
.vdl-nav ul{list-style:none;margin:0;padding:6px;overflow:auto}
.vdl-nav li a{display:flex;align-items:center;gap:10px;padding:8px 10px;border-radius:7px;color:var(--text);text-decoration:none;font-size:.88rem}
.vdl-nav li a:hover{background:var(--light)}
.vdl-nav li a:focus-visible,.vdl-table a:focus-visible,.vdl-tile:focus-visible{outline:2px solid var(--info);outline-offset:2px}
.vdl-nav li a[aria-current="page"]{background:var(--teal-light);color:#1f5a4e;font-weight:700}
.vdl-nav .vdl-n{margin-left:auto;font-size:.75rem;color:var(--text-muted)}
.vdl-nav .fa-folder{color:#d4a017}
.vdl-commandbar{display:flex;flex-wrap:wrap;align-items:center;gap:10px;padding:12px 16px;border-bottom:1px solid var(--border)}
.vdl-crumbs{display:flex;flex-wrap:wrap;align-items:center;gap:4px;font-size:1.05rem;font-weight:600;margin:0;padding:0;list-style:none}
.vdl-crumbs li{display:flex;align-items:center;gap:4px}
.vdl-crumbs li+li::before{content:"\203A";color:var(--text-muted);font-weight:400;margin:0 2px}
.vdl-crumbs a{color:var(--text-muted);text-decoration:none}
.vdl-crumbs a:hover{color:var(--text);text-decoration:underline}
.vdl-search{margin-left:auto;display:flex;gap:6px}
.vdl-search input{width:230px;max-width:100%}
.vdl-body{padding:16px}
.vdl-tiles{display:grid;grid-template-columns:repeat(auto-fill,minmax(210px,1fr));gap:12px}
.vdl-tile{display:flex;flex-direction:column;gap:6px;padding:14px;border:1px solid var(--border);border-radius:10px;text-decoration:none;color:var(--text);background:var(--white);transition:var(--transition)}
.vdl-tile:hover{border-color:var(--teal);box-shadow:var(--shadow)}
.vdl-tile .fa-folder{font-size:30px;color:#d4a017}
.vdl-tile strong{font-size:.95rem;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.vdl-tile span{font-size:.78rem;color:var(--text-muted)}
.vdl-tile .vdl-mine{align-self:flex-start;font-size:.7rem;font-weight:700;color:#1f5a4e;background:var(--teal-light);padding:1px 8px;border-radius:999px}
.vdl-table{width:100%;border-collapse:collapse;font-size:.88rem}
.vdl-table th{text-align:left;font-size:.75rem;text-transform:uppercase;letter-spacing:.04em;color:var(--text-muted);font-weight:600;padding:8px 10px;border-bottom:1px solid var(--border);white-space:nowrap}
.vdl-table td{padding:10px;border-bottom:1px solid #eef1f4;vertical-align:middle}
.vdl-table tr:hover td{background:#f8fafc}
.vdl-table tr.is-selected td{background:#e8f1fd}
.vdl-name{display:flex;align-items:center;gap:10px;min-width:0}
.vdl-name i{font-size:20px;width:22px;text-align:center;flex:0 0 22px}
.vdl-name a{color:var(--text);font-weight:600;text-decoration:none;overflow-wrap:anywhere}
.vdl-name a:hover{text-decoration:underline;color:var(--info)}
.vdl-sub{font-size:.75rem;color:var(--text-muted)}
.vdl-actions{display:flex;gap:4px;justify-content:flex-end}
.vdl-details{position:sticky;top:calc(var(--topbar-h) + 12px);max-height:calc(100vh - var(--topbar-h) - 32px);overflow:auto}
.vdl-details-head{display:flex;gap:12px;align-items:flex-start;padding:16px;border-bottom:1px solid var(--border)}
.vdl-details-head i.vdl-big{font-size:34px}
.vdl-details-head h2{font-size:1rem;margin:0;overflow-wrap:anywhere}
.vdl-close{margin-left:auto;color:var(--text-muted);font-size:20px;text-decoration:none;line-height:1}
.vdl-props{display:grid;grid-template-columns:auto 1fr;gap:6px 12px;font-size:.84rem;padding:14px 16px;margin:0;border-bottom:1px solid var(--border)}
.vdl-props dt{color:var(--text-muted)}
.vdl-props dd{margin:0;overflow-wrap:anywhere}
.vdl-open{display:flex;gap:8px;padding:12px 16px;border-bottom:1px solid var(--border)}
.vdl-comments{padding:16px}
.vdl-section-title{font-size:.8rem;text-transform:uppercase;letter-spacing:.06em;color:var(--text-muted);margin:22px 0 10px}
.vdl-recent{list-style:none;margin:0;padding:0}
.vdl-recent li{padding:10px 0;border-bottom:1px solid #eef1f4;font-size:.86rem}
.vdl-recent a{font-weight:600;color:var(--text);text-decoration:none}
.vdl-recent a:hover{text-decoration:underline}
.vdl-recent p{margin:4px 0 0;color:var(--text-muted)}
.vdl-nav-filter{width:100%}
@media (max-width:1280px){
  .vdl-shell.has-details{grid-template-columns:240px minmax(0,1fr)}
  .vdl-shell.has-details .vdl-details{grid-column:1 / -1;position:static;max-height:none}
}
@media (max-width:860px){
  .vdl-shell,.vdl-shell.has-details{grid-template-columns:1fr}
  .vdl-nav{position:static;max-height:320px}
  .vdl-search{margin-left:0;width:100%}
  .vdl-search input{flex:1;width:auto}
  .vdl-col-hide{display:none}
}
</style>
</head>
<body>
<a href="#vdlMain" class="vdl-skip">Skip to files</a>

<?php include 'includes/sidebar.php'; ?>

<div class="admin-main" id="adminMain">
<header class="admin-topbar">
    <div class="topbar-left"><div class="topbar-breadcrumb"><a href="./">Dashboard</a> › <strong>Ventures Documents</strong></div></div>
    <div class="topbar-right"><div class="admin-avatar"><div class="avatar-circle"><?= h(strtoupper(substr($ADMIN['full_name'] ?? 'A', 0, 1))) ?></div></div></div>
</header>

<div class="admin-content">
<?php show_flash('ventures_documents'); ?>

<div class="page-header">
    <div>
        <h1 class="page-title">Ventures Documents</h1>
        <p class="page-subtitle">Every venture's submitted files in one library. Open a file to read it and leave feedback. All mentors and the venture team see the same comment thread.</p>
    </div>
</div>

<div class="vdl-shell<?= $selected ? ' has-details' : '' ?>">

    <!-- Library navigation -->
    <nav class="vdl-pane vdl-nav" aria-label="Venture folders">
        <div class="vdl-nav-head">
            <h2>Venture folders</h2>
            <label for="vdlFilter" class="vdl-skip">Filter ventures</label>
            <input type="search" id="vdlFilter" class="form-control vdl-nav-filter" placeholder="Filter ventures…" autocomplete="off">
            <?php if ($is_mentor): ?>
            <div class="vdl-scope" role="group" aria-label="Which ventures to show">
                <a href="<?= h('ventures-documents' . ($venture_id ? '?venture=' . $venture_id : '')) ?>" aria-current="<?= $only_mine ? 'false' : 'true' ?>">All ventures</a>
                <a href="<?= h('ventures-documents?mine=1' . ($venture_id ? '&venture=' . $venture_id : '')) ?>" aria-current="<?= $only_mine ? 'true' : 'false' ?>">My ventures</a>
            </div>
            <?php endif; ?>
        </div>
        <ul id="vdlVentureList">
            <li><a href="<?= h(vdl_url([])) ?>"<?= !$venture && $search === '' ? ' aria-current="page"' : '' ?>><i class="fa fa-home" aria-hidden="true"></i> All folders</a></li>
            <?php foreach ($ventures as $v): ?>
            <li data-name="<?= h(mb_strtolower((string)$v['name'])) ?>">
                <a href="<?= h(vdl_url(['venture' => (int)$v['id']])) ?>"<?= (int)$v['id'] === $venture_id ? ' aria-current="page"' : '' ?>>
                    <i class="fa fa-folder" aria-hidden="true"></i>
                    <span><?= h($v['name']) ?></span>
                    <span class="vdl-n" aria-label="<?= (int)$v['doc_count'] ?> files"><?= (int)$v['doc_count'] ?></span>
                </a>
            </li>
            <?php endforeach; ?>
            <?php if (!$ventures): ?><li class="vdl-sub" style="padding:10px">No ventures to show.</li><?php endif; ?>
        </ul>
    </nav>

    <!-- Main library -->
    <main class="vdl-pane" id="vdlMain" tabindex="-1">
        <div class="vdl-commandbar">
            <ol class="vdl-crumbs" aria-label="Location">
                <li><a href="<?= h(vdl_url([])) ?>">Ventures Documents</a></li>
                <?php if ($venture): ?>
                    <li><?php if ($folder_id > 0): ?><a href="<?= h(vdl_url(['venture' => $venture_id])) ?>"><?= h($venture['name']) ?></a><?php else: ?><span aria-current="page"><?= h($venture['name']) ?></span><?php endif; ?></li>
                    <?php foreach ($breadcrumb as $i => $bc): $last = $i === array_key_last($breadcrumb); ?>
                        <li><?php if ($last): ?><span aria-current="page"><?= h($bc['folder_name']) ?></span><?php else: ?><a href="<?= h(vdl_url(['venture' => $venture_id, 'folder' => (int)$bc['id']])) ?>"><?= h($bc['folder_name']) ?></a><?php endif; ?></li>
                    <?php endforeach; ?>
                <?php elseif ($search !== ''): ?>
                    <li><span aria-current="page">Search results</span></li>
                <?php endif; ?>
            </ol>
            <form class="vdl-search" method="GET" action="ventures-documents" role="search">
                <?php if ($only_mine): ?><input type="hidden" name="mine" value="1"><?php endif; ?>
                <label for="vdlSearch" class="vdl-skip">Search all files</label>
                <input type="search" id="vdlSearch" name="q" class="form-control" value="<?= h($search) ?>" placeholder="Search all files">
                <button type="submit" class="btn btn-secondary btn-sm"><i class="fa fa-search" aria-hidden="true"></i><span class="vdl-skip">Search</span></button>
            </form>
            <?php if ($venture && $can_manage): ?>
                <a href="venture-docs?venture_id=<?= (int)$venture_id ?><?= $folder_id > 0 ? '&folder=' . $folder_id : '' ?>" class="btn btn-secondary btn-sm"><i class="fa fa-cog" aria-hidden="true"></i> Manage files</a>
            <?php endif; ?>
        </div>

        <div class="vdl-body">
        <?php if ($search !== ''): ?>
            <p class="vdl-sub" role="status"><?= count($search_results) ?> file<?= count($search_results) === 1 ? '' : 's' ?> match “<?= h($search) ?>”.</p>
            <?php if ($search_results): ?>
            <div class="table-wrap">
            <table class="vdl-table">
                <caption class="vdl-skip">Files matching your search</caption>
                <thead><tr><th scope="col">Name</th><th scope="col">Venture</th><th scope="col" class="vdl-col-hide">Modified</th><th scope="col">Status</th></tr></thead>
                <tbody>
                <?php foreach ($search_results as $d): [$ic, $col] = vdl_file_meta($d); ?>
                    <tr>
                        <td><div class="vdl-name"><i class="fa <?= h($ic) ?>" style="color:<?= h($col) ?>" aria-hidden="true"></i>
                            <a href="<?= h(vdl_url(['venture' => (int)$d['venture_id'], 'folder' => (int)($d['folder_id'] ?? 0), 'doc' => (int)$d['id']])) ?>#comments"><?= h($d['doc_name']) ?></a></div></td>
                        <td><?= h($d['venture_name']) ?><?php if (!empty($d['folder_name'])): ?><div class="vdl-sub"><i class="fa fa-folder" aria-hidden="true"></i> <?= h($d['folder_name']) ?></div><?php endif; ?></td>
                        <td class="vdl-col-hide"><?= h(vdl_date($d['uploaded_at'] ?? null)) ?></td>
                        <td><?= vdl_status($d) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            </div>
            <?php endif; ?>

        <?php elseif (!$venture): ?>
            <?php if ($ventures): ?>
            <h2 class="vdl-sub" style="margin:0 0 12px;font-size:.85rem">Open a venture folder to see its submitted files</h2>
            <div class="vdl-tiles">
                <?php foreach ($ventures as $v): ?>
                <a class="vdl-tile" href="<?= h(vdl_url(['venture' => (int)$v['id']])) ?>">
                    <i class="fa fa-folder" aria-hidden="true"></i>
                    <strong><?= h($v['name']) ?></strong>
                    <span><?= (int)$v['doc_count'] ?> file<?= (int)$v['doc_count'] === 1 ? '' : 's' ?> · <?= (int)$v['comment_count'] ?> comment<?= (int)$v['comment_count'] === 1 ? '' : 's' ?></span>
                    <span><?= !empty($v['last_upload']) ? 'Updated ' . h(vdl_date($v['last_upload'])) : 'No files yet' ?><?= !empty($v['cohort_name']) ? ' · ' . h($v['cohort_name']) : '' ?></span>
                    <?php if ($is_mentor && in_array((int)$v['id'], $my_ids, true)): ?><span class="vdl-mine">Assigned to you</span><?php endif; ?>
                </a>
                <?php endforeach; ?>
            </div>
            <?php else: ?>
            <div class="empty-state"><i class="fa fa-folder-open" aria-hidden="true"></i><h3><?= $only_mine ? 'No ventures are assigned to you yet' : 'No ventures yet' ?></h3></div>
            <?php endif; ?>

            <?php if ($recent): ?>
            <h2 class="vdl-section-title">Recent comments</h2>
            <ul class="vdl-recent">
                <?php foreach ($recent as $c): ?>
                <li>
                    <strong><?= h($c['author_name']) ?></strong> <span class="dc-role dc-role-<?= h($c['author_type']) ?>"><?= h(dc_role_label((string)$c['author_type'])) ?></span>
                    on <a href="<?= h(vdl_url(['venture' => (int)$c['venture_id'], 'folder' => (int)($c['folder_id'] ?? 0), 'doc' => (int)$c['document_id']])) ?>#comments"><?= h($c['doc_name'] ?? 'a file') ?></a>
                    · <?= h($c['venture_name']) ?> · <span class="vdl-sub"><?= h(dc_time((string)$c['created_at'])) ?></span>
                    <p><?= h(mb_strimwidth((string)$c['body'], 0, 160, '…')) ?></p>
                </li>
                <?php endforeach; ?>
            </ul>
            <?php endif; ?>

        <?php else: ?>
            <?php if (!$folders && !$files): ?>
                <div class="empty-state"><i class="fa fa-folder-open" aria-hidden="true"></i><h3>This folder is empty</h3><p><?= h($venture['name']) ?> has not submitted files here yet.</p></div>
            <?php else: ?>
            <div class="table-wrap">
            <table class="vdl-table">
                <caption class="vdl-skip">Folders and files in <?= h($breadcrumb ? end($breadcrumb)['folder_name'] : $venture['name']) ?></caption>
                <thead>
                    <tr>
                        <th scope="col">Name</th>
                        <th scope="col" class="vdl-col-hide">Modified</th>
                        <th scope="col" class="vdl-col-hide">Modified by</th>
                        <th scope="col" class="vdl-col-hide">Size</th>
                        <th scope="col">Status</th>
                        <th scope="col">Comments</th>
                        <th scope="col"><span class="vdl-skip">Actions</span></th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($folders as $f): $items = (int)$f['doc_count'] + (int)$f['subfolder_count']; ?>
                    <tr>
                        <td><div class="vdl-name"><i class="fa fa-folder" style="color:#d4a017" aria-hidden="true"></i>
                            <a href="<?= h(vdl_url(['venture' => $venture_id, 'folder' => (int)$f['id']])) ?>"><?= h($f['folder_name']) ?></a></div></td>
                        <td class="vdl-col-hide"><?= h(vdl_date($f['updated_at'] ?? $f['created_at'] ?? null)) ?></td>
                        <td class="vdl-col-hide">—</td>
                        <td class="vdl-col-hide"><?= $items ?> item<?= $items === 1 ? '' : 's' ?></td>
                        <td></td><td></td><td></td>
                    </tr>
                <?php endforeach; ?>
                <?php foreach ($files as $d):
                    [$ic, $col, $label] = vdl_file_meta($d);
                    $n = $comment_counts[dc_doc_key($d)] ?? 0;
                    $is_sel = $selected && (int)$selected['id'] === (int)$d['id'];
                    $open_url = vdl_url(['venture' => $venture_id, 'folder' => $folder_id, 'doc' => (int)$d['id']]) . '#comments';
                ?>
                    <tr<?= $is_sel ? ' class="is-selected"' : '' ?>>
                        <td><div class="vdl-name"><i class="fa <?= h($ic) ?>" style="color:<?= h($col) ?>" aria-hidden="true"></i>
                            <div><a href="<?= h($open_url) ?>"<?= $is_sel ? ' aria-current="true"' : '' ?>><?= h($d['doc_name']) ?></a>
                            <div class="vdl-sub"><?= h($label) ?><?= (int)($d['version_number'] ?? 1) > 1 ? ' · v' . (int)$d['version_number'] : '' ?></div></div></div></td>
                        <td class="vdl-col-hide"><?= h(vdl_date($d['uploaded_at'] ?? null)) ?></td>
                        <td class="vdl-col-hide"><?= h(($d['uploaded_by_name'] ?? '') !== '' ? $d['uploaded_by_name'] : $venture['name']) ?></td>
                        <td class="vdl-col-hide"><?= h(vdl_bytes($d['file_size'] ?? 0)) ?></td>
                        <td><?= vdl_status($d) ?></td>
                        <td><a href="<?= h($open_url) ?>" class="dc-badge<?= $n > 0 ? ' has' : '' ?>" aria-label="<?= $n ?> comment<?= $n === 1 ? '' : 's' ?> on <?= h($d['doc_name']) ?>"><i class="fa fa-comment" aria-hidden="true"></i> <?= $n ?></a></td>
                        <td><div class="vdl-actions">
                            <a href="includes/process-ventures.php?action=view&amp;id=<?= (int)$d['id'] ?>" target="_blank" rel="noopener" class="btn btn-secondary btn-sm" title="Open <?= h($d['doc_name']) ?> in a new tab"><i class="fa fa-external-link-alt" aria-hidden="true"></i><span class="vdl-skip">Open <?= h($d['doc_name']) ?></span></a>
                            <a href="includes/process-ventures.php?action=download&amp;id=<?= (int)$d['id'] ?>" class="btn btn-secondary btn-sm" title="Download <?= h($d['doc_name']) ?>"><i class="fa fa-download" aria-hidden="true"></i><span class="vdl-skip">Download <?= h($d['doc_name']) ?></span></a>
                        </div></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            </div>
            <?php endif; ?>
        <?php endif; ?>
        </div>
    </main>

    <?php if ($selected): [$ic, $col, $label] = vdl_file_meta($selected); ?>
    <!-- Details pane -->
    <aside class="vdl-pane vdl-details" id="comments" aria-labelledby="vdlDocTitle" tabindex="-1">
        <div class="vdl-details-head">
            <i class="fa <?= h($ic) ?> vdl-big" style="color:<?= h($col) ?>" aria-hidden="true"></i>
            <div>
                <h2 id="vdlDocTitle"><?= h($selected['doc_name']) ?></h2>
                <div class="vdl-sub"><?= h($venture['name']) ?></div>
            </div>
            <a href="<?= h(vdl_url(['venture' => $venture_id, 'folder' => $folder_id])) ?>" class="vdl-close" aria-label="Close file details">&times;</a>
        </div>
        <div class="vdl-open">
            <a href="includes/process-ventures.php?action=view&amp;id=<?= (int)$selected['id'] ?>" target="_blank" rel="noopener" class="btn btn-primary btn-sm"><i class="fa fa-external-link-alt" aria-hidden="true"></i> Open file</a>
            <a href="includes/process-ventures.php?action=download&amp;id=<?= (int)$selected['id'] ?>" class="btn btn-secondary btn-sm"><i class="fa fa-download" aria-hidden="true"></i> Download</a>
        </div>
        <dl class="vdl-props">
            <dt>Type</dt><dd><?= h($label) ?></dd>
            <dt>Size</dt><dd><?= h(vdl_bytes($selected['file_size'] ?? 0)) ?></dd>
            <dt>Uploaded</dt><dd><?= h(vdl_date($selected['uploaded_at'] ?? null)) ?><?= ($selected['uploaded_by_name'] ?? '') !== '' ? ' by ' . h($selected['uploaded_by_name']) : '' ?></dd>
            <dt>Version</dt><dd>v<?= (int)($selected['version_number'] ?? 1) ?><?= $selected_versions > 1 ? ' (' . $selected_versions . ' versions)' : '' ?></dd>
            <dt>Status</dt><dd><?= vdl_status($selected) ?></dd>
            <?php if (!empty($selected['description'])): ?><dt>Notes</dt><dd><?= h($selected['description']) ?></dd><?php endif; ?>
        </dl>
        <div class="vdl-comments">
            <?php dc_render_thread($thread, [
                'action'          => 'includes/process-doc-comments.php',
                'hidden'          => $folder_id > 0 ? ['folder' => $folder_id] : [],
                'author'          => $author,
                'can_moderate'    => $can_manage,
                'doc_id'          => (int)$selected['id'],
                'current_version' => (int)($selected['version_number'] ?? 1),
            ]); ?>
        </div>
    </aside>
    <?php endif; ?>
</div>

</div>
</div>

<script>
document.getElementById('sidebarToggle')?.addEventListener('click', () => {
    document.getElementById('adminSidebar')?.classList.toggle('collapsed');
    document.getElementById('adminMain')?.classList.toggle('collapsed');
});
(function () {
    const input = document.getElementById('vdlFilter');
    const items = document.querySelectorAll('#vdlVentureList li[data-name]');
    input?.addEventListener('input', () => {
        const q = input.value.trim().toLowerCase();
        items.forEach(li => { li.hidden = q !== '' && !li.dataset.name.includes(q); });
    });
    if (location.hash === '#comments') {
        document.getElementById('comments')?.focus({preventScroll: false});
    }
})();
</script>
</body>
</html>
