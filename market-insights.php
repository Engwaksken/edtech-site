<?php
declare(strict_types=1);

/**
 * Public, read-only market intelligence for Uganda's EdTech sector:
 * district indicators, published insights and a summary of the expert
 * network. No learner-level or venture-identifying data is shown here.
 */
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/ecosystem.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$conn->set_charset('utf8mb4');
eco_ensure_schema($conn);

$region   = in_array($_GET['region'] ?? '', ECO_REGIONS, true) ? (string)$_GET['region'] : '';
$q        = trim((string)($_GET['q'] ?? ''));
$selected = (int)($_GET['district'] ?? 0);
$icat     = in_array($_GET['category'] ?? '', ECO_INSIGHT_CATEGORIES, true) ? (string)$_GET['category'] : '';

$all = eco_districts($conn);
$rows = array_values(array_filter($all, static function (array $d) use ($region, $q): bool {
    if ($region !== '' && $d['region'] !== $region) {
        return false;
    }
    return $q === '' || stripos($d['name'] . ' ' . $d['sub_region'], $q) !== false;
}));

$detail = null;
foreach ($all as $d) {
    if ((int)$d['id'] === $selected) {
        $detail = $d;
        break;
    }
}

/* Region roll-up of the indicators that add up meaningfully */
$regionTotals = [];
foreach ($all as $d) {
    $r = $d['region'] ?: 'Other';
    $regionTotals[$r]['districts'] = ($regionTotals[$r]['districts'] ?? 0) + 1;
    foreach (['population', 'primary_schools', 'secondary_schools', 'learners_enrolled'] as $k) {
        if ($d[$k] !== null) {
            $regionTotals[$r][$k] = ($regionTotals[$r][$k] ?? 0) + (int)$d[$k];
        }
    }
}

/* Published insights */
$sql = "SELECT i.*, d.name AS district_name FROM eco_market_insights i LEFT JOIN eco_districts d ON d.id = i.district_id WHERE i.status = 'published'";
$types = '';
$params = [];
if ($icat !== '') {
    $sql .= ' AND i.category = ?';
    $types .= 's';
    $params[] = $icat;
}
if ($region !== '') {
    $sql .= " AND (i.region = ? OR d.region = ? OR (i.region = '' AND i.district_id IS NULL))";
    $types .= 'ss';
    array_push($params, $region, $region);
}
if ($detail) {
    $sql .= ' AND (i.district_id = ? OR (i.district_id IS NULL AND (i.region = ? OR i.region = \'\')))';
    $types .= 'is';
    array_push($params, (int)$detail['id'], $detail['region']);
}
$sql .= ' ORDER BY COALESCE(i.published_on, DATE(i.created_at)) DESC, i.id DESC LIMIT 24';
$stmt = $conn->prepare($sql);
if ($types !== '') {
    $stmt->bind_param($types, ...$params);
}
$stmt->execute();
$insights = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

/* Expert network summary (counts only; no names or contact details) */
$expertTotal = 0;
$expertDistricts = [];
$expertSkills = array_fill_keys(array_keys(ECO_EXPERTISE), 0);
$expertTypes = array_fill_keys(array_keys(ECO_EXPERT_TYPES), 0);
$res = $conn->query("SELECT expertise, district, location, expert_type FROM mentors WHERE status = 'active' AND directory_visible = 1");
while ($res && ($m = $res->fetch_assoc())) {
    $expertTotal++;
    $place = trim((string)($m['district'] ?: $m['location']));
    if ($place !== '') {
        $expertDistricts[strtolower($place)] = true;
    }
    foreach (array_filter(array_map('trim', explode(',', (string)$m['expertise']))) as $skill) {
        if (isset($expertSkills[$skill])) {
            $expertSkills[$skill]++;
        }
    }
    $type = (string)($m['expert_type'] ?: 'mentor');
    if (isset($expertTypes[$type])) {
        $expertTypes[$type]++;
    }
}
arsort($expertSkills);
$expertSkills = array_filter($expertSkills);
$skillMax = $expertSkills ? max($expertSkills) : 0;

