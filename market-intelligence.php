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

$page_title  = 'Market Intelligence';
$current_nav = 'market-intelligence';
$venture_id  = (int)$_SESSION['venture_id'];

$cssVer = @filemtime(__DIR__ . '/assets/css/ecosystem.css') ?: 1;
$portal_extra_head = '<link rel="stylesheet" href="' . eco_h((defined('SITE_URL') ? rtrim(SITE_URL, '/') : '') . '/assets/css/ecosystem.css?v=' . $cssVer) . '">';

$view     = ($_GET['view'] ?? '') === 'insights' ? 'insights' : 'districts';
$region   = in_array($_GET['region'] ?? '', ECO_REGIONS, true) ? (string)$_GET['region'] : '';
$q        = trim((string)($_GET['q'] ?? ''));
$metric   = (string)($_GET['metric'] ?? 'reach');
$metrics  = ['reach' => ['Learners reached by fellowship ventures', '']] + ECO_DISTRICT_INDICATORS;
if (!isset($metrics[$metric])) {
    $metric = 'reach';
}
$selected = (int)($_GET['district'] ?? 0);

/* ---------------- Districts ---------------- */
$all = eco_districts($conn);
$reach = eco_reach_by_district($conn, array_column($all, 'name'));
$myReach = eco_reach_by_district($conn, array_column($all, 'name'), $venture_id);

$rows = array_values(array_filter($all, static function ($d) use ($region, $q) {
    if ($region !== '' && $d['region'] !== $region) {
        return false;
    }
    if ($q !== '' && stripos($d['name'] . ' ' . $d['sub_region'], $q) === false) {
        return false;
    }
    return true;
}));
foreach ($rows as &$d) {
    $d['reach'] = $reach[$d['name']]['learners'] ?? 0;
    $d['reach_ventures'] = $reach[$d['name']]['ventures'] ?? 0;
    $d['my_reach'] = $myReach[$d['name']]['learners'] ?? 0;
}
unset($d);

$sortVal = static fn($d) => $d[$metric] === null ? -1 : (float)$d[$metric];
usort($rows, static function ($a, $b) use ($sortVal) {
    return $sortVal($b) <=> $sortVal($a) ?: strcmp($a['name'], $b['name']);
});

$chart = array_slice(array_values(array_filter($rows, static fn($d) => $d[$metric] !== null && (float)$d[$metric] > 0)), 0, 10);
$chartMax = $chart ? max(array_map(static fn($d) => (float)$d[$metric], $chart)) : 0;

$detail = null;
foreach ($all as $d) {
    if ((int)$d['id'] === $selected) {
        $detail = $d;
        break;
    }
}

$detailInsights = [];
$detailExperts = 0;
if ($detail) {
    $stmt = $conn->prepare("SELECT id, title, category, published_on FROM eco_market_insights WHERE status = 'published' AND (district_id = ? OR (district_id IS NULL AND region = ?)) ORDER BY published_on DESC LIMIT 5");
    $stmt->bind_param('is', $selected, $detail['region']);
    $stmt->execute();
    $detailInsights = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    $like = '%' . $detail['name'] . '%';
    $stmt = $conn->prepare("SELECT COUNT(*) FROM mentors WHERE status = 'active' AND directory_visible = 1 AND (district = ? OR location LIKE ?)");
    $stmt->bind_param('ss', $detail['name'], $like);
    $stmt->execute();
    $detailExperts = (int)$stmt->get_result()->fetch_row()[0];
    $stmt->close();
}

/* ---------------- Insights ---------------- */
$icat = in_array($_GET['category'] ?? '', ECO_INSIGHT_CATEGORIES, true) ? (string)$_GET['category'] : '';
$isql = "SELECT i.*, d.name AS district_name FROM eco_market_insights i LEFT JOIN eco_districts d ON d.id = i.district_id WHERE i.status = 'published'";
$itypes = '';
$iparams = [];
if ($icat !== '') {
    $isql .= ' AND i.category = ?';
    $itypes .= 's';
    $iparams[] = $icat;
}
if ($region !== '' && $view === 'insights') {
    $isql .= ' AND (i.region = ? OR d.region = ?)';
    $itypes .= 'ss';
    array_push($iparams, $region, $region);
}
$isql .= ' ORDER BY COALESCE(i.published_on, DATE(i.created_at)) DESC, i.id DESC LIMIT 60';
$stmt = $conn->prepare($isql);
if ($itypes !== '') {
    $stmt->bind_param($itypes, ...$iparams);
}
$stmt->execute();
$insights = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

