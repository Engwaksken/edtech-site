<?php
declare(strict_types=1);

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../../includes/ecosystem.php';

$conn->set_charset('utf8mb4');
eco_ensure_schema($conn);

function org_redirect(string $message, string $type = 'success'): never
{
    flash('organisations', $message, $type);
    header('Location: ../organisations');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ../organisations');
    exit;
}
site_require_csrf();

$action = (string)($_POST['action'] ?? '');
$id = (int)($_POST['id'] ?? 0);
$old = null;
if ($id > 0) {
    $stmt = $conn->prepare('SELECT * FROM eco_organisations WHERE id = ?');
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $old = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$old) {
        org_redirect('That organisation no longer exists.', 'error');
    }
}

if ($action === 'save') {
    $text = static fn(string $k, int $max): string => mb_substr(trim((string)($_POST[$k] ?? '')), 0, $max);
    $linked = $old && $old['source_table'] !== null;
    $name     = $linked ? $old['name'] : $text('name', 190);
    $website  = $linked ? $old['website'] : eco_safe_url($text('website', 500));
    $focus    = $linked ? $old['focus'] : $text('focus', 255);
    $location = $linked ? $old['location'] : $text('location', 190);
    $type  = $text('type', 20);
    $email = $text('email', 190);
    $phone = $text('phone', 60);
    $desc  = $text('description', 5000);
    $vis   = ($_POST['visibility'] ?? '') === 'public' ? 'public' : 'private';

    if ($name === '' || !isset(ECO_ORG_TYPES[$type])) {
        org_redirect('Enter a name and choose a type.', 'error');
    }
    if (!$linked && $text('website', 500) !== '' && $website === '') {
        org_redirect('The website must start with http:// or https://.', 'error');
    }
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        org_redirect('Enter a valid contact email.', 'error');
    }
    if ($old) {
        $stmt = $conn->prepare('UPDATE eco_organisations SET name=?, type=?, description=?, focus=?, website=?, email=?, phone=?, location=?, visibility=? WHERE id=?');
        $stmt->bind_param('sssssssssi', $name, $type, $desc, $focus, $website, $email, $phone, $location, $vis, $id);
    } else {
        $by = (int)$ADMIN['id'];
        $stmt = $conn->prepare('INSERT INTO eco_organisations (name, type, description, focus, website, email, phone, location, visibility, created_by) VALUES (?,?,?,?,?,?,?,?,?,?)');
        $stmt->bind_param('sssssssssi', $name, $type, $desc, $focus, $website, $email, $phone, $location, $vis, $by);
    }
    $stmt->execute();
    $stmt->close();
    org_redirect('Organisation saved.');
}

if ($action === 'toggle_visibility' && $old) {
    $vis = $old['visibility'] === 'public' ? 'private' : 'public';
    $stmt = $conn->prepare('UPDATE eco_organisations SET visibility = ? WHERE id = ?');
    $stmt->bind_param('si', $vis, $id);
    $stmt->execute();
    $stmt->close();
    org_redirect($old['name'] . ' is now ' . $vis . '.');
}

if ($action === 'delete' && $old) {
    if ($old['source_table'] !== null) {
        org_redirect('Delete this entry on the ' . eco_org_source_label($old['source_table']) . '.', 'error');
    }
    $conn->query('UPDATE eco_opportunities SET organisation_id = NULL WHERE organisation_id = ' . $id);
    $conn->query('DELETE FROM eco_organisations WHERE id = ' . $id);
    org_redirect('Organisation deleted.');
}

org_redirect('Unknown action.', 'error');
