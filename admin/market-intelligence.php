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
require_page_access($conn, 'market_intelligence');

$tab = in_array($_GET['tab'] ?? '', ['insights', 'years'], true) ? (string)$_GET['tab'] : 'districts';
$region = in_array($_GET['region'] ?? '', ECO_REGIONS, true) ? (string)$_GET['region'] : '';

$districts = eco_districts($conn, $region);
$allDistricts = $region === '' ? $districts : eco_districts($conn);
$districtNames = array_column($allDistricts, 'name', 'id');
$reach = eco_reach_by_district($conn, array_values($districtNames));

$years = $conn->query("
    SELECT y.*, d.name AS district, e.full_name AS entered_name, v.full_name AS verified_name
    FROM eco_district_years y
    JOIN eco_districts d ON d.id = y.district_id
    LEFT JOIN admin_users e ON e.id = y.entered_by
    LEFT JOIN admin_users v ON v.id = y.verified_by
    ORDER BY (y.status = 'unverified') DESC, y.data_year DESC, d.name
")->fetch_all(MYSQLI_ASSOC);
$pending = [];
$latestYear = [];
foreach ($years as $y) {
    if ($y['status'] === 'unverified') {
        $pending[(int)$y['data_year']] = ($pending[(int)$y['data_year']] ?? 0) + 1;
    }
    $did = (int)$y['district_id'];
    if (!isset($latestYear[$did]) || $y['data_year'] > $latestYear[$did]['data_year']) {
        $latestYear[$did] = $y;
    }
}
$figureKeys = array_flip(array_merge(array_keys(ECO_DISTRICT_INDICATORS), ['data_source', 'data_year']));
[$licence] = eco_open_data_licence($conn);

$insights = [];
$res = $conn->query('
    SELECT i.*, d.name AS district_name
    FROM eco_market_insights i
    LEFT JOIN eco_districts d ON d.id = i.district_id
    ORDER BY COALESCE(i.published_on, DATE(i.created_at)) DESC, i.id DESC
');
if ($res) {
    $insights = $res->fetch_all(MYSQLI_ASSOC);
}
$published = count(array_filter($insights, static fn($i) => $i['status'] === 'published'));
$withData = count(array_filter($allDistricts, static fn($d) => $d['population'] !== null || $d['learners_enrolled'] !== null));

$site_name = get_setting($conn, 'site_name', 'EdTech Fellowship');
$json = JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT;
?>
<!DOCTYPE html>
<html lang="en">
<head>
<?php require_once __DIR__ . '/../includes/favicon.php'; ?>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1.0">
<title>Market Intelligence - <?= h($site_name) ?> Admin</title>
<link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css">
<link rel="stylesheet" href="assets/css/admin.css">
<style>
.mi-table td, .mi-table th { white-space:nowrap; }
.mi-table td.wrap { white-space:normal; min-width:220px; }
.mi-muted { color:var(--text-muted); font-size:.8rem; }
.mi-import { display:flex; gap:10px; flex-wrap:wrap; align-items:center; }
.mi-import input[type=file] { max-width:260px; }
.mi-region-chips { display:flex; gap:8px; flex-wrap:wrap; }
.mi-chip { padding:6px 12px; border:1px solid var(--border); border-radius:999px; font-size:.8rem; font-weight:600; color:var(--text); text-decoration:none; background:var(--white); }
.mi-chip.active { background:var(--primary); border-color:var(--primary); color:#fff; }
.mi-help { background:#f8fafc; border:1px dashed var(--border); border-radius:10px; padding:14px 16px; font-size:.84rem; color:var(--text-muted); margin-bottom:18px; }
.mi-actions { display:flex; gap:6px; }
.mi-actions form { margin:0; }
.modal.modal-wide { max-width:820px; }
</style>
</head>
<body>

<?php include 'includes/sidebar.php'; ?>

<div class="admin-main" id="adminMain">

<header class="admin-topbar">
    <div class="topbar-left">
        <div class="topbar-breadcrumb"><a href="./">Dashboard</a> › <strong>Market Intelligence</strong></div>
    </div>
    <div class="topbar-right">
        <div class="admin-avatar"><div class="avatar-circle"><?= h(strtoupper(substr($ADMIN['full_name'] ?? 'A', 0, 1))) ?></div></div>
    </div>
</header>

<div class="admin-content">
<?php show_flash('market'); ?>

<div class="stats-grid">
    <div class="stat-card"><div class="stat-icon teal"><i class="fa fa-map-marked-alt"></i></div><div><div class="stat-val"><?= count($allDistricts) ?></div><div class="stat-label">Districts</div></div></div>
    <div class="stat-card"><div class="stat-icon blue"><i class="fa fa-database"></i></div><div><div class="stat-val"><?= $withData ?></div><div class="stat-label">Districts with indicators</div></div></div>
    <div class="stat-card"><div class="stat-icon green"><i class="fa fa-chart-line"></i></div><div><div class="stat-val"><?= $published ?></div><div class="stat-label">Published insights</div></div></div>
    <div class="stat-card"><div class="stat-icon orange"><i class="fa fa-user-graduate"></i></div><div><div class="stat-val"><?= number_format(array_sum(array_column($reach, 'learners'))) ?></div><div class="stat-label">Learners matched to districts</div></div></div>
</div>

<div class="page-header">
    <div>
        <h1 class="page-title">Market Intelligence</h1>
        <p class="page-subtitle">District data and market insights shown to ventures in the portal's Market Intelligence page.</p>
    </div>
    <div class="mi-actions">
        <button type="button" class="btn btn-secondary" onclick="openDistrict()"><i class="fa fa-plus"></i> Add District</button>
        <button type="button" class="btn btn-primary" onclick="openInsight()"><i class="fa fa-plus"></i> Add Insight</button>
    </div>
</div>

<div class="tabs">
    <button class="tab-btn <?= $tab === 'districts' ? 'active' : '' ?>" onclick="setTab('districts',this)" type="button"><i class="fa fa-map"></i> District Data</button>
    <button class="tab-btn <?= $tab === 'years' ? 'active' : '' ?>" onclick="setTab('years',this)" type="button"><i class="fa fa-calendar-check"></i> Data by year<?= $pending ? ' (' . array_sum($pending) . ' to verify)' : '' ?></button>
    <button class="tab-btn <?= $tab === 'insights' ? 'active' : '' ?>" onclick="setTab('insights',this)" type="button"><i class="fa fa-lightbulb"></i> Insights (<?= count($insights) ?>)</button>
</div>

<!-- DISTRICTS -->
<div id="tab_districts" class="tab-content <?= $tab === 'districts' ? 'active' : '' ?>">
    <div class="mi-help">
        <strong>Bulk import:</strong> download the CSV template (it includes any districts already saved), fill it in from a trusted source such as UBOS or the Ministry of Education EMIS, and import it.
        Every row needs a data source and a data year. Rows are matched by district name and year, so a new year is added next to the older ones. Percentages are 0–100. Leave a cell blank when the figure is not known.
        New figures appear on the site after someone else verifies them under <em>Data by year</em>.
        <em>Learners reached</em> is calculated automatically from ventures' M&amp;E participant records.
    </div>

    <div class="filter-bar">
        <div class="mi-region-chips">
            <a class="mi-chip <?= $region === '' ? 'active' : '' ?>" href="?tab=districts">All regions</a>
            <?php foreach (ECO_REGIONS as $r): ?>
                <a class="mi-chip <?= $region === $r ? 'active' : '' ?>" href="?tab=districts&amp;region=<?= h(urlencode($r)) ?>"><?= h($r) ?></a>
            <?php endforeach; ?>
        </div>
        <form class="mi-import" method="POST" action="includes/process-market-intelligence.php" enctype="multipart/form-data">
            <input type="hidden" name="action" value="import_districts">
            <a class="btn btn-secondary btn-sm" href="includes/process-market-intelligence.php?action=template"><i class="fa fa-download"></i> CSV template</a>
            <input type="file" name="csv_file" accept=".csv" class="form-control" required>
            <button type="submit" class="btn btn-teal btn-sm"><i class="fa fa-file-import"></i> Import</button>
        </form>
    </div>

    <div class="card"><div class="table-wrap">
    <table class="mi-table">
        <thead><tr>
            <th>District</th><th>Region</th><th>Population</th><th>Schools (P / S)</th><th>Learners enrolled</th>
            <th>Internet</th><th>Electricity</th><th>Learners reached</th><th>Source</th><th>Actions</th>
        </tr></thead>
        <tbody>
        <?php if (!$districts): ?>
            <tr><td colspan="10"><div class="empty-state"><i class="fa fa-map-marked-alt"></i><h3>No districts yet</h3><p>Add districts one at a time or import them from a CSV file.</p></div></td></tr>
        <?php endif; ?>
        <?php foreach ($districts as $d): $r = $reach[$d['name']] ?? null; ?>
            <tr>
                <td><strong><?= h($d['name']) ?></strong><?php if ($d['sub_region'] !== ''): ?><div class="mi-muted"><?= h($d['sub_region']) ?></div><?php endif; ?></td>
                <td><?= h($d['region']) ?></td>
                <td><?= h(eco_format_indicator($d['population'], '')) ?></td>
                <td><?= h(eco_format_indicator($d['primary_schools'], '')) ?> / <?= h(eco_format_indicator($d['secondary_schools'], '')) ?></td>
                <td><?= h(eco_format_indicator($d['learners_enrolled'], '')) ?></td>
                <td><?= h(eco_format_indicator($d['internet_access'], '%')) ?></td>
                <td><?= h(eco_format_indicator($d['electricity_access'], '%')) ?></td>
                <td><?= $r ? number_format($r['learners']) . ' <span class="mi-muted">(' . (int)$r['ventures'] . ' venture' . ($r['ventures'] === 1 ? '' : 's') . ')</span>' : '—' ?></td>
                <td class="wrap"><span class="mi-muted"><?= h(trim($d['data_source'] . ($d['data_year'] ? ' (' . $d['data_year'] . ')' : ''))) ?: '—' ?></span></td>
                <td>
                    <div class="mi-actions">
                        <button type="button" class="btn btn-secondary btn-sm" onclick='editDistrict(<?= json_encode(array_merge($d, array_intersect_key($latestYear[(int)$d['id']] ?? [], $figureKeys)), $json) ?>)'><i class="fa fa-edit"></i></button>
                        <form method="POST" action="includes/process-market-intelligence.php" onsubmit="return confirm('Delete this district?')">
                            <input type="hidden" name="action" value="delete_district">
                            <input type="hidden" name="id" value="<?= (int)$d['id'] ?>">
                            <button type="submit" class="btn btn-danger btn-sm" aria-label="Delete district"><i class="fa fa-trash"></i></button>
                        </form>
                    </div>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div></div>
</div>

<!-- DATA BY YEAR -->
<div id="tab_years" class="tab-content <?= $tab === 'years' ? 'active' : '' ?>">
    <div class="mi-help">
        New and changed figures wait here until someone other than the person who entered them compares them with the source and verifies them.
        The website shows the newest verified year of each district. Figures that were already online before this step was added stay online and are marked as not yet verified.
    </div>
    <div class="filter-bar">
        <form class="mi-import" method="POST" action="includes/process-market-intelligence.php">
            <input type="hidden" name="action" value="save_licence">
            <label for="licence"><strong>Open data licence</strong></label>
            <select name="licence" id="licence" class="form-control" style="width:auto">
                <option value="">Not chosen: downloads are off</option>
                <?php foreach (ECO_OPEN_DATA_LICENCES as $name => $url): ?><option value="<?= h($name) ?>" <?= $licence === $name ? 'selected' : '' ?>><?= h($name) ?></option><?php endforeach; ?>
            </select>
            <button type="submit" class="btn btn-secondary btn-sm"><i class="fa fa-save"></i> Save</button>
        </form>
        <?php if ($pending): ?>
        <form class="mi-import" method="POST" action="includes/process-market-intelligence.php" onsubmit="return confirm('Have you compared these figures with their source? They will be published.')">
            <input type="hidden" name="action" value="verify_all_years">
            <select name="data_year" class="form-control" style="width:auto" aria-label="Year to verify">
                <?php foreach ($pending as $yr => $n): ?><option value="<?= (int)$yr ?>"><?= (int)$yr ?> (<?= (int)$n ?> to verify)</option><?php endforeach; ?>
            </select>
            <button type="submit" class="btn btn-teal btn-sm"><i class="fa fa-check"></i> Verify all for this year</button>
        </form>
        <?php endif; ?>
    </div>
    <div class="card"><div class="table-wrap">
    <table class="mi-table">
        <thead><tr><th>District</th><th>Year</th>
            <?php foreach (ECO_DISTRICT_INDICATORS as [$label]): ?><th><?= h($label) ?></th><?php endforeach; ?>
            <th>Source</th><th>Status</th><th>Actions</th></tr></thead>
        <tbody>
        <?php if (!$years): ?>
            <tr><td colspan="14"><div class="empty-state"><i class="fa fa-calendar-check"></i><h3>No yearly figures yet</h3><p>Add figures to a district, or import a CSV file.</p></div></td></tr>
        <?php endif; ?>
        <?php foreach ($years as $y): ?>
            <tr>
                <td><strong><?= h($y['district']) ?></strong></td>
                <td><?= (int)$y['data_year'] ?></td>
                <?php foreach (ECO_DISTRICT_INDICATORS as $k => [$label, $unit]): ?><td><?= h(eco_format_indicator($y[$k], $unit)) ?></td><?php endforeach; ?>
                <td class="wrap"><span class="mi-muted"><?= h($y['data_source']) ?></span></td>
                <td>
                    <span class="badge <?= $y['status'] === 'verified' ? 'badge-success' : 'badge-warning' ?>"><?= $y['status'] === 'verified' ? 'Verified' : 'Not verified' ?></span>
                    <div class="mi-muted"><?= h($y['status'] === 'verified' ? 'by ' . ($y['verified_name'] ?: 'unknown') : ($y['entered_name'] ? 'entered by ' . $y['entered_name'] : 'entered before this step')) ?></div>
                </td>
                <td>
                    <div class="mi-actions">
                        <?php if ($y['status'] !== 'verified'): ?>
                        <form method="POST" action="includes/process-market-intelligence.php">
                            <input type="hidden" name="action" value="verify_year"><input type="hidden" name="id" value="<?= (int)$y['id'] ?>">
                            <button type="submit" class="btn btn-secondary btn-sm" title="Verify"><i class="fa fa-check"></i></button>
                        </form>
                        <?php endif; ?>
                        <form method="POST" action="includes/process-market-intelligence.php" onsubmit="return confirm('Delete the figures for this year?')">
                            <input type="hidden" name="action" value="delete_year"><input type="hidden" name="id" value="<?= (int)$y['id'] ?>">
                            <button type="submit" class="btn btn-danger btn-sm" title="Delete"><i class="fa fa-trash"></i></button>
                        </form>
                    </div>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div></div>
</div>

<!-- INSIGHTS -->
<div id="tab_insights" class="tab-content <?= $tab === 'insights' ? 'active' : '' ?>">
    <div class="card"><div class="table-wrap">
    <table class="mi-table">
        <thead><tr><th>Title</th><th>Category</th><th>Area</th><th>Published</th><th>Status</th><th>Actions</th></tr></thead>
        <tbody>
        <?php if (!$insights): ?>
            <tr><td colspan="6"><div class="empty-state"><i class="fa fa-lightbulb"></i><h3>No insights yet</h3><p>Publish market reports, policy changes, funding news and data briefs for ventures.</p></div></td></tr>
        <?php endif; ?>
        <?php foreach ($insights as $i): ?>
            <tr>
                <td class="wrap"><strong><?= h($i['title']) ?></strong><div class="mi-muted"><?= h(eco_excerpt($i['summary'], 90)) ?></div></td>
                <td><span class="badge badge-info"><?= h($i['category']) ?></span></td>
                <td><?= h($i['district_name'] ?: ($i['region'] ?: 'National')) ?></td>
                <td><?= h($i['published_on'] ? date('j M Y', strtotime($i['published_on'])) : '—') ?></td>
                <td><span class="badge <?= $i['status'] === 'published' ? 'badge-success' : 'badge-gray' ?>"><?= h(ucfirst($i['status'])) ?></span></td>
                <td>
                    <div class="mi-actions">
                        <button type="button" class="btn btn-secondary btn-sm" onclick='editInsight(<?= json_encode($i, $json) ?>)'><i class="fa fa-edit"></i></button>
                        <form method="POST" action="includes/process-market-intelligence.php" onsubmit="return confirm('Delete this insight?')">
                            <input type="hidden" name="action" value="delete_insight">
                            <input type="hidden" name="id" value="<?= (int)$i['id'] ?>">
                            <button type="submit" class="btn btn-danger btn-sm" aria-label="Delete insight"><i class="fa fa-trash"></i></button>
                        </form>
                    </div>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div></div>
</div>

</div>
</div>

<!-- District modal -->
<div class="modal-overlay" id="districtModal">
<div class="modal modal-wide">
    <div class="modal-header">
        <h2 class="modal-title" id="districtTitle">Add District</h2>
        <button type="button" class="modal-close" onclick="closeModals()">×</button>
    </div>
    <form method="POST" action="includes/process-market-intelligence.php">
        <input type="hidden" name="action" value="save_district">
        <input type="hidden" name="id" id="d_id">
        <div class="modal-body">
            <div class="form-grid form-grid-3">
                <div class="form-group"><label>District <span class="req">*</span></label><input placeholder="e.g. Gulu" data-form-tab="District" type="text" name="name" id="d_name" class="form-control" maxlength="120" required></div>
                <div class="form-group"><label>Region <span class="req">*</span></label>
                    <select name="region" id="d_region" class="form-control" required>
                        <option value="">Select…</option>
                        <?php foreach (ECO_REGIONS as $r): ?><option value="<?= h($r) ?>"><?= h($r) ?></option><?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group"><label>Sub-region</label><input type="text" name="sub_region" id="d_sub_region" class="form-control" maxlength="80" placeholder="e.g. Acholi, Busoga"></div>
                <?php foreach (ECO_DISTRICT_INDICATORS as $k => [$label, $unit]): ?>
                    <div class="form-group"><label><?= h($label) ?><?= $unit === '%' ? ' (%)' : '' ?></label>
                        <input placeholder="<?= $unit === '%' ? '0 to 100' : 'e.g. 120' ?>" type="number"<?= ['primary_schools' => ' data-form-tab="Education"', 'internet_access' => ' data-form-tab="Connectivity"'][$k] ?? '' ?> name="<?= h($k) ?>" id="d_<?= h($k) ?>" class="form-control" min="0" <?= $unit === '%' ? 'max="100" step="0.1"' : 'step="1"' ?>></div>
                <?php endforeach; ?>
                <div class="form-group"><label>Data source</label><input data-form-tab="Source" type="text" name="data_source" id="d_data_source" class="form-control" maxlength="255" placeholder="e.g. UBOS Census"></div>
                <div class="form-group"><label>Data year</label><input placeholder="e.g. 2024" type="number" name="data_year" id="d_data_year" class="form-control" min="1990" max="<?= (int)date('Y') + 1 ?>"></div>
            </div>
            <p class="mi-muted">Figures need a data source and a data year. Change the year to add a new year next to the older ones.</p>
            <div class="form-group"><label>Notes for ventures</label><textarea name="notes" id="d_notes" class="form-control" rows="3" placeholder="Context, market characteristics, distribution channels, key partners…"></textarea></div>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn btn-secondary" onclick="closeModals()">Cancel</button>
            <button type="submit" class="btn btn-primary"><i class="fa fa-save"></i> Save District</button>
        </div>
    </form>
</div>
</div>

<!-- Insight modal -->
<div class="modal-overlay" id="insightModal">
<div class="modal modal-wide">
    <div class="modal-header">
        <h2 class="modal-title" id="insightTitle">Add Insight</h2>
        <button type="button" class="modal-close" onclick="closeModals()">×</button>
    </div>
    <form method="POST" action="includes/process-market-intelligence.php">
        <input type="hidden" name="action" value="save_insight">
        <input type="hidden" name="id" id="i_id">
        <div class="modal-body">
            <div class="form-grid">
                <div class="form-group"><label>Title <span class="req">*</span></label><input placeholder="e.g. Internet access in northern schools" data-form-tab="Insight" type="text" name="title" id="i_title" class="form-control" maxlength="255" required></div>
                <div class="form-grid form-grid-3">
                    <div class="form-group"><label>Category</label>
                        <select name="category" id="i_category" class="form-control">
                            <?php foreach (ECO_INSIGHT_CATEGORIES as $c): ?><option value="<?= h($c) ?>"><?= h($c) ?></option><?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group"><label>Region</label>
                        <select name="region" id="i_region" class="form-control">
                            <option value="">National</option>
                            <?php foreach (ECO_REGIONS as $r): ?><option value="<?= h($r) ?>"><?= h($r) ?></option><?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group"><label>District</label>
                        <select name="district_id" id="i_district_id" class="form-control">
                            <option value="">— Any —</option>
                            <?php foreach ($districtNames as $did => $dname): ?><option value="<?= (int)$did ?>"><?= h($dname) ?></option><?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <div class="form-group"><label>Summary</label><textarea name="summary" id="i_summary" class="form-control" rows="2" placeholder="One or two sentences shown on the card."></textarea></div>
                <div class="form-group"><label>Full text</label><textarea placeholder="Full text of the insight" data-form-tab="Full text" name="body" id="i_body" class="form-control" rows="7"></textarea></div>
                <div class="form-grid form-grid-2">
                    <div class="form-group"><label>Source name</label><input placeholder="e.g. UBOS" data-form-tab="Source &amp; publishing" type="text" name="source_name" id="i_source_name" class="form-control" maxlength="255"></div>
                    <div class="form-group"><label>Source link</label><input type="url" name="source_url" id="i_source_url" class="form-control" maxlength="500" placeholder="https://"></div>
                </div>
                <div class="form-grid form-grid-2">
                    <div class="form-group"><label>Published on</label><input type="date" name="published_on" id="i_published_on" class="form-control"></div>
                    <div class="form-group"><label>Status</label>
                        <select name="status" id="i_status" class="form-control"><option value="published">Published</option><option value="draft">Draft</option></select>
                    </div>
                </div>
            </div>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn btn-secondary" onclick="closeModals()">Cancel</button>
            <button type="submit" class="btn btn-primary"><i class="fa fa-save"></i> Save Insight</button>
        </div>
    </form>
</div>
</div>

<script>
document.getElementById('sidebarToggle')?.addEventListener('click', () => {
    document.getElementById('adminSidebar')?.classList.toggle('collapsed');
    document.getElementById('adminMain')?.classList.toggle('collapsed');
});

function setTab(id, btn) {
    document.querySelectorAll('.tab-btn').forEach(b => b.classList.remove('active'));
    document.querySelectorAll('.tab-content').forEach(c => c.classList.remove('active'));
    btn.classList.add('active');
    document.getElementById('tab_' + id).classList.add('active');
    const url = new URL(window.location.href);
    url.searchParams.set('tab', id);
    history.replaceState(null, '', url.toString());
}

const districtModal = document.getElementById('districtModal');
const insightModal = document.getElementById('insightModal');

function closeModals() {
    districtModal.classList.remove('open');
    insightModal.classList.remove('open');
}
[districtModal, insightModal].forEach(m => m.addEventListener('click', e => { if (e.target === m) closeModals(); }));

function fill(prefix, data) {
    Object.keys(data).forEach(k => {
        const el = document.getElementById(prefix + k);
        if (el) el.value = data[k] === null || data[k] === undefined ? '' : data[k];
    });
}

function openDistrict() {
    districtModal.querySelector('form').reset();
    document.getElementById('d_id').value = '';
    document.getElementById('districtTitle').textContent = 'Add District';
    districtModal.classList.add('open');
}

function editDistrict(d) {
    openDistrict();
    document.getElementById('districtTitle').textContent = 'Edit ' + d.name;
    fill('d_', d);
}

function openInsight() {
    insightModal.querySelector('form').reset();
    document.getElementById('i_id').value = '';
    document.getElementById('i_published_on').value = new Date().toISOString().slice(0, 10);
    document.getElementById('insightTitle').textContent = 'Add Insight';
    insightModal.classList.add('open');
}

function editInsight(i) {
    openInsight();
    document.getElementById('insightTitle').textContent = 'Edit Insight';
    fill('i_', i);
}
</script>
</body>
</html>