function mi_link(array $over): string
{
    $params = array_merge(array_intersect_key($_GET, array_flip(['view', 'region', 'q', 'metric', 'district', 'category'])), $over);
    $params = array_filter($params, static fn($v) => $v !== '' && $v !== null && $v !== 0);
    return 'market-intelligence' . ($params ? '?' . http_build_query($params) : '');
}

include 'layout.php';
?>

<div class="eco-head">
    <div>
        <h2>Market Intelligence</h2>
        <p>District data, sector insights and the fellowship's own reach to help you choose markets, plan distribution and scale. Figures come from the sources shown; blanks mean the figure has not been published yet.</p>
    </div>
    <div class="filter-chips">
        <a class="filter-chip" href="venture_resources?category=<?= urlencode('Toolkits') ?>"><i class="fa fa-toolbox"></i> Toolkits</a>
        <a class="filter-chip" href="venture_resources?category=<?= urlencode('Market Intelligence') ?>"><i class="fa fa-file-alt"></i> Market reports</a>
    </div>
</div>

<div class="eco-subnav filter-chips">
    <a class="filter-chip <?= $view === 'districts' ? 'active' : '' ?>" href="<?= eco_h(mi_link(['view' => '', 'category' => ''])) ?>"><i class="fa fa-map-marked-alt"></i> District data (<?= count($all) ?>)</a>
    <a class="filter-chip <?= $view === 'insights' ? 'active' : '' ?>" href="<?= eco_h(mi_link(['view' => 'insights', 'district' => '', 'metric' => '', 'q' => ''])) ?>"><i class="fa fa-lightbulb"></i> Insights</a>
</div>

<?php if ($view === 'districts'): ?>

<?php if (!$all): ?>
    <div class="card"><div class="empty-state"><i class="fa fa-map-marked-alt"></i><p>District data is being prepared by the programme team. Check back soon, or browse <a href="market-intelligence?view=insights">insights</a>.</p></div></div>
<?php else: ?>

<form class="eco-toolbar" method="GET" action="market-intelligence">
    <div class="form-group grow">
        <label class="form-label" for="miQ">Find a district</label>
        <input id="miQ" type="search" name="q" class="form-control" value="<?= eco_h($q) ?>" placeholder="e.g. Gulu, Busoga">
    </div>
    <div class="form-group">
        <label class="form-label" for="miRegion">Region</label>
        <select id="miRegion" name="region" class="form-control">
            <option value="">All regions</option>
            <?php foreach (ECO_REGIONS as $r): ?><option value="<?= eco_h($r) ?>" <?= $region === $r ? 'selected' : '' ?>><?= eco_h($r) ?></option><?php endforeach; ?>
        </select>
    </div>
    <div class="form-group">
        <label class="form-label" for="miMetric">Rank by</label>
        <select id="miMetric" name="metric" class="form-control">
            <?php foreach ($metrics as $k => [$label]): ?><option value="<?= eco_h($k) ?>" <?= $metric === $k ? 'selected' : '' ?>><?= eco_h($label) ?></option><?php endforeach; ?>
        </select>
    </div>
    <div class="eco-toolbar-actions"><button type="submit" class="btn btn-primary"><i class="fa fa-filter"></i> Apply</button></div>
</form>

