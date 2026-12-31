<?php
declare(strict_types=1);

/*
 * Central page permission gate for the admin area.
 *
 * auth.php calls admin_enforce_script_access() on every admin request, so a
 * new page or handler is protected without extra code: by default a script
 * needs the Role Permissions entry of the page with the same name. Handlers
 * and sub-pages that belong to another page are listed below.
 */

/** Scripts that apply their own access rule, or that every signed-in user may open. */
const ADMIN_ACCESS_OWN_RULE = [
    // Every signed-in user
    'index', 'profile', 'error',
    'includes/process-dashboard', 'includes/process-profile',
    // Own page or role check
    'community', 'includes/process-community',
    'expert-requests', 'includes/process-expert-requests',
    'market-intelligence', 'includes/process-market-intelligence',
    'site-settings', 'includes/process-site-settings',
    'role-permissions', 'includes/process-role-permissions',
    'includes/process-users',
    'ventures-documents', 'includes/process-doc-comments',
    'interviews', 'mentor-assignments', 'messages',
    'risk_rating', 'risk_rating_form', 'risk_ratings_report',
    'includes/process_risk_rating', 'includes/process_signature',
    'includes/milestone-deliverables-process', 'includes/milestone-details-process',
    'includes/milestones-process', 'includes/startup-milestones-process',
    'includes/startup-field-visits-process', 'includes/startup-field-signature-report-process',
    'includes/startup-milestone-evidence-process', 'includes/startup-milestone-evidence-review-process',
    'mentor-reports', 'includes/google-calendar-disconnect', 'includes/google-oauth-callback',
];

/** Mentoring scripts: mentors (own records only) and managers pass, others need one of the pages. */
const ADMIN_ACCESS_MENTORING = [
    'mentor-calendar'                      => ['mentor-calendar'],
    'mentor-sessions'                      => ['mentor-sessions'],
    'google-calendar-connect'              => ['mentor-calendar'],
    'includes/process-mentor-availability' => ['mentor-calendar'],
    'includes/process-mentor-messages'     => ['mentor-calendar'],
    'includes/process-mentor-reports'      => ['mentor-reports'],
    'includes/process-mentor-sessions'     => ['mentor-sessions', 'mentor-calendar'],
    'includes/process-session-comments'    => ['mentor-sessions', 'mentor-calendar'],
];

/** Sub-pages: the first of these pages that exists in Role Permissions decides. */
const ADMIN_ACCESS_SUB_PAGES = [
    'assign-staff'             => ['assign-staff', 'staff'],
    'eligibility'              => ['eligibility', 'sections'],
    'event-attendees'          => ['event-attendees', 'events'],
    'investor-matches'         => ['investor-matches', 'investors'],
    'loa-template'             => ['loa-template', 'grant-tracking'],
    'milestone-details'        => ['milestone-details', 'milestones'],
    'resource-file'            => ['resources'],
    'startup-field-visits'     => ['startup-field-visits', 'startup-milestones-dashboard', 'startup-milestones'],
    'startup-milestones-dashboard' => ['startup-milestones-dashboard', 'startup-milestones'],
    'survey-builder'           => ['survey-builder', 'surveys'],
    'survey-responses'         => ['survey-responses', 'surveys'],
    'venture-docs'             => ['venture-docs', 'ventures'],
    'venture-milestone-evidence' => ['venture-milestone-evidence', 'startup-milestones'],
    'venture-team'             => ['venture-team', 'ventures'],
];

/** Handlers: access to any one of the pages that submit to them is enough. */
const ADMIN_ACCESS_HANDLERS = [
    'includes/export-excel'         => ['milestones'],
    'includes/export-pdf'           => ['milestones'],
    'includes/process-blogs'        => ['blogs'],
    'includes/process-bulk-emails'  => ['bulk-emails'],
    'includes/process-cohorts'      => ['cohorts'],
    'includes/process-events'       => ['events', 'event-attendees'],
    'includes/process-faqs'         => ['faqs'],
    'includes/process-investors'    => ['investors', 'investor-matches'],
    'includes/process-meal-report'  => ['meal-report'],
    'includes/process-messages'     => ['contact-us'],
    'includes/process-milestones'   => ['milestones'],
    'includes/process-newsletters'  => ['newsletters'],
    'includes/process-opportunities' => ['opportunities'],
    'includes/process-organisations' => ['organisations'],
    'includes/process-partners'     => ['partners'],
    'includes/process-referrals'    => ['referrals'],
    'includes/process-resources'    => ['resources'],
    'includes/process-schools'      => ['schools'],
    'includes/process-slides'       => ['slides'],
    'includes/process-staff'        => ['staff'],
    'includes/process-startups'     => ['startups'],
    'includes/process-surveys'      => ['surveys', 'survey-builder', 'survey-responses'],
    'includes/process-venture-team' => ['venture-team', 'ventures'],
];

/**
 * Access rule for an admin script ('users', 'includes/process-staff', ...),
 * or null when the script applies its own rule.
 *
 * pages:    page names whose permission grants access
 * mode:     'any' page is enough, or the 'first' registered page decides
 * managers: programme managers (ms_can_manage) also pass
 * mentors:  mentors also pass; the script limits them to their own records
 */
