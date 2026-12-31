<?php
require_once '../../includes/config.php';
require_once 'auth.php';
require_once __DIR__ . '/../../includes/ecosystem.php';

if (!isset($conn) || !($conn instanceof mysqli)) {
    die('Database connection not found.');
}

$conn->set_charset('utf8mb4');
require_page_access($conn, 'market_intelligence');
eco_ensure_schema($conn);

function mi_redirect(string $tab, string $msg, string $type = 'success'): void
{
    flash('market', $msg, $type);
    header('Location: ../market-intelligence?tab=' . urlencode($tab));
    exit;
}

/** '' or non-numeric => NULL, otherwise a clamped number. */
function mi_num($value, bool $percent = false)
{
    $value = trim(str_replace([',', '%', ' '], '', (string)$value));
    if ($value === '' || !is_numeric($value)) {
        return null;
    }
    $n = (float)$value;
    if ($percent) {
        return max(0, min(100, round($n, 2)));
    }
    return (int)max(0, round($n));
}

function mi_region(string $region): string
{
    foreach (ECO_REGIONS as $r) {
        if (strcasecmp(trim($region), $r) === 0) {
            return $r;
        }
    }
    return '';
}

/** Create or update the district itself (not its yearly figures). Returns its id, or 0. */
function mi_upsert_district(mysqli $conn, array $d, int $id = 0, bool $merge = false): int
{
    if ($id === 0) {
        $stmt = $conn->prepare('SELECT id FROM eco_districts WHERE name = ?');
        $stmt->bind_param('s', $d['name']);
        $stmt->execute();
        $id = (int)($stmt->get_result()->fetch_row()[0] ?? 0);
        $stmt->close();
    }
    if ($id > 0) {
        // An import leaves the sub-region and notes alone where the cell is blank.
        $stmt = $conn->prepare($merge
            ? "UPDATE eco_districts SET name = ?, region = ?, sub_region = IF(? = '', sub_region, ?), notes = IF(? = '', notes, ?) WHERE id = ?"
            : 'UPDATE eco_districts SET name = ?, region = ?, sub_region = COALESCE(?, ?), notes = COALESCE(?, ?) WHERE id = ?');
        $stmt->bind_param('ssssssi', $d['name'], $d['region'], $d['sub_region'], $d['sub_region'], $d['notes'], $d['notes'], $id);
        $stmt->execute();
        $stmt->close();
        return $id;
    }
    $stmt = $conn->prepare('INSERT INTO eco_districts (name, region, sub_region, notes) VALUES (?, ?, ?, ?)');
    $stmt->bind_param('ssss', $d['name'], $d['region'], $d['sub_region'], $d['notes']);
    $stmt->execute();
    $id = (int)$stmt->insert_id;
    $stmt->close();
    return $id;
}

function mi_has_figures(array $d): bool
{
    foreach (array_keys(ECO_DISTRICT_INDICATORS) as $k) {
        if ($d[$k] !== null) {
            return true;
        }
    }
    return false;
}

function mi_district_from_input(array $in): array
{
    $d = [
        'name'        => trim((string)($in['name'] ?? '')),
        'region'      => mi_region((string)($in['region'] ?? '')),
        'sub_region'  => trim((string)($in['sub_region'] ?? '')),
        'notes'       => trim((string)($in['notes'] ?? '')),
        'data_source' => mb_substr(trim((string)($in['data_source'] ?? '')), 0, 255),
        'data_year'   => null,
    ];
    foreach (ECO_DISTRICT_INDICATORS as $k => [$label, $unit]) {
        $d[$k] = mi_num($in[$k] ?? '', $unit === '%');
    }
    $year = (int)($in['data_year'] ?? 0);
    if (eco_valid_year($year)) {
        $d['data_year'] = $year;
    }
    return $d;
}

$action = (string)($_POST['action'] ?? $_GET['action'] ?? '');

/* CSV template (GET) */
if ($action === 'template') {
    $header = array_merge(['name', 'region', 'sub_region'], array_keys(ECO_DISTRICT_INDICATORS), ['data_source', 'data_year', 'notes']);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="district-data-template.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, $header);
    foreach (eco_districts($conn) as $row) {
        $row = array_merge($row, eco_district_history($conn, (int)$row['id'], false)[0] ?? []);
        $line = [];
        foreach ($header as $col) {
            $line[] = $row[$col] ?? '';
        }
        fputcsv($out, $line);
    }
    fclose($out);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ../market-intelligence');
    exit;
}

/* ---------------- Districts ---------------- */