<div class="eco-split">
    <div>
        <div class="card">
            <div class="card-header"><div class="card-title">Top districts · <?= eco_h($metrics[$metric][0]) ?></div></div>
            <?php if (!$chart): ?>
                <div class="empty-state"><p>No data for this measure yet<?= $region !== '' ? ' in ' . eco_h($region) : '' ?>.</p></div>
            <?php else: ?>
                <div class="eco-bars" role="img" aria-label="<?= eco_h('Top districts by ' . $metrics[$metric][0]) ?>">
                    <?php foreach ($chart as $d): $v = (float)$d[$metric]; ?>
                        <div class="eco-bar-row">
                            <span class="lbl"><a href="<?= eco_h(mi_link(['district' => (int)$d['id']])) ?>"><?= eco_h($d['name']) ?></a></span>
                            <span class="eco-bar-track"><span class="eco-bar-fill" style="width:<?= $chartMax > 0 ? round($v / $chartMax * 100, 1) : 0 ?>%"></span></span>
                            <span class="val"><?= eco_h(eco_format_indicator($v, $metrics[$metric][1])) ?></span>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>

        <div class="card eco-gap-top">
            <div class="card-header"><div class="card-title"><?= count($rows) ?> district<?= count($rows) === 1 ? '' : 's' ?></div><span class="eco-muted">Select a district for details</span></div>
            <div class="table-wrap">
                <table class="eco-district-table">
                    <thead><tr>
                        <th>District</th><th>Region</th>
                        <th class="num"><a href="<?= eco_h(mi_link(['metric' => 'population'])) ?>">Population</a></th>
                        <th class="num"><a href="<?= eco_h(mi_link(['metric' => 'learners_enrolled'])) ?>">Learners enrolled</a></th>
                        <th class="num"><a href="<?= eco_h(mi_link(['metric' => 'internet_access'])) ?>">Internet</a></th>
                        <th class="num"><a href="<?= eco_h(mi_link(['metric' => 'electricity_access'])) ?>">Electricity</a></th>
                        <th class="num"><a href="<?= eco_h(mi_link(['metric' => 'reach'])) ?>">Fellowship reach</a></th>
                    </tr></thead>
                    <tbody>
                    <?php foreach ($rows as $d): ?>
                        <tr class="<?= (int)$d['id'] === $selected ? 'is-selected' : '' ?>">
                            <td><a class="eco-dname" href="<?= eco_h(mi_link(['district' => (int)$d['id']])) ?>"><?= eco_h($d['name']) ?></a></td>
                            <td><?= eco_h($d['region']) ?></td>
                            <td class="num"><?= eco_h(eco_format_indicator($d['population'], '')) ?></td>
                            <td class="num"><?= eco_h(eco_format_indicator($d['learners_enrolled'], '')) ?></td>
                            <td class="num"><?= eco_h(eco_format_indicator($d['internet_access'], '%')) ?></td>
                            <td class="num"><?= eco_h(eco_format_indicator($d['electricity_access'], '%')) ?></td>
                            <td class="num"><?= $d['reach'] > 0 ? number_format($d['reach']) : '—' ?></td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (!$rows): ?><tr><td colspan="7" class="eco-muted">No districts match.</td></tr><?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div class="card">
        <?php if (!$detail): ?>
            <div class="empty-state"><i class="fa fa-hand-pointer"></i><p>Select a district to see its education, connectivity and market profile.</p></div>
        <?php else:
            $dr = $reach[$detail['name']] ?? ['learners' => 0, 'ventures' => 0];
            $mine = $myReach[$detail['name']]['learners'] ?? 0;
        ?>
            <div class="eco-detail">
                <h3><?= eco_h($detail['name']) ?></h3>
                <div class="eco-muted"><?= eco_h(trim($detail['region'] . ' region' . ($detail['sub_region'] !== '' ? ' · ' . $detail['sub_region'] : ''))) ?></div>

                <div class="eco-kv">
                    <?php foreach (ECO_DISTRICT_INDICATORS as $k => [$label, $unit]): ?>
                        <div><b><?= eco_h(eco_format_indicator($detail[$k], $unit)) ?></b><span><?= eco_h($label) ?></span></div>
                    <?php endforeach; ?>
                    <div><b><?= number_format((int)$dr['learners']) ?></b><span>Learners reached by <?= (int)$dr['ventures'] ?> fellowship venture<?= (int)$dr['ventures'] === 1 ? '' : 's' ?></span></div>
                    <div><b><?= number_format((int)$mine) ?></b><span>Learners your venture has reached here</span></div>
                </div>

                <?php if (trim((string)$detail['notes']) !== ''): ?>
                    <h4>Market notes</h4>
                    <p class="eco-notes"><?= eco_h($detail['notes']) ?></p>
                <?php endif; ?>

                <?php if ($detail['data_source'] !== '' || $detail['data_year']): ?>
                    <p class="eco-muted">Source: <?= eco_h(trim($detail['data_source'] . ($detail['data_year'] ? ' (' . $detail['data_year'] . ')' : ''))) ?></p>
                <?php endif; ?>

                <p><a class="btn btn-outline btn-sm" href="experts?district=<?= urlencode($detail['name']) ?>"><i class="fa fa-user-tie"></i> <?= $detailExperts ?> expert<?= $detailExperts === 1 ? '' : 's' ?> in <?= eco_h($detail['name']) ?></a></p>

                <?php if ($detailInsights): ?>
                    <h4>Related insights</h4>
                    <ul>
                        <?php foreach ($detailInsights as $i): ?>
                            <li><a href="market-intelligence?view=insights#insight-<?= (int)$i['id'] ?>"><?= eco_h($i['title']) ?></a> <span class="eco-muted">· <?= eco_h($i['category']) ?></span></li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </div>