function admin_access_rule(string $script, string $action = ''): ?array
{
    if (in_array($script, ADMIN_ACCESS_OWN_RULE, true)) {
        return null;
    }

    $rule = ['pages' => [$script], 'mode' => 'any', 'managers' => false, 'mentors' => false];

    // Same rules as the pages that submit to these handlers.
    if ($script === 'includes/process-interviews') {
        return ['pages' => ['interviews'], 'managers' => true] + $rule;
    }
    if ($script === 'includes/process-mentor-assignments') {
        return ['pages' => ['mentor-assignments'], 'managers' => true] + $rule;
    }
    if ($script === 'includes/process-mentors') {
        $messaging = ['send_message', 'send_bulk_message', 'reply_message', 'save_draft', 'delete_draft', 'delete_thread'];
        return in_array($action, $messaging, true)
            ? ['pages' => ['mentor-messages', 'messages'], 'managers' => true, 'mentors' => true] + $rule
            : ['pages' => ['mentors']] + $rule;
    }
    if ($script === 'includes/process-ventures') {
        // Reading files is also offered by the Ventures Documents library.
        return in_array($action, ['view', 'download', 'version_history'], true)
            ? ['pages' => ['ventures', 'venture-docs', 'ventures-documents'], 'managers' => true, 'mentors' => true] + $rule
            : ['pages' => ['ventures', 'venture-docs']] + $rule;
    }

    if (isset(ADMIN_ACCESS_MENTORING[$script])) {
        return ['pages' => ADMIN_ACCESS_MENTORING[$script], 'managers' => true, 'mentors' => true] + $rule;
    }
    if (isset(ADMIN_ACCESS_SUB_PAGES[$script])) {
        return ['pages' => ADMIN_ACCESS_SUB_PAGES[$script], 'mode' => 'first'] + $rule;
    }
    if (isset(ADMIN_ACCESS_HANDLERS[$script])) {
        return ['pages' => ADMIN_ACCESS_HANDLERS[$script]] + $rule;
    }
    return $rule;
}

/** Page name used for comparison: 'admin/bulk-emails.php?tab=1' and 'bulk_emails' give 'bulk-emails'. */
function admin_access_slug(string $url): string
{
    $name = basename(rtrim((string)parse_url(trim($url), PHP_URL_PATH), '/'));
    return str_replace('_', '-', strtolower((string)preg_replace('/\.php$/i', '', $name)));
}

/** @return array<string, string[]> page name => page keys registered in Role Permissions */
function admin_access_registered_pages(mysqli $conn): array
{
    $pages = [];
    $res = $conn->query('SELECT page_key, page_url FROM admin_pages');
    while ($res && ($row = $res->fetch_assoc())) {
        $key = (string)$row['page_key'];
        foreach (array_unique([admin_access_slug((string)$row['page_url']), admin_access_slug($key)]) as $slug) {
            if ($slug !== '') {
                $pages[$slug][] = $key;
            }
        }
    }
    return $pages;
}

function admin_access_allowed(mysqli $conn, string $script, string $action = ''): bool
{
    $rule = admin_access_rule($script, $action);
    if ($rule === null || admin_is_super()) {
        return true;
    }
    if (($rule['managers'] && ms_can_manage()) || ($rule['mentors'] && ms_is_mentor())) {
        return true;
    }
    // Same people as can_manage_users() in process-users.php.
    if ($script === 'users'
        && (in_array(ms_current_role(), ['admin'], true) || admin_can_manage_permissions($conn))) {
        return true;
    }

    $registered = admin_access_registered_pages($conn);
    $known = false;
    foreach ($rule['pages'] as $page) {
        foreach ($registered[admin_access_slug($page)] ?? [] as $key) {
            $known = true;
            if (admin_has_permission($conn, $key)) {
                return true;
            }
        }
        if ($known && $rule['mode'] === 'first') {
            return false;
        }
    }
    if (!$known) {
        error_log("Admin access: '{$script}' is not listed in Role Permissions, so only super admins can open it.");
    }
    return false;
}

/** Stop with a 403 unless the signed-in user may run the requested admin script. */
function admin_enforce_script_access(mysqli $conn): void
{
    $file = realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? ''));
    $root = realpath(dirname(__DIR__));
    if ($file === false || $root === false) {
        return;
    }
    $file = str_replace('\\', '/', $file);
    $root = str_replace('\\', '/', $root) . '/';
    if (strncasecmp($file, $root, strlen($root)) !== 0) {
        return; // Scripts outside admin/ (private-file.php) check access themselves.
    }

    $script = (string)preg_replace('/\.php$/i', '', substr($file, strlen($root)));
    $action = $_POST['action'] ?? $_GET['action'] ?? '';
    if (admin_access_allowed($conn, $script, is_string($action) ? $action : '')) {
        return;
    }

    http_response_code(403);
    $wantsJson = strcasecmp((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? ''), 'XMLHttpRequest') === 0
        || str_contains((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json');
    if ($wantsJson) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'message' => 'Your role is not allowed to do this.']);
        exit;
    }
    echo '<h2 style="font-family:Arial;margin:40px">Access denied</h2>';
    echo '<p style="font-family:Arial;margin:40px">Your role is not allowed to access this page.</p>';
    exit;
}