if ($action === 'save_district') {
    $id = (int)($_POST['id'] ?? 0);
    $d = mi_district_from_input($_POST);
    if ($d['name'] === '') {
        mi_redirect('districts', 'District name is required.', 'error');
    }
    if ($d['region'] === '') {
        mi_redirect('districts', 'Choose a region for the district.', 'error');
    }
    $hasFigures = mi_has_figures($d);
    if (($hasFigures || $d['data_source'] !== '' || $d['data_year']) && ($d['data_source'] === '' || !$d['data_year'])) {
        mi_redirect('districts', 'Give both the data source and the data year.', 'error');
    }
    try {
        $districtId = mi_upsert_district($conn, $d, $id);
    } catch (mysqli_sql_exception $e) {
        mi_redirect('districts', $e->getCode() === 1062 ? 'Another district already has that name.' : 'Could not save the district.', 'error');
    }
    if (!$hasFigures) {
        mi_redirect('districts', 'District saved.');
    }
    $result = eco_save_district_year($conn, $districtId, (int)$d['data_year'], $d, $d['data_source'], (int)($ADMIN['id'] ?? 0));
    mi_redirect($result === 'saved' ? 'years' : 'districts', $result === 'saved'
        ? 'Figures for ' . $d['data_year'] . ' saved. Someone else must verify them before they are published.'
        : 'District saved. The figures for ' . $d['data_year'] . ' did not change.');
}

if ($action === 'delete_district') {
    $id = (int)($_POST['id'] ?? 0);
    if ((int)$conn->query('SELECT COUNT(*) FROM eco_schools WHERE district_id = ' . $id)->fetch_row()[0] > 0) {
        mi_redirect('districts', 'This district still has schools. Move or delete them on the Schools page first.', 'error');
    }
    $stmt = $conn->prepare('DELETE FROM eco_districts WHERE id = ? LIMIT 1');
    $stmt->bind_param('i', $id);
    $ok = $stmt->execute();
    $stmt->close();
    if ($ok) {
        $conn->query('DELETE FROM eco_district_years WHERE district_id = ' . $id);
        $u = $conn->prepare('UPDATE eco_market_insights SET district_id = NULL WHERE district_id = ?');
        $u->bind_param('i', $id);
        $u->execute();
        $u->close();
    }
    mi_redirect('districts', $ok ? 'District deleted.' : 'Delete failed.', $ok ? 'success' : 'error');
}

/* ---------------- Yearly figures ---------------- */

if ($action === 'verify_year' || $action === 'verify_all_years') {
    $userId = (int)($ADMIN['id'] ?? 0);
    $sql = "SELECT id, district_id FROM eco_district_years WHERE status = 'unverified' AND (entered_by IS NULL OR entered_by <> {$userId})";
    if ($action === 'verify_year') {
        $sql .= ' AND id = ' . (int)($_POST['id'] ?? 0);
    } elseif (($year = (int)($_POST['data_year'] ?? 0)) > 0) {
        $sql .= ' AND data_year = ' . $year;
    }
    $found = $conn->query($sql)->fetch_all(MYSQLI_ASSOC);
    foreach ($found as $row) {
        $conn->query("UPDATE eco_district_years SET status = 'verified', verified_by = {$userId}, verified_at = NOW() WHERE id = " . (int)$row['id']);
        eco_publish_district($conn, (int)$row['district_id']);
    }
    $n = count($found);
    mi_redirect('years', $n ? $n . ' record' . ($n === 1 ? '' : 's') . ' verified and published.'
        : 'Nothing was verified. Someone other than the person who entered the figures must verify them.', $n ? 'success' : 'error');
}

if ($action === 'delete_year') {
    $id = (int)($_POST['id'] ?? 0);
    $row = $conn->query('SELECT * FROM eco_district_years WHERE id = ' . $id)->fetch_assoc();
    if (!$row) {
        mi_redirect('years', 'That record no longer exists.', 'error');
    }
    $conn->query('DELETE FROM eco_district_years WHERE id = ' . $id);
    // If this year was the one on display, clear it, then fall back to the newest verified year.
    $clear = implode(', ', array_map(static fn($c) => "{$c} = NULL", array_keys(ECO_DISTRICT_INDICATORS)));
    $conn->query("UPDATE eco_districts SET {$clear}, data_source = '', data_year = NULL WHERE id = " . (int)$row['district_id'] . ' AND data_year = ' . (int)$row['data_year']);
    eco_publish_district($conn, (int)$row['district_id']);
    mi_redirect('years', 'Record deleted.');
}

