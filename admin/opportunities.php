<?php
require_once '../includes/config.php';
require_once 'includes/auth.php';
require_once __DIR__ . '/../includes/ecosystem.php';

$conn->set_charset('utf8mb4');
eco_ensure_schema($conn);
eco_register_admin_pages($conn);
eco_sync_organisations($conn);

$q     = trim((string)($_GET['q'] ?? ''));
$type  = isset(ECO_OPPORTUNITY_TYPES[$_GET['type'] ?? '']) ? (string)$_GET['type'] : '';
$today = date('Y-m-d');
$states = ['open' => ['Open', 'badge-success'], 'draft' => ['Draft', 'badge-gray'], 'expired' => ['Deadline passed', 'badge-warning'], 'closed' => ['Closed', 'badge-gray']];
$state = isset($states[$_GET['state'] ?? '']) ? (string)$_GET['state'] : '';

$all = $conn->query('SELECT p.*, COALESCE(o.name, p.organisation_name) AS org FROM eco_opportunities p LEFT JOIN eco_organisations o ON o.id = p.organisation_id ORDER BY p.deadline DESC, p.id DESC')->fetch_all(MYSQLI_ASSOC);
foreach ($all as &$row) {
    $row['state'] = $row['status'] !== 'published' ? $row['status'] : ($row['deadline'] < $today ? 'expired' : 'open');
}
unset($row);
$counts = array_count_values(array_column($all, 'state'));
$rows = array_filter($all, static fn($r) => ($type === '' || $r['type'] === $type) && ($state === '' || $r['state'] === $state)
    && ($q === '' || mb_stripos($r['title'] . ' ' . $r['org'], $q) !== false));
$orgs = $conn->query("SELECT id, name FROM eco_organisations WHERE status = 'active' ORDER BY name")->fetch_all(MYSQLI_ASSOC);

$page_heading = 'Opportunities';
$page_subtitle = 'Funding, tenders, events and challenges shown on the public Opportunities Board.';
$page_buttons = '<a class="btn btn-secondary" href="../opportunities" target="_blank" rel="noopener"><i class="fa fa-external-link-alt"></i> View board</a>'
    . '<button type="button" class="btn btn-primary" data-ea-add><i class="fa fa-plus"></i> Add opportunity</button>';
include 'includes/eco-page-top.php';
show_flash('opportunities');
?>

<div class="ea-note">A published opportunity leaves the public board by itself the day after its deadline. It stays here, and you can publish it again with a new deadline.</div>

<form class="ea-filters" method="GET">
    <label>Search<input type="search" name="q" class="form-control" value="<?= h($q) ?>" placeholder="Title or organisation"></label>
    <label>Type<select name="type" class="form-control"><option value="">All types</option>
        <?php foreach (ECO_OPPORTUNITY_TYPES as $k => [$l]): ?><option value="<?= h($k) ?>" <?= $type === $k ? 'selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?>
    </select></label>
    <label>Status<select name="state" class="form-control"><option value="">Any</option>
        <?php foreach ($states as $k => [$l]): ?><option value="<?= h($k) ?>" <?= $state === $k ? 'selected' : '' ?>><?= h($l) ?> (<?= (int)($counts[$k] ?? 0) ?>)</option><?php endforeach; ?>
    </select></label>
    <button type="submit" class="btn btn-primary"><i class="fa fa-filter"></i> Filter</button>
    <a class="btn btn-secondary" href="opportunities">Clear</a>
</form>