$is_venture = !empty($_SESSION['venture_id']);
$link = static function (array $over): string {
    $p = array_merge(array_intersect_key($_GET, array_flip(['region', 'q', 'district', 'category'])), $over);
    $p = array_filter($p, static fn($v) => $v !== '' && $v !== null && $v !== 0);
    return 'market-insights' . ($p ? '?' . http_build_query($p) : '');
};

$school_points = $detail ? eco_district_schools($conn, (int)$detail['id']) : [];

$page_extra_css = ['assets/css/knowledge-hub.css'];
if ($school_points) {
    $page_extra_css[] = 'assets/vendor/leaflet/leaflet.css';
}
include __DIR__ . '/includes/header.php';
?>

<main class="kh-page">
    <section class="kh-hero">
        <div class="container kh-hero__inner">
            <span class="kh-hero__tag">Market Insights</span>
            <h1 class="kh-hero__title">Uganda EdTech market insights</h1>
            <p class="kh-hero__subtitle">District education and connectivity data, sector insights and the expert network behind the fellowship, open to everyone building education technology in Uganda.</p>
            <form class="kh-hero__search" method="GET" action="market-insights" role="search">
                <label for="miSearch" class="sr-only">Find a district</label>
                <i class="fas fa-search" aria-hidden="true"></i>
                <input id="miSearch" type="search" name="q" value="<?= h($q) ?>" placeholder="Find a district, e.g. Gulu or Busoga" autocomplete="off">
                <?php if ($region !== ''): ?><input type="hidden" name="region" value="<?= h($region) ?>"><?php endif; ?>
                <button type="submit">Search</button>
            </form>
            <ul class="kh-hero__facts">
                <li><strong><?= count($all) ?></strong> districts profiled</li>
                <li><strong><?= count($insights) ?></strong> insights<?= $icat !== '' || $region !== '' || $detail ? ' matching' : '' ?></li>
                <li><strong><?= number_format($expertTotal) ?></strong> experts in <?= count($expertDistricts) ?> locations</li>
            </ul>
        </div>
    </section>

    <section class="kh-section">
        <div class="container">

            <?php eco_hub_nav('market-insights'); ?>

            <nav class="kh-cats kh-cats--regions" aria-label="Filter by region">
                <a class="kh-cat<?= $region === '' ? ' is-active' : '' ?>" href="<?= h($link(['region' => '', 'district' => ''])) ?>">
                    <span class="kh-cat__icon kh-tone-slate"><i class="fas fa-globe-africa" aria-hidden="true"></i></span>
                    <span class="kh-cat__name">All of Uganda</span>
                    <span class="kh-cat__count"><?= count($all) ?> district<?= count($all) === 1 ? '' : 's' ?></span>
                </a>
                <?php foreach (ECO_REGIONS as $r): ?>
                    <a class="kh-cat<?= $region === $r ? ' is-active' : '' ?>" href="<?= h($link(['region' => $r, 'district' => ''])) ?>">
                        <span class="kh-cat__icon kh-tone-<?= h(['Central' => 'orange', 'Eastern' => 'teal', 'Northern' => 'blue', 'Western' => 'green'][$r]) ?>"><i class="fas fa-map" aria-hidden="true"></i></span>
                        <span class="kh-cat__name"><?= h($r) ?></span>
                        <?php $rc = (int)($regionTotals[$r]['districts'] ?? 0); ?><span class="kh-cat__count"><?= $rc ?> district<?= $rc === 1 ? '' : 's' ?><?= !empty($regionTotals[$r]['population']) ? ' · ' . h(number_format($regionTotals[$r]['population'])) . ' people' : '' ?></span>
                    </a>
                <?php endforeach; ?>
            </nav>

            <div class="kh-block mi-split" role="region" aria-labelledby="miDistrictsTitle">
                <div>
                    <div class="kh-block__head">
                        <h2 id="miDistrictsTitle">District data<?= $region !== '' ? ': ' . h($region) : '' ?></h2>
                        <?php if ($q !== ''): ?><a class="kh-pill" href="<?= h($link(['q' => ''])) ?>">“<?= h($q) ?>” <span aria-hidden="true">×</span><span class="sr-only">Clear search</span></a><?php endif; ?>
                    </div>
                    <?php if (!$all): ?>
                        <div class="kh-empty">
                            <i class="fas fa-map-marked-alt" aria-hidden="true"></i>
                            <h3>District profiles are being prepared</h3>
                            <p>The programme team is compiling education and connectivity data for each district. Browse the insights below meanwhile.</p>
                        </div>
                    <?php elseif (!$rows): ?>
                        <div class="kh-empty"><h3>No districts match</h3><p><a href="market-insights">Show all districts</a></p></div>
                    <?php else: ?>
                        <div class="mi-table-wrap">
                            <table class="mi-table">
                                <thead><tr>
                                    <th scope="col">District</th>
                                    <th scope="col">Region</th>
                                    <th scope="col" class="num">Population</th>
                                    <th scope="col" class="num">Schools</th>
                                    <th scope="col" class="num">Learners enrolled</th>
                                    <th scope="col" class="num">Internet</th>
                                    <th scope="col" class="num">Electricity</th>
                                </tr></thead>
                                <tbody>
                                <?php foreach ($rows as $d):
                                    $schools = ($d['primary_schools'] ?? null) === null && ($d['secondary_schools'] ?? null) === null
                                        ? null : (int)$d['primary_schools'] + (int)$d['secondary_schools']; ?>
                                    <tr class="<?= (int)$d['id'] === $selected ? 'is-selected' : '' ?>">
                                        <th scope="row"><a href="<?= h($link(['district' => (int)$d['id']])) ?>#miDetail"><?= h($d['name']) ?></a></th>
                                        <td><?= h($d['region']) ?></td>
                                        <td class="num"><?= h(eco_format_indicator($d['population'], '')) ?></td>
                                        <td class="num"><?= h(eco_format_indicator($schools, '')) ?></td>
                                        <td class="num"><?= h(eco_format_indicator($d['learners_enrolled'], '')) ?></td>
                                        <td class="num"><?= h(eco_format_indicator($d['internet_access'], '%')) ?></td>
                                        <td class="num"><?= h(eco_format_indicator($d['electricity_access'], '%')) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>

                <aside class="mi-detail" id="miDetail" aria-live="polite">
                    <?php if (!$detail): ?>
                        <div class="mi-detail__empty">
                            <i class="fas fa-hand-pointer" aria-hidden="true"></i>
                            <p>Select a district to see its full profile and related insights.</p>
                        </div>
                    <?php else: ?>
                        <h3><?= h($detail['name']) ?></h3>
                        <p class="mi-muted"><?= h(trim($detail['region'] . ' region' . ($detail['sub_region'] !== '' ? ' · ' . $detail['sub_region'] : ''))) ?></p>
                        <dl class="mi-kv">
                            <?php foreach (ECO_DISTRICT_INDICATORS as $k => [$label, $unit]): ?>
                                <div><dt><?= h($label) ?></dt><dd><?= h(eco_format_indicator($detail[$k], $unit)) ?></dd></div>
                            <?php endforeach; ?>
                        </dl>
                        <?php if (trim((string)$detail['notes']) !== ''): ?>
                            <h4>Market notes</h4>
                            <p class="mi-notes"><?= h($detail['notes']) ?></p>
                        <?php endif; ?>
                        <?php eco_render_district_trend($conn, (int)$detail['id'], 'mi-table'); ?>
                        <?php if (($source = eco_district_source_line($conn, $detail)) !== ''): ?><p class="mi-muted"><?= h($source) ?></p><?php endif; ?>
                        <a class="kh-btn kh-btn--ghost" href="<?= h($link(['district' => ''])) ?>">Close</a>
                    <?php endif; ?>
                </aside>
            </div>

            <?php if ($school_points): $level_counts = array_count_values(array_column($school_points, 'level')); ?>
            <div class="kh-block" role="region" aria-labelledby="miSchoolsTitle">
                <div class="kh-block__head"><h2 id="miSchoolsTitle">Schools in <?= h($detail['name']) ?></h2></div>
                <ul class="mi-legend">
                    <?php foreach (ECO_SCHOOL_LEVELS as $k => $l): if (!empty($level_counts[$k])): ?><li><span class="mi-dot mi-dot--<?= h($k) ?>" aria-hidden="true"></span> <?= h($l) ?>: <?= number_format($level_counts[$k]) ?></li><?php endif; endforeach; ?>
                </ul>
                <div id="schoolMap" class="mi-map" role="application" aria-label="Map of schools in <?= h($detail['name']) ?>"></div>
                <details class="mi-more"><summary>Show the schools as a list</summary>
                    <div class="mi-table-wrap"><table class="mi-table"><thead><tr><th scope="col">School</th><th scope="col">Level</th><th scope="col">Sub-county</th></tr></thead><tbody>
                    <?php foreach ($school_points as $s): ?><tr><th scope="row"><?= h($s['name']) ?></th><td><?= h(ECO_SCHOOL_LEVELS[$s['level']] ?? '') ?></td><td><?= h($s['sub_county'] ?: '—') ?></td></tr><?php endforeach; ?>
                    </tbody></table></div>
                </details>
                <p class="mi-muted">Source: <?= h(implode('; ', array_unique(array_map(static fn($s) => $s['data_source'] . ' (' . $s['data_year'] . ')', $school_points)))) ?></p>
            </div>
            <?php endif; ?>

            <div class="kh-block" role="region" aria-labelledby="miInsightsTitle">
                <div class="kh-block__head">
                    <h2 id="miInsightsTitle"><?= $detail ? 'Insights for ' . h($detail['name']) : 'Sector insights' ?></h2>
                </div>
                <div class="kh-toolbar">
                    <div class="kh-types" role="list" aria-label="Filter insights by category">
                        <a role="listitem" class="kh-chip<?= $icat === '' ? ' is-active' : '' ?>" href="<?= h($link(['category' => ''])) ?>#miInsightsTitle">All</a>
                        <?php foreach (ECO_INSIGHT_CATEGORIES as $c): ?>
                            <a role="listitem" class="kh-chip<?= $icat === $c ? ' is-active' : '' ?>" href="<?= h($link(['category' => $c])) ?>#miInsightsTitle"><?= h($c) ?></a>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php if (!$insights): ?>
                    <div class="kh-empty"><i class="fas fa-lightbulb" aria-hidden="true"></i><h3>No insights published yet</h3><p>Market reports, policy changes and data briefs will appear here.</p></div>
                <?php else: ?>
                    <div class="kh-grid">
                        <?php foreach ($insights as $i): $src = eco_safe_url((string)$i['source_url']); ?>
                            <article class="kh-card mi-insight" id="insight-<?= (int)$i['id'] ?>">
                                <div class="kh-card__body">
                                    <span class="kh-card__cat kh-tone-text-blue"><?= h($i['category']) ?></span>
                                    <h3 class="kh-card__title"><?= h($i['title']) ?></h3>
                                    <?php if (trim((string)$i['summary']) !== ''): ?><p class="kh-card__desc"><?= h($i['summary']) ?></p><?php endif; ?>
                                    <?php if (trim((string)$i['body']) !== ''): ?>
                                        <details class="mi-more"><summary>Read more</summary><div><?= h($i['body']) ?></div></details>
                                    <?php endif; ?>
                                    <ul class="kh-card__meta">
                                        <li><i class="fas fa-map-marker-alt" aria-hidden="true"></i> <?= h($i['district_name'] ?: ($i['region'] ?: 'National')) ?></li>
                                        <?php if ($i['published_on']): ?><li><?= h(date('j M Y', strtotime((string)$i['published_on']))) ?></li><?php endif; ?>
                                    </ul>
                                </div>
                                <?php if ($src !== '' || $i['source_name'] !== ''): ?>
                                    <div class="kh-card__footer">
                                        <span class="kh-access kh-access--open"><i class="fas fa-link" aria-hidden="true"></i> <?= h($i['source_name'] ?: 'Source') ?></span>
                                        <?php if ($src !== ''): ?><div class="kh-card__actions"><a class="kh-btn kh-btn--ghost" href="<?= h($src) ?>" target="_blank" rel="noopener">Open source</a></div><?php endif; ?>
                                    </div>
                                <?php endif; ?>
                            </article>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>

            <div class="kh-block mi-experts" role="region" aria-labelledby="miExpertsTitle">
                <div>
                    <h2 id="miExpertsTitle">Local experts across Uganda</h2>
                    <p><?= number_format($expertTotal) ?> mentors, consultants and subject experts in <?= count($expertDistricts) ?> locations support EdTech ventures with fundraising, product, distribution and more. Fellowship ventures find them by skill and district and request support at no cost.</p>
                    <ul class="mi-expert-types">
                        <?php foreach ($expertTypes as $k => $n): if ($n > 0): ?>
                            <li><strong><?= (int)$n ?></strong> <?= h(strtolower(ECO_EXPERT_TYPES[$k])) ?><?= $n === 1 ? '' : 's' ?></li>
                        <?php endif; endforeach; ?>
                    </ul>
                    <div class="kh-card__actions mi-expert-cta">
                        <a class="kh-btn kh-btn--primary" href="<?= $is_venture ? 'experts' : 'login?redirect=' . h(urlencode('experts')) ?>"><?= $is_venture ? 'Open the Expert Directory' : 'Fellows: find an expert' ?></a>
                        <a class="kh-btn kh-btn--ghost" href="join-expert">Join as an expert</a>
                    </div>
                </div>
                <?php if ($expertSkills): ?>
                    <div class="mi-skills" aria-label="Experts by area of expertise">
                        <?php foreach (array_slice($expertSkills, 0, 8, true) as $skill => $n): ?>
                            <div class="mi-skill">
                                <span><?= h(ECO_EXPERTISE[$skill]) ?></span>
                                <span class="mi-skill__track"><span style="width:<?= $skillMax > 0 ? round($n / $skillMax * 100) : 0 ?>%"></span></span>
                                <strong><?= (int)$n ?></strong>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>

        </div>
    </section>
