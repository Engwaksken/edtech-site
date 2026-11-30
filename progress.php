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

$page_title  = 'My Progress';
$current_nav = 'progress';
$venture_id  = (int)$_SESSION['venture_id'];

$cssVer = @filemtime(__DIR__ . '/assets/css/ecosystem.css') ?: 1;
$portal_extra_head = '<link rel="stylesheet" href="' . eco_h((defined('SITE_URL') ? rtrim(SITE_URL, '/') : '') . '/assets/css/ecosystem.css?v=' . $cssVer) . '">';

/** Run a scalar query for this venture, returning 0 when the table/column is missing. */
function pg_scalar(mysqli $conn, string $sql, int $vid): float
{
    try {
        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            return 0;
        }
        $stmt->bind_param('i', $vid);
        $stmt->execute();
        $v = $stmt->get_result()->fetch_row()[0] ?? 0;
        $stmt->close();
        return (float)$v;
    } catch (Throwable $e) {
        return 0;
    }
}

/** Month-keyed sums for the last 12 months: ['2026-01' => n, ...]. */
function pg_monthly(mysqli $conn, string $table, string $dateCol, string $valueExpr, int $vid): array
{
    $months = [];
    for ($i = 11; $i >= 0; $i--) {
        $months[date('Y-m', strtotime("first day of -$i month"))] = 0.0;
    }
    if (!eco_table_exists($conn, $table) || !eco_column_exists($conn, $table, $dateCol)) {
        return $months;
    }
    $from = array_key_first($months) . '-01';
    try {
        $stmt = $conn->prepare("SELECT DATE_FORMAT(`$dateCol`, '%Y-%m') AS ym, $valueExpr AS v FROM `$table` WHERE venture_id = ? AND `$dateCol` >= ? GROUP BY ym");
        if (!$stmt) {
            return $months;
        }
        $stmt->bind_param('is', $vid, $from);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($r = $res->fetch_assoc()) {
            if (isset($months[$r['ym']])) {
                $months[$r['ym']] = (float)$r['v'];
            }
        }
        $stmt->close();
    } catch (Throwable $e) {
    }
    return $months;
}

function pg_breakdown(mysqli $conn, string $table, string $col, int $vid): array
{
    if (!eco_table_exists($conn, $table) || !eco_column_exists($conn, $table, $col)) {
        return [];
    }
    $out = [];
    try {
        $stmt = $conn->prepare("SELECT COALESCE(NULLIF(TRIM(`$col`), ''), 'Not recorded') AS k, COUNT(*) AS n FROM `$table` WHERE venture_id = ? GROUP BY k ORDER BY n DESC");
        $stmt->bind_param('i', $vid);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($r = $res->fetch_assoc()) {
            $out[$r['k']] = (int)$r['n'];
        }
        $stmt->close();
    } catch (Throwable $e) {
    }
    return $out;
}

$has = static fn(string $t) => eco_table_exists($conn, $t);

$totals = [
    'learners' => $has('venture_participants') ? pg_scalar($conn, 'SELECT COUNT(*) FROM venture_participants WHERE venture_id = ?', $venture_id) : 0,
    'teachers' => $has('meal_teachers') ? pg_scalar($conn, 'SELECT COUNT(*) FROM meal_teachers WHERE venture_id = ?', $venture_id) : 0,
    'schools'  => $has('meal_schools') ? pg_scalar($conn, 'SELECT COUNT(*) FROM meal_schools WHERE venture_id = ?', $venture_id) : 0,
    'jobs'     => $has('meal_employment') ? pg_scalar($conn, 'SELECT COUNT(*) FROM meal_employment WHERE venture_id = ?', $venture_id) : 0,
    'revenue'  => $has('meal_revenue') ? pg_scalar($conn, 'SELECT COALESCE(SUM(gross_revenue_ugx),0) FROM meal_revenue WHERE venture_id = ?', $venture_id) : 0,
    'finance'  => $has('meal_finance') ? pg_scalar($conn, 'SELECT COALESCE(SUM(finance_usd),0) FROM meal_finance WHERE venture_id = ?', $venture_id) : 0,
    'partners' => $has('meal_partnerships') ? pg_scalar($conn, 'SELECT COUNT(*) FROM meal_partnerships WHERE venture_id = ?', $venture_id) : 0,
];

$learnersMonthly = pg_monthly($conn, 'venture_participants', 'entry_date', 'COUNT(*)', $venture_id);
$revenueMonthly  = pg_monthly($conn, 'meal_revenue', 'revenue_date', 'COALESCE(SUM(gross_revenue_ugx),0)', $venture_id);

$gender   = pg_breakdown($conn, 'venture_participants', 'gender', $venture_id);
$setting  = pg_breakdown($conn, 'venture_participants', 'location_type', $venture_id);

$districtReach = eco_reach_by_district($conn, eco_district_names($conn), $venture_id);
uasort($districtReach, static fn($a, $b) => $b['learners'] <=> $a['learners']);
$districtReach = array_slice($districtReach, 0, 10, true);
$districtMax = $districtReach ? max(array_column($districtReach, 'learners')) : 0;

