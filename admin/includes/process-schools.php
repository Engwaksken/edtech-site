<?php
declare(strict_types=1);

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../../includes/ecosystem.php';

$conn->set_charset('utf8mb4');
eco_ensure_schema($conn);

const SCHOOL_COLUMNS = ['name', 'code', 'level', 'ownership', 'district', 'sub_county', 'latitude', 'longitude', 'data_source', 'data_year'];

function schools_redirect(string $message, string $type = 'success'): never
{
    flash('schools', $message, $type);
    header('Location: ../schools');
    exit;
}

/** Insert, or update the school with the same key. A changed school must be verified again. */
function school_upsert(mysqli $conn): mysqli_stmt
{
    $changed = "NOT (name <=> VALUES(name) AND code <=> VALUES(code) AND level <=> VALUES(level) AND ownership <=> VALUES(ownership)
        AND district_id <=> VALUES(district_id) AND sub_county <=> VALUES(sub_county) AND latitude <=> VALUES(latitude)
        AND longitude <=> VALUES(longitude) AND data_source <=> VALUES(data_source) AND data_year <=> VALUES(data_year))";
    return $conn->prepare("
        INSERT INTO eco_schools (dedupe_key, name, code, level, ownership, district_id, sub_county, latitude, longitude, data_source, data_year, entered_by)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?)
        ON DUPLICATE KEY UPDATE
            status = IF({$changed}, 'unverified', status),
            verified_by = IF({$changed}, NULL, verified_by),
            verified_at = IF({$changed}, NULL, verified_at),
            entered_by = IF({$changed}, VALUES(entered_by), entered_by),
            name = VALUES(name), code = VALUES(code), level = VALUES(level), ownership = VALUES(ownership),
            district_id = VALUES(district_id), sub_county = VALUES(sub_county), latitude = VALUES(latitude),
            longitude = VALUES(longitude), data_source = VALUES(data_source), data_year = VALUES(data_year)
    ");
}

$userId = (int)$ADMIN['id'];
$action = (string)($_POST['action'] ?? $_GET['action'] ?? '');
if ($action === 'template' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="schools-template.csv"');
    fputcsv(fopen('php://output', 'w'), SCHOOL_COLUMNS);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ../schools');
    exit;
}
site_require_csrf();

$id = (int)($_POST['id'] ?? 0);
$districts = [];
foreach (eco_districts($conn) as $d) {
    $districts[mb_strtolower($d['name'])] = (int)$d['id'];
}

if ($action === 'save') {
    [$row, $why] = eco_school_from_input($_POST, $districts);
    if (!$row) {
        schools_redirect('School not saved: ' . $why . '.', 'error');
    }
    $stmt = $conn->prepare('SELECT id FROM eco_schools WHERE dedupe_key = ? AND id <> ?');
    $stmt->bind_param('si', $row['dedupe_key'], $id);
    $stmt->execute();
    if ($stmt->get_result()->num_rows > 0) {
        schools_redirect('School not saved: this school is already in the list.', 'error');
    }
    $stmt->close();
    if ($id > 0) {
        // Move the row to its new key first so the upsert below finds it.
        $stmt = $conn->prepare('UPDATE eco_schools SET dedupe_key = ? WHERE id = ?');
        $stmt->bind_param('si', $row['dedupe_key'], $id);
        $stmt->execute();
        $stmt->close();
    }
    $stmt = school_upsert($conn);
    $params = array_merge(array_values($row), [$userId]);
    $stmt->bind_param(str_repeat('s', count($params)), ...$params);
    $stmt->execute();
    schools_redirect('School saved. Someone else must verify it before it becomes public.');
}

if ($action === 'verify' || $action === 'verify_batch') {
    $set = "UPDATE eco_schools SET status = 'verified', verified_by = ?, verified_at = NOW() WHERE status = 'unverified' AND (entered_by IS NULL OR entered_by <> ?) AND ";
    if ($action === 'verify') {
        $stmt = $conn->prepare($set . 'id = ?');
        $stmt->bind_param('iii', $userId, $userId, $id);
    } else {
        $source = (string)($_POST['data_source'] ?? '');
        $year = (int)($_POST['data_year'] ?? 0);
        $stmt = $conn->prepare($set . 'data_source = ? AND data_year = ?');
        $stmt->bind_param('iisi', $userId, $userId, $source, $year);
    }
    $stmt->execute();
    $n = $stmt->affected_rows;
    $stmt->close();
    $n > 0
        ? schools_redirect(number_format($n) . ' school' . ($n === 1 ? '' : 's') . ' verified.')
        : schools_redirect('Nothing was verified. Someone other than the person who entered the data must verify it.', 'error');
}

if ($action === 'delete' && $id > 0) {
    $conn->query('DELETE FROM eco_schools WHERE id = ' . $id);
    schools_redirect('School deleted.');
}

if ($action === 'import') {
    $file = $_FILES['csv_file'] ?? null;
    if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string)$file['tmp_name'])) {
        schools_redirect('Choose a CSV file to import.', 'error');
    }
    if (strtolower(pathinfo((string)$file['name'], PATHINFO_EXTENSION)) !== 'csv' || (int)$file['size'] > 10 * 1024 * 1024) {
        schools_redirect('Upload a .csv file under 10 MB.', 'error');
    }
    $fh = fopen((string)$file['tmp_name'], 'r');
    $header = $fh ? fgetcsv($fh) : false;
    $header = $header ? array_map(static fn($v) => strtolower(trim((string)preg_replace('/^\xEF\xBB\xBF/', '', (string)$v))), $header) : [];
    if ($missing = array_diff(['name', 'level', 'district', 'data_source', 'data_year'], $header)) {
        schools_redirect('The CSV is missing these columns: ' . implode(', ', $missing) . '.', 'error');
    }

    set_time_limit(300);
    $saved = 0;
    $line = 1;
    $reasons = [];
    $stmt = school_upsert($conn);
    $conn->begin_transaction();
    while (($cells = fgetcsv($fh)) !== false) {
        $line++;
        if (trim(implode('', array_map('strval', $cells))) === '') {
            continue;
        }
        $in = [];
        foreach ($header as $i => $column) {
            $in[$column] = $cells[$i] ?? '';
            if (!mb_check_encoding((string)$in[$column], 'UTF-8')) {
                $in[$column] = mb_convert_encoding((string)$in[$column], 'UTF-8', 'Windows-1252');
            }
        }
        [$row, $why] = eco_school_from_input($in, $districts);
        if (!$row) {
            $reasons[$why][] = $line;
            continue;
        }
        $params = array_merge(array_values($row), [$userId]);
        $stmt->bind_param(str_repeat('s', count($params)), ...$params);
        $stmt->execute();
        $saved++;
    }
    $conn->commit();
    fclose($fh);

    $message = number_format($saved) . ' school' . ($saved === 1 ? '' : 's') . ' imported.' . ($saved ? ' New and changed schools must be verified by someone else.' : '');
    foreach ($reasons as $why => $lines) {
        $message .= ' ' . count($lines) . ' skipped because ' . $why . ' (row ' . implode(', ', array_slice($lines, 0, 8)) . (count($lines) > 8 ? '…' : '') . ').';
    }
    schools_redirect($message, $saved ? 'success' : 'error');
}

schools_redirect('Unknown action.', 'error');
