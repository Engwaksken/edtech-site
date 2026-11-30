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

/** Insert or update one district by name. Returns true on success. */
function mi_upsert_district(mysqli $conn, array $d, int $id = 0): bool
{
    $cols = ['name', 'region', 'sub_region'];
    foreach (array_keys(ECO_DISTRICT_INDICATORS) as $k) {
        $cols[] = $k;
    }
    $cols = array_merge($cols, ['notes', 'data_source', 'data_year']);

    $values = [];
    foreach ($cols as $c) {
        $values[] = $d[$c] ?? null;
    }
    $types = str_repeat('s', count($cols));

    if ($id > 0) {
        $set = implode(', ', array_map(static fn($c) => "`$c` = ?", $cols));
        $stmt = $conn->prepare("UPDATE eco_districts SET $set WHERE id = ?");
        if (!$stmt) {
            return false;
        }
        $values[] = $id;
        $stmt->bind_param($types . 'i', ...$values);
    } else {
        $place = implode(',', array_fill(0, count($cols), '?'));
        $update = implode(', ', array_map(static fn($c) => "`$c` = VALUES(`$c`)", array_slice($cols, 1)));
        $stmt = $conn->prepare('INSERT INTO eco_districts (`' . implode('`,`', $cols) . "`) VALUES ($place) ON DUPLICATE KEY UPDATE $update");
        if (!$stmt) {
            return false;
        }
        $stmt->bind_param($types, ...$values);
    }

    $ok = $stmt->execute();
    $stmt->close();
    return $ok;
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
    if ($year >= 1990 && $year <= (int)date('Y') + 1) {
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
    $ok = mi_upsert_district($conn, $d, $id);
    mi_redirect('districts', $ok ? 'District saved.' : 'Could not save district: ' . $conn->error, $ok ? 'success' : 'error');
}

if ($action === 'delete_district') {
    $id = (int)($_POST['id'] ?? 0);
    $stmt = $conn->prepare('DELETE FROM eco_districts WHERE id = ? LIMIT 1');
    $stmt->bind_param('i', $id);
    $ok = $stmt->execute();
    $stmt->close();
    if ($ok) {
        $u = $conn->prepare('UPDATE eco_market_insights SET district_id = NULL WHERE district_id = ?');
        $u->bind_param('i', $id);
        $u->execute();
        $u->close();
    }
    mi_redirect('districts', $ok ? 'District deleted.' : 'Delete failed.', $ok ? 'success' : 'error');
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
        if ($d['name'] === '' || $d['region'] === '') {
            $skipped[] = $line;
            continue;
        }
        if (mi_upsert_district($conn, $d)) {
            $saved++;
        } else {
            $skipped[] = $line;
        }
    }
    fclose($fh);

    $msg = "Imported {$saved} district" . ($saved === 1 ? '' : 's') . '.';
    if ($skipped) {
        $msg .= ' Skipped rows ' . implode(', ', array_slice($skipped, 0, 15)) . (count($skipped) > 15 ? '…' : '')
            . ' (missing name or a region other than Central, Eastern, Northern or Western).';
    }
    mi_redirect('districts', $msg, $saved > 0 ? 'success' : 'error');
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