if ($action === 'save_licence') {
    $licence = (string)($_POST['licence'] ?? '');
    if ($licence !== '' && !isset(ECO_OPEN_DATA_LICENCES[$licence])) {
        mi_redirect('years', 'Choose a licence from the list.', 'error');
    }
    $stmt = $conn->prepare("INSERT INTO site_settings (setting_key, setting_value) VALUES ('open_data_licence', ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
    $stmt->bind_param('s', $licence);
    $stmt->execute();
    $stmt->close();
    mi_redirect('years', $licence !== '' ? 'Open data downloads are on, under ' . $licence . '.' : 'Open data downloads are off.');
}

if ($action === 'import_districts') {
    $file = $_FILES['csv_file'] ?? null;
    if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        mi_redirect('districts', 'Choose a CSV file to import.', 'error');
    }
    if (strtolower(pathinfo((string)$file['name'], PATHINFO_EXTENSION)) !== 'csv' || (int)$file['size'] > 2 * 1024 * 1024) {
        mi_redirect('districts', 'Upload a .csv file under 2 MB.', 'error');
    }

    $fh = fopen((string)$file['tmp_name'], 'r');
    $header = $fh ? fgetcsv($fh) : false;
    if (!$header) {
        mi_redirect('districts', 'The CSV file is empty.', 'error');
    }
    $header = array_map(static fn($h) => strtolower(trim(preg_replace('/^\xEF\xBB\xBF/', '', (string)$h))), $header);
    if (!in_array('name', $header, true) || !in_array('region', $header, true)) {
        mi_redirect('districts', 'The CSV needs at least "name" and "region" columns. Download the template for the full layout.', 'error');
    }

    $saved = 0;
    $unchanged = 0;
    $skipped = [];
    $line = 1;
    while (($row = fgetcsv($fh)) !== false) {
        $line++;
        if (count(array_filter($row, static fn($v) => trim((string)$v) !== '')) === 0) {
            continue;
        }
        $in = [];
        foreach ($header as $i => $col) {
            $in[$col] = $row[$i] ?? '';
        }
        $d = mi_district_from_input($in);
        if ($d['name'] === '' || $d['region'] === '' || $d['data_source'] === '' || !$d['data_year'] || !mi_has_figures($d)) {
            $skipped[] = $line;
            continue;
        }
        $districtId = mi_upsert_district($conn, $d, 0, true);
        if (eco_save_district_year($conn, $districtId, (int)$d['data_year'], $d, $d['data_source'], (int)($ADMIN['id'] ?? 0), true) === 'saved') {
            $saved++;
        } else {
            $unchanged++;
        }
    }
    fclose($fh);

    $msg = "Saved {$saved} district record" . ($saved === 1 ? '' : 's') . '.' . ($saved ? ' Someone else must verify them before they are published.' : '')
        . ($unchanged ? " {$unchanged} had no changes." : '');
    if ($skipped) {
        $msg .= ' Skipped rows ' . implode(', ', array_slice($skipped, 0, 15)) . (count($skipped) > 15 ? '…' : '')
            . ' (each row needs a name, a region of Central, Eastern, Northern or Western, a data source, a data year and at least one figure).';
    }
    mi_redirect($saved > 0 ? 'years' : 'districts', $msg, $saved + $unchanged > 0 ? 'success' : 'error');
}

/* ---------------- Insights ---------------- */

if ($action === 'save_insight') {
    $id       = (int)($_POST['id'] ?? 0);
    $title    = mb_substr(trim((string)($_POST['title'] ?? '')), 0, 255);
    $category = in_array($_POST['category'] ?? '', ECO_INSIGHT_CATEGORIES, true) ? (string)$_POST['category'] : ECO_INSIGHT_CATEGORIES[0];
    $summary  = trim((string)($_POST['summary'] ?? ''));
    $body     = trim((string)($_POST['body'] ?? ''));
    $district = (int)($_POST['district_id'] ?? 0) ?: null;
    $region   = mi_region((string)($_POST['region'] ?? ''));
    $srcName  = mb_substr(trim((string)($_POST['source_name'] ?? '')), 0, 255);
    $srcUrl   = eco_safe_url((string)($_POST['source_url'] ?? ''));
    $pub      = trim((string)($_POST['published_on'] ?? ''));
    $pub      = preg_match('~^\d{4}-\d{2}-\d{2}$~', $pub) ? $pub : date('Y-m-d');
    $status   = ($_POST['status'] ?? '') === 'draft' ? 'draft' : 'published';
    $adminId  = (int)($ADMIN['id'] ?? 0);

    if ($title === '') {
        mi_redirect('insights', 'Title is required.', 'error');
    }
    if (trim((string)($_POST['source_url'] ?? '')) !== '' && $srcUrl === '') {
        mi_redirect('insights', 'Source link must start with http:// or https://.', 'error');
    }

    if ($id > 0) {
        $stmt = $conn->prepare('UPDATE eco_market_insights SET title=?, category=?, summary=?, body=?, district_id=?, region=?, source_name=?, source_url=?, published_on=?, status=? WHERE id=?');
        $stmt->bind_param('ssssisssssi', $title, $category, $summary, $body, $district, $region, $srcName, $srcUrl, $pub, $status, $id);
    } else {
        $stmt = $conn->prepare('INSERT INTO eco_market_insights (title, category, summary, body, district_id, region, source_name, source_url, published_on, status, created_by) VALUES (?,?,?,?,?,?,?,?,?,?,?)');
        $stmt->bind_param('ssssisssssi', $title, $category, $summary, $body, $district, $region, $srcName, $srcUrl, $pub, $status, $adminId);
    }
    $ok = $stmt->execute();
    $stmt->close();
    mi_redirect('insights', $ok ? 'Insight saved.' : 'Could not save insight: ' . $conn->error, $ok ? 'success' : 'error');
}

if ($action === 'delete_insight') {
    $id = (int)($_POST['id'] ?? 0);
    $stmt = $conn->prepare('DELETE FROM eco_market_insights WHERE id = ? LIMIT 1');
    $stmt->bind_param('i', $id);
    $ok = $stmt->execute();
    $stmt->close();
    mi_redirect('insights', $ok ? 'Insight deleted.' : 'Delete failed.', $ok ? 'success' : 'error');
}

mi_redirect('districts', 'Unknown action.', 'error');
