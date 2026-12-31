<?php
/**
 * Organisations, opportunities, yearly district data, schools and open data.
 * Loaded by ecosystem.php. Tables are created on first use; the same schema is
 * kept as a reviewed migration in admin/database/2026_12_31_audit_recommendations.sql.
 */

if (defined('ECO_DATA_LOADED')) {
    return;
}
define('ECO_DATA_LOADED', true);

/* --------------------------------------------------------------------------
   Reference lists
   -------------------------------------------------------------------------- */

/** Directory groups agreed in the Phase 2 plan: key => [singular, plural, icon]. */
const ECO_ORG_TYPES = [
    'partner'     => ['Partner', 'Partners', 'fa-handshake'],
    'investor'    => ['Investor', 'Investors', 'fa-coins'],
    'incubator'   => ['Incubator', 'Incubators', 'fa-seedling'],
    'accelerator' => ['Accelerator', 'Accelerators', 'fa-rocket'],
    'government'  => ['Government agency', 'Government agencies', 'fa-landmark'],
    'university'  => ['University', 'Universities', 'fa-university'],
];

const ECO_OPPORTUNITY_TYPES = [
    'funding'   => ['Funding', 'fa-coins', 'green'],
    'tender'    => ['Tender', 'fa-file-signature', 'blue'],
    'event'     => ['Event', 'fa-calendar-alt', 'violet'],
    'challenge' => ['Challenge', 'fa-trophy', 'amber'],
];

/** Same stages as venture profiles (admin/ventures.php). */
const ECO_LIFECYCLE_STAGES = [
    'idea'     => 'Idea',
    'mvp'      => 'MVP',
    'pre_seed' => 'Pre-Seed',
    'seed'     => 'Seed',
    'series_a' => 'Series A',
    'growth'   => 'Growth',
];

/** Categories that must name an author, a publisher and a publication date. */
const ECO_PUBLICATION_CATEGORIES = ['Research Reports', 'Policy Briefs'];

const ECO_SCHOOL_LEVELS = [
    'pre_primary' => 'Pre-primary',
    'primary'     => 'Primary',
    'secondary'   => 'Secondary',
    'tertiary'    => 'Tertiary / vocational',
];

const ECO_SCHOOL_OWNERSHIP = ['government' => 'Government', 'private' => 'Private', 'community' => 'Community'];

/** Rough limits of Uganda, to catch swapped or mistyped coordinates. */
const ECO_UGANDA_BOUNDS = ['lat' => [-1.6, 4.4], 'lng' => [29.4, 35.2]];

const ECO_OPEN_DATA_LICENCES = [
    'CC BY 4.0'    => 'https://creativecommons.org/licenses/by/4.0/',
    'CC BY-SA 4.0' => 'https://creativecommons.org/licenses/by-sa/4.0/',
    'CC0 1.0'      => 'https://creativecommons.org/publicdomain/zero/1.0/',
    'ODbL 1.0'     => 'https://opendatacommons.org/licenses/odbl/1-0/',
];

/* --------------------------------------------------------------------------
   Schema (called by eco_ensure_schema)
   -------------------------------------------------------------------------- */

