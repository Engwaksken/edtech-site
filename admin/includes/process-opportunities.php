<?php
declare(strict_types=1);

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../../includes/ecosystem.php';

$conn->set_charset('utf8mb4');
eco_ensure_schema($conn);

function opp_redirect(string $message, string $type = 'success'): never
{
    flash('opportunities', $message, $type);
    header('Location: ../opportunities');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ../opportunities');
    exit;
}
site_require_csrf();

$action = (string)($_POST['action'] ?? '');
$id = (int)($_POST['id'] ?? 0);

if ($action === 'save') {
    $text = static fn(string $k, int $max): string => mb_substr(trim((string)($_POST[$k] ?? '')), 0, $max);
    $title    = $text('title', 255);
    $type     = $text('type', 20);
    $deadline = $text('deadline', 10);
    $link     = eco_safe_url($text('link', 500));
    $status   = in_array($_POST['status'] ?? '', ['draft', 'published', 'closed'], true) ? (string)$_POST['status'] : 'draft';
    $orgId    = (int)($_POST['organisation_id'] ?? 0) ?: null;
    $orgName  = $text('organisation_name', 190);
    $summary  = $text('summary', 5000);
    $who      = $text('eligibility', 3000);
    $amount   = $text('amount', 120);
    $location = $text('location', 190);

    if ($title === '' || !isset(ECO_OPPORTUNITY_TYPES[$type])) {
        opp_redirect('Enter a title and choose a type.', 'error');
    }
    $d = DateTime::createFromFormat('!Y-m-d', $deadline);
    if (!$d || $d->format('Y-m-d') !== $deadline) {
        opp_redirect('Enter a valid deadline.', 'error');
    }
    if ($link === '') {
        opp_redirect('The link must start with http:// or https://.', 'error');
    }
    if ($orgId !== null) {
        $found = $conn->query('SELECT name FROM eco_organisations WHERE id = ' . $orgId)->fetch_row();
        if (!$found) {
            opp_redirect('Choose an organisation from the list.', 'error');
        }
        $orgName = (string)$found[0]; // Still shown if the organisation is removed later.
    }
    if ($orgName === '') {
        opp_redirect('Choose an organisation or type its name.', 'error');
    }

    if ($id > 0) {
        $stmt = $conn->prepare('UPDATE eco_opportunities SET title=?, type=?, organisation_id=?, organisation_name=?, summary=?, eligibility=?, amount=?, location=?, link=?, deadline=?, status=? WHERE id=?');
        $stmt->bind_param('ssissssssssi', $title, $type, $orgId, $orgName, $summary, $who, $amount, $location, $link, $deadline, $status, $id);
    } else {
        $by = (int)$ADMIN['id'];
        $stmt = $conn->prepare('INSERT INTO eco_opportunities (title, type, organisation_id, organisation_name, summary, eligibility, amount, location, link, deadline, status, created_by) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)');
        $stmt->bind_param('ssissssssssi', $title, $type, $orgId, $orgName, $summary, $who, $amount, $location, $link, $deadline, $status, $by);
    }
    $stmt->execute();
    $stmt->close();
    opp_redirect('Opportunity saved.' . ($status === 'published' && $deadline < date('Y-m-d') ? ' Its deadline has passed, so it is not on the public board.' : ''));
}

if ($action === 'delete' && $id > 0) {
    $conn->query('DELETE FROM eco_opportunities WHERE id = ' . $id);
    opp_redirect('Opportunity deleted.');
}

opp_redirect('Unknown action.', 'error');
