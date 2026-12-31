<?php
/**
 * Ecosystem features shared by the venture portal, public pages and admin:
 *  - District data and market intelligence
 *  - Expert / consultant directory and support requests
 *  - Fixed Knowledge Hub categories and regulatory updates
 *  - Venture community board
 *
 * Tables are created on first use (see eco_ensure_schema); the same schema is
 * kept as a reviewed migration in admin/database/2026_11_30_ecosystem_hub.sql.
 */

if (defined('ECO_LOADED')) {
    return;
}
define('ECO_LOADED', true);

if (!function_exists('eco_h')) {
    function eco_h($value): string
    {
        return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
    }
}

/* --------------------------------------------------------------------------
   Reference lists
   -------------------------------------------------------------------------- */

/** Fixed Knowledge Hub categories, in display order. */
const ECO_KH_CATEGORIES = [
    'Best Practices',
    'Case Studies',
    'Research Reports',
    'Policy Briefs',
    'Regulatory Updates',
    'Toolkits',
    'Market Intelligence',
    'Templates',
    'Programme Guides',
    'Other',
];

const ECO_KH_CATEGORY_ICONS = [
    'Best Practices'      => 'fa-star',
    'Case Studies'        => 'fa-book-reader',
    'Research Reports'    => 'fa-microscope',
    'Policy Briefs'       => 'fa-file-contract',
    'Regulatory Updates'  => 'fa-balance-scale',
    'Toolkits'            => 'fa-toolbox',
    'Market Intelligence' => 'fa-chart-area',
    'Templates'           => 'fa-file-alt',
    'Programme Guides'    => 'fa-compass',
    'Other'               => 'fa-folder',
];

const ECO_REGIONS = ['Central', 'Eastern', 'Northern', 'Western'];

const ECO_INSIGHT_CATEGORIES = [
    'Market Report',
    'Policy & Regulation',
    'Funding & Investment',
    'Sector News',
    'Data Brief',
];

const ECO_EXPERT_TYPES = [
    'mentor'     => 'Mentor',
    'consultant' => 'Consultant',
    'expert'     => 'Subject Expert',
];

const ECO_EXPERTISE = [
    'fundraising' => 'Fundraising',
    'product'     => 'Product',
    'marketing'   => 'Marketing',
    'tech'        => 'Technology',
    'ops'         => 'Operations',
    'legal'       => 'Legal',
    'finance'     => 'Finance',
    'sales'       => 'Sales',
    'strategy'    => 'Strategy',
    'impact'      => 'Impact',
    'design'      => 'Design',
    'hr'          => 'HR',
    'growth'      => 'Growth Hacking',
];

const ECO_REQUEST_STATUSES = [
    'pending'   => 'Pending',
    'approved'  => 'Approved',
    'declined'  => 'Declined',
    'completed' => 'Completed',
];

const ECO_COMMUNITY_TOPICS = [
    'General',
    'Ask the Community',
    'Partnerships',
    'Distribution & Sales',
    'Fundraising',
    'Product & Tech',
    'Policy & Regulation',
    'Events & Opportunities',
];

/** Numeric district indicators: column => [label, unit]. */
const ECO_DISTRICT_INDICATORS = [
    'population'            => ['Population', ''],
    'primary_schools'       => ['Primary schools', ''],
    'secondary_schools'     => ['Secondary schools', ''],
    'learners_enrolled'     => ['Learners enrolled', ''],
    'teachers'              => ['Teachers', ''],
    'literacy_rate'         => ['Literacy rate', '%'],
    'internet_access'       => ['Internet access', '%'],
    'electricity_access'    => ['Electricity access', '%'],
    'mobile_phone_access'   => ['Mobile phone access', '%'],
];

require_once __DIR__ . '/ecosystem-data.php';

/* --------------------------------------------------------------------------
   Schema
   -------------------------------------------------------------------------- */

function eco_table_exists(mysqli $conn, string $table): bool
{
    static $cache = [];
    if (isset($cache[$table])) {
        return $cache[$table];
    }
    $t = $conn->real_escape_string($table);
    $res = $conn->query("SHOW TABLES LIKE '{$t}'");
    return $cache[$table] = ($res && $res->num_rows > 0);
}