function eco_ensure_data_schema(mysqli $conn, string $opts): void
{
    $conn->query("
        CREATE TABLE IF NOT EXISTS eco_organisations (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(190) NOT NULL,
            type VARCHAR(20) NOT NULL,
            description TEXT NULL,
            focus VARCHAR(255) NOT NULL DEFAULT '',
            website VARCHAR(500) NOT NULL DEFAULT '',
            email VARCHAR(190) NOT NULL DEFAULT '',
            phone VARCHAR(60) NOT NULL DEFAULT '',
            location VARCHAR(190) NOT NULL DEFAULT '',
            logo VARCHAR(500) NOT NULL DEFAULT '',
            visibility ENUM('private','public') NOT NULL DEFAULT 'private',
            status ENUM('active','archived') NOT NULL DEFAULT 'active',
            source_table VARCHAR(20) NULL,
            source_id INT UNSIGNED NULL,
            created_by INT UNSIGNED NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_eco_org_source (source_table, source_id),
            KEY idx_eco_org_list (status, visibility, type, name)
        ) {$opts}
    ");

    $conn->query("
        CREATE TABLE IF NOT EXISTS eco_opportunities (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            title VARCHAR(255) NOT NULL,
            type VARCHAR(20) NOT NULL,
            organisation_id INT UNSIGNED NULL,
            organisation_name VARCHAR(190) NOT NULL DEFAULT '',
            summary TEXT NULL,
            eligibility TEXT NULL,
            amount VARCHAR(120) NOT NULL DEFAULT '',
            location VARCHAR(190) NOT NULL DEFAULT '',
            link VARCHAR(500) NOT NULL DEFAULT '',
            deadline DATE NOT NULL,
            status ENUM('draft','published','closed') NOT NULL DEFAULT 'draft',
            created_by INT UNSIGNED NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            KEY idx_eco_opp_list (status, deadline, type),
            KEY idx_eco_opp_org (organisation_id)
        ) {$opts}
    ");

    $yearsExist = $conn->query("SHOW TABLES LIKE 'eco_district_years'")->num_rows > 0;
    $conn->query("
        CREATE TABLE IF NOT EXISTS eco_district_years (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            district_id INT UNSIGNED NOT NULL,
            data_year SMALLINT UNSIGNED NOT NULL,
            population INT UNSIGNED NULL,
            primary_schools INT UNSIGNED NULL,
            secondary_schools INT UNSIGNED NULL,
            learners_enrolled INT UNSIGNED NULL,
            teachers INT UNSIGNED NULL,
            literacy_rate DECIMAL(5,2) NULL,
            internet_access DECIMAL(5,2) NULL,
            electricity_access DECIMAL(5,2) NULL,
            mobile_phone_access DECIMAL(5,2) NULL,
            data_source VARCHAR(255) NOT NULL,
            status ENUM('unverified','verified') NOT NULL DEFAULT 'unverified',
            entered_by INT UNSIGNED NULL,
            verified_by INT UNSIGNED NULL,
            verified_at DATETIME NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_eco_district_year (district_id, data_year),
            KEY idx_eco_dy_status (status, data_year)
        ) {$opts}
    ");
    if (!$yearsExist) {
        // Keep what is already recorded as the first year of each district's history.
        $cols = implode(', ', array_keys(ECO_DISTRICT_INDICATORS));
        $conn->query("
            INSERT IGNORE INTO eco_district_years (district_id, data_year, {$cols}, data_source)
            SELECT id, data_year, {$cols}, data_source FROM eco_districts
            WHERE data_year IS NOT NULL AND data_source <> ''
        ");
    }

    $conn->query("
        CREATE TABLE IF NOT EXISTS eco_schools (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            dedupe_key CHAR(40) NOT NULL,
            name VARCHAR(190) NOT NULL,
            code VARCHAR(60) NOT NULL DEFAULT '',
            level VARCHAR(20) NOT NULL,
            ownership VARCHAR(20) NOT NULL DEFAULT '',
            district_id INT UNSIGNED NOT NULL,
            sub_county VARCHAR(120) NOT NULL DEFAULT '',
            latitude DECIMAL(9,6) NULL,
            longitude DECIMAL(9,6) NULL,
            data_source VARCHAR(255) NOT NULL,
            data_year SMALLINT UNSIGNED NOT NULL,
            status ENUM('unverified','verified') NOT NULL DEFAULT 'unverified',
            entered_by INT UNSIGNED NULL,
            verified_by INT UNSIGNED NULL,
            verified_at DATETIME NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_eco_school (dedupe_key),
            KEY idx_eco_school_list (district_id, status, level),
            KEY idx_eco_school_status (status)
        ) {$opts}
    ");

    if ($conn->query("SHOW TABLES LIKE 'resources'")->num_rows > 0) {
        foreach ([
            'lifecycle_stages' => "VARCHAR(120) NOT NULL DEFAULT ''",
            'author'           => "VARCHAR(190) NOT NULL DEFAULT ''",
            'publisher'        => "VARCHAR(190) NOT NULL DEFAULT ''",
            'published_on'     => 'DATE NULL',
        ] as $column => $definition) {
            if (!eco_column_exists($conn, 'resources', $column)) {
                $conn->query("ALTER TABLE resources ADD COLUMN {$column} {$definition}");
            }
        }
    }
}

/* --------------------------------------------------------------------------
   Organisations
   -------------------------------------------------------------------------- */

/**
 * Bring investors and partners into the organisation directory. Their own
 * pages stay the place to edit name, website and logo; type, description and
 * visibility are managed in the directory and never overwritten here.
 * Partners already shown on the homepage start public, investors private.
 */
function eco_sync_organisations(mysqli $conn): void
{
    try {
        $want = [];
        if ($conn->query("SHOW TABLES LIKE 'partners'")->num_rows > 0) {
            foreach ($conn->query('SELECT * FROM partners ORDER BY id')->fetch_all(MYSQLI_ASSOC) as $p) {
                $want['partners:' . (int)$p['id']] = [
                    'name' => $p['name'] ?? '', 'type' => 'partner', 'description' => $p['description'] ?? '',
                    'website' => $p['website'] ?? '', 'logo' => $p['logo'] ?? '', 'focus' => '', 'location' => '',
                    'visibility' => (int)$p['status'] === 1 ? 'public' : 'private',
                    'status' => (int)$p['status'] === 1 ? 'active' : 'archived',
                ];
            }
        }
        if ($conn->query("SHOW TABLES LIKE 'investors'")->num_rows > 0) {
            // Several people can work for one firm; the firm is listed once.
            $firms = [];
            foreach ($conn->query("SELECT * FROM investors WHERE status = 'approved' ORDER BY id")->fetch_all(MYSQLI_ASSOC) as $i) {
                $firm = trim((string)($i['firm_name'] ?? ''));
                $key = mb_strtolower($firm);
                if ($firm !== '' && isset($firms[$key])) {
                    continue;
                }
                $firms[$key] = true;
                $want['investors:' . (int)$i['id']] = [
                    'name' => $firm !== '' ? $firm : ($i['name'] ?? ''),
                    'type' => ($i['investor_type'] ?? '') === 'accelerator' ? 'accelerator' : 'investor',
                    'description' => '', 'website' => $i['website'] ?? '', 'logo' => '',
                    'focus' => $i['sector_focus'] ?? '', 'location' => $i['location'] ?? '',
                    'visibility' => 'private', 'status' => 'active',
                ];
            }
        }

        $have = [];
        foreach ($conn->query('SELECT id, source_table, source_id FROM eco_organisations WHERE source_table IS NOT NULL')->fetch_all(MYSQLI_ASSOC) as $o) {
            $have[$o['source_table'] . ':' . (int)$o['source_id']] = (int)$o['id'];
        }

        $ins = $conn->prepare('INSERT IGNORE INTO eco_organisations (name, type, description, focus, website, location, logo, visibility, status, source_table, source_id) VALUES (?,?,?,?,?,?,?,?,?,?,?)');
        $upd = $conn->prepare('UPDATE eco_organisations SET name = ?, focus = ?, website = ?, location = ?, logo = ?, status = ? WHERE id = ?');
        foreach ($want as $key => $w) {
            $name = mb_substr(trim((string)$w['name']), 0, 190);
            if ($name === '') {
                unset($want[$key]);
                continue;
            }
            $focus = mb_substr((string)$w['focus'], 0, 255);
            $site  = eco_safe_url((string)$w['website']);
            $place = mb_substr((string)$w['location'], 0, 190);
            $logo  = mb_substr((string)$w['logo'], 0, 500);
            if (isset($have[$key])) {
                $upd->bind_param('ssssssi', $name, $focus, $site, $place, $logo, $w['status'], $have[$key]);
                $upd->execute();
            } else {
                [$table, $id] = explode(':', $key);
                $id = (int)$id;
                $desc = (string)$w['description'];
                $ins->bind_param('ssssssssssi', $name, $w['type'], $desc, $focus, $site, $place, $logo, $w['visibility'], $w['status'], $table, $id);
                $ins->execute();
            }
        }
        $ins->close();
        $upd->close();

        // The source was deleted or is no longer approved.
        $gone = array_diff_key($have, $want);
        if ($gone) {
            $ids = implode(',', array_map('intval', $gone));
            $conn->query("UPDATE eco_opportunities SET organisation_id = NULL WHERE organisation_id IN ({$ids})");
            $conn->query("DELETE FROM eco_organisations WHERE id IN ({$ids})");
        }
    } catch (Throwable $e) {
        error_log('eco_sync_organisations failed: ' . $e->getMessage());
    }
}

function eco_org_type_label(string $type, bool $plural = false): string
{
    return ECO_ORG_TYPES[$type][$plural ? 1 : 0] ?? 'Organisation';
}

/** First name of the approved investor or partner page that owns a linked entry. */
function eco_org_source_label(?string $table): string
{
    return ['investors' => 'Investors page', 'partners' => 'Partners page'][$table] ?? '';
}

/* --------------------------------------------------------------------------
   Yearly district data
   -------------------------------------------------------------------------- */

/**
 * Save one district's figures for one year. A changed row goes back to
 * unverified and is only published once somebody else verifies it.
 *
 * @param array $values indicator => number|null
 * @param bool  $merge  keep the stored figure where the new one is blank (CSV import)
 * @return string 'saved' or 'unchanged'
 */
function eco_save_district_year(mysqli $conn, int $districtId, int $year, array $values, string $source, int $userId, bool $merge = false): string
{
    $keys = array_keys(ECO_DISTRICT_INDICATORS);
    $stmt = $conn->prepare('SELECT * FROM eco_district_years WHERE district_id = ? AND data_year = ?');
    $stmt->bind_param('ii', $districtId, $year);
    $stmt->execute();
    $old = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $new = [];
    foreach ($keys as $k) {
        $v = $values[$k] ?? null;
        $new[$k] = $v === null && $merge && $old ? $old[$k] : $v;
    }
    if ($old) {
        $same = $old['data_source'] === $source;
        foreach ($keys as $k) {
            $a = $old[$k] === null ? null : round((float)$old[$k], 2);
            $b = $new[$k] === null ? null : round((float)$new[$k], 2);
            $same = $same && $a === $b;
        }
        if ($same) {
            return 'unchanged';
        }
    }

    $cols = array_merge(['district_id', 'data_year'], $keys, ['data_source', 'entered_by']);
    $params = array_merge([$districtId, $year], array_values($new), [$source, $userId > 0 ? $userId : null]);
    $update = implode(', ', array_map(static fn($c) => "{$c} = VALUES({$c})", array_slice($cols, 2)));
    $stmt = $conn->prepare('INSERT INTO eco_district_years (' . implode(', ', $cols) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ")
        ON DUPLICATE KEY UPDATE {$update}, status = 'unverified', verified_by = NULL, verified_at = NULL");
    $stmt->bind_param(str_repeat('s', count($params)), ...$params);
    $stmt->execute();
    $stmt->close();
    return 'saved';
}

/** Show a district's newest verified year on the district and market pages. */
function eco_publish_district(mysqli $conn, int $districtId): void
{
    $set = implode(', ', array_map(static fn($c) => "d.{$c} = y.{$c}", array_keys(ECO_DISTRICT_INDICATORS)));
    $stmt = $conn->prepare("
        UPDATE eco_districts d
        JOIN eco_district_years y ON y.district_id = d.id AND y.status = 'verified'
        SET {$set}, d.data_source = y.data_source, d.data_year = y.data_year
        WHERE d.id = ? AND y.data_year = (
            SELECT MAX(z.data_year) FROM (SELECT district_id, data_year FROM eco_district_years WHERE status = 'verified') z WHERE z.district_id = d.id
        )
    ");
    $stmt->bind_param('i', $districtId);
    $stmt->execute();
    $stmt->close();
}

/** @return array<int,array> yearly rows of one district, newest first */
function eco_district_history(mysqli $conn, int $districtId, bool $verifiedOnly = true): array
{
    $sql = 'SELECT * FROM eco_district_years WHERE district_id = ?' . ($verifiedOnly ? " AND status = 'verified'" : '') . ' ORDER BY data_year DESC';
    $stmt = $conn->prepare($sql);
    $stmt->bind_param('i', $districtId);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

/** "Source: X (2024) · Verified", for the figures currently shown for a district. */
function eco_district_source_line(mysqli $conn, array $district): string
{
    $source = trim($district['data_source'] . ($district['data_year'] ? ' (' . $district['data_year'] . ')' : ''));
    if ($source === '') {
        return '';
    }
    $verified = false;
    foreach (eco_district_history($conn, (int)$district['id']) as $y) {
        $verified = $verified || (int)$y['data_year'] === (int)$district['data_year'];
    }
    return 'Source: ' . $source . ' · ' . ($verified ? 'Verified' : 'Not yet verified');
}

/** Table of the verified years of a district, shown when there are at least two. */
function eco_render_district_trend(mysqli $conn, int $districtId, string $class): void
{
    $years = array_reverse(array_slice(eco_district_history($conn, $districtId), 0, 5));
    if (count($years) < 2) {
        return;
    }
    echo '<h4>Change over time</h4><div class="mi-table-wrap table-wrap"><table class="' . eco_h($class) . '"><thead><tr><th scope="col">Indicator</th>';
    foreach ($years as $y) {
        echo '<th scope="col" class="num">' . (int)$y['data_year'] . '</th>';
    }
    echo '</tr></thead><tbody>';
    foreach (ECO_DISTRICT_INDICATORS as $k => [$label, $unit]) {
        if (!array_filter(array_column($years, $k), static fn($v) => $v !== null)) {
            continue;
        }
        echo '<tr><th scope="row">' . eco_h($label) . '</th>';
        foreach ($years as $y) {
            echo '<td class="num">' . eco_h(eco_format_indicator($y[$k], $unit)) . '</td>';
        }
        echo '</tr>';
    }
    echo '</tbody></table></div>';
}

/* --------------------------------------------------------------------------
   Schools
   -------------------------------------------------------------------------- */

function eco_school_key(string $code, int $districtId, string $level, string $subCounty, string $name): string
{
    return $code !== ''
        ? sha1('code|' . mb_strtolower($code))
        : sha1(implode('|', ['name', $districtId, $level, mb_strtolower($subCounty), mb_strtolower($name)]));
}

/**
 * Clean and check one school.
 *
 * @param array<string,int> $districts lowercase district name => id
 * @return array{0:?array,1:string} the row to save, or null and the reason
 */
function eco_school_from_input(array $in, array $districts): array
{
    $text = static fn(string $k, int $max): string => mb_substr(trim((string)($in[$k] ?? '')), 0, $max);
    $name = $text('name', 190);
    if ($name === '') {
        return [null, 'school name is missing'];
    }
    $level = str_replace(['-', ' '], '_', strtolower($text('level', 40)));
    $level = ['preprimary' => 'pre_primary', 'nursery' => 'pre_primary', 'vocational' => 'tertiary'][$level] ?? $level;
    if (!isset(ECO_SCHOOL_LEVELS[$level])) {
        return [null, 'level is not ' . implode(', ', array_keys(ECO_SCHOOL_LEVELS))];
    }
    $ownership = strtolower($text('ownership', 40));
    if ($ownership !== '' && !isset(ECO_SCHOOL_OWNERSHIP[$ownership])) {
        return [null, 'ownership is not ' . implode(', ', array_keys(ECO_SCHOOL_OWNERSHIP))];
    }
    $districtId = $districts[mb_strtolower($text('district', 120))] ?? 0;
    if ($districtId === 0) {
        return [null, 'district is not in District Data'];
    }
    $source = $text('data_source', 255);
    $year = (int)($in['data_year'] ?? 0);
    if ($source === '' || !eco_valid_year($year)) {
        return [null, 'data source and year are required'];
    }
    $lat = $text('latitude', 20);
    $lng = $text('longitude', 20);
    if (($lat === '') !== ($lng === '')) {
        return [null, 'latitude and longitude must both be given'];
    }
    if ($lat !== '') {
        [$latMin, $latMax] = ECO_UGANDA_BOUNDS['lat'];
        [$lngMin, $lngMax] = ECO_UGANDA_BOUNDS['lng'];
        if (!is_numeric($lat) || !is_numeric($lng) || $lat < $latMin || $lat > $latMax || $lng < $lngMin || $lng > $lngMax) {
            return [null, 'coordinates are outside Uganda'];
        }
    }
    $code = $text('code', 60);
    $sub = $text('sub_county', 120);
    return [[
        'dedupe_key' => eco_school_key($code, $districtId, $level, $sub, $name),
        'name' => $name, 'code' => $code, 'level' => $level, 'ownership' => $ownership,
        'district_id' => $districtId, 'sub_county' => $sub,
        'latitude' => $lat === '' ? null : round((float)$lat, 6),
        'longitude' => $lng === '' ? null : round((float)$lng, 6),
        'data_source' => $source, 'data_year' => $year,
    ], ''];
}

function eco_valid_year(int $year): bool
{
    return $year >= 1990 && $year <= (int)date('Y') + 1;
}

/** Verified schools with coordinates, for the map of one district. */
function eco_district_schools(mysqli $conn, int $districtId): array
{
    $stmt = $conn->prepare("SELECT name, level, ownership, sub_county, latitude, longitude, data_source, data_year FROM eco_schools WHERE district_id = ? AND status = 'verified' AND latitude IS NOT NULL ORDER BY name LIMIT 3000");
    $stmt->bind_param('i', $districtId);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

/* --------------------------------------------------------------------------
   Open data and shared page parts
   -------------------------------------------------------------------------- */

/** @return array{0:string,1:string} licence name and link, or empty strings until one is chosen */
function eco_open_data_licence(mysqli $conn): array
{
    $name = get_setting($conn, 'open_data_licence', '');
    return isset(ECO_OPEN_DATA_LICENCES[$name]) ? [$name, ECO_OPEN_DATA_LICENCES[$name]] : ['', ''];
}

/** Stop spreadsheet programs from running text that looks like a formula. */
function eco_csv_text($value): string
{
    $value = (string)($value ?? '');
    return $value !== '' && !is_numeric($value) && preg_match('~^[=+\-@\t\r]~', $value) ? "'" . $value : $value;
}

/** Tabs shared by the public Knowledge Hub pages. */
function eco_hub_nav(string $current): void
{
    $items = [
        'resources'       => ['fa-book-open', 'Resources'],
        'opportunities'   => ['fa-bullhorn', 'Opportunities'],
        'directory'       => ['fa-sitemap', 'Directory'],
        'market-insights' => ['fa-map-marked-alt', 'Market Insights'],
        'open-data'       => ['fa-database', 'Open Data'],
        'join-expert'     => ['fa-hands-helping', 'Experts'],
    ];
    echo '<nav class="kh-subnav" aria-label="Knowledge Hub sections">';
    foreach ($items as $url => [$icon, $label]) {
        echo '<a href="' . $url . '"' . ($url === $current ? ' class="is-active" aria-current="page"' : '') . '><i class="fas ' . $icon . '" aria-hidden="true"></i> ' . $label . '</a>';
    }
    echo '</nav>';
}

/** @return string[] stage keys from a stored list or submitted array */
function eco_lifecycle_keys($value): array
{
    $keys = is_array($value) ? $value : explode(',', (string)$value);
    return array_values(array_intersect(array_keys(ECO_LIFECYCLE_STAGES), array_map(static fn($v) => is_string($v) ? trim($v) : '', $keys)));
}

/** "By A. Author · Publisher · 3 Mar 2026" for research reports and policy briefs. */
function eco_publication_line(array $resource): string
{
    $parts = [];
    if (trim((string)($resource['author'] ?? '')) !== '') {
        $parts[] = 'By ' . trim((string)$resource['author']);
    }
    if (trim((string)($resource['publisher'] ?? '')) !== '') {
        $parts[] = trim((string)$resource['publisher']);
    }
    if (!empty($resource['published_on'])) {
        $parts[] = date('j M Y', strtotime((string)$resource['published_on']));
    }
    return implode(' · ', $parts);
}