</main>

<?php if ($school_points): ?>
<script src="assets/vendor/leaflet/leaflet.js"></script>
<script>
(function () {
    const schools = <?= json_encode(array_map(static fn($s) => [(float)$s['latitude'], (float)$s['longitude'], $s['name'], $s['level']], $school_points), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE) ?>;
    const colours = { pre_primary: '#b45309', primary: '#1d4ed8', secondary: '#15803d', tertiary: '#6d28d9' };
    const labels = <?= json_encode(ECO_SCHOOL_LEVELS) ?>;
    const map = L.map('schoolMap', { preferCanvas: true, scrollWheelZoom: false });
    L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
        maxZoom: 18,
        attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors'
    }).addTo(map);
    schools.forEach(function (s) {
        const label = document.createElement('span');
        label.textContent = s[2] + ' · ' + (labels[s[3]] || '');
        L.circleMarker([s[0], s[1]], { radius: 6, weight: 1.5, color: '#fff', fillColor: colours[s[3]] || '#475569', fillOpacity: .9 }).bindPopup(label).addTo(map);
    });
    map.fitBounds(schools.map(function (s) { return [s[0], s[1]]; }), { padding: [30, 30], maxZoom: 14 });
})();
</script>
<?php endif; ?>

<?php include __DIR__ . '/includes/footer.php'; ?>