function eco_column_exists(mysqli $conn, string $table, string $column): bool
{
    $t = $conn->real_escape_string($table);
    $c = $conn->real_escape_string($column);
    $res = $conn->query("SHOW COLUMNS FROM `{$t}` LIKE '{$c}'");
    return $res && $res->num_rows > 0;
}

function eco_ensure_schema(mysqli $conn): void
{
    static $done = false;
    if ($done || !empty($_SESSION['eco_schema_v2'])) {
        return;
    }
    $done = true;

    $opts = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

    $conn->query("
        CREATE TABLE IF NOT EXISTS eco_districts (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(120) NOT NULL,
            region VARCHAR(40) NOT NULL DEFAULT '',
            sub_region VARCHAR(80) NOT NULL DEFAULT '',
            population INT UNSIGNED NULL,
            primary_schools INT UNSIGNED NULL,
            secondary_schools INT UNSIGNED NULL,
            learners_enrolled INT UNSIGNED NULL,
            teachers INT UNSIGNED NULL,
            literacy_rate DECIMAL(5,2) NULL,
            internet_access DECIMAL(5,2) NULL,
            electricity_access DECIMAL(5,2) NULL,
            mobile_phone_access DECIMAL(5,2) NULL,
            notes TEXT NULL,
            data_source VARCHAR(255) NOT NULL DEFAULT '',
            data_year SMALLINT UNSIGNED NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_eco_district_name (name),
            KEY idx_eco_district_region (region)
        ) {$opts}
    ");

    $conn->query("
        CREATE TABLE IF NOT EXISTS eco_market_insights (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            title VARCHAR(255) NOT NULL,
            category VARCHAR(60) NOT NULL DEFAULT 'Market Report',
            summary TEXT NULL,
            body MEDIUMTEXT NULL,
            district_id INT UNSIGNED NULL,
            region VARCHAR(40) NOT NULL DEFAULT '',
            source_name VARCHAR(255) NOT NULL DEFAULT '',
            source_url VARCHAR(500) NOT NULL DEFAULT '',
            published_on DATE NULL,
            status ENUM('published','draft') NOT NULL DEFAULT 'published',
            created_by INT UNSIGNED NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            KEY idx_eco_insight_status (status, published_on),
            KEY idx_eco_insight_district (district_id)
        ) {$opts}
    ");

    $conn->query("
        CREATE TABLE IF NOT EXISTS eco_expert_requests (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            venture_id INT UNSIGNED NOT NULL,
            mentor_id INT UNSIGNED NOT NULL,
            topic VARCHAR(60) NOT NULL DEFAULT '',
            message TEXT NOT NULL,
            preferred_mode VARCHAR(30) NOT NULL DEFAULT '',
            status ENUM('pending','approved','declined','completed') NOT NULL DEFAULT 'pending',
            admin_note TEXT NULL,
            handled_by INT UNSIGNED NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            KEY idx_eco_req_venture (venture_id, created_at),
            KEY idx_eco_req_mentor (mentor_id),
            KEY idx_eco_req_status (status)
        ) {$opts}
    ");

    $conn->query("
        CREATE TABLE IF NOT EXISTS eco_community_posts (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            venture_id INT UNSIGNED NULL,
            admin_id INT UNSIGNED NULL,
            author_name VARCHAR(190) NOT NULL DEFAULT '',
            topic VARCHAR(60) NOT NULL DEFAULT 'General',
            title VARCHAR(200) NOT NULL,
            body TEXT NOT NULL,
            is_pinned TINYINT(1) NOT NULL DEFAULT 0,
            status ENUM('visible','hidden') NOT NULL DEFAULT 'visible',
            last_activity_at DATETIME NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            KEY idx_eco_post_list (status, is_pinned, last_activity_at),
            KEY idx_eco_post_venture (venture_id)
        ) {$opts}
    ");

    $conn->query("
        CREATE TABLE IF NOT EXISTS eco_community_replies (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            post_id INT UNSIGNED NOT NULL,
            venture_id INT UNSIGNED NULL,
            admin_id INT UNSIGNED NULL,
            author_name VARCHAR(190) NOT NULL DEFAULT '',
            body TEXT NOT NULL,
            status ENUM('visible','hidden') NOT NULL DEFAULT 'visible',
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_eco_reply_post (post_id, status, created_at)
        ) {$opts}
    ");

    if (eco_table_exists($conn, 'mentors')) {
        if (!eco_column_exists($conn, 'mentors', 'expert_type')) {
            $conn->query("ALTER TABLE mentors ADD COLUMN expert_type VARCHAR(20) NOT NULL DEFAULT 'mentor'");
        }
        if (!eco_column_exists($conn, 'mentors', 'district')) {
            $conn->query("ALTER TABLE mentors ADD COLUMN district VARCHAR(120) NOT NULL DEFAULT ''");
        }
        if (!eco_column_exists($conn, 'mentors', 'directory_visible')) {
            $conn->query("ALTER TABLE mentors ADD COLUMN directory_visible TINYINT(1) NOT NULL DEFAULT 1");
        }
    }

    eco_ensure_data_schema($conn, $opts);

    if (session_status() === PHP_SESSION_ACTIVE && eco_table_exists($conn, 'eco_community_replies')) {
        $_SESSION['eco_schema_v2'] = 1;
    }
}

/* --------------------------------------------------------------------------
   Admin sidebar registration
   -------------------------------------------------------------------------- */

/**
 * Add the new admin screens to admin_pages (which drives the sidebar) the
 * first time an admin loads the panel. Each new page copies the role
 * permissions of an existing related page so the right roles see it.
 */
function eco_register_admin_pages(mysqli $conn): void
{
    if (!empty($_SESSION['eco_admin_pages_v3']) || !eco_table_exists($conn, 'admin_pages')) {
        return;
    }

    $pages = [
        // key, title, url, icon, page whose permissions/group to copy
        ['market_intelligence', 'Market Intelligence', 'market-intelligence', 'fa-chart-area', 'resources'],
        ['expert_requests',     'Expert Requests',     'expert-requests',     'fa-hands-helping', 'mentor-assignments'],
        ['community',           'Community',           'community',           'fa-comments',   'resources'],
        ['organisations',       'Organisations',       'organisations',       'fa-sitemap',    'resources'],
        ['opportunities',       'Opportunities',       'opportunities',       'fa-bullhorn',   'resources'],
        ['schools',             'Schools',             'schools',             'fa-school',     'resources'],
        // Same roles as the people who manage admin accounts.
        ['audit_log',           'Audit Log',           'audit-log',           'fa-clipboard-list', 'users'],
    ];

    foreach ($pages as [$key, $title, $url, $icon, $refUrl]) {
        $chk = $conn->prepare('SELECT 1 FROM admin_pages WHERE page_key = ? LIMIT 1');
        if (!$chk) {
            return;
        }
        $chk->bind_param('s', $key);
        $chk->execute();
        $exists = $chk->get_result()->num_rows > 0;
        $chk->close();
        if ($exists) {
            continue;
        }

        $refPhp = $refUrl . '.php';
        $ref = null;
        $stmt = $conn->prepare('SELECT page_key, group_name, section_order, sort_order FROM admin_pages WHERE page_url IN (?, ?) LIMIT 1');
        if ($stmt) {
            $stmt->bind_param('ss', $refUrl, $refPhp);
            $stmt->execute();
            $ref = $stmt->get_result()->fetch_assoc() ?: null;
            $stmt->close();
        }

        $group   = (string)($ref['group_name'] ?? 'Ecosystem');
        $section = (int)($ref['section_order'] ?? 990);
        $sort    = (int)($ref['sort_order'] ?? 100) + 1;

        $ins = $conn->prepare('INSERT INTO admin_pages (page_key, page_title, page_url, group_name, icon, sort_order, section_order, is_active) VALUES (?,?,?,?,?,?,?,1)');
        if (!$ins) {
            return;
        }
        $ins->bind_param('sssssii', $key, $title, $url, $group, $icon, $sort, $section);
        $ins->execute();
        $ins->close();

        if ($ref && eco_table_exists($conn, 'role_permissions')) {
            $refKey = (string)$ref['page_key'];
            $perm = $conn->prepare('
                INSERT IGNORE INTO role_permissions (role_key, page_key, page_title, page_url, can_access)
                SELECT role_key, ?, ?, ?, can_access FROM role_permissions WHERE page_key = ?
            ');
            if ($perm) {
                $perm->bind_param('ssss', $key, $title, $url, $refKey);
                $perm->execute();
                $perm->close();
            }
        }
    }

    // Experts sign in with the "mentor" role; let them open Expert Requests
    // (the page only shows a mentor the requests addressed to them).
    if (eco_table_exists($conn, 'role_permissions') && eco_table_exists($conn, 'roles')) {
        $roleRes = $conn->query("SELECT role_key FROM roles WHERE role_key = 'mentor' LIMIT 1");
        if ($roleRes && $roleRes->num_rows > 0) {
            $conn->query("INSERT IGNORE INTO role_permissions (role_key, page_key, page_title, page_url, can_access)
                          VALUES ('mentor', 'expert_requests', 'Expert Requests', 'expert-requests', 1)");
        }
    }

    $_SESSION['eco_admin_pages_v3'] = 1;
}

/* --------------------------------------------------------------------------
   Email notifications
   -------------------------------------------------------------------------- */

function eco_site_url(string $path = ''): string
{
    $base = defined('SITE_URL') ? rtrim((string)SITE_URL, '/') : '';
    return $base . '/' . ltrim($path, '/');
}

/** Programme team inbox (Site Settings > site email), or '' when not set. */
function eco_team_email(mysqli $conn): string
{
    foreach (['site_email', 'contact_email'] as $key) {
        $email = trim(function_exists('get_setting') ? (string)get_setting($conn, $key, '') : '');
        if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $email;
        }
    }
    return '';
}

/**
 * Send a short branded email. Never throws: a mail failure must not break
 * the action that triggered it. Returns true when the mailer reports success.
 *
 * @param array<int,array{0:string,1:string}> $rows label/value pairs shown as a table
 */
function eco_notify(string $to, string $subject, string $intro, array $rows = [], string $ctaUrl = '', string $ctaLabel = ''): bool
{
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
        return false;
    }
    try {
        require_once __DIR__ . '/mail-function.php';
        if (!function_exists('sendEmail')) {
            return false;
        }
        $html = '<p style="margin:0 0 14px">' . nl2br(eco_h($intro)) . '</p>';
        if ($rows) {
            $html .= '<table style="width:100%;border-collapse:collapse;margin:0 0 18px">';
            foreach ($rows as [$label, $value]) {
                $html .= '<tr><td style="padding:8px 10px;border:1px solid #e5e7eb;background:#f9fafb;font-weight:600;width:34%;vertical-align:top">'
                    . eco_h($label) . '</td><td style="padding:8px 10px;border:1px solid #e5e7eb;white-space:pre-line">' . eco_h($value) . '</td></tr>';
            }
            $html .= '</table>';
        }
        if ($ctaUrl !== '') {
            $html .= '<p><a href="' . eco_h($ctaUrl) . '" style="display:inline-block;padding:11px 20px;background:#fc7f10;color:#fff;text-decoration:none;border-radius:8px;font-weight:700">'
                . eco_h($ctaLabel ?: 'Open') . '</a></p>';
        }
        $body = function_exists('email_wrapper') ? email_wrapper($html) : $html;
        $text = $intro . "\n\n"
            . implode("\n", array_map(static fn($r) => $r[0] . ': ' . $r[1], $rows))
            . ($ctaUrl !== '' ? "\n\n" . $ctaUrl : '');
        return sendEmail($to, $subject, $body, $text) === true;
    } catch (Throwable $e) {
        error_log('eco_notify failed: ' . $e->getMessage());
        return false;
    }
}

/** Load an expert request with venture and expert contact details. */
function eco_expert_request(mysqli $conn, int $id): ?array
{
    $stmt = $conn->prepare('
        SELECT r.*, v.name AS venture_name, v.email AS venture_email,
               m.full_name AS mentor_name, m.email AS mentor_email, m.expert_type
        FROM eco_expert_requests r
        LEFT JOIN ventures v ON v.id = r.venture_id
        LEFT JOIN mentors m ON m.id = r.mentor_id
        WHERE r.id = ? LIMIT 1
    ');
    if (!$stmt) {
        return null;
    }
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc() ?: null;
    $stmt->close();
    return $row;
}

/** Tell the expert and the programme team about a new request. */
function eco_notify_new_request(mysqli $conn, int $requestId): void
{
    $r = eco_expert_request($conn, $requestId);
    if (!$r) {
        return;
    }
    $topic = $r['topic'] !== '' ? (ECO_EXPERTISE[$r['topic']] ?? $r['topic']) : 'General';
    $rows = [
        ['Venture', (string)$r['venture_name']],
        ['Area of support', $topic],
        ['Message', (string)$r['message']],
    ];
    eco_notify(
        (string)$r['mentor_email'],
        'New support request from ' . $r['venture_name'],
        'Hello ' . $r['mentor_name'] . ",\n\n" . $r['venture_name']
            . ' has asked for your support through the Expert Directory. You can accept or decline the request from your dashboard.',
        $rows,
        eco_site_url('admin/expert-requests'),
        'Review request'
    );
    eco_notify(
        eco_team_email($conn),
        'Expert request: ' . $r['venture_name'] . ' to ' . $r['mentor_name'],
        'A venture has requested support through the Expert Directory.',
        array_merge([['Expert', (string)$r['mentor_name']]], $rows),
        eco_site_url('admin/expert-requests'),
        'Open Expert Requests'
    );
}

/** Tell the venture its request changed status. */
function eco_notify_request_status(mysqli $conn, int $requestId): void
{
    $r = eco_expert_request($conn, $requestId);
    if (!$r || $r['status'] === 'pending') {
        return;
    }
    $lines = [
        'approved'  => $r['mentor_name'] . ' has accepted your support request. You can now book sessions from My Mentors.',
        'declined'  => 'Your support request to ' . $r['mentor_name'] . ' was declined. You can find other experts in the Expert Directory.',
        'completed' => 'Your support request with ' . $r['mentor_name'] . ' has been marked as completed.',
    ];
    $rows = [['Status', ECO_REQUEST_STATUSES[$r['status']] ?? $r['status']]];
    if (trim((string)$r['admin_note']) !== '') {
        $rows[] = ['Note', (string)$r['admin_note']];
    }
    eco_notify(
        (string)$r['venture_email'],
        'Your expert request: ' . (ECO_REQUEST_STATUSES[$r['status']] ?? $r['status']),
        'Hello ' . $r['venture_name'] . ",\n\n" . ($lines[$r['status']] ?? 'Your support request was updated.'),
        $rows,
        eco_site_url($r['status'] === 'approved' ? 'mentors' : 'experts?view=requests'),
        $r['status'] === 'approved' ? 'Book a session' : 'View request'
    );
}

/* --------------------------------------------------------------------------
   Districts
   -------------------------------------------------------------------------- */

/** @return array<int, array> districts ordered by region then name */
function eco_districts(mysqli $conn, string $region = ''): array
{
    eco_ensure_schema($conn);
    if ($region !== '') {
        $stmt = $conn->prepare('SELECT * FROM eco_districts WHERE region = ? ORDER BY name');
        $stmt->bind_param('s', $region);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        return $rows;
    }
    $res = $conn->query('SELECT * FROM eco_districts ORDER BY region, name');
    return $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
}

/** @return string[] district names, for dropdowns */
function eco_district_names(mysqli $conn): array
{
    eco_ensure_schema($conn);
    $res = $conn->query('SELECT name FROM eco_districts ORDER BY name');
    $names = [];
    while ($res && ($r = $res->fetch_row())) {
        $names[] = (string)$r[0];
    }
    return $names;
}

/**
 * Normalise a free-text location ("Kampala / Makindye", "kampala district")
 * to a known district name, or '' when it can't be matched.
 *
 * @param array<string,string> $lookup lowercase name => display name
 */
function eco_match_district(string $location, array $lookup): string
{
    $loc = strtolower(trim($location));
    if ($loc === '') {
        return '';
    }
    $first = trim((string)preg_split('~[/,;\-]~', $loc)[0]);
    $first = trim(preg_replace('~\s+(district|city|municipality)$~', '', $first));
    if (isset($lookup[$first])) {
        return $lookup[$first];
    }
    foreach ($lookup as $lower => $name) {
        if (preg_match('~\b' . preg_quote($lower, '~') . '\b~', $loc)) {
            return $name;
        }
    }
    return '';
}

/**
 * Learners reached by all fellowship ventures, aggregated per district from
 * M&E participant records. Returns district name => [learners, ventures].
 * Only aggregate counts are exposed; no learner details leave this function.
 */
function eco_reach_by_district(mysqli $conn, array $districtNames, int $ventureId = 0): array
{
    if (!$districtNames || !eco_table_exists($conn, 'venture_participants')
        || !eco_column_exists($conn, 'venture_participants', 'specific_location')) {
        return [];
    }

    $lookup = [];
    foreach ($districtNames as $n) {
        $lookup[strtolower($n)] = $n;
    }

    $sql = 'SELECT specific_location, venture_id, COUNT(*) AS n FROM venture_participants WHERE specific_location IS NOT NULL AND specific_location <> \'\'';
    if ($ventureId > 0) {
        $sql .= ' AND venture_id = ' . (int)$ventureId;
    }
    $sql .= ' GROUP BY specific_location, venture_id';

    $res = $conn->query($sql);
    $out = [];
    while ($res && ($r = $res->fetch_assoc())) {
        $d = eco_match_district((string)$r['specific_location'], $lookup);
        if ($d === '') {
            continue;
        }
        $out[$d]['learners'] = ($out[$d]['learners'] ?? 0) + (int)$r['n'];
        $out[$d]['ventures'][(int)$r['venture_id']] = true;
    }
    foreach ($out as $d => $v) {
        $out[$d]['ventures'] = count($v['ventures']);
    }
    return $out;
}

function eco_format_indicator($value, string $unit): string
{
    if ($value === null || $value === '') {
        return '—';
    }
    if ($unit === '%') {
        return rtrim(rtrim(number_format((float)$value, 1), '0'), '.') . '%';
    }
    return number_format((float)$value);
}

/* --------------------------------------------------------------------------
   Experts
   -------------------------------------------------------------------------- */

function eco_expert_type_label(string $type): string
{
    return ECO_EXPERT_TYPES[$type] ?? 'Mentor';
}

/* --------------------------------------------------------------------------
   Knowledge Hub
   -------------------------------------------------------------------------- */

function eco_kh_category_icon(string $category): string
{
    return ECO_KH_CATEGORY_ICONS[$category] ?? 'fa-folder';
}

/** Latest active resources in the Regulatory Updates category. */
function eco_regulatory_updates(mysqli $conn, int $limit = 4): array
{
    if (!eco_table_exists($conn, 'resources')) {
        return [];
    }
    $stmt = $conn->prepare("
        SELECT id, title, description, access_level, created_at
        FROM resources
        WHERE status = 'active' AND category = 'Regulatory Updates'
        ORDER BY created_at DESC, id DESC
        LIMIT ?
    ");
    if (!$stmt) {
        return [];
    }
    $stmt->bind_param('i', $limit);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

/** Whether logged-in ventures get "Request Required" items without waiting for approval. */
function eco_auto_approve_resources(mysqli $conn): bool
{
    if (!function_exists('get_setting')) {
        return true;
    }
    return get_setting($conn, 'resources_auto_approve_ventures', '1') === '1';
}

/* --------------------------------------------------------------------------
   Small helpers
   -------------------------------------------------------------------------- */

function eco_excerpt(?string $text, int $limit = 160): string
{
    $text = trim(preg_replace('~\s+~', ' ', strip_tags((string)$text)));
    if (mb_strlen($text) <= $limit) {
        return $text;
    }
    return rtrim(mb_substr($text, 0, $limit - 1)) . '…';
}

function eco_time_ago(?string $datetime): string
{
    $ts = $datetime ? strtotime($datetime) : false;
    if (!$ts) {
        return '';
    }
    $diff = time() - $ts;
    if ($diff < 60) {
        return 'just now';
    }
    if ($diff < 3600) {
        return floor($diff / 60) . ' min ago';
    }
    if ($diff < 86400) {
        return floor($diff / 3600) . ' h ago';
    }
    if ($diff < 86400 * 7) {
        return floor($diff / 86400) . ' d ago';
    }
    return date('j M Y', $ts);
}

function eco_safe_url(string $url): string
{
    $url = trim($url);
    return preg_match('~^https?://~i', $url) ? $url : '';
}
