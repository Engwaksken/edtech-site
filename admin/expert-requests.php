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

// Experts (mentor role) see only the requests addressed to them.
$er_mentor_id = admin_is_mentor() ? admin_current_mentor_id($conn) : 0;
if (admin_is_mentor()) {
    if ($er_mentor_id <= 0) {
        http_response_code(403);
        exit('Your account is not linked to an expert profile yet. Please contact the programme team.');
    }
} else {
    require_page_access($conn, 'expert_requests');
}
$er_scope = $er_mentor_id > 0 ? ' WHERE mentor_id = ' . (int)$er_mentor_id : '';

$status = array_key_exists($_GET['status'] ?? '', ECO_REQUEST_STATUSES) ? (string)$_GET['status'] : '';

$counts = array_fill_keys(array_keys(ECO_REQUEST_STATUSES), 0);
$res = $conn->query('SELECT status, COUNT(*) AS n FROM eco_expert_requests' . $er_scope . ' GROUP BY status');
while ($res && ($r = $res->fetch_assoc())) {
    $counts[$r['status']] = (int)$r['n'];
}

$sql = '
    SELECT r.*, v.name AS venture_name, m.full_name AS mentor_name, m.expert_type, m.organisation,
           EXISTS(SELECT 1 FROM mentor_assignments ma WHERE ma.mentor_id = r.mentor_id AND ma.venture_id = r.venture_id) AS is_assigned
    FROM eco_expert_requests r
    LEFT JOIN ventures v ON v.id = r.venture_id
    LEFT JOIN mentors m ON m.id = r.mentor_id';
$where = [];
if ($er_mentor_id > 0) {
    $where[] = 'r.mentor_id = ' . (int)$er_mentor_id;
}
if ($status !== '') {
    $where[] = 'r.status = ?';
}
if ($where) {
    $sql .= ' WHERE ' . implode(' AND ', $where);
}
$sql .= " ORDER BY FIELD(r.status, 'pending') DESC, r.created_at DESC LIMIT 300";

$stmt = $conn->prepare($sql);
if ($status !== '') {
    $stmt->bind_param('s', $status);
}
$stmt->execute();
$requests = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

