<?php
declare(strict_types=1);

/**
 * Ecosystem Directory. Signed-out visitors see public entries without contact
 * details; signed-in ventures see every active entry.
 */
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/ecosystem.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
$conn->set_charset('utf8mb4');
eco_ensure_schema($conn);

$in_portal = !empty($_SESSION['venture_id']);
$type = isset(ECO_ORG_TYPES[$_GET['type'] ?? '']) ? (string)$_GET['type'] : '';
$q = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';

$columns = 'id, name, type, description, focus, website, location, logo, visibility' . ($in_portal ? ', email, phone' : '');
$all = $conn->query("SELECT {$columns} FROM eco_organisations WHERE status = 'active'" . ($in_portal ? '' : " AND visibility = 'public'") . ' ORDER BY name')->fetch_all(MYSQLI_ASSOC);
$counts = array_count_values(array_column($all, 'type'));
$rows = array_filter($all, static fn($o) => ($type === '' || $o['type'] === $type)
    && ($q === '' || mb_stripos(implode(' ', [$o['name'], $o['focus'], $o['location'], $o['description']]), $q) !== false));

$link = static function (array $over) use ($type, $q): string {
    $p = array_filter(array_merge(['type' => $type, 'q' => $q], $over), static fn($v) => $v !== '');
    return 'directory' . ($p ? '?' . http_build_query($p) : '');
};

$page_title = 'Ecosystem Directory';
if ($in_portal) {
    $current_nav = 'directory';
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
            <span class="kh-hero__tag">Ecosystem Directory</span>
            <h1 class="kh-hero__title">Who supports EdTech in Uganda</h1>
            <p class="kh-hero__subtitle">Partners, investors, incubators, accelerators, government agencies and universities working with education technology.</p>
            <form class="kh-hero__search" method="GET" action="directory" role="search">
                <label for="dirSearch" class="sr-only">Search the directory</label>
                <i class="fas fa-search" aria-hidden="true"></i>
                <input id="dirSearch" type="search" name="q" value="<?= eco_h($q) ?>" placeholder="Search by name, focus or location" autocomplete="off">
                <?php if ($type !== ''): ?><input type="hidden" name="type" value="<?= eco_h($type) ?>"><?php endif; ?>
                <button type="submit">Search</button>
            </form>
        </div>
    </section>

    <section class="kh-section"><div class="container">
        <?php if (!$in_portal) { eco_hub_nav('directory'); } ?>

        <div class="kh-toolbar">
            <div class="kh-types" role="list" aria-label="Filter by type">
                <a role="listitem" class="kh-chip<?= $type === '' ? ' is-active' : '' ?>" href="<?= eco_h($link(['type' => ''])) ?>">All (<?= count($all) ?>)</a>
                <?php foreach (ECO_ORG_TYPES as $k => [$one, $many, $icon]): ?>
                    <a role="listitem" class="kh-chip<?= $type === $k ? ' is-active' : '' ?>" href="<?= eco_h($link(['type' => $k])) ?>"><i class="fas <?= $icon ?>" aria-hidden="true"></i> <?= eco_h($many) ?> (<?= (int)($counts[$k] ?? 0) ?>)</a>
                <?php endforeach; ?>
            </div>
            <?php if ($q !== ''): ?><a class="kh-pill" href="<?= eco_h($link(['q' => ''])) ?>">“<?= eco_h($q) ?>” <span aria-hidden="true">×</span><span class="sr-only">Clear search</span></a><?php endif; ?>
        </div>

        <?php if (!$rows): ?>
            <div class="kh-empty"><i class="fas fa-sitemap" aria-hidden="true"></i>
                <h2><?= $all ? 'Nothing matches those filters' : 'The directory is being prepared' ?></h2>
                <p><?= $all ? 'Try another type or a broader search.' : 'Organisations will appear here soon.' ?></p>
                <?php if ($all): ?><a class="kh-btn kh-btn--ghost" href="directory">Show all</a><?php endif; ?>
            </div>
        <?php else: ?>
            <h2 class="sr-only">Organisations</h2>
            <div class="kh-grid">
            <?php foreach ($rows as $o): $site = eco_safe_url($o['website']); $icon = ECO_ORG_TYPES[$o['type']][2] ?? 'fa-building'; ?>
                <article class="kh-card">
                    <div class="kh-card__body">
                        <div class="kh-org">
                            <?php if ($o['logo'] !== ''): ?><img src="<?= eco_h(asset_url($o['logo'])) ?>" alt="" loading="lazy">
                            <?php else: ?><span class="kh-cat__icon kh-tone-slate"><i class="fas <?= $icon ?>" aria-hidden="true"></i></span><?php endif; ?>
                            <div><span class="kh-card__cat kh-tone-text-blue"><?= eco_h(eco_org_type_label($o['type'])) ?></span><h3 class="kh-card__title"><?= eco_h($o['name']) ?></h3></div>
                        </div>
                        <?php if (trim((string)$o['description']) !== ''): ?><p class="kh-card__desc"><?= eco_h(eco_excerpt($o['description'], 220)) ?></p><?php endif; ?>
                        <ul class="kh-card__meta">
                            <?php if ($o['focus'] !== ''): ?><li><i class="fas fa-bullseye" aria-hidden="true"></i> <?= eco_h($o['focus']) ?></li><?php endif; ?>
                            <?php if ($o['location'] !== ''): ?><li><i class="fas fa-map-marker-alt" aria-hidden="true"></i> <?= eco_h($o['location']) ?></li><?php endif; ?>
                            <?php if (!empty($o['email'])): ?><li><a href="mailto:<?= eco_h($o['email']) ?>"><?= eco_h($o['email']) ?></a></li><?php endif; ?>
                            <?php if (!empty($o['phone'])): ?><li><?= eco_h($o['phone']) ?></li><?php endif; ?>
                        </ul>
                    </div>
                    <?php if ($site !== '' || $o['visibility'] === 'private'): ?>
                    <div class="kh-card__footer">
                        <?php if ($o['visibility'] === 'private'): ?><span class="kh-access kh-access--locked"><i class="fas fa-user-lock" aria-hidden="true"></i> Fellowship ventures</span><?php endif; ?>
                        <?php if ($site !== ''): ?><div class="kh-card__actions"><a class="kh-btn kh-btn--ghost" href="<?= eco_h($site) ?>" target="_blank" rel="noopener">Visit website<span class="sr-only">: <?= eco_h($o['name']) ?></span></a></div><?php endif; ?>
                    </div>
                    <?php endif; ?>
                </article>
            <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <?php if (!$in_portal): ?><p class="mi-muted kh-foot-note">Some organisations are listed only for fellowship ventures. <a href="login?redirect=directory">Sign in</a> to see the full directory.</p><?php endif; ?>
    </div></section>
</<?= $in_portal ? 'div' : 'main' ?>>
<?php
if ($in_portal) {
    echo "</main></div></body></html>";
} else {
    include __DIR__ . '/includes/footer.php';
}
