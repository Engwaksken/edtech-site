<?php
require_once '../includes/config.php';
require_once 'includes/auth.php';
require_once __DIR__ . '/../includes/ecosystem.php';

$conn->set_charset('utf8mb4');
eco_ensure_schema($conn);
eco_register_admin_pages($conn);
eco_sync_organisations($conn);

$q    = trim((string)($_GET['q'] ?? ''));
$type = isset(ECO_ORG_TYPES[$_GET['type'] ?? '']) ? (string)$_GET['type'] : '';
$vis  = in_array($_GET['visibility'] ?? '', ['public', 'private'], true) ? (string)$_GET['visibility'] : '';

$all = $conn->query('SELECT * FROM eco_organisations ORDER BY status, name')->fetch_all(MYSQLI_ASSOC);
$rows = array_filter($all, static fn($o) => ($type === '' || $o['type'] === $type) && ($vis === '' || $o['visibility'] === $vis)
    && ($q === '' || mb_stripos($o['name'] . ' ' . $o['focus'] . ' ' . $o['location'], $q) !== false));
$active = array_filter($all, static fn($o) => $o['status'] === 'active');
$public = count(array_filter($active, static fn($o) => $o['visibility'] === 'public'));

$page_heading = 'Organisations';
$page_subtitle = 'The Ecosystem Directory: partners, investors, incubators, accelerators, government agencies and universities.';
$page_buttons = '<a class="btn btn-secondary" href="../directory" target="_blank" rel="noopener"><i class="fa fa-external-link-alt"></i> View directory</a>'
    . '<button type="button" class="btn btn-primary" data-ea-add><i class="fa fa-plus"></i> Add organisation</button>';
include 'includes/eco-page-top.php';
show_flash('organisations');
?>

<div class="ea-note">
    <strong>Public</strong> entries can be seen by anyone. <strong>Private</strong> entries are seen only by signed-in ventures, and new ones start private.
    Investors and partners arrive here from their own pages, where their name, website and logo are still edited. Contact details are never shown to signed-out visitors.
</div>

<form class="ea-filters" method="GET">
    <label>Search<input type="search" name="q" class="form-control" value="<?= h($q) ?>" placeholder="Name, focus or location"></label>
    <label>Type<select name="type" class="form-control"><option value="">All types</option>
        <?php foreach (ECO_ORG_TYPES as $k => [$one, $many]): ?><option value="<?= h($k) ?>" <?= $type === $k ? 'selected' : '' ?>><?= h($many) ?></option><?php endforeach; ?>
    </select></label>
    <label>Visibility<select name="visibility" class="form-control"><option value="">Any</option>
        <option value="public" <?= $vis === 'public' ? 'selected' : '' ?>>Public</option><option value="private" <?= $vis === 'private' ? 'selected' : '' ?>>Private</option>
    </select></label>
    <button type="submit" class="btn btn-primary"><i class="fa fa-filter"></i> Filter</button>
    <a class="btn btn-secondary" href="organisations">Clear</a>
    <span class="ea-muted"><?= count($active) ?> active, <?= $public ?> public</span>
</form>