$modes = ['any' => 'No preference', 'virtual' => 'Virtual', 'in_person' => 'In person', 'phone' => 'Phone'];
$badge = ['pending' => 'badge-warning', 'approved' => 'badge-success', 'declined' => 'badge-danger', 'completed' => 'badge-info'];
$site_name = get_setting($conn, 'site_name', 'EdTech Fellowship');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<?php require_once __DIR__ . '/../includes/favicon.php'; ?>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1.0">
<title>Expert Requests - <?= h($site_name) ?> Admin</title>
<link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css">
<link rel="stylesheet" href="assets/css/admin.css">
<style>
.er-chips { display:flex; gap:8px; flex-wrap:wrap; margin-bottom:18px; }
.er-chip { padding:6px 12px; border:1px solid var(--border); border-radius:999px; font-size:.8rem; font-weight:600; color:var(--text); text-decoration:none; background:var(--white); }
.er-chip.active { background:var(--primary); border-color:var(--primary); color:#fff; }
.er-list { display:flex; flex-direction:column; gap:14px; }
.er-item { background:var(--white); border:1px solid var(--border); border-radius:var(--radius); padding:18px; display:grid; grid-template-columns:minmax(0,1.4fr) minmax(260px,1fr); gap:20px; }
.er-msg { white-space:pre-line; font-size:.88rem; margin:10px 0 0; }
.er-meta { font-size:.8rem; color:var(--text-muted); }
.er-form .form-group { margin-bottom:10px; }
.er-form textarea { min-height:70px; }
.er-row { display:flex; gap:8px; align-items:center; flex-wrap:wrap; }
@media (max-width:900px) { .er-item { grid-template-columns:1fr; } }
</style>
</head>
<body>

<?php include 'includes/sidebar.php'; ?>

<div class="admin-main" id="adminMain">
<header class="admin-topbar">
    <div class="topbar-left"><div class="topbar-breadcrumb"><a href="./">Dashboard</a> › <strong>Expert Requests</strong></div></div>
    <div class="topbar-right"><div class="admin-avatar"><div class="avatar-circle"><?= h(strtoupper(substr($ADMIN['full_name'] ?? 'A', 0, 1))) ?></div></div></div>
</header>

<div class="admin-content">
<?php show_flash('expert_requests'); ?>

<div class="page-header">
    <div>
        <h1 class="page-title">Expert Requests</h1>
        <?php if ($er_mentor_id > 0): ?>
            <p class="page-subtitle">Ventures that asked for your support through the Expert Directory. Accept a request to connect with the venture (they can then book sessions with you), or decline it with a short note.</p>
        <?php else: ?>
            <p class="page-subtitle">Support requests ventures send from the Expert Directory. Experts can accept or decline their own requests; you can also approve here to assign the expert to the venture.</p>
        <?php endif; ?>
    </div>
    <?php if ($er_mentor_id <= 0): ?>
        <a href="mentors" class="btn btn-secondary"><i class="fa fa-user-tie"></i> Manage experts</a>
    <?php endif; ?>
</div>

<div class="er-chips">
    <a class="er-chip <?= $status === '' ? 'active' : '' ?>" href="expert-requests">All (<?= array_sum($counts) ?>)</a>
    <?php foreach (ECO_REQUEST_STATUSES as $k => $v): ?>
        <a class="er-chip <?= $status === $k ? 'active' : '' ?>" href="?status=<?= h($k) ?>"><?= h($v) ?> (<?= (int)$counts[$k] ?>)</a>
    <?php endforeach; ?>
</div>

<?php if (!$requests): ?>
    <div class="card"><div class="empty-state"><i class="fa fa-hands-helping"></i><h3>No requests</h3><p>Requests from ventures will appear here.</p></div></div>
<?php endif; ?>

<div class="er-list">
<?php foreach ($requests as $r): ?>
    <div class="er-item">
        <div>
            <div class="er-row">
                <strong><?= h($r['venture_name'] ?: 'Venture #' . $r['venture_id']) ?></strong>
                <i class="fa fa-arrow-right er-meta"></i>
                <strong><?= h($r['mentor_name'] ?: 'Expert #' . $r['mentor_id']) ?></strong>
                <span class="badge badge-gray"><?= h(eco_expert_type_label((string)$r['expert_type'])) ?></span>
                <span class="badge <?= h($badge[$r['status']] ?? 'badge-gray') ?>"><?= h(ECO_REQUEST_STATUSES[$r['status']] ?? $r['status']) ?></span>
                <?php if ((int)$r['is_assigned'] === 1): ?><span class="badge badge-success"><i class="fa fa-link"></i> Assigned</span><?php endif; ?>
            </div>
            <div class="er-meta">
                <?= h(date('j M Y, H:i', strtotime($r['created_at']))) ?>
                · <?= h($r['topic'] !== '' ? (ECO_EXPERTISE[$r['topic']] ?? $r['topic']) : 'General') ?>
                · <?= h($modes[$r['preferred_mode']] ?? 'No preference') ?>
            </div>
            <p class="er-msg"><?= h($r['message']) ?></p>
        </div>
        <form class="er-form" method="POST" action="includes/process-expert-requests.php">
            <input type="hidden" name="action" value="update_request">
            <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
            <input type="hidden" name="return_status" value="<?= h($status) ?>">
            <div class="form-group">
                <label>Status</label>
                <select name="status" class="form-control">
                    <?php foreach (ECO_REQUEST_STATUSES as $k => $v): ?><option value="<?= h($k) ?>" <?= $r['status'] === $k ? 'selected' : '' ?>><?= h($er_mentor_id > 0 && $k === 'approved' ? 'Accepted' : $v) ?></option><?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label>Note to the venture</label>
                <textarea name="admin_note" class="form-control" placeholder="Shown to the venture with the status."><?= h($r['admin_note']) ?></textarea>
            </div>
            <?php if ((int)$r['is_assigned'] !== 1 && $er_mentor_id <= 0): ?>
                <div class="form-group"><label><input type="checkbox" name="assign_mentor" value="1" checked> When approving, assign this expert to the venture</label></div>
            <?php endif; ?>
            <p class="er-meta">The venture is emailed when the status changes.</p>
            <div class="er-row">
                <button type="submit" class="btn btn-primary btn-sm"><i class="fa fa-save"></i> Save</button>
                <?php if ($er_mentor_id <= 0): ?>
                    <button type="submit" class="btn btn-danger btn-sm" name="action" value="delete_request" formnovalidate onclick="return confirm('Delete this request?')"><i class="fa fa-trash"></i></button>
                <?php endif; ?>
            </div>
        </form>
    </div>
<?php endforeach; ?>
</div>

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
