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

$page_title  = 'Expert Directory';
$current_nav = 'experts';
$venture_id  = (int)$_SESSION['venture_id'];
$view        = ($_GET['view'] ?? '') === 'requests' ? 'requests' : 'directory';

$cssVer = @filemtime(__DIR__ . '/assets/css/ecosystem.css') ?: 1;
$portal_extra_head = '<link rel="stylesheet" href="' . eco_h((defined('SITE_URL') ? rtrim(SITE_URL, '/') : '') . '/assets/css/ecosystem.css?v=' . $cssVer) . '">';

/* Venture + cohort (layout.php also loads this; we need cohort for assignments) */
$stmt = $conn->prepare('SELECT * FROM ventures WHERE id = ? LIMIT 1');
$stmt->bind_param('i', $venture_id);
$stmt->execute();
$VENTURE = $stmt->get_result()->fetch_assoc() ?: [];
$stmt->close();
$cohort_id = (int)($VENTURE['cohort_id'] ?? 0);

/* Filters */
$q         = trim((string)($_GET['q'] ?? ''));
$expertise = array_key_exists($_GET['expertise'] ?? '', ECO_EXPERTISE) ? (string)$_GET['expertise'] : '';
$type      = array_key_exists($_GET['type'] ?? '', ECO_EXPERT_TYPES) ? (string)$_GET['type'] : '';
$district  = trim((string)($_GET['district'] ?? ''));

$where  = ["m.status = 'active'", 'm.directory_visible = 1'];
$params = [];
$types  = '';
if ($q !== '') {
    $where[] = '(m.full_name LIKE ? OR m.organisation LIKE ? OR m.job_title LIKE ? OR m.bio LIKE ? OR m.industries LIKE ?)';
    $like = '%' . $q . '%';
    array_push($params, $like, $like, $like, $like, $like);
    $types .= 'sssss';
}
if ($expertise !== '') {
    $where[] = 'FIND_IN_SET(?, m.expertise)';
    $params[] = $expertise;
    $types .= 's';
}
if ($type !== '') {
    $where[] = 'm.expert_type = ?';
    $params[] = $type;
    $types .= 's';
}
if ($district !== '') {
    $where[] = '(m.district = ? OR m.location LIKE ?)';
    array_push($params, $district, '%' . $district . '%');
    $types .= 'ss';
}

$sql = '
    SELECT m.id, m.full_name, m.job_title, m.organisation, m.photo, m.bio, m.expertise, m.industries,
           m.location, m.district, m.expert_type, m.linkedin_url, m.is_featured,
           EXISTS(
               SELECT 1 FROM mentor_assignments ma
               WHERE ma.mentor_id = m.id AND (ma.venture_id = ? OR (ma.venture_id IS NULL AND ma.cohort_id = ?))
           ) AS is_assigned
    FROM mentors m
    WHERE ' . implode(' AND ', $where) . '
    ORDER BY m.is_featured DESC, m.full_name ASC';

$experts = [];
$stmt = $conn->prepare($sql);
if ($stmt) {
    $bindTypes = 'ii' . $types;
    $bindVals = array_merge([$venture_id, $cohort_id], $params);
    $stmt->bind_param($bindTypes, ...$bindVals);
    $stmt->execute();
    $experts = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
}

/* District options: configured districts plus any used on expert profiles */
$districtOptions = eco_district_names($conn);
$res = $conn->query("SELECT DISTINCT district FROM mentors WHERE district <> '' AND status = 'active'");
while ($res && ($r = $res->fetch_row())) {
    $districtOptions[] = (string)$r[0];
}
$districtOptions = array_values(array_unique($districtOptions));
sort($districtOptions, SORT_NATURAL | SORT_FLAG_CASE);

