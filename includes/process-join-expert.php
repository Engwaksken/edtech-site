<?php
/**
 * Public "Join as an expert" applications. Creates a pending expert profile
 * that the programme team reviews in Admin > Mentors before it appears in the
 * ventures' Expert Directory. CSRF is enforced for POSTs by config.php.
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/ecosystem.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$base = defined('SITE_URL') ? rtrim((string)SITE_URL, '/') : '';

function je_back(string $msg, string $type, array $old = []): void
{
    $_SESSION['join_expert_flash'] = ['msg' => $msg, 'type' => $type];
    $_SESSION['join_expert_old'] = $old;
    $base = defined('SITE_URL') ? rtrim((string)SITE_URL, '/') : '';
    header('Location: ' . $base . '/join-expert' . ($type === 'success' ? '?sent=1' : ''));
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . $base . '/join-expert');
    exit;
}

$conn->set_charset('utf8mb4');
eco_ensure_schema($conn);

$old = [
    'full_name'    => mb_substr(trim((string)($_POST['full_name'] ?? '')), 0, 120),
    'email'        => mb_substr(trim((string)($_POST['email'] ?? '')), 0, 190),
    'phone'        => mb_substr(trim((string)($_POST['phone'] ?? '')), 0, 40),
    'organisation' => mb_substr(trim((string)($_POST['organisation'] ?? '')), 0, 150),
    'job_title'    => mb_substr(trim((string)($_POST['job_title'] ?? '')), 0, 150),
    'district'     => mb_substr(trim((string)($_POST['district'] ?? '')), 0, 120),
    'expert_type'  => array_key_exists($_POST['expert_type'] ?? '', ECO_EXPERT_TYPES) ? (string)$_POST['expert_type'] : 'consultant',
    'expertise'    => array_values(array_intersect((array)($_POST['expertise'] ?? []), array_keys(ECO_EXPERTISE))),
    'bio'          => trim((string)($_POST['bio'] ?? '')),
    'linkedin_url' => mb_substr(trim((string)($_POST['linkedin_url'] ?? '')), 0, 255),
];

// Honeypot: real visitors never see or fill this field.
if (trim((string)($_POST['company_website'] ?? '')) !== '') {
    je_back('Thank you. Your application has been received.', 'success');
}

// Simple per-session rate limit.
$recent = array_filter((array)($_SESSION['join_expert_times'] ?? []), static fn($t) => $t > time() - 3600);
if (count($recent) >= 3) {
    je_back('You have sent several applications in the last hour. Please try again later.', 'error', $old);
}

$errors = [];
if ($old['full_name'] === '') {
    $errors[] = 'your full name';
}
if (!filter_var($old['email'], FILTER_VALIDATE_EMAIL)) {
    $errors[] = 'a valid email address';
}
if ($old['district'] === '') {
    $errors[] = 'the district you are based in';
}
if (!$old['expertise']) {
    $errors[] = 'at least one area of expertise';
}
if (mb_strlen($old['bio']) < 40 || mb_strlen($old['bio']) > 1500) {
    $errors[] = 'a short profile (40 to 1,500 characters)';
}
if ($old['linkedin_url'] !== '' && eco_safe_url($old['linkedin_url']) === '') {
    $errors[] = 'a LinkedIn link starting with https://';
}
if (empty($_POST['consent'])) {
    $errors[] = 'your agreement to be listed and contacted';
}
if ($errors) {
    je_back('Please add ' . implode(', ', $errors) . '.', 'error', $old);
}

$stmt = $conn->prepare('SELECT status FROM mentors WHERE email = ? LIMIT 1');
$stmt->bind_param('s', $old['email']);
$stmt->execute();
$existing = $stmt->get_result()->fetch_assoc();
$stmt->close();
if ($existing) {
    je_back(
        ($existing['status'] ?? '') === 'pending'
            ? 'An application with this email is already under review. The programme team will be in touch.'
            : 'This email is already registered as an expert. Contact the programme team if you need to update your profile.',
        'error',
        $old
    );
}

$expertise   = implode(',', $old['expertise']);
$industries  = '';
$website     = '';
$photo       = '';
$status      = 'pending';
$weeklyHours = 2;
$featured    = 0;
$notes       = 'Applied through the public "Join as an expert" form on ' . date('j M Y') . '.';

$stmt = $conn->prepare('
    INSERT INTO mentors (
        full_name, email, job_title, organisation, phone, location,
        bio, expertise, industries, linkedin_url, website, photo,
        status, weekly_hours, is_featured, admin_notes
    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
');
if (!$stmt) {
    error_log('join-expert insert prepare failed: ' . $conn->error);
    je_back('We could not save your application. Please try again shortly.', 'error', $old);
}
$stmt->bind_param(
    'sssssssssssssiis',
    $old['full_name'], $old['email'], $old['job_title'], $old['organisation'], $old['phone'], $old['district'],
    $old['bio'], $expertise, $industries, $old['linkedin_url'], $website, $photo,
    $status, $weeklyHours, $featured, $notes
);
$ok = $stmt->execute();
$newId = (int)$stmt->insert_id;
$stmt->close();

if (!$ok || $newId <= 0) {
    error_log('join-expert insert failed: ' . $conn->error);
    je_back('We could not save your application. Please try again shortly.', 'error', $old);
}

$u = $conn->prepare('UPDATE mentors SET expert_type = ?, district = ?, directory_visible = 1 WHERE id = ?');
$u->bind_param('ssi', $old['expert_type'], $old['district'], $newId);
$u->execute();
$u->close();

$recent[] = time();
$_SESSION['join_expert_times'] = array_values($recent);

$skills = implode(', ', array_map(static fn($k) => ECO_EXPERTISE[$k] ?? $k, $old['expertise']));
eco_notify(
    eco_team_email($conn),
    'New expert application: ' . $old['full_name'],
    'Someone has applied to join the Expert Directory. Review the profile and set its status to Active to list it for ventures.',
    [
        ['Name', $old['full_name']],
        ['Email', $old['email']],
        ['Type', eco_expert_type_label($old['expert_type'])],
        ['Organisation', trim($old['job_title'] . ', ' . $old['organisation'], ', ')],
        ['District', $old['district']],
        ['Expertise', $skills],
        ['Profile', $old['bio']],
    ],
    eco_site_url('admin/mentors?status=pending'),
    'Review applications'
);
eco_notify(
    $old['email'],
    'We received your expert application',
    'Hello ' . $old['full_name'] . ",\n\nThank you for offering your expertise to Uganda's EdTech ventures. The programme team will review your profile and email you once it is listed in the Expert Directory.",
    [['Areas of expertise', $skills], ['District', $old['district']]]
);

je_back('Thank you. Your application has been received and the programme team will review it shortly.', 'success');
