<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/config.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!isset($conn) || !($conn instanceof mysqli)) {
    die('Database connection failed.');
}

require_once __DIR__ . '/includes/ecosystem.php';
$conn->set_charset('utf8mb4');
eco_ensure_schema($conn);
date_default_timezone_set('Africa/Nairobi');

if (!function_exists('h')) {
    function h($v): string
    {
        return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('vr_column_exists')) {
    function vr_column_exists(mysqli $conn, string $table, string $column): bool
    {
        $stmt = $conn->prepare("\n            SELECT COUNT(*) AS total\n            FROM INFORMATION_SCHEMA.COLUMNS\n            WHERE TABLE_SCHEMA = DATABASE()\n              AND TABLE_NAME = ?\n              AND COLUMN_NAME = ?\n        ");
        if (!$stmt) return false;
        $stmt->bind_param('ss', $table, $column);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return (int)($row['total'] ?? 0) > 0;
    }
}

if (!function_exists('vr_asset_src')) {
    function vr_asset_src(string $path): string
    {
        $path = trim($path);
        if ($path === '') return '';
        if (preg_match('#^https?://#i', $path)) return $path;
        return rtrim((string)SITE_URL, '/') . '/' . ltrim($path, '/');
    }
}

if (!function_exists('vr_file_size')) {
    function vr_file_size($bytes): string
    {
        $bytes = (float)$bytes;
        if ($bytes <= 0) return '';
        return $bytes >= 1048576 ? round($bytes / 1048576, 1) . ' MB' : round($bytes / 1024) . ' KB';
    }
}

if (!function_exists('vr_short')) {
    function vr_short(string $text, int $limit = 115): string
    {
        if (function_exists('mb_strimwidth')) {
            return mb_strimwidth($text, 0, $limit, '...', 'UTF-8');
        }
        return strlen($text) > $limit ? substr($text, 0, $limit - 3) . '...' : $text;
    }
}


foreach (['dash_resource_flash', 'resource_flash', 'flash_message', 'error', 'success'] as $k) {
    if (isset($_SESSION[$k]) && stripos((string)$_SESSION[$k], 'token expired') !== false) {
        unset($_SESSION[$k]);
    }
}

$type_labels = [
    'pdf'      => ['label' => 'PDF',      'icon' => 'fa-file-pdf'],
    'video'    => ['label' => 'Video',    'icon' => 'fa-film'],
    'image'    => ['label' => 'Image',    'icon' => 'fa-image'],
    'document' => ['label' => 'Document', 'icon' => 'fa-file-word'],
    'other'    => ['label' => 'Other',    'icon' => 'fa-file'],
];

$type_colors = [
    'pdf'      => 'res-c-pdf',
    'video'    => 'res-c-video',
    'image'    => 'res-c-image',
    'document' => 'res-c-doc',
    'other'    => 'res-c-other',
];

$filter_type = trim((string)($_GET['type'] ?? ''));
$filter_cat  = trim((string)($_GET['category'] ?? ''));
$filter_stage = isset(ECO_LIFECYCLE_STAGES[$_GET['stage'] ?? '']) ? (string)$_GET['stage'] : '';
$search      = trim((string)($_GET['q'] ?? ''));
$page        = max(1, (int)($_GET['page'] ?? 1));
$allowed_per_pages = [6, 12, 24, 48];
$per_page = (int)($_GET['per_page'] ?? 12);
if (!in_array($per_page, $allowed_per_pages, true)) {
    $per_page = 12;
}

$where  = ["status = 'active'"];
$params = [];
$types  = '';

if ($filter_type !== '' && isset($type_labels[$filter_type])) {
    $where[] = 'type = ?';
    $params[] = $filter_type;
    $types .= 's';
}
if ($filter_cat !== '') {
    $where[] = 'category = ?';
    $params[] = $filter_cat;
    $types .= 's';
}
if ($filter_stage !== '') {
    // Untagged resources suit every stage.
    $where[] = "(lifecycle_stages = '' OR FIND_IN_SET(?, lifecycle_stages))";
    $params[] = $filter_stage;
    $types .= 's';
}
if ($search !== '') {
    $where[] = '(title LIKE ? OR description LIKE ? OR tags LIKE ? OR author LIKE ? OR publisher LIKE ?)';
    $term = '%' . $search . '%';
    array_push($params, $term, $term, $term, $term, $term);
    $types .= 'sssss';
}
$where_sql = implode(' AND ', $where);

$count_sql = "SELECT COUNT(*) AS total FROM resources WHERE $where_sql";
$stmt = $conn->prepare($count_sql);
if (!$stmt) die('Resource count query failed: ' . h($conn->error));
if ($params) $stmt->bind_param($types, ...$params);
$stmt->execute();
$total_resources = (int)($stmt->get_result()->fetch_assoc()['total'] ?? 0);
$stmt->close();
$total_pages = max(1, (int)ceil($total_resources / $per_page));
$page = min($page, $total_pages);
$offset = ($page - 1) * $per_page;

$categories = [];
$category_result = $conn->query("SELECT DISTINCT category FROM resources WHERE status = 'active' AND category IS NOT NULL AND TRIM(category) <> '' ORDER BY category ASC");
if ($category_result) {
    while ($category_row = $category_result->fetch_assoc()) {
        $categories[] = (string)$category_row['category'];
    }
    $category_result->free();
}
$categories = array_values(array_unique(array_merge(array_values(array_diff(ECO_KH_CATEGORIES, ['Other'])), $categories)));
$kh_regulatory = eco_regulatory_updates($conn, 4);

/* Sorting */
$sort_options = ['featured' => 'Recommended', 'newest' => 'Newest first', 'az' => 'Title A–Z'];
$sort = (string)($_GET['sort'] ?? 'featured');
if (!isset($sort_options[$sort])) {
    $sort = 'featured';
}
$order_sql = [
    'featured' => 'sort_order ASC, created_at DESC',
    'newest'   => 'created_at DESC, id DESC',
    'az'       => 'title ASC',
][$sort];

/* Library overview: totals, per-category counts, newest items */
$library_total = 0;
$library_free = 0;
$category_counts = [];
$count_res = $conn->query("SELECT category, access_level, COUNT(*) AS n FROM resources WHERE status = 'active' GROUP BY category, access_level");
while ($count_res && ($row = $count_res->fetch_assoc())) {
    $n = (int)$row['n'];
    $library_total += $n;
    if (strtolower((string)$row['access_level']) === 'public') {
        $library_free += $n;
    }
    $cat = trim((string)$row['category']);
    if ($cat !== '') {
        $category_counts[$cat] = ($category_counts[$cat] ?? 0) + $n;
    }
}

$is_filtered = $search !== '' || $filter_stage !== '' || $filter_cat !== '' || $filter_type !== '';
$new_items = [];
if (!$is_filtered && $page === 1 && $library_total > $per_page) {
    $new_res = $conn->query("SELECT * FROM resources WHERE status = 'active' AND created_at >= (NOW() - INTERVAL 45 DAY) ORDER BY created_at DESC, id DESC LIMIT 3");
    $new_items = $new_res ? $new_res->fetch_all(MYSQLI_ASSOC) : [];
}

/* Hero (configured in Admin > Knowledge Hub > Settings) */
$hero_label    = get_setting($conn, 'resources_hero_label', 'Knowledge Hub');
$hero_title    = get_setting($conn, 'resources_hero_title', 'Venture Knowledge Hub');
$hero_subtitle = get_setting($conn, 'resources_hero_subtitle', '');
if (trim($hero_subtitle) === '') {
    $hero_subtitle = "Best practices, local case studies, regulatory updates and toolkits for Uganda's EdTech ventures.";
}
$hero_bg_type  = get_setting($conn, 'resources_hero_bg_type', 'color');
$hero_bg_color = get_setting($conn, 'resources_hero_bg_color', '#111827');
$hero_bg_image = get_setting($conn, 'resources_hero_bg_image', '');
$hero_bg_video = get_setting($conn, 'resources_hero_bg_video', '');
$hero_overlay  = get_setting($conn, 'resources_hero_bg_overlay', '1') === '1';
$hero_overlay_color   = get_setting($conn, 'resources_hero_bg_overlay_color', '#000000');
$hero_overlay_opacity = max(0, min(100, (int)get_setting($conn, 'resources_hero_bg_overlay_opacity', '45')));
if (!preg_match('/^#[0-9a-f]{6}$/i', $hero_bg_color)) {
    $hero_bg_color = '#111827';
}
if (!preg_match('/^#[0-9a-f]{6}$/i', $hero_overlay_color)) {
    $hero_overlay_color = '#000000';
}
$hero_has_media = ($hero_bg_type === 'image' && $hero_bg_image !== '') || ($hero_bg_type === 'video' && $hero_bg_video !== '');
// Light solid colours get dark text; images, video and dark colours get light text.
$hero_light = false;
if (!$hero_has_media) {
    [$hr, $hg, $hb] = sscanf($hero_bg_color, '#%02x%02x%02x');
    $hero_light = (0.299 * $hr + 0.587 * $hg + 0.114 * $hb) > 170;
}

$kh_auto_approve = eco_auto_approve_resources($conn);

$sql = "\n    SELECT *\n    FROM resources\n    WHERE $where_sql\n    ORDER BY $order_sql\n    LIMIT ? OFFSET ?\n";
$stmt = $conn->prepare($sql);
if (!$stmt) die('Resource query failed: ' . h($conn->error));
$params2 = $params;
$types2 = $types . 'ii';
$params2[] = $per_page;
$params2[] = $offset;
$stmt->bind_param($types2, ...$params2);
$stmt->execute();
$resources = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

$current_venture_id = 0;
foreach (['venture_id', 'venture_user_id', 'user_id', 'id'] as $session_key) {
    if (!empty($_SESSION[$session_key]) && (int)$_SESSION[$session_key] > 0) {
        $current_venture_id = (int)$_SESSION[$session_key];
        break;
    }
}

$current_venture_email = '';
foreach (['venture_email', 'email', 'user_email'] as $session_key) {
    if (!empty($_SESSION[$session_key]) && filter_var((string)$_SESSION[$session_key], FILTER_VALIDATE_EMAIL)) {
        $current_venture_email = trim((string)$_SESSION[$session_key]);
        break;
    }
}

if ($current_venture_id > 0) {
    $stmt = $conn->prepare("SELECT id, email FROM ventures WHERE id = ? LIMIT 1");
    if ($stmt) {
        $stmt->bind_param('i', $current_venture_id);
        $stmt->execute();
        $venture = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($venture) {
            $current_venture_id = (int)$venture['id'];
            if ($current_venture_email === '') $current_venture_email = (string)$venture['email'];
        }
    }
}

if ($current_venture_email !== '' && $current_venture_id <= 0) {
    $stmt = $conn->prepare("SELECT id, email FROM ventures WHERE email = ? LIMIT 1");
    if ($stmt) {
        $stmt->bind_param('s', $current_venture_email);
        $stmt->execute();
        $venture = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($venture) {
            $current_venture_id = (int)$venture['id'];
            $current_venture_email = (string)$venture['email'];
            $_SESSION['venture_id'] = $current_venture_id;
        }
    }
}

$has_request_venture_id = vr_column_exists($conn, 'resource_requests', 'venture_id');
$venture_request_status = [];

/* IMPORTANT: Approved access is permanent. Do NOT check token_expires here. */
if ($current_venture_id > 0 || $current_venture_email !== '') {
    if ($has_request_venture_id && $current_venture_id > 0 && $current_venture_email !== '') {
        $stmt = $conn->prepare("\n            SELECT resource_id, status\n            FROM resource_requests\n            WHERE venture_id = ? OR requester_email = ?\n            ORDER BY\n                CASE LOWER(TRIM(status))\n                    WHEN 'approved' THEN 1\n                    WHEN 'pending' THEN 2\n                    WHEN 'rejected' THEN 3\n                    ELSE 4\n                END ASC,\n                id DESC\n        ");
        if ($stmt) $stmt->bind_param('is', $current_venture_id, $current_venture_email);
    } elseif ($has_request_venture_id && $current_venture_id > 0) {
        $stmt = $conn->prepare("\n            SELECT resource_id, status\n            FROM resource_requests\n            WHERE venture_id = ?\n            ORDER BY CASE LOWER(TRIM(status)) WHEN 'approved' THEN 1 WHEN 'pending' THEN 2 WHEN 'rejected' THEN 3 ELSE 4 END ASC, id DESC\n        ");
        if ($stmt) $stmt->bind_param('i', $current_venture_id);
    } else {
        $stmt = $conn->prepare("\n            SELECT resource_id, status\n            FROM resource_requests\n            WHERE requester_email = ?\n            ORDER BY CASE LOWER(TRIM(status)) WHEN 'approved' THEN 1 WHEN 'pending' THEN 2 WHEN 'rejected' THEN 3 ELSE 4 END ASC, id DESC\n        ");
        if ($stmt) $stmt->bind_param('s', $current_venture_email);
    }

    if (isset($stmt) && $stmt) {
        $stmt->execute();
        $rs = $stmt->get_result();
        while ($row = $rs->fetch_assoc()) {
            $rid = (int)$row['resource_id'];
            $status = strtolower(trim((string)$row['status']));
            if ($rid > 0 && !isset($venture_request_status[$rid])) {
                $venture_request_status[$rid] = $status;
            }
        }
        $stmt->close();
    }
}

$flash_msg  = $_SESSION['dash_resource_flash'] ?? '';
$flash_type = $_SESSION['dash_resource_flash_type'] ?? 'success';
unset($_SESSION['dash_resource_flash'], $_SESSION['dash_resource_flash_type']);

$page_extra_css = ['assets/css/knowledge-hub.css'];
include __DIR__ . '/includes/header.php';

$kh_category_tones = [
    'Best Practices'      => 'amber',
    'Case Studies'        => 'violet',
    'Research Reports'    => 'blue',
    'Policy Briefs'       => 'green',
    'Regulatory Updates'  => 'teal',
    'Toolkits'            => 'orange',
    'Market Intelligence' => 'blue',
    'Templates'           => 'slate',
    'Programme Guides'    => 'green',
];

/** Build a /resources URL from the current filters with overrides ('' removes a key). */
$kh_url = static function (array $over = []): string {
    $q = array_intersect_key($_GET, array_flip(['q', 'category', 'type', 'stage', 'sort', 'per_page']));
    foreach ($over as $k => $v) {
        $q[$k] = $v;
    }
    $q = array_filter($q, static fn($v) => $v !== '' && $v !== null);
    if (($q['sort'] ?? '') === 'featured') {
        unset($q['sort']);
    }
    if ((int)($q['per_page'] ?? 12) === 12) {
        unset($q['per_page']);
    }
    return 'resources' . ($q ? '?' . http_build_query($q) : '');
};

$kh_card = static function (array $r, bool $featured = false) use ($type_labels, $kh_category_tones, $venture_request_status, $current_venture_id, $kh_auto_approve): void {
    $resource_id  = (int)$r['id'];
    $type         = strtolower(trim((string)($r['type'] ?? 'other')));
    $type_icon    = $type_labels[$type]['icon'] ?? 'fa-file';
    $type_label   = $type_labels[$type]['label'] ?? 'File';
    $category     = trim((string)($r['category'] ?? ''));
    $tone         = $kh_category_tones[$category] ?? 'slate';
    $title        = (string)($r['title'] ?? 'Untitled resource');
    $desc         = trim((string)($r['description'] ?? ''));
    $thumbnail    = trim((string)($r['thumbnail'] ?? ''));
    $img_src      = $thumbnail !== '' ? vr_asset_src($thumbnail) : '';
    $fsize        = vr_file_size($r['file_size'] ?? 0);
    $created      = strtotime((string)($r['created_at'] ?? '')) ?: 0;
    $is_new       = $created > 0 && $created >= strtotime('-30 days');
    $is_public    = strtolower(trim((string)($r['access_level'] ?? 'public'))) !== 'request_required';
    $status       = $venture_request_status[$resource_id] ?? '';
    $unlocked     = $is_public || $status === 'approved';
    $request_url  = 'venture_resources?request_resource_id=' . $resource_id;
    $login_url    = 'login?redirect=' . urlencode($request_url);
    $download_url = 'includes/process-resources.php?action=download&resource_id=' . $resource_id;
    $view_url     = $download_url . '&view=1';
    $viewable     = in_array($type, ['pdf', 'image', 'video'], true);
    ?>
    <article class="kh-card<?= $featured ? ' kh-card--featured' : '' ?>">
        <div class="kh-card__media kh-tone-<?= h($tone) ?>">
            <?php if ($img_src !== ''): ?>
                <img src="<?= h($img_src) ?>" alt="" loading="lazy">
            <?php else: ?>
                <i class="fas <?= h($category !== '' ? eco_kh_category_icon($category) : $type_icon) ?>" aria-hidden="true"></i>
            <?php endif; ?>
            <?php if ($is_new): ?><span class="kh-card__new">New</span><?php endif; ?>
        </div>
        <div class="kh-card__body">
            <?php if ($category !== ''): ?>
                <a class="kh-card__cat kh-tone-text-<?= h($tone) ?>" href="resources?category=<?= h(urlencode($category)) ?>"><?= h($category) ?></a>
            <?php endif; ?>
            <h3 class="kh-card__title"><?= h($title) ?></h3>
            <?php if (($published = eco_publication_line($r)) !== ''): ?><p class="kh-card__byline"><?= h($published) ?></p><?php endif; ?>
            <?php if ($desc !== ''): ?><p class="kh-card__desc"><?= h(vr_short($desc, 160)) ?></p><?php endif; ?>
            <ul class="kh-card__meta">
                <li><i class="fas <?= h($type_icon) ?>" aria-hidden="true"></i> <?= h($type_label) ?></li>
                <?php if ($fsize !== ''): ?><li><?= h($fsize) ?></li><?php endif; ?>
                <?php if ($created > 0): ?><li>Added <?= h(date('j M Y', $created)) ?></li><?php endif; ?>
                <?php if ($stages = eco_lifecycle_keys($r['lifecycle_stages'] ?? '')): ?><li><i class="fas fa-seedling" aria-hidden="true"></i> <?= h(implode(', ', array_map(static fn($k) => ECO_LIFECYCLE_STAGES[$k], $stages))) ?></li><?php endif; ?>
            </ul>
        </div>
        <div class="kh-card__footer">
            <?php if ($is_public): ?>
                <span class="kh-access kh-access--free"><i class="fas fa-globe-africa" aria-hidden="true"></i> Free download</span>
            <?php elseif ($status === 'approved'): ?>
                <span class="kh-access kh-access--open"><i class="fas fa-unlock" aria-hidden="true"></i> Unlocked for you</span>
            <?php else: ?>
                <span class="kh-access kh-access--locked"><i class="fas fa-user-lock" aria-hidden="true"></i> Fellowship ventures</span>
            <?php endif; ?>

            <div class="kh-card__actions">
                <?php if ($unlocked): ?>
                    <?php if ($viewable): ?>
                        <a href="<?= h($view_url) ?>" class="kh-btn kh-btn--ghost" target="_blank" rel="noopener">View</a>
                    <?php endif; ?>
                    <a href="<?= h($download_url) ?>" class="kh-btn kh-btn--primary"><i class="fas fa-download" aria-hidden="true"></i> Download</a>
                <?php elseif ($current_venture_id <= 0): ?>
                    <a href="<?= h($login_url) ?>" class="kh-btn kh-btn--primary"><i class="fas fa-sign-in-alt" aria-hidden="true"></i> Sign in to access</a>
                <?php elseif ($status === 'pending'): ?>
                    <a href="<?= h($request_url) ?>" class="kh-btn kh-btn--ghost"><i class="fas fa-clock" aria-hidden="true"></i> Request pending</a>
                <?php elseif ($kh_auto_approve): ?>
                    <form method="POST" action="includes/process-resources.php">
                        <input type="hidden" name="action" value="request_access">
                        <input type="hidden" name="resource_id" value="<?= $resource_id ?>">
                        <button type="submit" class="kh-btn kh-btn--primary"><i class="fas fa-unlock" aria-hidden="true"></i> Get free access</button>
                    </form>
                <?php else: ?>
                    <a href="<?= h($request_url) ?>" class="kh-btn kh-btn--primary"><i class="fas fa-lock" aria-hidden="true"></i> Request access</a>
                <?php endif; ?>
            </div>
        </div>
    </article>
    <?php
};

$active_categories = count(array_filter($category_counts));
?>

<main class="kh-page">

    <section class="kh-hero<?= $hero_light ? ' kh-hero--light' : '' ?>" style="--kh-hero-bg:<?= h($hero_bg_color) ?>">
        <?php if ($hero_bg_type === 'image' && $hero_bg_image !== ''): ?>
            <div class="kh-hero__media" style="background-image:url('<?= h(vr_asset_src($hero_bg_image)) ?>')"></div>
        <?php elseif ($hero_bg_type === 'video' && $hero_bg_video !== ''): ?>
            <div class="kh-hero__media"><video autoplay muted loop playsinline><source src="<?= h(vr_asset_src($hero_bg_video)) ?>"></video></div>
        <?php endif; ?>
        <?php if ($hero_has_media && $hero_overlay): ?>
            <div class="kh-hero__overlay" style="background:<?= h($hero_overlay_color) ?>;opacity:<?= round($hero_overlay_opacity / 100, 2) ?>"></div>
        <?php endif; ?>

        <div class="container kh-hero__inner">
            <span class="kh-hero__tag"><?= h($hero_label) ?></span>
            <h1 class="kh-hero__title"><?= h($hero_title) ?></h1>
            <p class="kh-hero__subtitle"><?= h($hero_subtitle) ?></p>

            <form class="kh-hero__search" method="GET" action="resources" role="search">
                <label for="khSearch" class="sr-only">Search the Knowledge Hub</label>
                <i class="fas fa-search" aria-hidden="true"></i>
                <input id="khSearch" type="search" name="q" value="<?= h($search) ?>" placeholder="Search guides, case studies, toolkits…" autocomplete="off">
                <?php if ($filter_cat !== ''): ?><input type="hidden" name="category" value="<?= h($filter_cat) ?>"><?php endif; ?>
                <button type="submit">Search</button>
            </form>

            <ul class="kh-hero__facts">
                <li><strong><?= number_format($library_total) ?></strong> resources</li>
                <li><strong><?= (int)$active_categories ?></strong> topics</li>
                <li><strong><?= number_format($library_free) ?></strong> free to everyone</li>
                <li><strong>No cost</strong> for fellowship ventures</li>
            </ul>
        </div>
    </section>

    <section class="kh-section">
        <div class="container">

            <?php if ($flash_msg !== ''): ?>
                <div class="kh-flash kh-flash--<?= h($flash_type === 'error' ? 'error' : 'success') ?>" role="status"><?= h($flash_msg) ?></div>
            <?php endif; ?>

            <?php eco_hub_nav('resources'); ?>

            <nav class="kh-cats" aria-label="Browse by topic">
                <a class="kh-cat<?= $filter_cat === '' ? ' is-active' : '' ?>" href="<?= h($kh_url(['category' => '', 'page' => ''])) ?>">
                    <span class="kh-cat__icon kh-tone-slate"><i class="fas fa-th-large" aria-hidden="true"></i></span>
                    <span class="kh-cat__name">All topics</span>
                    <span class="kh-cat__count"><?= number_format($library_total) ?></span>
                </a>
                <?php foreach ($categories as $cat):
                    $tone = $kh_category_tones[$cat] ?? 'slate'; ?>
                    <a class="kh-cat<?= $filter_cat === $cat ? ' is-active' : '' ?>" href="<?= h($kh_url(['category' => $cat, 'page' => ''])) ?>"<?= $filter_cat === $cat ? ' aria-current="page"' : '' ?>>
                        <span class="kh-cat__icon kh-tone-<?= h($tone) ?>"><i class="fas <?= h(eco_kh_category_icon($cat)) ?>" aria-hidden="true"></i></span>
                        <span class="kh-cat__name"><?= h($cat) ?></span>
                        <span class="kh-cat__count"><?= number_format($category_counts[$cat] ?? 0) ?></span>
                    </a>
                <?php endforeach; ?>
            </nav>

            <?php if ($kh_regulatory && !$is_filtered): ?>
                <div class="kh-regulatory" role="region" aria-labelledby="khRegTitle">
                    <div class="kh-regulatory-head">
                        <h2 id="khRegTitle"><i class="fas fa-balance-scale" aria-hidden="true"></i> Latest regulatory updates</h2>
                        <a href="resources?category=<?= h(urlencode('Regulatory Updates')) ?>">View all <i class="fas fa-arrow-right" aria-hidden="true"></i></a>
                    </div>
                    <ul>
                        <?php foreach ($kh_regulatory as $reg): ?>
                            <li>
                                <span class="kh-regulatory-date"><?= h(date('j M Y', strtotime((string)$reg['created_at']))) ?></span>
                                <strong><?= h($reg['title']) ?></strong>
                                <?php if (trim((string)$reg['description']) !== ''): ?><p><?= h(eco_excerpt((string)$reg['description'], 140)) ?></p><?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <?php if ($new_items): ?>
                <div class="kh-block" role="region" aria-labelledby="khNewTitle">
                    <div class="kh-block__head"><h2 id="khNewTitle">Recently added</h2></div>
                    <div class="kh-grid kh-grid--featured">
                        <?php foreach ($new_items as $item) { $kh_card($item, true); } ?>
                    </div>
                </div>
            <?php endif; ?>

            <div class="kh-block" role="region" aria-labelledby="khResultsTitle">
                <div class="kh-block__head">
                    <h2 id="khResultsTitle"><?= h($filter_cat !== '' ? $filter_cat : ($search !== '' ? 'Search results' : 'All resources')) ?></h2>
                    <form class="kh-sort" method="GET" action="resources">
                        <?php foreach (['q' => $search, 'category' => $filter_cat, 'type' => $filter_type, 'stage' => $filter_stage] as $k => $v): ?>
                            <?php if ($v !== ''): ?><input type="hidden" name="<?= h($k) ?>" value="<?= h($v) ?>"><?php endif; ?>
                        <?php endforeach; ?>
                        <label for="khSort">Sort</label>
                        <select id="khSort" name="sort" data-autosubmit>
                            <?php foreach ($sort_options as $k => $v): ?><option value="<?= h($k) ?>" <?= $sort === $k ? 'selected' : '' ?>><?= h($v) ?></option><?php endforeach; ?>
                        </select>
                        <label for="khPer">Show</label>
                        <select id="khPer" name="per_page" data-autosubmit>
                            <?php foreach ($allowed_per_pages as $size): ?><option value="<?= $size ?>" <?= $per_page === $size ? 'selected' : '' ?>><?= $size ?></option><?php endforeach; ?>
                        </select>
                        <noscript><button type="submit">Apply</button></noscript>
                    </form>
                </div>

                <div class="kh-types kh-types--stages" role="list" aria-label="Filter by venture stage">
                    <a role="listitem" class="kh-chip<?= $filter_stage === '' ? ' is-active' : '' ?>" href="<?= h($kh_url(['stage' => '', 'page' => ''])) ?>">All venture stages</a>
                    <?php foreach (ECO_LIFECYCLE_STAGES as $sk => $sl): ?>
                        <a role="listitem" class="kh-chip<?= $filter_stage === $sk ? ' is-active' : '' ?>" href="<?= h($kh_url(['stage' => $sk, 'page' => ''])) ?>"><?= h($sl) ?></a>
                    <?php endforeach; ?>
                </div>
                <div class="kh-toolbar">
                    <div class="kh-types" role="list" aria-label="Filter by format">
                        <a role="listitem" class="kh-chip<?= $filter_type === '' ? ' is-active' : '' ?>" href="<?= h($kh_url(['type' => '', 'page' => ''])) ?>">All formats</a>
                        <?php foreach ($type_labels as $tk => $td): ?>
                            <a role="listitem" class="kh-chip<?= $filter_type === $tk ? ' is-active' : '' ?>" href="<?= h($kh_url(['type' => $tk, 'page' => ''])) ?>"><i class="fas <?= h($td['icon']) ?>" aria-hidden="true"></i> <?= h($td['label']) ?></a>
                        <?php endforeach; ?>
                    </div>
                    <p class="kh-count" aria-live="polite">
                        <?php if ($total_resources > 0): ?>
                            Showing <strong><?= (int)($offset + 1) ?>–<?= (int)min($offset + count($resources), $total_resources) ?></strong> of <strong><?= (int)$total_resources ?></strong>
                        <?php else: ?>
                            No results
                        <?php endif; ?>
                    </p>
                </div>

                <?php if ($is_filtered): ?>
                    <div class="kh-active-filters">
                        <?php if ($search !== ''): ?><a class="kh-pill" href="<?= h($kh_url(['q' => '', 'page' => ''])) ?>">“<?= h($search) ?>” <span aria-hidden="true">×</span><span class="sr-only">Remove search</span></a><?php endif; ?>
                        <?php if ($filter_cat !== ''): ?><a class="kh-pill" href="<?= h($kh_url(['category' => '', 'page' => ''])) ?>"><?= h($filter_cat) ?> <span aria-hidden="true">×</span><span class="sr-only">Remove topic filter</span></a><?php endif; ?>
                        <?php if ($filter_type !== '' && isset($type_labels[$filter_type])): ?><a class="kh-pill" href="<?= h($kh_url(['type' => '', 'page' => ''])) ?>"><?= h($type_labels[$filter_type]['label']) ?> <span aria-hidden="true">×</span><span class="sr-only">Remove format filter</span></a><?php endif; ?>
                        <?php if ($filter_stage !== ''): ?><a class="kh-pill" href="<?= h($kh_url(['stage' => '', 'page' => ''])) ?>"><?= h(ECO_LIFECYCLE_STAGES[$filter_stage]) ?> <span aria-hidden="true">×</span><span class="sr-only">Remove filter</span></a><?php endif; ?>
                        <a class="kh-clear" href="resources">Clear all</a>
                    </div>
                <?php endif; ?>

                <?php if (empty($resources)): ?>
                    <div class="kh-empty">
                        <i class="fas fa-search" aria-hidden="true"></i>
                        <h3><?= $is_filtered ? 'Nothing matches those filters' : 'Resources are on their way' ?></h3>
                        <p><?= $is_filtered ? 'Try a different topic or a broader search.' : 'The programme team is adding guides and toolkits. Check back soon.' ?></p>
                        <?php if ($is_filtered): ?><a class="kh-btn kh-btn--ghost" href="resources">Browse everything</a><?php endif; ?>
                    </div>
                <?php else: ?>
                    <div class="kh-grid">
                        <?php foreach ($resources as $r) { $kh_card($r); } ?>
                    </div>
                <?php endif; ?>

                <?php if ($total_pages > 1):
                    $window_start = max(1, $page - 2);
                    $window_end = min($total_pages, $page + 2);
                    if ($window_end - $window_start < 4) {
                        $window_start = max(1, $window_end - 4);
                        $window_end = min($total_pages, $window_start + 4);
                    }
                ?>
                    <nav class="kh-pager" aria-label="Knowledge Hub pages">
                        <?php if ($page > 1): ?>
                            <a href="<?= h($kh_url(['page' => $page - 1])) ?>" class="kh-pager__step"><i class="fas fa-chevron-left" aria-hidden="true"></i> Previous</a>
                        <?php endif; ?>
                        <?php if ($window_start > 1): ?><a href="<?= h($kh_url(['page' => 1])) ?>">1</a><?php if ($window_start > 2): ?><span aria-hidden="true">…</span><?php endif; ?><?php endif; ?>
                        <?php for ($p = $window_start; $p <= $window_end; $p++): ?>
                            <a href="<?= h($kh_url(['page' => $p])) ?>" class="<?= $p === $page ? 'is-active' : '' ?>"<?= $p === $page ? ' aria-current="page"' : '' ?>><?= $p ?></a>
                        <?php endfor; ?>
                        <?php if ($window_end < $total_pages): ?><?php if ($window_end < $total_pages - 1): ?><span aria-hidden="true">…</span><?php endif; ?><a href="<?= h($kh_url(['page' => $total_pages])) ?>"><?= $total_pages ?></a><?php endif; ?>
                        <?php if ($page < $total_pages): ?>
                            <a href="<?= h($kh_url(['page' => $page + 1])) ?>" class="kh-pager__step">Next <i class="fas fa-chevron-right" aria-hidden="true"></i></a>
                        <?php endif; ?>
                    </nav>
                <?php endif; ?>
            </div>

            <?php if ($current_venture_id <= 0): ?>
                <div class="kh-access-band" role="region" aria-labelledby="khAccessTitle">
                    <div>
                        <h2 id="khAccessTitle">How access works</h2>
                        <ul>
                            <li><i class="fas fa-globe-africa" aria-hidden="true"></i> <span><strong>Free download</strong> resources are open to everyone.</span></li>
                            <li><i class="fas fa-user-lock" aria-hidden="true"></i> <span><strong>Fellowship venture</strong> resources are free for ventures in the programme after signing in.</span></li>
                        </ul>
                    </div>
                    <div class="kh-access-band__cta">
                        <a href="login?redirect=<?= h(urlencode('venture_resources')) ?>" class="kh-btn kh-btn--primary">Sign in</a>
                        <a href="<?= h(rtrim((string)SITE_URL, '/')) ?>/#program" class="kh-btn kh-btn--ghost-light">About the fellowship</a>
                        <a href="join-expert" class="kh-btn kh-btn--ghost-light">Join as an expert</a>
                    </div>
                </div>
            <?php endif; ?>

        </div>
    </section>
</main>

<script>
document.querySelectorAll('[data-autosubmit]').forEach(function (el) {
    el.addEventListener('change', function () { el.form.submit(); });
});
</script>

<?php include __DIR__ . '/includes/footer.php'; ?>