/* My requests */
$requests = [];
$stmt = $conn->prepare('
    SELECT r.*, m.full_name, m.organisation, m.expert_type
    FROM eco_expert_requests r
    JOIN mentors m ON m.id = r.mentor_id
    WHERE r.venture_id = ?
    ORDER BY r.created_at DESC
');
$stmt->bind_param('i', $venture_id);
$stmt->execute();
$requests = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();
$pendingByMentor = [];
foreach ($requests as $r) {
    if ($r['status'] === 'pending') {
        $pendingByMentor[(int)$r['mentor_id']] = true;
    }
}

$modes = ['any' => 'No preference', 'virtual' => 'Virtual (video call)', 'in_person' => 'In person', 'phone' => 'Phone'];

function eco_initials(string $name): string
{
    $parts = preg_split('/\s+/', trim($name)) ?: [];
    $a = $parts[0] ?? '';
    $b = $parts[1] ?? $a;
    return strtoupper(substr($a, 0, 1) . substr($b, 0, 1));
}

include 'layout.php';
?>

<div class="eco-head">
    <div>
        <h2>Expert Directory</h2>
        <p>Find mentors, consultants and subject experts across Uganda by skill and district, then request support. The expert (or the programme team) responds and you are emailed when they accept. There is no cost to ventures.</p>
    </div>
</div>

<div class="eco-subnav filter-chips">
    <a class="filter-chip <?= $view === 'directory' ? 'active' : '' ?>" href="experts"><i class="fa fa-search"></i> Browse experts</a>
    <a class="filter-chip <?= $view === 'requests' ? 'active' : '' ?>" href="experts?view=requests"><i class="fa fa-inbox"></i> My requests (<?= count($requests) ?>)</a>
</div>

<?php if ($view === 'directory'): ?>

<form class="eco-toolbar" method="GET" action="experts" role="search">
    <div class="form-group grow">
        <label class="form-label" for="expQ">Search</label>
        <input id="expQ" type="search" name="q" class="form-control" value="<?= eco_h($q) ?>" placeholder="Name, organisation, industry…">
    </div>
    <div class="form-group">
        <label class="form-label" for="expSkill">Expertise</label>
        <select id="expSkill" name="expertise" class="form-control">
            <option value="">All expertise</option>
            <?php foreach (ECO_EXPERTISE as $k => $v): ?><option value="<?= eco_h($k) ?>" <?= $expertise === $k ? 'selected' : '' ?>><?= eco_h($v) ?></option><?php endforeach; ?>
        </select>
    </div>
    <div class="form-group">
        <label class="form-label" for="expDistrict">District</label>
        <select id="expDistrict" name="district" class="form-control">
            <option value="">All districts</option>
            <?php foreach ($districtOptions as $d): ?><option value="<?= eco_h($d) ?>" <?= $district === $d ? 'selected' : '' ?>><?= eco_h($d) ?></option><?php endforeach; ?>
        </select>
    </div>
    <div class="form-group">
        <label class="form-label" for="expType">Type</label>
        <select id="expType" name="type" class="form-control">
            <option value="">All types</option>
            <?php foreach (ECO_EXPERT_TYPES as $k => $v): ?><option value="<?= eco_h($k) ?>" <?= $type === $k ? 'selected' : '' ?>><?= eco_h($v) ?></option><?php endforeach; ?>
        </select>
    </div>
    <div class="eco-toolbar-actions">
        <button type="submit" class="btn btn-primary"><i class="fa fa-filter"></i> Filter</button>
        <?php if ($q !== '' || $expertise !== '' || $district !== '' || $type !== ''): ?>
            <a href="experts" class="btn btn-outline">Clear</a>
        <?php endif; ?>
    </div>
</form>

<p class="eco-count"><?= count($experts) ?> expert<?= count($experts) === 1 ? '' : 's' ?> found</p>

<?php if (!$experts): ?>
    <div class="mentor-empty-state">
        <i class="fa fa-user-tie"></i>
        <h3>No experts match these filters</h3>
        <p>Try another skill or district, or clear the filters.</p>
    </div>
<?php else: ?>
    <div class="mentor-grid">
    <?php foreach ($experts as $m):
        $mid = (int)$m['id'];
        $name = (string)$m['full_name'];
        $photo = trim((string)$m['photo']);
        $skills = array_filter(array_map('trim', explode(',', (string)$m['expertise'])));
        $where = $m['district'] !== '' ? $m['district'] : $m['location'];
        $etype = (string)($m['expert_type'] ?: 'mentor');
    ?>
        <div class="mentor-card">
            <div class="mentor-card-hero"></div>
            <div class="mentor-card-body">
                <div class="mentor-avatar-wrap">
                    <?php if ($photo !== ''): ?>
                        <img src="<?= eco_h(rtrim(SITE_URL, '/') . '/' . ltrim($photo, '/')) ?>" class="m-photo" alt="">
                    <?php else: ?>
                        <div class="m-initials" aria-hidden="true"><?= eco_h(eco_initials($name)) ?></div>
                    <?php endif; ?>
                    <div class="mentor-main-info">
                        <div class="m-name"><?= eco_h($name) ?><?php if (!empty($m['is_featured'])): ?> <i class="fa fa-star m-featured-star" title="Featured"></i><?php endif; ?></div>
                        <div class="m-role"><?= eco_h($m['job_title']) ?><?= $m['organisation'] !== '' && $m['organisation'] !== null ? ' · ' . eco_h($m['organisation']) : '' ?></div>
                        <span class="eco-type-badge <?= eco_h($etype) ?>"><?= eco_h(eco_expert_type_label($etype)) ?></span>
                        <?php if ((int)$m['is_assigned'] === 1): ?><div class="eco-assigned"><i class="fa fa-check-circle"></i> Assigned to your venture</div><?php endif; ?>
                    </div>
                </div>

                <?php if (!empty($m['bio'])): ?><p class="m-bio"><?= eco_h(eco_excerpt($m['bio'], 150)) ?></p><?php endif; ?>

                <?php if ($skills): ?>
                    <div class="m-tags">
                        <?php foreach (array_slice($skills, 0, 5) as $s): ?><span class="m-tag"><?= eco_h(ECO_EXPERTISE[$s] ?? $s) ?></span><?php endforeach; ?>
                    </div>
                <?php endif; ?>

                <?php if ($where || !empty($m['linkedin_url'])): ?>
                    <div class="mentor-links-row">
                        <?php if ($where): ?><span><i class="fa fa-map-marker-alt"></i> <?= eco_h($where) ?></span><?php endif; ?>
                        <?php if (eco_safe_url((string)$m['linkedin_url']) !== ''): ?>
                            <a href="<?= eco_h($m['linkedin_url']) ?>" target="_blank" rel="noopener"><i class="fab fa-linkedin"></i> LinkedIn</a>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
            </div>

            <div class="m-card-footer">
                <?php if ((int)$m['is_assigned'] === 1): ?>
                    <a href="mentors" class="btn btn-primary"><i class="fa fa-calendar-plus"></i> Book a session</a>
                <?php elseif (isset($pendingByMentor[$mid])): ?>
                    <a href="experts?view=requests" class="btn btn-outline"><i class="fa fa-clock"></i> Request pending</a>
                <?php else: ?>
                    <button type="button" class="btn btn-primary eco-req-btn" data-id="<?= $mid ?>" data-name="<?= eco_h($name) ?>"><i class="fa fa-hands-helping"></i> Request support</button>
                <?php endif; ?>
            </div>
        </div>
    <?php endforeach; ?>
    </div>
<?php endif; ?>

<div class="vp-modal-overlay" id="ecoReqModal">
    <div class="vp-modal" role="dialog" aria-modal="true" aria-labelledby="ecoReqTitle">
        <div class="vp-modal-header">
            <div class="vp-modal-title" id="ecoReqTitle">Request support</div>
            <button type="button" class="vp-modal-close" data-close aria-label="Close">&times;</button>
        </div>
        <form method="POST" action="includes/process-ecosystem.php">
            <input type="hidden" name="action" value="request_expert">
            <input type="hidden" name="mentor_id" id="ecoReqMentor">
            <div class="vp-modal-body">
                <div class="form-group">
                    <label class="form-label" for="ecoReqTopic">Area of support</label>
                    <select name="topic" id="ecoReqTopic" class="form-control">
                        <option value="">General</option>
                        <?php foreach (ECO_EXPERTISE as $k => $v): ?><option value="<?= eco_h($k) ?>" <?= $expertise === $k ? 'selected' : '' ?>><?= eco_h($v) ?></option><?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label class="form-label" for="ecoReqMsg">What do you need help with? <span class="req">*</span></label>
                    <textarea name="message" id="ecoReqMsg" class="form-control" rows="5" maxlength="2000" required placeholder="Describe the challenge, what you have tried, and what a good outcome looks like."></textarea>
                </div>
                <div class="form-group">
                    <label class="form-label" for="ecoReqMode">Preferred way to meet</label>
                    <select name="preferred_mode" id="ecoReqMode" class="form-control">
                        <?php foreach ($modes as $k => $v): ?><option value="<?= eco_h($k) ?>"><?= eco_h($v) ?></option><?php endforeach; ?>
                    </select>
                </div>
            </div>
            <div class="vp-modal-footer">
                <button type="button" class="btn btn-outline" data-close>Cancel</button>
                <button type="submit" class="btn btn-primary"><i class="fa fa-paper-plane"></i> Send request</button>
            </div>
        </form>
    </div>
</div>

<script>
(function () {
    const modal = document.getElementById('ecoReqModal');
    if (!modal) return;
    const close = () => modal.classList.remove('open');
    document.querySelectorAll('.eco-req-btn').forEach(btn => btn.addEventListener('click', () => {
        document.getElementById('ecoReqMentor').value = btn.dataset.id;
        document.getElementById('ecoReqTitle').textContent = 'Request support from ' + btn.dataset.name;
        modal.classList.add('open');
        document.getElementById('ecoReqMsg').focus();
    }));
    modal.querySelectorAll('[data-close]').forEach(b => b.addEventListener('click', close));
    modal.addEventListener('click', e => { if (e.target === modal) close(); });
    document.addEventListener('keydown', e => { if (e.key === 'Escape') close(); });
})();
</script>

<?php else: ?>

<div class="card">
    <div class="card-header"><div class="card-title">My support requests</div></div>
    <?php if (!$requests): ?>
        <div class="empty-state"><i class="fa fa-inbox"></i><p>You have not requested support yet. <a href="experts">Browse the directory</a>.</p></div>
    <?php endif; ?>
    <?php foreach ($requests as $r): ?>
        <div class="eco-request">
            <div>
                <strong><?= eco_h($r['full_name']) ?></strong>
                <span class="eco-muted"> · <?= eco_h(eco_expert_type_label((string)$r['expert_type'])) ?><?= $r['topic'] !== '' ? ' · ' . eco_h(ECO_EXPERTISE[$r['topic']] ?? $r['topic']) : '' ?> · <?= eco_h(date('j M Y', strtotime($r['created_at']))) ?></span>
                <p><?= eco_h($r['message']) ?></p>
                <?php if (!empty($r['admin_note'])): ?><div class="eco-note"><strong>Programme team:</strong> <?= eco_h($r['admin_note']) ?></div><?php endif; ?>
                <?php if ($r['status'] === 'approved'): ?><div class="eco-note"><i class="fa fa-check-circle"></i> Approved. You can now book sessions from <a href="mentors">My Mentors</a>.</div><?php endif; ?>
            </div>
            <div>
                <span class="eco-status <?= eco_h($r['status']) ?>"><?= eco_h(ECO_REQUEST_STATUSES[$r['status']] ?? $r['status']) ?></span>
                <?php if ($r['status'] === 'pending'): ?>
                    <form method="POST" action="includes/process-ecosystem.php" onsubmit="return confirm('Cancel this request?')">
                        <input type="hidden" name="action" value="cancel_expert_request">
                        <input type="hidden" name="request_id" value="<?= (int)$r['id'] ?>">
                        <button type="submit" class="eco-link-btn">Cancel</button>
                    </form>
                <?php endif; ?>
            </div>
        </div>
    <?php endforeach; ?>
</div>

<?php endif; ?>
