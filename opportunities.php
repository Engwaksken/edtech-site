<?php
declare(strict_types=1);

/** Opportunities Board: public, and shown inside the portal to signed-in ventures. */
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/ecosystem.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
$conn->set_charset('utf8mb4');
eco_ensure_schema($conn);

$in_portal = !empty($_SESSION['venture_id']);
$type = isset(ECO_OPPORTUNITY_TYPES[$_GET['type'] ?? '']) ? (string)$_GET['type'] : '';
$q = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
$today = date('Y-m-d');

// Drafts, closed listings and passed deadlines never leave the database.
$stmt = $conn->prepare("
    SELECT p.*, COALESCE(o.name, p.organisation_name) AS org
    FROM eco_opportunities p
    LEFT JOIN eco_organisations o ON o.id = p.organisation_id
    WHERE p.status = 'published' AND p.deadline >= ?
    ORDER BY p.deadline, p.id
");
$stmt->bind_param('s', $today);
$stmt->execute();
$open = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();
$counts = array_count_values(array_column($open, 'type'));
$rows = array_filter($open, static fn($r) => ($type === '' || $r['type'] === $type)
    && ($q === '' || mb_stripos($r['title'] . ' ' . $r['org'] . ' ' . $r['summary'], $q) !== false));

$link = static function (array $over) use ($type, $q): string {
    $p = array_filter(array_merge(['type' => $type, 'q' => $q], $over), static fn($v) => $v !== '');
    return 'opportunities' . ($p ? '?' . http_build_query($p) : '');
};

$page_title = 'Opportunities';
if ($in_portal) {
    $current_nav = 'opportunities';
    $portal_extra_head = '<link rel="stylesheet" href="' . eco_h(eco_site_url('assets/css/knowledge-hub.css')) . '?v=' . (int)@filemtime(__DIR__ . '/assets/css/knowledge-hub.css') . '">';
    include __DIR__ . '/layout.php';
} else {
    $page_extra_css = ['assets/css/knowledge-hub.css'];
    include __DIR__ . '/includes/header.php';
}
?>
<<?= $in_portal ? 'div' : 'main' ?> class="kh-page<?= $in_portal ? ' kh-page--portal' : '' ?>">
    <section class="kh-hero">
        <div class="container kh-hero__inner">
            <span class="kh-hero__tag">Opportunities</span>
            <h1 class="kh-hero__title">Opportunities for EdTech ventures</h1>
            <p class="kh-hero__subtitle">Open funding calls, tenders, events and challenges. Listings leave this page once their deadline has passed.</p>
            <form class="kh-hero__search" method="GET" action="opportunities" role="search">
                <label for="opSearch" class="sr-only">Search opportunities</label>
                <i class="fas fa-search" aria-hidden="true"></i>
                <input id="opSearch" type="search" name="q" value="<?= eco_h($q) ?>" placeholder="Search by title or organisation" autocomplete="off">
                <?php if ($type !== ''): ?><input type="hidden" name="type" value="<?= eco_h($type) ?>"><?php endif; ?>
                <button type="submit">Search</button>
            </form>
        </div>
    </section>

    <section class="kh-section"><div class="container">
        <?php if (!$in_portal) { eco_hub_nav('opportunities'); } ?>

        <div class="kh-toolbar">
            <div class="kh-types" role="list" aria-label="Filter by type">
                <a role="listitem" class="kh-chip<?= $type === '' ? ' is-active' : '' ?>" href="<?= eco_h($link(['type' => ''])) ?>">All (<?= count($open) ?>)</a>
                <?php foreach (ECO_OPPORTUNITY_TYPES as $k => [$label, $icon]): ?>
                    <a role="listitem" class="kh-chip<?= $type === $k ? ' is-active' : '' ?>" href="<?= eco_h($link(['type' => $k])) ?>"><i class="fas <?= $icon ?>" aria-hidden="true"></i> <?= eco_h($label) ?> (<?= (int)($counts[$k] ?? 0) ?>)</a>
                <?php endforeach; ?>
            </div>
            <?php if ($q !== ''): ?><a class="kh-pill" href="<?= eco_h($link(['q' => ''])) ?>">“<?= eco_h($q) ?>” <span aria-hidden="true">×</span><span class="sr-only">Clear search</span></a><?php endif; ?>
        </div>

        <?php if (!$rows): ?>
            <div class="kh-empty"><i class="fas fa-bullhorn" aria-hidden="true"></i>
                <h2><?= $open ? 'Nothing matches those filters' : 'No open opportunities right now' ?></h2>
                <p><?= $open ? 'Try another type or a broader search.' : 'New calls are added as they open. Please check back soon.' ?></p>
                <?php if ($open): ?><a class="kh-btn kh-btn--ghost" href="opportunities">Show all</a><?php endif; ?>
            </div>
        <?php else: ?>
            <h2 class="sr-only">Open opportunities</h2>
            <div class="kh-grid">
            <?php foreach ($rows as $r):
                [$label, $icon, $tone] = ECO_OPPORTUNITY_TYPES[$r['type']] ?? ['Opportunity', 'fa-bullhorn', 'slate'];
                $days = (int)round((strtotime($r['deadline']) - strtotime($today)) / 86400); ?>
                <article class="kh-card" id="opportunity-<?= (int)$r['id'] ?>">
                    <div class="kh-card__body">
                        <span class="kh-card__cat kh-tone-text-<?= $tone ?>"><i class="fas <?= $icon ?>" aria-hidden="true"></i> <?= eco_h($label) ?></span>
                        <h3 class="kh-card__title"><?= eco_h($r['title']) ?></h3>
                        <p class="kh-card__byline"><?= eco_h($r['org']) ?></p>
                        <?php if (trim((string)$r['summary']) !== ''): ?><p class="kh-card__desc"><?= eco_h(eco_excerpt($r['summary'], 220)) ?></p><?php endif; ?>
                        <?php if (trim((string)$r['eligibility']) !== ''): ?><details class="mi-more"><summary>Who can apply</summary><div><?= eco_h($r['eligibility']) ?></div></details><?php endif; ?>
                        <ul class="kh-card__meta">
                            <?php if ($r['amount'] !== ''): ?><li><i class="fas fa-coins" aria-hidden="true"></i> <?= eco_h($r['amount']) ?></li><?php endif; ?>
                            <?php if ($r['location'] !== ''): ?><li><i class="fas fa-map-marker-alt" aria-hidden="true"></i> <?= eco_h($r['location']) ?></li><?php endif; ?>
                        </ul>
                    </div>
                    <div class="kh-card__footer">
                        <span class="kh-access <?= $days <= 7 ? 'kh-access--locked' : 'kh-access--open' ?>"><i class="fas fa-clock" aria-hidden="true"></i>
                            <span><?= eco_h(date('j M Y', strtotime($r['deadline']))) ?><?= $days === 0 ? ' (today)' : ($days <= 7 ? ' (' . $days . ' day' . ($days === 1 ? '' : 's') . ' left)' : '') ?></span></span>
                        <div class="kh-card__actions"><a class="kh-btn kh-btn--primary" href="<?= eco_h(eco_safe_url($r['link'])) ?>" target="_blank" rel="noopener">Open call<span class="sr-only">: <?= eco_h($r['title']) ?></span></a></div>
                    </div>
                </article>
            <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div></section>
</<?= $in_portal ? 'div' : 'main' ?>>
<?php
if ($in_portal) {
    echo "</main></div></body></html>";
} else {
    include __DIR__ . '/includes/footer.php';
}
