<?php
require_once '../includes/config.php';
require_once 'includes/auth.php';
require_once __DIR__ . '/../includes/ecosystem.php';

$conn->set_charset('utf8mb4');
eco_ensure_schema($conn);
eco_register_admin_pages($conn);

$q        = trim((string)($_GET['q'] ?? ''));
$district = (int)($_GET['district'] ?? 0);
$level    = isset(ECO_SCHOOL_LEVELS[$_GET['level'] ?? '']) ? (string)$_GET['level'] : '';
$status   = in_array($_GET['status'] ?? '', ['verified', 'unverified'], true) ? (string)$_GET['status'] : '';

$where = ['1=1'];
$types = '';
$params = [];
$add = static function (string $sql, string $t, ...$v) use (&$where, &$types, &$params): void {
    $where[] = $sql;
    $types .= $t;
    array_push($params, ...$v);
};
if ($q !== '') {
    $add('(s.name LIKE ? OR s.code LIKE ?)', 'ss', "%{$q}%", "%{$q}%");
}
if ($district > 0) {
    $add('s.district_id = ?', 'i', $district);
}
if ($level !== '') {
    $add('s.level = ?', 's', $level);
}
if ($status !== '') {
    $add('s.status = ?', 's', $status);
}
$ws = implode(' AND ', $where);
$run = static function (string $sql, string $types, array $params) use ($conn): mysqli_result {
    $stmt = $conn->prepare($sql);
    if ($types !== '') {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    return $stmt->get_result();
};
$perPage = 50;
$total = (int)$run("SELECT COUNT(*) FROM eco_schools s WHERE {$ws}", $types, $params)->fetch_row()[0];
$pages = max(1, (int)ceil($total / $perPage));
$page  = min(max(1, (int)($_GET['page'] ?? 1)), $pages);
$rows  = $run("SELECT s.*, d.name AS district FROM eco_schools s LEFT JOIN eco_districts d ON d.id = s.district_id WHERE {$ws} ORDER BY s.name, s.id LIMIT ? OFFSET ?", $types . 'ii', array_merge($params, [$perPage, ($page - 1) * $perPage]))->fetch_all(MYSQLI_ASSOC);
$sum = $conn->query("SELECT COUNT(*) AS total, COALESCE(SUM(status = 'verified'), 0) AS verified, COALESCE(SUM(latitude IS NOT NULL), 0) AS mapped FROM eco_schools")->fetch_assoc();
$batches = $conn->query("SELECT data_source, data_year, COUNT(*) AS n FROM eco_schools WHERE status = 'unverified' GROUP BY data_source, data_year ORDER BY data_year DESC, data_source LIMIT 20")->fetch_all(MYSQLI_ASSOC);
$districts = eco_districts($conn);

$link = static fn(int $p): string => '?' . http_build_query(array_filter(['q' => $q, 'district' => $district, 'level' => $level, 'status' => $status, 'page' => $p]));

$page_heading = 'Schools';
$page_subtitle = 'School locations shown on the Market Insights map. Import them from an official list, such as the Ministry of Education EMIS.';
$page_buttons = '<button type="button" class="btn btn-primary" data-ea-add><i class="fa fa-plus"></i> Add school</button>';
include 'includes/eco-page-top.php';
show_flash('schools');
?>

<div class="stats-grid">
    <div class="stat-card"><div class="stat-icon teal"><i class="fa fa-school"></i></div><div><div class="stat-val"><?= number_format((int)$sum['total']) ?></div><div class="stat-label">Schools</div></div></div>
    <div class="stat-card"><div class="stat-icon green"><i class="fa fa-check-circle"></i></div><div><div class="stat-val"><?= number_format((int)$sum['verified']) ?></div><div class="stat-label">Verified</div></div></div>
    <div class="stat-card"><div class="stat-icon blue"><i class="fa fa-map-marker-alt"></i></div><div><div class="stat-val"><?= number_format((int)$sum['mapped']) ?></div><div class="stat-label">With coordinates</div></div></div>
</div>

<div class="ea-note">
    Only verified schools are public. The person who entered or imported a school cannot verify it. Districts must first exist in Market Intelligence.
    Importing again updates schools with the same code, or the same name, level, sub-county and district when there is no code.
    <form class="ea-import" method="POST" action="includes/process-schools.php" enctype="multipart/form-data" style="margin-top:12px">
        <input type="hidden" name="action" value="import">
        <a class="btn btn-secondary btn-sm" href="includes/process-schools.php?action=template"><i class="fa fa-download"></i> CSV template</a>
        <input type="file" name="csv_file" accept=".csv" class="form-control" required aria-label="Schools CSV file">
        <button type="submit" class="btn btn-teal btn-sm"><i class="fa fa-file-import"></i> Import</button>
    </form>
</div>

<?php if ($batches): ?>
<div class="card" style="margin-bottom:18px"><div class="table-wrap"><table>
    <thead><tr><th>Waiting for verification</th><th>Year</th><th>Schools</th><th>Check</th></tr></thead>
    <tbody>
    <?php foreach ($batches as $b): ?>
        <tr><td class="ea-wrap"><?= h($b['data_source']) ?></td><td><?= (int)$b['data_year'] ?></td><td><?= number_format((int)$b['n']) ?></td>
            <td><form method="POST" action="includes/process-schools.php" onsubmit="return confirm('Have you compared these schools with the source? They will become public.')">
                <input type="hidden" name="action" value="verify_batch"><input type="hidden" name="data_source" value="<?= h($b['data_source']) ?>"><input type="hidden" name="data_year" value="<?= (int)$b['data_year'] ?>">
                <button type="submit" class="btn btn-secondary btn-sm"><i class="fa fa-check"></i> Verify all</button>
            </form></td></tr>
    <?php endforeach; ?>
    </tbody>
</table></div></div>
<?php endif; ?>

<form class="ea-filters" method="GET">
    <label>Search<input type="search" name="q" class="form-control" value="<?= h($q) ?>" placeholder="Name or code"></label>
    <label>District<select name="district" class="form-control"><option value="">All districts</option>
        <?php foreach ($districts as $d): ?><option value="<?= (int)$d['id'] ?>" <?= $district === (int)$d['id'] ? 'selected' : '' ?>><?= h($d['name']) ?></option><?php endforeach; ?></select></label>
    <label>Level<select name="level" class="form-control"><option value="">All levels</option>
        <?php foreach (ECO_SCHOOL_LEVELS as $k => $l): ?><option value="<?= h($k) ?>" <?= $level === $k ? 'selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?></select></label>
    <label>Status<select name="status" class="form-control"><option value="">Any</option><option value="verified" <?= $status === 'verified' ? 'selected' : '' ?>>Verified</option><option value="unverified" <?= $status === 'unverified' ? 'selected' : '' ?>>Not verified</option></select></label>
    <button type="submit" class="btn btn-primary"><i class="fa fa-filter"></i> Filter</button>
    <a class="btn btn-secondary" href="schools">Clear</a>
</form>

<div class="card"><div class="table-wrap"><table>
    <thead><tr><th>School</th><th>Level</th><th>District</th><th>Coordinates</th><th>Source</th><th>Status</th><th>Actions</th></tr></thead>
    <tbody>
    <?php if (!$rows): ?><tr><td colspan="7"><div class="empty-state"><i class="fa fa-school"></i><h3>No schools found</h3><p>Import an official list, or change the filters.</p></div></td></tr><?php endif; ?>
    <?php foreach ($rows as $s): ?>
        <tr>
            <td class="ea-wrap"><strong><?= h($s['name']) ?></strong><div class="ea-muted"><?= h(implode(' · ', array_filter([$s['code'], ECO_SCHOOL_OWNERSHIP[$s['ownership']] ?? '']))) ?></div></td>
            <td><?= h(ECO_SCHOOL_LEVELS[$s['level']] ?? $s['level']) ?></td>
            <td><?= h($s['district'] ?: '—') ?><div class="ea-muted"><?= h($s['sub_county']) ?></div></td>
            <td class="ea-nowrap"><?= $s['latitude'] !== null ? h((float)$s['latitude'] . ', ' . (float)$s['longitude']) : '—' ?></td>
            <td class="ea-muted"><?= h($s['data_source'] . ' (' . $s['data_year'] . ')') ?></td>
            <td><span class="badge <?= $s['status'] === 'verified' ? 'badge-success' : 'badge-warning' ?>"><?= $s['status'] === 'verified' ? 'Verified' : 'Not verified' ?></span></td>
            <td><div class="tbl-actions">
                <?php if ($s['status'] !== 'verified'): ?>
                <form method="POST" action="includes/process-schools.php"><input type="hidden" name="action" value="verify"><input type="hidden" name="id" value="<?= (int)$s['id'] ?>">
                    <button type="submit" class="btn btn-secondary btn-sm" title="Verify"><i class="fa fa-check"></i></button></form>
                <?php endif; ?>
                <button type="button" class="btn btn-secondary btn-sm" title="Edit" data-ea-edit="<?= h(json_encode($s)) ?>"><i class="fa fa-edit"></i></button>
                <form method="POST" action="includes/process-schools.php" onsubmit="return confirm('Delete this school?')"><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int)$s['id'] ?>">
                    <button type="submit" class="btn btn-danger btn-sm" title="Delete"><i class="fa fa-trash"></i></button></form>
            </div></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table></div></div>