$tranches = [];
if ($has('grant_tranches')) {
    $stmt = $conn->prepare('SELECT * FROM grant_tranches WHERE venture_id = ? ORDER BY sort_order ASC, id ASC');
    if ($stmt) {
        $stmt->bind_param('i', $venture_id);
        $stmt->execute();
        $tranches = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
    }
}
$trancheDone = count(array_filter($tranches, static fn($t) => in_array($t['status'] ?? '', ['approved', 'disbursed'], true)));
$committed = array_sum(array_map(static fn($t) => (float)($t['amount'] ?? 0), $tranches));
$disbursed = array_sum(array_map(static fn($t) => ($t['status'] ?? '') === 'disbursed' ? (float)($t['amount'] ?? 0) : 0, $tranches));
$trancheLabels = ['locked' => 'Locked', 'open' => 'Open', 'submitted' => 'Under review', 'changes_requested' => 'Changes requested', 'rejected' => 'Rejected', 'approved' => 'Approved', 'disbursed' => 'Disbursed'];

$requests = pg_scalar($conn, "SELECT COUNT(*) FROM eco_expert_requests WHERE venture_id = ? AND status IN ('approved','completed')", $venture_id);

function pg_short(float $n): string
{
    if ($n >= 1e9) return rtrim(rtrim(number_format($n / 1e9, 1), '0'), '.') . 'B';
    if ($n >= 1e6) return rtrim(rtrim(number_format($n / 1e6, 1), '0'), '.') . 'M';
    if ($n >= 1e4) return rtrim(rtrim(number_format($n / 1e3, 1), '0'), '.') . 'K';
    return number_format($n);
}

function pg_columns(array $series, string $label, bool $alt = false): void
{
    $max = max($series) ?: 0;
    echo '<div class="eco-cols" role="img" aria-label="' . eco_h($label) . '">';
    foreach ($series as $ym => $v) {
        $h = $max > 0 ? round($v / $max * 100, 1) : 0;
        echo '<div class="eco-col" title="' . eco_h(date('M Y', strtotime($ym . '-01')) . ': ' . number_format($v)) . '">'
            . '<span class="eco-col-val">' . ($v > 0 ? eco_h(pg_short($v)) : '') . '</span>'
            . '<span class="eco-col-bar' . ($alt ? ' alt' : '') . '" style="height:' . $h . '%"></span></div>';
    }
    echo '</div><div class="eco-col-axis">';
    foreach (array_keys($series) as $ym) {
        echo '<span>' . eco_h(date('M', strtotime($ym . '-01'))) . '</span>';
    }
    echo '</div>';
}

function pg_bars(array $data, bool $alt = false): void
{
    $total = array_sum($data);
    echo '<div class="eco-bars">';
    foreach ($data as $k => $n) {
        $pct = $total > 0 ? $n / $total * 100 : 0;
        echo '<div class="eco-bar-row"><span class="lbl">' . eco_h($k) . '</span>'
            . '<span class="eco-bar-track"><span class="eco-bar-fill' . ($alt ? ' alt' : '') . '" style="width:' . round($pct, 1) . '%"></span></span>'
            . '<span class="val">' . number_format($n) . ' <span class="eco-muted">' . round($pct) . '%</span></span></div>';
    }
    echo '</div>';
}

include 'layout.php';
?>

<div class="eco-head">
    <div>
        <h2>My Progress</h2>
        <p>Your reach, revenue and grant milestones, built from the M&amp;E data you submit. Keep <a href="meal-data">M&amp;E Reports</a> up to date to see accurate trends.</p>
    </div>
    <a href="meal-data" class="btn btn-primary"><i class="fa fa-clipboard-list"></i> Update M&amp;E data</a>
</div>

<div class="stats-row">
    <div class="stat-tile"><div class="stat-tile-icon icon-team"><i class="fa fa-user-graduate"></i></div><div><div class="stat-tile-num"><?= number_format($totals['learners']) ?></div><div class="stat-tile-lbl">Learners reached</div></div></div>
    <div class="stat-tile"><div class="stat-tile-icon icon-doc"><i class="fa fa-chalkboard-teacher"></i></div><div><div class="stat-tile-num"><?= number_format($totals['teachers']) ?></div><div class="stat-tile-lbl">Teachers reached</div></div></div>
    <div class="stat-tile"><div class="stat-tile-icon icon-event"><i class="fa fa-school"></i></div><div><div class="stat-tile-num"><?= number_format($totals['schools']) ?></div><div class="stat-tile-lbl">Schools</div></div></div>
    <div class="stat-tile"><div class="stat-tile-icon icon-investor"><i class="fa fa-coins"></i></div><div><div class="stat-tile-num">UGX <?= eco_h(pg_short($totals['revenue'])) ?></div><div class="stat-tile-lbl">Revenue recorded</div></div></div>
    <div class="stat-tile"><div class="stat-tile-icon icon-investor"><i class="fa fa-hand-holding-usd"></i></div><div><div class="stat-tile-num">$<?= eco_h(pg_short($totals['finance'])) ?></div><div class="stat-tile-lbl">Finance mobilised</div></div></div>
    <div class="stat-tile"><div class="stat-tile-icon icon-team"><i class="fa fa-briefcase"></i></div><div><div class="stat-tile-num"><?= number_format($totals['jobs']) ?></div><div class="stat-tile-lbl">Jobs created</div></div></div>