</div>
<?php endif; ?>

<?php else: ?>

<form class="eco-toolbar" method="GET" action="market-intelligence">
    <input type="hidden" name="view" value="insights">
    <div class="form-group">
        <label class="form-label" for="miCat">Category</label>
        <select id="miCat" name="category" class="form-control">
            <option value="">All categories</option>
            <?php foreach (ECO_INSIGHT_CATEGORIES as $c): ?><option value="<?= eco_h($c) ?>" <?= $icat === $c ? 'selected' : '' ?>><?= eco_h($c) ?></option><?php endforeach; ?>
        </select>
    </div>
    <div class="form-group">
        <label class="form-label" for="miRegion2">Region</label>
        <select id="miRegion2" name="region" class="form-control">
            <option value="">All regions</option>
            <?php foreach (ECO_REGIONS as $r): ?><option value="<?= eco_h($r) ?>" <?= $region === $r ? 'selected' : '' ?>><?= eco_h($r) ?></option><?php endforeach; ?>
        </select>
    </div>
    <div class="eco-toolbar-actions"><button type="submit" class="btn btn-primary"><i class="fa fa-filter"></i> Apply</button></div>
</form>

<?php if (!$insights): ?>
    <div class="card"><div class="empty-state"><i class="fa fa-lightbulb"></i><p>No insights published<?= $icat !== '' || $region !== '' ? ' for these filters' : ' yet' ?>.</p></div></div>
<?php else: ?>
    <div class="eco-cards">
    <?php foreach ($insights as $i): $src = eco_safe_url((string)$i['source_url']); ?>
        <article class="eco-card" id="insight-<?= (int)$i['id'] ?>">
            <span class="eco-tag"><?= eco_h($i['category']) ?></span>
            <h4><?= eco_h($i['title']) ?></h4>
            <?php if (trim((string)$i['summary']) !== ''): ?><p><?= eco_h($i['summary']) ?></p><?php endif; ?>
            <?php if (trim((string)$i['body']) !== ''): ?>
                <details><summary>Read more</summary><div><?= eco_h($i['body']) ?></div></details>
            <?php endif; ?>
            <div class="eco-meta">
                <span><i class="fa fa-map-marker-alt"></i> <?= eco_h($i['district_name'] ?: ($i['region'] ?: 'National')) ?></span>
                <?php if ($i['published_on']): ?><span><i class="fa fa-calendar"></i> <?= eco_h(date('j M Y', strtotime($i['published_on']))) ?></span><?php endif; ?>
                <?php if ($src !== ''): ?>
                    <a href="<?= eco_h($src) ?>" target="_blank" rel="noopener"><i class="fa fa-external-link-alt"></i> <?= eco_h($i['source_name'] ?: 'Source') ?></a>
                <?php elseif ($i['source_name'] !== ''): ?>
                    <span>Source: <?= eco_h($i['source_name']) ?></span>
                <?php endif; ?>
            </div>
        </article>
    <?php endforeach; ?>
    </div>
<?php endif; ?>

<?php endif; ?>