<div class="ea-pager"><span class="ea-muted"><?= number_format($total) ?> schools · page <?= $page ?> of <?= $pages ?></span><span>
    <?php if ($page > 1): ?><a class="btn btn-secondary btn-sm" href="<?= h($link($page - 1)) ?>">Previous</a><?php endif; ?>
    <?php if ($page < $pages): ?><a class="btn btn-secondary btn-sm" href="<?= h($link($page + 1)) ?>">Next</a><?php endif; ?>
</span></div>

<div class="modal-overlay" id="eaModal" data-noun="school"><div class="modal ea-modal" role="dialog" aria-modal="true" aria-labelledby="eaTitle">
    <div class="modal-header"><h2 class="modal-title" id="eaTitle">Add school</h2><button type="button" class="modal-close" data-ea-close aria-label="Close">×</button></div>
    <form method="POST" action="includes/process-schools.php">
        <input type="hidden" name="action" value="save"><input type="hidden" name="id">
        <div class="modal-body"><div class="form-grid form-grid-2">
            <div class="form-group"><label for="s_name">Name <span class="req">*</span></label><input placeholder="e.g. Gulu Central Primary School" data-form-tab="School" id="s_name" name="name" class="form-control" maxlength="190" required></div>
            <div class="form-group"><label for="s_code">Official code</label><input placeholder="Official school code, if known" id="s_code" name="code" class="form-control" maxlength="60"></div>
            <div class="form-group"><label for="s_level">Level <span class="req">*</span></label><select id="s_level" name="level" class="form-control" required><option value="">Select…</option><?php foreach (ECO_SCHOOL_LEVELS as $k => $l): ?><option value="<?= h($k) ?>"><?= h($l) ?></option><?php endforeach; ?></select></div>
            <div class="form-group"><label for="s_own">Ownership</label><select id="s_own" name="ownership" class="form-control"><option value="">Not known</option><?php foreach (ECO_SCHOOL_OWNERSHIP as $k => $l): ?><option value="<?= h($k) ?>"><?= h($l) ?></option><?php endforeach; ?></select></div>
            <div class="form-group"><label for="s_district">District <span class="req">*</span></label><select data-form-tab="Location" id="s_district" name="district" class="form-control" required><option value="">Select…</option><?php foreach ($districts as $d): ?><option value="<?= h($d['name']) ?>"><?= h($d['name']) ?></option><?php endforeach; ?></select></div>
            <div class="form-group"><label for="s_sub">Sub-county</label><input placeholder="e.g. Bungatira" id="s_sub" name="sub_county" class="form-control" maxlength="120"></div>
            <div class="form-group"><label for="s_lat">Latitude</label><input placeholder="e.g. 2.7746" id="s_lat" type="number" step="0.000001" min="-1.6" max="4.4" name="latitude" class="form-control"></div>
            <div class="form-group"><label for="s_lng">Longitude</label><input placeholder="e.g. 32.2990" id="s_lng" type="number" step="0.000001" min="29.4" max="35.2" name="longitude" class="form-control"></div>
            <div class="form-group"><label for="s_src">Data source <span class="req">*</span></label><input placeholder="e.g. Ministry of Education and Sports" data-form-tab="Source" id="s_src" name="data_source" class="form-control" maxlength="255" required></div>
            <div class="form-group"><label for="s_year">Data year <span class="req">*</span></label><input placeholder="e.g. 2024" id="s_year" type="number" name="data_year" class="form-control" min="1990" max="<?= (int)date('Y') + 1 ?>" required></div>
        </div></div>
        <div class="modal-footer"><button type="button" class="btn btn-secondary" data-ea-close>Cancel</button><button type="submit" class="btn btn-primary"><i class="fa fa-save"></i> Save</button></div>
    </form>
</div></div>
<?php include 'includes/eco-page-bottom.php'; ?>
