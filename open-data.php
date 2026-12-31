<?php
declare(strict_types=1);

/** Public downloads of verified data. Off until an admin has chosen a licence. */
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/ecosystem.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
$conn->set_charset('utf8mb4');
eco_ensure_schema($conn);

[$licence, $licence_url] = eco_open_data_licence($conn);
$indicators = array_keys(ECO_DISTRICT_INDICATORS);

/** name => [title, description, icon, columns, query] */
$datasets = [
    'districts' => [
        'District education and connectivity data',
        'Population, schools, learners, teachers, literacy and access to internet, electricity and mobile phones, by district and year.',
        'fa-map-marked-alt',
        array_merge(['district', 'region', 'sub_region', 'data_year'], $indicators, ['data_source', 'verified_on']),
        "FROM eco_district_years y JOIN eco_districts d ON d.id = y.district_id WHERE y.status = 'verified'",
        'SELECT d.name AS district, d.region, d.sub_region, y.data_year, y.' . implode(', y.', $indicators) . ', y.data_source, DATE(y.verified_at) AS verified_on',
        'ORDER BY d.name, y.data_year',
    ],
    'schools' => [
        'Schools and their locations',
        'Name, level, ownership, district and coordinates of each school.',
        'fa-school',
        ['name', 'code', 'level', 'ownership', 'district', 'sub_county', 'latitude', 'longitude', 'data_year', 'data_source', 'verified_on'],
        "FROM eco_schools s JOIN eco_districts d ON d.id = s.district_id WHERE s.status = 'verified'",
        'SELECT s.name, s.code, s.level, s.ownership, d.name AS district, s.sub_county, s.latitude, s.longitude, s.data_year, s.data_source, DATE(s.verified_at) AS verified_on',
        'ORDER BY d.name, s.name',
    ],
];
foreach ($datasets as $key => $set) {
    $counts[$key] = (int)$conn->query('SELECT COUNT(*) ' . $set[4])->fetch_row()[0];
}

$download = $_GET['download'] ?? '';
if (is_string($download) && isset($datasets[$download])) {
    if ($licence === '' || $counts[$download] === 0) {
        header('Location: open-data');
        exit;
    }
    [, , , $columns, $from, $select, $order] = $datasets[$download];
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="uganda-edtech-' . $download . '-' . date('Y-m-d') . '.csv"');
    header('Cache-Control: public, max-age=3600');
    header_remove('Pragma');
    $out = fopen('php://output', 'w');
    fputcsv($out, array_merge($columns, ['licence', 'licence_url']));
    $res = $conn->query("{$select} {$from} {$order}", MYSQLI_USE_RESULT);
    while ($row = $res->fetch_assoc()) {
        fputcsv($out, array_merge(array_map('eco_csv_text', array_values($row)), [$licence, $licence_url]));
    }
    exit;
}

$page_title = 'Open Data';
$page_extra_css = ['assets/css/knowledge-hub.css'];
include __DIR__ . '/includes/header.php';
?>
<main class="kh-page">
    <section class="kh-hero">
        <div class="container kh-hero__inner">
            <span class="kh-hero__tag">Open Data</span>
            <h1 class="kh-hero__title">Download Uganda EdTech data</h1>
            <p class="kh-hero__subtitle">Verified figures you can use in research, planning and products. Every row names its source and year.</p>
        </div>
    </section>
    <section class="kh-section"><div class="container">
        <?php eco_hub_nav('open-data'); ?>
        <?php if ($licence === ''): ?>
            <div class="kh-flash kh-flash--info" role="status">Downloads will open once the licence for this data has been confirmed.</div>
        <?php endif; ?>
        <h2 class="sr-only">Datasets</h2>
        <div class="kh-grid">
            <?php foreach ($datasets as $key => [$title, $text, $icon]): $ready = $licence !== '' && $counts[$key] > 0; ?>
                <article class="kh-card">
                    <div class="kh-card__body">
                        <span class="kh-cat__icon kh-tone-teal"><i class="fas <?= $icon ?>" aria-hidden="true"></i></span>
                        <h3 class="kh-card__title"><?= eco_h($title) ?></h3>
                        <p class="kh-card__desc"><?= eco_h($text) ?></p>
                        <ul class="kh-card__meta"><li>CSV</li><li><?= number_format($counts[$key]) ?> verified row<?= $counts[$key] === 1 ? '' : 's' ?></li></ul>
                    </div>
                    <div class="kh-card__footer">
                        <?php if ($licence !== ''): ?><span class="kh-access kh-access--open"><i class="fas fa-balance-scale" aria-hidden="true"></i> <?= eco_h($licence) ?></span><?php endif; ?>
                        <div class="kh-card__actions">
                            <?php if ($ready): ?><a class="kh-btn kh-btn--primary" href="open-data?download=<?= $key ?>"><i class="fas fa-download" aria-hidden="true"></i> Download<span class="sr-only"> <?= eco_h($title) ?></span></a>
                            <?php else: ?><span class="kh-access kh-access--locked">Not available yet</span><?php endif; ?>
                        </div>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>
        <?php if ($licence !== ''): ?>
            <p class="mi-muted kh-foot-note">Use this data under <a href="<?= eco_h($licence_url) ?>" target="_blank" rel="noopener"><?= eco_h($licence) ?></a>. Please name the source shown in each row.</p>
        <?php endif; ?>
    </div></section>
</main>
<?php include __DIR__ . '/includes/footer.php';