</div>

<div class="eco-progress-grid">
    <div class="card">
        <div class="card-header"><div class="card-title">New learners per month</div><span class="eco-muted">Last 12 months</span></div>
        <?php if (array_sum($learnersMonthly) > 0): pg_columns($learnersMonthly, 'New learners per month over the last 12 months'); else: ?>
            <div class="empty-state"><p>No learner records in the last 12 months.</p></div>
        <?php endif; ?>
    </div>
    <div class="card">
        <div class="card-header"><div class="card-title">Revenue per month (UGX)</div><span class="eco-muted">Last 12 months</span></div>
        <?php if (array_sum($revenueMonthly) > 0): pg_columns($revenueMonthly, 'Revenue per month over the last 12 months', true); else: ?>
            <div class="empty-state"><p>No revenue recorded in the last 12 months.</p></div>
        <?php endif; ?>
    </div>

    <div class="card">
        <div class="card-header"><div class="card-title">Learners by gender</div></div>
        <?php if ($gender): pg_bars($gender); else: ?><div class="empty-state"><p>No learner data yet.</p></div><?php endif; ?>
        <div class="card-header"><div class="card-title">Learners by setting</div></div>
        <?php if ($setting): pg_bars($setting, true); else: ?><div class="empty-state"><p>No location data yet.</p></div><?php endif; ?>
    </div>

    <div class="card">
        <div class="card-header"><div class="card-title">Reach by district</div><a class="eco-muted" href="market-intelligence">Compare districts</a></div>
        <?php if ($districtReach): ?>
            <div class="eco-bars">
                <?php foreach ($districtReach as $name => $r): ?>
                    <div class="eco-bar-row">
                        <span class="lbl"><?= eco_h($name) ?></span>
                        <span class="eco-bar-track"><span class="eco-bar-fill" style="width:<?= $districtMax > 0 ? round($r['learners'] / $districtMax * 100, 1) : 0 ?>%"></span></span>
                        <span class="val"><?= number_format($r['learners']) ?></span>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php else: ?>
            <div class="empty-state"><p>Districts appear here once learner locations in your M&amp;E records match the districts in Market Intelligence.</p></div>
        <?php endif; ?>
    </div>
</div>

<div class="eco-progress-grid">
    <div class="card">
        <div class="card-header"><div class="card-title">Grant milestones</div><a class="eco-muted" href="tranches">View tranches</a></div>
        <?php if (!$tranches): ?>
            <div class="empty-state"><p>No grant tranches have been set up for your venture yet.</p></div>
        <?php else: $pct = count($tranches) > 0 ? round($trancheDone / count($tranches) * 100) : 0; ?>
            <div class="eco-split-stat">
                <div><b><?= $trancheDone ?> / <?= count($tranches) ?></b><span>Tranches approved or disbursed</span></div>
                <?php if ($committed > 0): ?>
                    <div><b><?= eco_h(pg_short($disbursed)) ?> / <?= eco_h(pg_short($committed)) ?></b><span>Disbursed of committed</span></div>
                <?php endif; ?>
            </div>
            <div style="padding:0 20px 12px"><div class="eco-meter"><span style="width:<?= $pct ?>%"></span></div><span class="eco-muted"><?= $pct ?>% complete</span></div>
            <?php foreach ($tranches as $t): ?>
                <div class="eco-tranche">
                    <span><?= eco_h($t['label'] ?? ('Tranche ' . ($t['phase'] ?? ''))) ?></span>
                    <span class="eco-status <?= in_array($t['status'] ?? '', ['approved', 'disbursed'], true) ? 'approved' : (($t['status'] ?? '') === 'locked' ? 'completed' : 'pending') ?>"><?= eco_h($trancheLabels[$t['status'] ?? ''] ?? ucfirst((string)($t['status'] ?? ''))) ?></span>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>

    <div class="card">
        <div class="card-header"><div class="card-title">Ecosystem connections</div></div>
        <div class="eco-split-stat">
            <div><b><?= number_format($totals['partners']) ?></b><span>Partnerships recorded</span></div>
            <div><b><?= number_format($requests) ?></b><span>Expert requests approved</span></div>
        </div>
        <div class="eco-bars">
            <a class="btn btn-outline btn-sm" href="experts"><i class="fa fa-user-tie"></i> Find an expert</a>
            <a class="btn btn-outline btn-sm" href="community"><i class="fa fa-comments"></i> Ask the community</a>
            <a class="btn btn-outline btn-sm" href="venture_resources?category=<?= urlencode('Toolkits') ?>"><i class="fa fa-toolbox"></i> Scaling toolkits</a>
        </div>
    </div>
</div>