<div class="card"><div class="table-wrap"><table>
    <thead><tr><th>Organisation</th><th>Type</th><th>Location</th><th>Visibility</th><th>Status</th><th>Managed on</th><th>Actions</th></tr></thead>
    <tbody>
    <?php if (!$rows): ?><tr><td colspan="7"><div class="empty-state"><i class="fa fa-sitemap"></i><h3>No organisations found</h3><p>Add one, or change the filters.</p></div></td></tr><?php endif; ?>
    <?php foreach ($rows as $o): $source = eco_org_source_label($o['source_table']); ?>
        <tr>
            <td class="ea-wrap"><strong><?= h($o['name']) ?></strong><?php if ($o['focus'] !== ''): ?><div class="ea-muted"><?= h(truncate($o['focus'], 80)) ?></div><?php endif; ?></td>
            <td><span class="badge badge-info"><?= h(eco_org_type_label($o['type'])) ?></span></td>
            <td><?= h($o['location'] ?: '—') ?></td>
            <td><span class="badge <?= $o['visibility'] === 'public' ? 'badge-success' : 'badge-gray' ?>"><?= h(ucfirst($o['visibility'])) ?></span></td>
            <td><?= h(ucfirst($o['status'])) ?></td>
            <td class="ea-muted"><?= h($source ?: 'This page') ?></td>
            <td><div class="tbl-actions">
                <button type="button" class="btn btn-secondary btn-sm" title="Edit" data-ea-edit="<?= h(json_encode($o)) ?>"><i class="fa fa-edit"></i></button>
                <form method="POST" action="includes/process-organisations.php">
                    <input type="hidden" name="action" value="toggle_visibility"><input type="hidden" name="id" value="<?= (int)$o['id'] ?>">
                    <button type="submit" class="btn btn-secondary btn-sm" title="<?= $o['visibility'] === 'public' ? 'Make private' : 'Make public' ?>"><i class="fa <?= $o['visibility'] === 'public' ? 'fa-lock' : 'fa-globe-africa' ?>"></i></button>
                </form>
                <?php if (!$source): ?>
                <form method="POST" action="includes/process-organisations.php" onsubmit="return confirm('Delete this organisation?')">
                    <input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int)$o['id'] ?>">
                    <button type="submit" class="btn btn-danger btn-sm" title="Delete"><i class="fa fa-trash"></i></button>
                </form>
                <?php endif; ?>
            </div></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table></div></div>

<div class="modal-overlay" id="eaModal" data-noun="organisation"><div class="modal ea-modal" role="dialog" aria-modal="true" aria-labelledby="eaTitle">
    <div class="modal-header"><h2 class="modal-title" id="eaTitle">Add organisation</h2><button type="button" class="modal-close" data-ea-close aria-label="Close">×</button></div>
    <form method="POST" action="includes/process-organisations.php">
        <input type="hidden" name="action" value="save"><input type="hidden" name="id">
        <div class="modal-body">
            <p class="ea-note" data-locked-note hidden>Name, website, focus and location come from this organisation's own page and are edited there.</p>
            <div class="form-grid form-grid-2">
                <div class="form-group"><label for="o_name">Name <span class="req">*</span></label><input placeholder="e.g. Savannah Education Trust" data-form-tab="Organisation" id="o_name" name="name" class="form-control" maxlength="190" required data-locked></div>
                <div class="form-group"><label for="o_type">Type <span class="req">*</span></label><select id="o_type" name="type" class="form-control" required><option value="">Select…</option>
                    <?php foreach (ECO_ORG_TYPES as $k => [$one]): ?><option value="<?= h($k) ?>"><?= h($one) ?></option><?php endforeach; ?></select></div>
                <div class="form-group"><label for="o_website">Website</label><input id="o_website" type="url" name="website" class="form-control" maxlength="500" placeholder="https://" data-locked></div>
                <div class="form-group"><label for="o_location">Location</label><input placeholder="e.g. Kampala, Uganda" id="o_location" name="location" class="form-control" maxlength="190" data-locked></div>
                <div class="form-group"><label for="o_focus">Focus areas</label><input id="o_focus" name="focus" class="form-control" maxlength="255" placeholder="e.g. Early learning, teacher training" data-locked></div>
                <div class="form-group"><label for="o_email">Contact email</label><input placeholder="contact@example.org" data-form-tab="Contact &amp; visibility" id="o_email" type="email" name="email" class="form-control" maxlength="190"></div>
                <div class="form-group"><label for="o_phone">Contact phone</label><input placeholder="e.g. +256 700 123456" id="o_phone" name="phone" class="form-control" maxlength="60"></div>
                <div class="form-group"><label for="o_visibility">Visibility</label><select id="o_visibility" name="visibility" class="form-control"><option value="private">Private: signed-in ventures</option><option value="public">Public: everyone</option></select></div>
            </div>
            <div class="form-group"><label for="o_description">Description</label><textarea placeholder="What the organisation does and who it supports" id="o_description" name="description" class="form-control" rows="4"></textarea></div>
        </div>
        <div class="modal-footer"><button type="button" class="btn btn-secondary" data-ea-close>Cancel</button><button type="submit" class="btn btn-primary"><i class="fa fa-save"></i> Save</button></div>
    </form>
</div></div>
<?php include 'includes/eco-page-bottom.php'; ?>
