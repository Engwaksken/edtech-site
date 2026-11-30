<?php
require_once '../../includes/config.php';
require_once 'auth.php';
require_once __DIR__ . '/../../includes/ecosystem.php';

if (!isset($conn) || !($conn instanceof mysqli)) {
    die('Database connection not found.');
}

$conn->set_charset('utf8mb4');
eco_ensure_schema($conn);

// Experts (mentor role) may act only on requests addressed to them.
$er_mentor_id = admin_is_mentor() ? admin_current_mentor_id($conn) : 0;
if (admin_is_mentor()) {
    if ($er_mentor_id <= 0) {
        http_response_code(403);
        exit('Your account is not linked to an expert profile.');
    }
} else {
    require_page_access($conn, 'expert_requests');
}

function er_redirect(string $msg, string $type = 'success'): void
{
    flash('expert_requests', $msg, $type);
    $status = (string)($_POST['return_status'] ?? '');
    header('Location: ../expert-requests' . ($status !== '' ? '?status=' . urlencode($status) : ''));
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ../expert-requests');
    exit;
}

$action = (string)($_POST['action'] ?? '');

if ($action === 'update_request') {
    $id     = (int)($_POST['id'] ?? 0);
    $status = array_key_exists($_POST['status'] ?? '', ECO_REQUEST_STATUSES) ? (string)$_POST['status'] : '';
    $note   = trim((string)($_POST['admin_note'] ?? ''));
    $assign = isset($_POST['assign_mentor']);
    $admin  = (int)($ADMIN['id'] ?? 0);

    if ($status === '') {
        er_redirect('Choose a status.', 'error');
    }

    $stmt = $conn->prepare('SELECT r.*, v.cohort_id, v.name AS venture_name, m.full_name FROM eco_expert_requests r JOIN ventures v ON v.id = r.venture_id JOIN mentors m ON m.id = r.mentor_id WHERE r.id = ? LIMIT 1');
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $req = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$req || ($er_mentor_id > 0 && (int)$req['mentor_id'] !== $er_mentor_id)) {
        er_redirect('Request not found.', 'error');
    }
    $previousStatus = (string)$req['status'];
    if ($er_mentor_id > 0) {
        // An expert accepting a request is connected to the venture straight away.
        $assign = true;
    }

    $stmt = $conn->prepare('UPDATE eco_expert_requests SET status = ?, admin_note = ?, handled_by = ? WHERE id = ?');
    $stmt->bind_param('ssii', $status, $note, $admin, $id);
    $ok = $stmt->execute();
    $stmt->close();
    if (!$ok) {
        er_redirect('Could not update the request: ' . $conn->error, 'error');
    }

    $msg = 'Request updated.';
    if ($status === 'approved' && $assign) {
        $mentorId  = (int)$req['mentor_id'];
        $ventureId = (int)$req['venture_id'];
        $cohortId  = (int)$req['cohort_id'];

        $dup = $conn->prepare('SELECT id FROM mentor_assignments WHERE mentor_id = ? AND venture_id = ? LIMIT 1');
        $dup->bind_param('ii', $mentorId, $ventureId);
        $dup->execute();
        $exists = $dup->get_result()->num_rows > 0;
        $dup->close();

        if ($exists) {
            $msg = 'Request approved. ' . $req['full_name'] . ' was already assigned to ' . $req['venture_name'] . '.';
        } else {
            $role  = 'Expert support';
            $notes = 'Created from Expert Directory request #' . $id;
            $ins = $conn->prepare('INSERT INTO mentor_assignments (mentor_id, cohort_id, venture_id, role, notes) VALUES (?,?,?,?,?)');
            $ins->bind_param('iiiss', $mentorId, $cohortId, $ventureId, $role, $notes);
            $assigned = $ins->execute();
            $ins->close();
            $msg = $assigned
                ? 'Request approved and ' . $req['full_name'] . ' is now assigned to ' . $req['venture_name'] . '. The venture can book sessions from My Mentors.'
                : 'Request approved, but the assignment could not be created: ' . $conn->error;
        }
    }

    if ($status !== $previousStatus) {
        eco_notify_request_status($conn, $id);
    }

    er_redirect($msg);
}

if ($action === 'delete_request') {
    if ($er_mentor_id > 0) {
        er_redirect('Only the programme team can delete requests.', 'error');
    }
    $id = (int)($_POST['id'] ?? 0);
    $stmt = $conn->prepare('DELETE FROM eco_expert_requests WHERE id = ? LIMIT 1');
    $stmt->bind_param('i', $id);
    $ok = $stmt->execute();
    $stmt->close();
    er_redirect($ok ? 'Request deleted.' : 'Delete failed.', $ok ? 'success' : 'error');
}

er_redirect('Unknown action.', 'error');