<div class="card"><div class="table-wrap"><table>
    <thead><tr><th>Opportunity</th><th>Type</th><th>Organisation</th><th>Deadline</th><th>Status</th><th>Actions</th></tr></thead>
    <tbody>
    <?php if (!$rows): ?><tr><td colspan="6"><div class="empty-state"><i class="fa fa-bullhorn"></i><h3>No opportunities found</h3><p>Add one, or change the filters.</p></div></td></tr><?php endif; ?>
    <?php foreach ($rows as $r): ?>
        <tr>
            <td class="ea-wrap"><strong><?= h($r['title']) ?></strong><?php if ($r['amount'] !== ''): ?><div class="ea-muted"><?= h($r['amount']) ?></div><?php endif; ?></td>
            <td><span class="badge badge-info"><?= h(ECO_OPPORTUNITY_TYPES[$r['type']][0] ?? $r['type']) ?></span></td>
            <td><?= h($r['org'] ?: '—') ?></td>
            <td class="ea-nowrap"><?= h(date('j M Y', strtotime($r['deadline']))) ?></td>
            <td><span class="badge <?= h($states[$r['state']][1]) ?>"><?= h($states[$r['state']][0]) ?></span></td>
            <td><div class="tbl-actions">
                <button type="button" class="btn btn-secondary btn-sm" title="Edit" data-ea-edit="<?= h(json_encode($r)) ?>"><i class="fa fa-edit"></i></button>
                <form method="POST" action="includes/process-opportunities.php" onsubmit="return confirm('Delete this opportunity?')">
                    <input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                    <button type="submit" class="btn btn-danger btn-sm" title="Delete"><i class="fa fa-trash"></i></button>
                </form>
            </div></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table></div></div>

<div class="modal-overlay" id="eaModal" data-noun="opportunity"><div class="modal ea-modal" role="dialog" aria-modal="true" aria-labelledby="eaTitle">
    <div class="modal-header"><h2 class="modal-title" id="eaTitle">Add opportunity</h2><button type="button" class="modal-close" data-ea-close aria-label="Close">×</button></div>
    <form method="POST" action="includes/process-opportunities.php">
        <input type="hidden" name="action" value="save"><input type="hidden" name="id">
        <div class="modal-body">
            <div class="form-group"><label for="p_title">Title <span class="req">*</span></label><input placeholder="e.g. EdTech Innovation Grant 2027" data-form-tab="Opportunity" id="p_title" name="title" class="form-control" maxlength="255" required></div>
            <div class="form-grid form-grid-2">
                <div class="form-group"><label for="p_type">Type <span class="req">*</span></label><select id="p_type" name="type" class="form-control" required><option value="">Select…</option>
                    <?php foreach (ECO_OPPORTUNITY_TYPES as $k => [$l]): ?><option value="<?= h($k) ?>"><?= h($l) ?></option><?php endforeach; ?></select></div>
                <div class="form-group"><label for="p_deadline">Deadline <span class="req">*</span></label><input id="p_deadline" type="date" name="deadline" class="form-control" required></div>
                <div class="form-group"><label for="p_org">Organisation in the directory</label><select id="p_org" name="organisation_id" class="form-control"><option value="">Not listed</option>
                    <?php foreach ($orgs as $o): ?><option value="<?= (int)$o['id'] ?>"><?= h($o['name']) ?></option><?php endforeach; ?></select></div>
                <div class="form-group"><label for="p_orgname">Or type its name</label><input placeholder="Type the name if it is not listed" id="p_orgname" name="organisation_name" class="form-control" maxlength="190"></div>
                <div class="form-group"><label for="p_link">Link to apply or read more <span class="req">*</span></label><input id="p_link" type="url" name="link" class="form-control" maxlength="500" placeholder="https://" required></div>
                <div class="form-group"><label for="p_amount">Amount or value</label><input id="p_amount" name="amount" class="form-control" maxlength="120" placeholder="e.g. Up to UGX 50 million"></div>
                <div class="form-group"><label for="p_location">Location</label><input id="p_location" name="location" class="form-control" maxlength="190" placeholder="e.g. Kampala, Online"></div>
                <div class="form-group"><label for="p_status">Status</label><select id="p_status" name="status" class="form-control"><option value="draft">Draft</option><option value="published">Published</option><option value="closed">Closed</option></select></div>
            </div>
            <div class="form-group"><label for="p_summary">Summary</label><textarea placeholder="Two or three sentences on what is offered" data-form-tab="Description" id="p_summary" name="summary" class="form-control" rows="3"></textarea></div>
            <div class="form-group"><label for="p_eligibility">Who can apply</label><textarea placeholder="e.g. Ugandan EdTech ventures with a working product" id="p_eligibility" name="eligibility" class="form-control" rows="2"></textarea></div>
        </div>
        <div class="modal-footer"><button type="button" class="btn btn-secondary" data-ea-close>Cancel</button><button type="submit" class="btn btn-primary"><i class="fa fa-save"></i> Save</button></div>
    </form>
</div></div>
<?php include 'includes/eco-page-bottom.php'; ?>
