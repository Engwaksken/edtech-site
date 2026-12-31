<?php

declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/../includes/deliverables-functions.php';

/*
|--------------------------------------------------------------------------
| Database validation
|--------------------------------------------------------------------------
*/

if (!isset($conn) || !($conn instanceof mysqli)) {
    http_response_code(500);
    exit('Database connection error.');
}

if (!$conn->set_charset('utf8mb4')) {
    error_log(
        'Unable to set database charset: '
        . $conn->error
    );
}

date_default_timezone_set('Africa/Kampala');

if (!$conn->query("SET time_zone = '+03:00'")) {
    error_log(
        'Unable to set database timezone: '
        . $conn->error
    );
}

refresh_overdue_deliverables($conn);

/*
|--------------------------------------------------------------------------
| Page configuration
|--------------------------------------------------------------------------
*/

$page_title = 'Mentor Deliverables';
$current_nav = 'mentor-deliverables.php';

/*
|--------------------------------------------------------------------------
| Current authenticated user
|--------------------------------------------------------------------------
*/

$userId = (int)(
    $ADMIN['id']
    ?? $_SESSION['admin_id']
    ?? $_SESSION['user_id']
    ?? 0
);

$userEmail = trim(
    (string)(
        $ADMIN['email']
        ?? $_SESSION['email']
        ?? $_SESSION['user_email']
        ?? ''
    )
);

/*
|--------------------------------------------------------------------------
| Helper functions
|--------------------------------------------------------------------------
*/

/**
 * Return the available columns for an approved table.
 *
 * @return array<string, true>
 */
function deliverables_table_columns(
    mysqli $conn,
    string $table
): array {
    static $cache = [];

    if (isset($cache[$table])) {
        return $cache[$table];
    }

    $allowedTables = [
        'deliverables_catalogue',
        'deliverable_assignments',
        'mentors',
    ];

    if (!in_array($table, $allowedTables, true)) {
        return [];
    }

    $columns = [];

    $result = $conn->query(
        "SHOW COLUMNS FROM `{$table}`"
    );

    if (!($result instanceof mysqli_result)) {
        error_log(
            "Unable to read {$table} columns: "
            . $conn->error
        );

        $cache[$table] = [];

        return [];
    }

    while ($row = $result->fetch_assoc()) {
        $field = trim(
            (string)($row['Field'] ?? '')
        );

        if ($field !== '') {
            $columns[$field] = true;
        }
    }

    $result->free();

    $cache[$table] = $columns;

    return $columns;
}

/**
 * Build a safe text expression using only existing columns.
 *
 * @param list<string> $candidates
 */
function deliverables_text_expression(
    mysqli $conn,
    string $table,
    string $alias,
    array $candidates,
    string $fallbackExpression
): string {
    $columns = deliverables_table_columns(
        $conn,
        $table
    );

    $parts = [];

    foreach ($candidates as $candidate) {
        if (isset($columns[$candidate])) {
            $parts[] =
                "NULLIF(TRIM({$alias}.`{$candidate}`), '')";
        }
    }

    $parts[] = $fallbackExpression;

    return 'COALESCE('
        . implode(', ', $parts)
        . ')';
}

/**
 * Normalize system role values.
 */
function normalize_deliverables_role(mixed $role): string
{
    $value = strtolower(trim((string)$role));
    $value = preg_replace('/[^a-z0-9]+/', '_', $value) ?? '';
    $value = trim($value, '_');

    if ($value === '') {
        return '';
    }

    return match ($value) {
        'admin',
        'administrator',
        'super_admin',
        'superadministrator',
        'system_admin',
        'systemadministrator'
            => 'admin',

        'program_manager',
        'programme_manager',
        'programmanager',
        'program_manager_role',
        'programme_manager_role'
            => 'program_manager',

        'program_director',
        'programme_director',
        'programdirector',
        'programme_director_role',
        'program_director_role',
        'director'
            => 'program_director',

        'program_lead',
        'programme_lead',
        'programlead',
        'programmelead',
        'team_lead',
        'technical_lead',
        'lead'
            => 'program_lead',

        'consultant',
        'business_consultant',
        'consultant_role',
        'business_advisor',
        'advisor'
            => 'consultant',

        'mentor',
        'mentor_role'
            => 'mentor',

        default => $value,
    };
}

/**
 * Execute a normal query and return all rows.
 *
 * @return list<array<string, mixed>>
 */
function deliverables_fetch_all(
    mysqli $conn,
    string $sql,
    string $context
): array {
    $result = $conn->query($sql);

    if (!($result instanceof mysqli_result)) {
        error_log(
            "{$context}: {$conn->error}"
        );

        return [];
    }

    $rows = $result->fetch_all(
        MYSQLI_ASSOC
    );

    $result->free();

    return $rows;
}

/**
 * Bind dynamic values to a mysqli prepared statement.
 *
 * @param list<mixed> $params
 */
function deliverables_bind_params(
    mysqli_stmt $stmt,
    string $types,
    array &$params
): bool {
    if ($types === '' || $params === []) {
        return true;
    }

    $bindValues = [];
    $bindValues[] = &$types;

    foreach ($params as $index => &$value) {
        $bindValues[] = &$value;
    }

    unset($value);

    return (bool)call_user_func_array(
        [$stmt, 'bind_param'],
        $bindValues
    );
}

/**
 * Convert a stored submission path into a safe browser URL.
 */
function deliverables_submission_url(string $storedPath): string
{
    $storedPath = trim(str_replace('\\', '/', $storedPath));

    if (
        $storedPath === ''
        || str_contains($storedPath, "\0")
        || preg_match('#(^|/)\.\.(/|$)#', $storedPath)
        || preg_match('#^[a-z][a-z0-9+.-]*://#i', $storedPath)
    ) {
        return '';
    }

    $pathOnly = parse_url($storedPath, PHP_URL_PATH);

    if (!is_string($pathOnly) || $pathOnly === '') {
        return '';
    }

    $extension = strtolower(pathinfo($pathOnly, PATHINFO_EXTENSION));

    $allowedExtensions = [
        'pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx',
        'txt', 'csv', 'zip', 'jpg', 'jpeg', 'png', 'webp',
    ];

    if (!in_array($extension, $allowedExtensions, true)) {
        return '';
    }

    $storedPath = ltrim($storedPath, '/');

    if (
        str_starts_with($storedPath, 'uploads/')
        || str_starts_with($storedPath, 'storage/')
        || str_starts_with($storedPath, 'assets/')
        || str_starts_with($storedPath, 'admin/')
    ) {
        return '../' . $storedPath;
    }

    return '../uploads/deliverables/' . rawurlencode(
        basename($storedPath)
    );
}

$submissionSelectExpr = "
    da.submission_file_name,
    da.submission_file_path
";

/*
|--------------------------------------------------------------------------
| Dynamic table expressions
|--------------------------------------------------------------------------
*/

$catalogueNameExpr =
    deliverables_text_expression(
        $conn,
        'deliverables_catalogue',
        'dc',
        [
            'name',
            'deliverable_name',
            'title',
        ],
        "CONCAT('Deliverable #', dc.id)"
    );

$mentorNameExpr =
    deliverables_text_expression(
        $conn,
        'mentors',
        'm',
        [
            'full_name',
        ],
        "
        COALESCE(
            NULLIF(TRIM(m.email), ''),
            CONCAT('Mentor #', m.id)
        )
        "
    );

/*
|--------------------------------------------------------------------------
| Current user role
|--------------------------------------------------------------------------
*/

$roleCandidates = [
    $ADMIN['role'] ?? null,
    $_SESSION['role'] ?? null,
    $_SESSION['user_role'] ?? null,
    $_SESSION['admin_role'] ?? null,
    $_SESSION['role_name'] ?? null,
];

$role = '';

foreach ($roleCandidates as $roleCandidate) {
    $normalizedRole =
        normalize_deliverables_role(
            $roleCandidate
        );

    if ($normalizedRole !== '') {
        $role = $normalizedRole;
        break;
    }
}

$creatorRoles = [
    'admin',
    'program_lead',
    'program_manager',
    'program_director',
    'mentor',
    'consultant',
];

$managerRoles = [
    'admin',
    'program_lead',
    'program_manager',
    'program_director',
    'consultant',
];

$canCreate = in_array(
    $role,
    $creatorRoles,
    true
);

$canViewAll = in_array(
    $role,
    $managerRoles,
    true
);

/*
|--------------------------------------------------------------------------
| Deliverable catalogue creation permission
|--------------------------------------------------------------------------
|
| Mentors may create assignments for themselves, but they must not be able
| to create new deliverable catalogue items.
|
*/
$canCreateDeliverable = in_array(
    $role,
    $managerRoles,
    true
);

/*
|--------------------------------------------------------------------------
| Resolve current mentor profile
|--------------------------------------------------------------------------
|
| admin_users.id links to mentors.user_id.
| Deliverable assignments use mentors.id.
|
*/

$mentorId = 0;

if ($userId > 0) {
    $mentorLookup = $conn->prepare("
        SELECT
            m.id
        FROM mentors m
        WHERE m.user_id = ?
        LIMIT 1
    ");

    if ($mentorLookup) {
        $mentorLookup->bind_param(
            'i',
            $userId
        );

        if ($mentorLookup->execute()) {
            $mentorResult =
                $mentorLookup->get_result();

            $mentorRecord =
                $mentorResult->fetch_assoc();

            $mentorId = (int)(
                $mentorRecord['id'] ?? 0
            );

            $mentorResult->free();
        } else {
            error_log(
                'Mentor lookup by user ID failed: '
                . $mentorLookup->error
            );
        }

        $mentorLookup->close();
    } else {
        error_log(
            'Unable to prepare mentor user lookup: '
            . $conn->error
        );
    }
}

if (
    $mentorId <= 0
    && $userEmail !== ''
) {
    $mentorLookup = $conn->prepare("
        SELECT
            m.id
        FROM mentors m
        WHERE LOWER(TRIM(m.email))
            = LOWER(TRIM(?))
        LIMIT 1
    ");

    if ($mentorLookup) {
        $mentorLookup->bind_param(
            's',
            $userEmail
        );

        if ($mentorLookup->execute()) {
            $mentorResult =
                $mentorLookup->get_result();

            $mentorRecord =
                $mentorResult->fetch_assoc();

            $mentorId = (int)(
                $mentorRecord['id'] ?? 0
            );

            $mentorResult->free();
        } else {
            error_log(
                'Mentor lookup by email failed: '
                . $mentorLookup->error
            );
        }

        $mentorLookup->close();
    } else {
        error_log(
            'Unable to prepare mentor email lookup: '
            . $conn->error
        );
    }
}

/*
|--------------------------------------------------------------------------
| Request filters
|--------------------------------------------------------------------------
*/

$status = trim(
    (string)($_GET['status'] ?? '')
);

$theme = trim(
    (string)($_GET['theme'] ?? '')
);

$ventureId = max(
    0,
    (int)($_GET['venture_id'] ?? 0)
);

$mentorFilter = max(
    0,
    (int)($_GET['mentor_id'] ?? 0)
);

$cohortId = max(
    0,
    (int)($_GET['cohort_id'] ?? 0)
);

$dueWeek = isset(
    $_GET['due_this_week']
);

$overdue = isset(
    $_GET['overdue']
);

/*
|--------------------------------------------------------------------------
| Build assignment filters
|--------------------------------------------------------------------------
*/

$where = [];
$types = '';
$params = [];

if ($canViewAll) {
    if ($mentorFilter > 0) {
        $where[] = 'da.mentor_id = ?';
        $types .= 'i';
        $params[] = $mentorFilter;
    }
} else {
    /*
     * Mentors only see assignments linked to
     * their mentors.id profile.
     */
    $where[] = 'da.mentor_id = ?';
    $types .= 'i';
    $params[] = $mentorId;
}

if ($status !== '') {
    $where[] = 'da.status = ?';
    $types .= 's';
    $params[] = $status;
}

if ($theme !== '') {
    $where[] = 'dc.theme = ?';
    $types .= 's';
    $params[] = $theme;
}

if ($ventureId > 0) {
    $where[] = 'da.venture_id = ?';
    $types .= 'i';
    $params[] = $ventureId;
}

if ($cohortId > 0) {
    $where[] = 'da.cohort_id = ?';
    $types .= 'i';
    $params[] = $cohortId;
}

if ($dueWeek) {
    $where[] = "
        YEARWEEK(da.due_date, 1)
        = YEARWEEK(CURDATE(), 1)
    ";
}

if ($overdue) {
    $where[] = "da.status = 'overdue'";
}

$whereSql = $where !== []
    ? 'WHERE ' . implode(' AND ', $where)
    : '';

/*
|--------------------------------------------------------------------------
| Load deliverable assignments
|--------------------------------------------------------------------------
*/

$assignmentSql = "
    SELECT
        da.*,

        {$submissionSelectExpr},

        {$catalogueNameExpr}
            AS deliverable_name,

        COALESCE(
            NULLIF(TRIM(dc.theme), ''),
            'General'
        ) AS theme,

        dc.expected_completion_hours,

        v.name AS venture_name,

        c.name AS cohort_name,

        ac.phase,

        {$mentorNameExpr}
            AS mentor_name

    FROM deliverable_assignments da

    INNER JOIN deliverables_catalogue dc
        ON dc.id = da.catalogue_id

    INNER JOIN ventures v
        ON v.id = da.venture_id

    LEFT JOIN cohorts c
        ON c.id = da.cohort_id

    LEFT JOIN accelerator_cycles ac
        ON ac.id = da.cycle_id

    LEFT JOIN mentors m
        ON m.id = da.mentor_id

    {$whereSql}

    ORDER BY
        CASE
            WHEN da.status = 'overdue'
                THEN 0
            ELSE 1
        END ASC,

        da.due_date ASC,
        v.name ASC
";

$rows = [];
$assignmentsError = '';

$assignmentStatement =
    $conn->prepare($assignmentSql);

if (!$assignmentStatement) {
    $assignmentsError =
        'Deliverable assignments could not be loaded.';

    error_log(
        'Unable to prepare assignment query: '
        . $conn->error
    );
} else {
    if (
        $types !== ''
        && !deliverables_bind_params(
            $assignmentStatement,
            $types,
            $params
        )
    ) {
        $assignmentsError =
            'Deliverable assignment filters could not be applied.';

        error_log(
            'Unable to bind assignment filters: '
            . $assignmentStatement->error
        );
    } elseif (!$assignmentStatement->execute()) {
        $assignmentsError =
            'Deliverable assignments could not be loaded.';

        error_log(
            'Assignment query execution failed: '
            . $assignmentStatement->error
        );
    } else {
        $assignmentResult =
            $assignmentStatement->get_result();

        if ($assignmentResult instanceof mysqli_result) {
            $rows =
                $assignmentResult->fetch_all(
                    MYSQLI_ASSOC
                );

            $assignmentResult->free();
        }
    }

    $assignmentStatement->close();
}

$summary = deliverable_summary($rows);

/*
|--------------------------------------------------------------------------
| Load ventures
|--------------------------------------------------------------------------
*/

$ventures = deliverables_fetch_all(
    $conn,
    "
    SELECT
        id,
        name,
        cohort_id
    FROM ventures
    ORDER BY name ASC
    ",
    'Unable to load ventures'
);

/*
|--------------------------------------------------------------------------
| Load cohorts
|--------------------------------------------------------------------------
*/

$cohorts = deliverables_fetch_all(
    $conn,
    "
    SELECT
        id,
        name
    FROM cohorts
    ORDER BY name ASC
    ",
    'Unable to load cohorts'
);

/*
|--------------------------------------------------------------------------
| Load deliverables catalogue
|--------------------------------------------------------------------------
*/

$catalogue = [];
$catalogueError = '';

$catalogueSql = "
    SELECT
        dc.id,

        {$catalogueNameExpr}
            AS display_name,

        COALESCE(
            NULLIF(TRIM(dc.theme), ''),
            'General'
        ) AS theme

    FROM deliverables_catalogue dc

    WHERE
        dc.is_active IS NULL

        OR dc.is_active = 1

        OR LOWER(
            TRIM(
                CAST(dc.is_active AS CHAR)
            )
        ) IN (
            '1',
            'active',
            'enabled',
            'yes',
            'true'
        )

    ORDER BY
        theme ASC,
        display_name ASC
";

$catalogueResult =
    $conn->query($catalogueSql);

if ($catalogueResult instanceof mysqli_result) {
    $catalogue =
        $catalogueResult->fetch_all(
            MYSQLI_ASSOC
        );

    $catalogueResult->free();
} else {
    $catalogueError =
        'Deliverables catalogue could not be loaded.';

    error_log(
        'Deliverables catalogue query failed: '
        . $conn->error
    );
}

/*
|--------------------------------------------------------------------------
| Load catalogue themes
|--------------------------------------------------------------------------
*/

$themes = deliverables_fetch_all(
    $conn,
    "
    SELECT DISTINCT
        COALESCE(
            NULLIF(TRIM(theme), ''),
            'General'
        ) AS theme

    FROM deliverables_catalogue

    WHERE
        is_active IS NULL

        OR is_active = 1

        OR LOWER(
            TRIM(
                CAST(is_active AS CHAR)
            )
        ) IN (
            '1',
            'active',
            'enabled',
            'yes',
            'true'
        )

    ORDER BY theme ASC
    ",
    'Unable to load deliverable themes'
);

/*
|--------------------------------------------------------------------------
| Load mentors
|--------------------------------------------------------------------------
|
| Relationship:
|
| admin_users.id = mentors.user_id
|
| The assignment value must be mentors.id because:
|
| deliverable_assignments.mentor_id = mentors.id
|
*/

$mentors = [];
$mentorsError = '';

$mentorsSql = "
    SELECT
        m.id,
        m.user_id,

        COALESCE(
            NULLIF(TRIM(m.full_name), ''),
            NULLIF(TRIM(au.full_name), ''),
            NULLIF(TRIM(m.email), ''),
            NULLIF(TRIM(au.email), ''),
            CONCAT('Mentor #', m.id)
        ) AS display_name,

        COALESCE(
            NULLIF(TRIM(m.email), ''),
            NULLIF(TRIM(au.email), ''),
            ''
        ) AS email,

        COALESCE(
            NULLIF(TRIM(m.phone), ''),
            ''
        ) AS phone,

        COALESCE(
            NULLIF(TRIM(m.job_title), ''),
            ''
        ) AS job_title,

        COALESCE(
            NULLIF(TRIM(m.organisation), ''),
            ''
        ) AS organisation,

        COALESCE(
            NULLIF(TRIM(m.bio), ''),
            ''
        ) AS bio,

        COALESCE(
            NULLIF(TRIM(m.photo), ''),
            NULLIF(TRIM(au.photo), ''),
            ''
        ) AS photo,

        COALESCE(
            NULLIF(TRIM(m.location), ''),
            ''
        ) AS location,

        COALESCE(
            NULLIF(TRIM(m.expertise), ''),
            ''
        ) AS expertise,

        COALESCE(
            NULLIF(TRIM(m.industries), ''),
            ''
        ) AS industries,

        COALESCE(
            m.weekly_hours,
            0
        ) AS weekly_hours,

        COALESCE(
            NULLIF(TRIM(m.status), ''),
            'active'
        ) AS mentor_status,

        COALESCE(
            NULLIF(TRIM(au.status), ''),
            ''
        ) AS account_status,

        COALESCE(
            NULLIF(TRIM(au.role), ''),
            'mentor'
        ) AS account_role

    FROM mentors m

    LEFT JOIN admin_users au
        ON au.id = m.user_id

    WHERE
        m.id > 0

        AND LOWER(
            COALESCE(
                NULLIF(TRIM(m.status), ''),
                'active'
            )
        ) NOT IN (
            'inactive',
            'disabled',
            'deleted',
            'rejected',
            'suspended',
            'blocked'
        )

    ORDER BY
        display_name ASC,
        m.id ASC
";

$mentorsResult = $conn->query($mentorsSql);

if ($mentorsResult instanceof mysqli_result) {
    $mentors = $mentorsResult->fetch_all(MYSQLI_ASSOC);
    $mentorsResult->free();
} else {
    $mentorsError =
        'Mentors could not be loaded: '
        . $conn->error;

    error_log($mentorsError);
}

foreach ($mentors as &$mentorRow) {
    $mentorRow['id'] = (int)($mentorRow['id'] ?? 0);
    $mentorRow['user_id'] = (int)($mentorRow['user_id'] ?? 0);
    $mentorRow['weekly_hours'] = (float)($mentorRow['weekly_hours'] ?? 0);

    $mentorRow['full_name'] = trim(
        (string)($mentorRow['display_name'] ?? '')
    );

    if ($mentorRow['full_name'] === '') {
        $mentorRow['full_name'] =
            'Mentor #' . $mentorRow['id'];
    }

    foreach (
        [
            'email',
            'phone',
            'job_title',
            'organisation',
            'bio',
            'photo',
            'location',
            'expertise',
            'industries',
            'mentor_status',
            'account_status',
            'account_role',
        ] as $mentorTextField
    ) {
        $mentorRow[$mentorTextField] = trim(
            (string)($mentorRow[$mentorTextField] ?? '')
        );
    }
}

unset($mentorRow);

/*
|--------------------------------------------------------------------------
| Load accelerator cycles
|--------------------------------------------------------------------------
*/

$cycles = deliverables_fetch_all(
    $conn,
    "
    SELECT
        ac.id,
        ac.cohort_id,
        ac.phase,
        ac.theme,
        c.name AS cohort_name

    FROM accelerator_cycles ac

    LEFT JOIN cohorts c
        ON c.id = ac.cohort_id

    WHERE
        ac.status IN (
            'planned',
            'active'
        )

    ORDER BY
        ac.start_date ASC,
        ac.theme ASC
    ",
    'Unable to load accelerator cycles'
);

/*
|--------------------------------------------------------------------------
| Flash messages
|--------------------------------------------------------------------------
*/

$message = trim(
    (string)($_GET['message'] ?? '')
);

$messageType = trim(
    (string)($_GET['message_type'] ?? '')
);

/*
|--------------------------------------------------------------------------
| Include page layout or continue with the page HTML
|--------------------------------------------------------------------------
|
| The checkbox value must use $mentor['id'], not $mentor['user_id'].
|
*/
?>
<?php
/* ---------- view helpers ---------- */
$assignBlocked = (!$canViewAll && $mentorId <= 0) || !$catalogue || !$ventures;
$statusOptions = ['not_started', 'in_progress', 'submitted', 'returned_for_revision', 'approved', 'overdue', 'completed'];
$filtersActive = $ventureId > 0 || $mentorFilter > 0 || $theme !== '' || $status !== '' || $dueWeek || $overdue;
$adminInitial = strtoupper(substr((string)($ADMIN['full_name'] ?? 'A'), 0, 1));
?>
<!doctype html>
<html lang="en">
<head>
<?php require_once __DIR__ . '/../includes/favicon.php'; ?>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= h($page_title) ?> - Admin</title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">
<link rel="stylesheet" href="assets/css/admin.css">
<style>
/* ==========================================================
   Mentor Deliverables — page-scoped styles (dlv-*).
   Self-contained so the older md-* rules in admin.css
   cannot change the size or look of these forms.
========================================================== */
.dlv{--dlv-border:#e2e8f0;--dlv-muted:#64748b;--dlv-text:#0f172a;--dlv-accent:var(--primary,#fc7f10);--dlv-accent-soft:#fff4e8;--dlv-focus:#2563eb;color:var(--dlv-text)}
.dlv *,.dlv-modal *{box-sizing:border-box}
.dlv-sr{position:absolute!important;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap}

/* header */
.dlv-head{display:flex;align-items:flex-end;justify-content:space-between;gap:16px;flex-wrap:wrap;margin-bottom:18px}
.dlv-head h1{margin:0;font-size:1.45rem;letter-spacing:-.02em}
.dlv-head p{margin:4px 0 0;color:var(--dlv-muted);font-size:.9rem;max-width:640px}
.dlv-head-actions{display:flex;gap:8px;flex-wrap:wrap}

/* alerts */
.dlv-alert{display:flex;gap:10px;align-items:flex-start;padding:12px 14px;border-radius:10px;margin-bottom:16px;font-size:.9rem;line-height:1.5}
.dlv-alert-success{background:#dcfce7;color:#14532d}
.dlv-alert-error{background:#fee2e2;color:#7f1d1d}
.dlv-alert-info{background:#eff6ff;color:#1e3a8a}

/* stats */
.dlv-stats{display:grid;grid-template-columns:repeat(5,minmax(0,1fr));gap:12px;margin-bottom:18px}
.dlv-stat{background:#fff;border:1px solid var(--dlv-border);border-left:4px solid var(--dlv-accent);border-radius:12px;padding:14px 16px}
.dlv-stat strong{display:block;font-size:1.6rem;line-height:1.1}
.dlv-stat span{font-size:.75rem;font-weight:700;text-transform:uppercase;letter-spacing:.04em;color:var(--dlv-muted)}
.dlv-stat.is-success{border-left-color:#16a34a}.dlv-stat.is-info{border-left-color:#2563eb}
.dlv-stat.is-warning{border-left-color:#d97706}.dlv-stat.is-danger{border-left-color:#dc2626}

/* filter bar */
.dlv-filter{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:10px;align-items:end;background:#fff;border:1px solid var(--dlv-border);border-radius:12px;padding:14px;margin-bottom:18px}
.dlv-filter .dlv-checks{display:flex;gap:14px;flex-wrap:wrap;align-items:center;min-height:40px}
.dlv-filter .dlv-filter-actions{display:flex;gap:8px;align-items:center}

/* form controls (filter + modals) */
.dlv-label{display:block;font-size:.8rem;font-weight:700;color:#334155;margin-bottom:6px}
.dlv-req{color:#dc2626;margin-left:2px}
.dlv-control{display:block;width:100%;min-height:40px;padding:8px 11px;border:1px solid #cbd5e1;border-radius:8px;background:#fff;color:var(--dlv-text);font:inherit;font-size:.9rem;line-height:1.4}
textarea.dlv-control{min-height:96px;resize:vertical}
.dlv-control:focus,.dlv-search:focus{outline:2px solid var(--dlv-focus);outline-offset:1px;border-color:var(--dlv-focus)}
.dlv-control:disabled{background:#f1f5f9;color:var(--dlv-muted)}
.dlv-control[type=file]{padding:7px}
.dlv-hint{margin:5px 0 0;font-size:.78rem;line-height:1.45;color:var(--dlv-muted)}
.dlv-error-text{margin:5px 0 0;font-size:.78rem;color:#b91c1c}
.dlv-inline-check{display:inline-flex;align-items:center;gap:7px;font-size:.88rem;cursor:pointer}
.dlv-inline-check input{width:16px;height:16px;accent-color:var(--dlv-accent)}

/* table */
.dlv-card{background:#fff;border:1px solid var(--dlv-border);border-radius:12px;overflow:hidden}
.dlv-table-wrap{overflow-x:auto}
.dlv-table{width:100%;min-width:1000px;border-collapse:collapse;font-size:.86rem}
.dlv-table th{position:sticky;top:0;background:#f8fafc;color:var(--dlv-muted);font-size:.72rem;font-weight:700;text-transform:uppercase;letter-spacing:.04em;text-align:left;padding:10px 12px;border-bottom:1px solid var(--dlv-border);white-space:nowrap}
.dlv-table td{padding:12px;border-bottom:1px solid #f1f5f9;vertical-align:top}
.dlv-table tr:hover td{background:#fafbfc}
.dlv-sub{display:block;margin-top:2px;font-size:.76rem;color:var(--dlv-muted)}
.dlv-empty{padding:40px 20px;text-align:center;color:var(--dlv-muted)}
.dlv-empty i{font-size:2rem;opacity:.35;display:block;margin-bottom:10px}
.dlv-file{display:inline-flex;align-items:center;gap:6px;padding:6px 10px;border:1px solid var(--dlv-border);border-radius:7px;color:#334155;text-decoration:none;font-size:.78rem;font-weight:700}
.dlv-file:hover,.dlv-file:focus-visible{border-color:var(--dlv-accent);color:var(--dlv-accent)}
.dlv-progress-cell{display:flex;align-items:center;gap:8px;min-width:170px}
.dlv-bar{flex:1;height:8px;border-radius:99px;background:#e2e8f0;overflow:hidden;min-width:60px}
.dlv-bar span{display:block;height:100%;background:var(--dlv-accent);border-radius:99px}
.dlv-icon-btn{width:32px;height:32px;padding:0;display:inline-flex;align-items:center;justify-content:center}

/* modal */
body.dlv-modal-open{overflow:hidden}
.dlv-overlay{position:fixed;inset:0;z-index:10000;display:none;align-items:center;justify-content:center;padding:24px;background:rgba(15,23,42,.55);backdrop-filter:blur(2px)}
.dlv-overlay.open{display:flex}
.dlv-modal{width:100%;max-height:calc(100dvh / var(--screen-zoom, 1) - 48px);display:flex;flex-direction:column;background:#fff;border-radius:14px;box-shadow:0 24px 60px rgba(15,23,42,.3);color:var(--dlv-text);overflow:hidden}
.dlv-modal-sm{max-width:520px}
.dlv-modal-md{max-width:680px}
.dlv-modal-lg{max-width:920px}
.dlv-modal form{display:flex;flex-direction:column;min-height:0;flex:1;margin:0}
.dlv-modal-head{display:flex;align-items:flex-start;justify-content:space-between;gap:16px;padding:18px 22px;border-bottom:1px solid var(--dlv-border)}
.dlv-modal-head h2{margin:0;font-size:1.12rem}
.dlv-modal-head p{margin:4px 0 0;font-size:.84rem;color:var(--dlv-muted)}
.dlv-close{flex:0 0 36px;width:36px;height:36px;border:0;border-radius:50%;background:#f1f5f9;color:#334155;cursor:pointer;display:inline-flex;align-items:center;justify-content:center;font-size:15px}
.dlv-close:hover{background:#e2e8f0}
.dlv-close:focus-visible{outline:2px solid var(--dlv-focus);outline-offset:2px}
.dlv-modal-body{flex:1;min-height:0;overflow-y:auto;padding:20px 22px}
.dlv-modal-foot{display:flex;justify-content:flex-end;align-items:center;gap:10px;padding:14px 22px;border-top:1px solid var(--dlv-border);background:#f8fafc}
.dlv-modal-foot .dlv-foot-note{margin-right:auto;font-size:.8rem;color:var(--dlv-muted)}

/* form layout inside modals */
.dlv-section{border:0;margin:0 0 20px;padding:0;min-width:0}
.dlv-section:last-child{margin-bottom:0}
.dlv-section legend{padding:0;margin:0 0 12px;font-size:.74rem;font-weight:800;letter-spacing:.06em;text-transform:uppercase;color:var(--dlv-muted);width:100%;border-bottom:1px solid var(--dlv-border);padding-bottom:7px}
.dlv-grid{display:grid;gap:14px 16px}
.dlv-grid-2{grid-template-columns:repeat(2,minmax(0,1fr))}
.dlv-grid-3{grid-template-columns:repeat(3,minmax(0,1fr))}
.dlv-grid-4{grid-template-columns:repeat(4,minmax(0,1fr))}
.dlv-full{grid-column:1 / -1}
.dlv-field{min-width:0}

/* checklists */
.dlv-picker{border:1px solid #cbd5e1;border-radius:10px;background:#fff;display:flex;flex-direction:column;min-width:0}
.dlv-picker-tools{display:flex;gap:6px;align-items:center;padding:8px;border-bottom:1px solid var(--dlv-border)}
.dlv-search{flex:1;min-width:0;min-height:34px;padding:6px 10px;border:1px solid #cbd5e1;border-radius:7px;font:inherit;font-size:.85rem}
.dlv-link-btn{border:0;background:none;padding:4px 6px;border-radius:6px;color:#1d4ed8;font:inherit;font-size:.78rem;font-weight:700;cursor:pointer;white-space:nowrap}
.dlv-link-btn:hover{background:#eff6ff}
.dlv-link-btn:focus-visible{outline:2px solid var(--dlv-focus)}
.dlv-list{height:220px;overflow-y:auto;padding:4px}
.dlv-option{display:flex;align-items:flex-start;gap:9px;padding:7px 8px;border-radius:7px;cursor:pointer;font-size:.86rem;line-height:1.4;color:var(--dlv-text)}
.dlv-option:hover{background:#f8fafc}
.dlv-option:has(input:checked){background:var(--dlv-accent-soft)}
.dlv-option input{flex:0 0 16px;width:16px;height:16px;margin:2px 0 0;accent-color:var(--dlv-accent)}
.dlv-option small{display:block;color:var(--dlv-muted);font-size:.75rem}
.dlv-picker-foot{padding:6px 10px;border-top:1px solid var(--dlv-border);font-size:.76rem;color:var(--dlv-muted)}
.dlv-picker.is-invalid{border-color:#dc2626}
.dlv-solo{display:flex;align-items:center;gap:9px;min-height:40px;padding:8px 11px;border:1px solid var(--dlv-border);border-radius:8px;background:#f8fafc;font-size:.88rem}
.dlv-range{display:flex;align-items:center;gap:12px}
.dlv-range input[type=range]{flex:1;accent-color:var(--dlv-accent)}
.dlv-range .dlv-control{width:90px;flex:0 0 90px}

@media (max-width:1100px){
  .dlv-stats{grid-template-columns:repeat(3,minmax(0,1fr))}
}
@media (max-width:820px){
  .dlv-grid-3,.dlv-grid-4{grid-template-columns:repeat(2,minmax(0,1fr))}
}
@media (max-width:640px){
  .dlv-stats{grid-template-columns:repeat(2,minmax(0,1fr))}
  .dlv-grid-2,.dlv-grid-3,.dlv-grid-4{grid-template-columns:1fr}
  .dlv-overlay{padding:0;align-items:flex-end}
  .dlv-modal{max-width:none;max-height:calc(100dvh / var(--screen-zoom, 1) - 12px);border-radius:14px 14px 0 0}
  .dlv-modal-head,.dlv-modal-body,.dlv-modal-foot{padding-left:16px;padding-right:16px}
  .dlv-modal-foot{flex-wrap:wrap}
  .dlv-modal-foot .btn{flex:1 1 140px;justify-content:center}
  .dlv-modal-foot .dlv-foot-note{flex-basis:100%}
  .dlv-head-actions{width:100%}
  .dlv-head-actions .btn{flex:1 1 180px;justify-content:center}
}
</style>
</head>
<body>
<?php include __DIR__ . '/includes/sidebar.php'; ?>
<div class="admin-main" id="adminMain">
<header class="admin-topbar">
    <div class="topbar-left"><div class="topbar-breadcrumb"><a href="./">Dashboard</a> › <strong>Mentor Deliverables</strong></div></div>
    <div class="topbar-right"><div class="admin-avatar"><div class="avatar-circle"><?= h($adminInitial) ?></div></div></div>
</header>

<main class="admin-content dlv">

<div class="dlv-head">
    <div>
        <h1>Mentor Deliverables &amp; Deadline Tracker</h1>
        <p>Assign deliverables to ventures and track mentor workload, progress and deadlines.</p>
    </div>
    <?php if ($canCreate): ?>
    <div class="dlv-head-actions">
        <?php if ($canCreateDeliverable): ?>
        <button type="button" class="btn btn-secondary" data-dlv-open="deliverableModal">
            <i class="fa-solid fa-file-circle-plus" aria-hidden="true"></i> Add New Deliverable
        </button>
        <?php endif; ?>
        <button type="button" class="btn btn-primary" data-dlv-open="assignmentModal">
            <i class="fa-solid fa-list-check" aria-hidden="true"></i> Create Assignment
        </button>
    </div>
    <?php endif; ?>
</div>

<?php if ($message !== ''): ?>
<div class="dlv-alert <?= $messageType === 'success' ? 'dlv-alert-success' : 'dlv-alert-error' ?>" role="<?= $messageType === 'success' ? 'status' : 'alert' ?>">
    <i class="fa-solid <?= $messageType === 'success' ? 'fa-circle-check' : 'fa-circle-exclamation' ?>" aria-hidden="true"></i>
    <span><?= h($message) ?></span>
</div>
<?php endif; ?>

<?php if (!$canCreate): ?>
<div class="dlv-alert dlv-alert-info" role="note">
    <i class="fa-solid fa-circle-info" aria-hidden="true"></i>
    <span>Your role <strong><?= h($role !== '' ? $role : 'unknown') ?></strong> can view deliverables but cannot create assignments.</span>
</div>
<?php endif; ?>

<div class="dlv-stats">
    <div class="dlv-stat"><strong><?= (int)$summary['total'] ?></strong><span>Total tasks</span></div>
    <div class="dlv-stat is-success"><strong><?= (int)$summary['completed'] ?></strong><span>Completed</span></div>
    <div class="dlv-stat is-info"><strong><?= (int)$summary['submitted'] ?></strong><span>Submitted</span></div>
    <div class="dlv-stat is-warning"><strong><?= (int)$summary['due_week'] ?></strong><span>Due this week</span></div>
    <div class="dlv-stat is-danger"><strong><?= (int)$summary['overdue'] ?></strong><span>Overdue</span></div>
</div>

<form class="dlv-filter" method="get" action="mentor-deliverables" aria-label="Filter deliverables">
    <div>
        <label class="dlv-label" for="fVenture">Venture</label>
        <select class="dlv-control" id="fVenture" name="venture_id">
            <option value="">All ventures</option>
            <?php foreach ($ventures as $v): ?>
            <option value="<?= (int)$v['id'] ?>" <?= $ventureId === (int)$v['id'] ? 'selected' : '' ?>><?= h($v['name']) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <?php if ($canViewAll): ?>
    <div>
        <label class="dlv-label" for="fMentor">Mentor</label>
        <select class="dlv-control" id="fMentor" name="mentor_id">
            <option value="">All mentors</option>
            <?php foreach ($mentors as $m): ?>
            <option value="<?= (int)$m['id'] ?>" <?= $mentorFilter === (int)$m['id'] ? 'selected' : '' ?>><?= h($m['full_name']) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <?php endif; ?>
    <div>
        <label class="dlv-label" for="fTheme">Theme</label>
        <select class="dlv-control" id="fTheme" name="theme">
            <option value="">All themes</option>
            <?php foreach ($themes as $t): ?>
            <option value="<?= h($t['theme']) ?>" <?= $theme === $t['theme'] ? 'selected' : '' ?>><?= h($t['theme']) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div>
        <label class="dlv-label" for="fStatus">Status</label>
        <select class="dlv-control" id="fStatus" name="status">
            <option value="">All statuses</option>
            <?php foreach ($statusOptions as $s): ?>
            <option value="<?= h($s) ?>" <?= $status === $s ? 'selected' : '' ?>><?= h(deliverable_status_label($s)) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="dlv-checks">
        <label class="dlv-inline-check"><input type="checkbox" name="due_this_week" value="1" <?= $dueWeek ? 'checked' : '' ?>> Due this week</label>
        <label class="dlv-inline-check"><input type="checkbox" name="overdue" value="1" <?= $overdue ? 'checked' : '' ?>> Overdue</label>
    </div>
    <div class="dlv-filter-actions">
        <button type="submit" class="btn btn-primary btn-sm"><i class="fa-solid fa-filter" aria-hidden="true"></i> Filter</button>
        <?php if ($filtersActive): ?><a href="mentor-deliverables" class="btn btn-secondary btn-sm">Reset</a><?php endif; ?>
    </div>
</form>

<div class="dlv-card">
<div class="dlv-table-wrap">
<table class="dlv-table">
    <caption class="dlv-sr">Assigned deliverables</caption>
    <thead>
        <tr>
            <th scope="col">Deliverable</th>
            <th scope="col">Venture</th>
            <th scope="col">Mentor</th>
            <th scope="col">Theme</th>
            <th scope="col">Due</th>
            <th scope="col">Status</th>
            <th scope="col">Submitted file</th>
            <th scope="col">Progress</th>
        </tr>
    </thead>
    <tbody>
    <?php if (!$rows): ?>
        <tr><td colspan="8"><div class="dlv-empty"><i class="fa-solid fa-clipboard-list" aria-hidden="true"></i>
            <?= h($assignmentsError !== '' ? $assignmentsError : ($filtersActive ? 'No deliverables match these filters.' : 'No deliverables assigned yet.')) ?>
        </div></td></tr>
    <?php endif; ?>

    <?php foreach ($rows as $r):
        $submissionFileName = trim((string)($r['submission_file_name'] ?? ''));
        $submissionFilePath = trim((string)($r['submission_file_path'] ?? ''));
        $submissionUrl = deliverables_submission_url($submissionFilePath);
        $canViewSubmission = $canViewAll
            || ($role === 'mentor' && (int)($r['mentor_id'] ?? 0) === $mentorId);
        $rowProgress = max(0, min(100, (int)($r['progress_percent'] ?? 0)));
        $canUpdateRow = $canViewAll || (int)$r['mentor_id'] === $mentorId;
        $rowNotes = trim((string)($r['submission_notes'] ?? ''));
        $hours = trim((string)($r['expected_completion_hours'] ?? ''));
    ?>
        <tr>
            <td>
                <strong><?= h((string)$r['deliverable_name']) ?></strong>
                <?php if ($hours !== '' && (float)$hours > 0): ?><span class="dlv-sub"><?= h($hours) ?> hours expected</span><?php endif; ?>
            </td>
            <td>
                <?= h((string)$r['venture_name']) ?>
                <?php if (!empty($r['cohort_name'])): ?><span class="dlv-sub"><?= h((string)$r['cohort_name']) ?></span><?php endif; ?>
            </td>
            <td><?= h((string)($r['mentor_name'] ?? 'Not assigned')) ?></td>
            <td>
                <?= h((string)$r['theme']) ?>
                <?php if (!empty($r['phase'])): ?><span class="dlv-sub"><?= h((string)$r['phase']) ?></span><?php endif; ?>
            </td>
            <td>
                <strong><?= h(deliverable_due_label((string)$r['due_date'])) ?></strong>
                <span class="dlv-sub"><?= h(date('j M Y', strtotime((string)$r['due_date']))) ?></span>
            </td>
            <td>
                <span class="tag <?= h(deliverable_status_class((string)$r['status'], (string)$r['due_date'])) ?>"><?= h(deliverable_status_label((string)$r['status'])) ?></span>
            </td>
            <td>
                <?php if (!$canViewSubmission): ?>
                    <span class="dlv-sub">Restricted</span>
                <?php elseif ($submissionUrl !== ''): ?>
                    <a class="dlv-file" href="<?= h($submissionUrl) ?>" target="_blank" rel="noopener noreferrer">
                        <i class="fa-solid fa-eye" aria-hidden="true"></i> View file
                    </a>
                    <span class="dlv-sub"><?= h($submissionFileName !== '' ? $submissionFileName : basename($submissionFilePath)) ?></span>
                <?php elseif ($submissionFilePath !== ''): ?>
                    <span class="dlv-sub">Invalid or unsupported file path</span>
                <?php else: ?>
                    <span class="dlv-sub">No file submitted</span>
                <?php endif; ?>
            </td>
            <td>
                <div class="dlv-progress-cell">
                    <div class="dlv-bar" role="progressbar" aria-valuenow="<?= $rowProgress ?>" aria-valuemin="0" aria-valuemax="100" aria-label="Progress"><span style="width:<?= $rowProgress ?>%"></span></div>
                    <small><?= $rowProgress ?>%</small>
                    <?php if ($canUpdateRow): ?>
                    <span data-action-menu><button type="button" class="btn btn-primary btn-sm dlv-icon-btn"
                        title="Update progress" aria-label="Update progress for <?= h((string)$r['deliverable_name']) ?>"
                        data-progress-update
                        data-id="<?= (int)$r['id'] ?>"
                        data-name="<?= h((string)$r['deliverable_name']) ?>"
                        data-venture="<?= h((string)$r['venture_name']) ?>"
                        data-status="<?= h((string)$r['status']) ?>"
                        data-progress="<?= $rowProgress ?>"
                        data-notes="<?= h($rowNotes) ?>">
                        <i class="fa-solid fa-pen-to-square" aria-hidden="true"></i>
                    </button></span>
                    <?php endif; ?>
                </div>
                <?php if ($rowNotes !== ''): ?>
                    <span class="dlv-sub" title="<?= h($rowNotes) ?>"><i class="fa-regular fa-note-sticky" aria-hidden="true"></i> <?= h(mb_strimwidth($rowNotes, 0, 60, '…')) ?></span>
                <?php elseif (!$canUpdateRow): ?>
                    <span class="dlv-sub">View only</span>
                <?php endif; ?>
            </td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
</div>
</div>

</main>
</div>

<?php if ($canCreate): ?>
<!-- ============ CREATE ASSIGNMENT ============ -->
<div class="dlv-overlay" id="assignmentModal" aria-hidden="true">
<div class="dlv-modal dlv-modal-lg" role="dialog" aria-modal="true" aria-labelledby="assignmentModalTitle" aria-describedby="assignmentModalDesc">
    <div class="dlv-modal-head">
        <div>
            <h2 id="assignmentModalTitle">Create Venture Assignment</h2>
            <p id="assignmentModalDesc">One assignment is created for every selected mentor and venture combination.</p>
        </div>
        <button type="button" class="dlv-close" data-dlv-close aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
    </div>

    <form method="post" action="../includes/process-deliverables.php" id="assignmentForm" novalidate>
        <input type="hidden" name="action" value="create_bulk_assignments">
        <div class="dlv-modal-body">

            <fieldset class="dlv-section" data-form-tab="Deliverable">
                <legend>Deliverable</legend>
                <div class="dlv-grid dlv-grid-2">
                    <div class="dlv-field">
                        <label class="dlv-label" for="aCatalogue">Deliverable<span class="dlv-req" aria-hidden="true">*</span></label>
                        <select class="dlv-control" id="aCatalogue" name="catalogue_id" required <?= !$catalogue ? 'disabled' : '' ?>>
                            <option value=""><?= $catalogue ? 'Select a deliverable' : 'No active deliverables available' ?></option>
                            <?php foreach ($catalogue as $d): ?>
                            <option value="<?= (int)$d['id'] ?>"><?= h((string)($d['display_name'] ?? ('Deliverable #' . (int)$d['id'])) . ' — ' . (string)($d['theme'] ?? 'General')) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <?php if ($catalogueError !== ''): ?>
                            <p class="dlv-error-text"><?= h($catalogueError) ?></p>
                        <?php elseif (!$catalogue): ?>
                            <p class="dlv-hint"><?= $canCreateDeliverable ? 'Add a deliverable first with “Add New Deliverable”.' : 'Ask a programme manager to add deliverables.' ?></p>
                        <?php endif; ?>
                    </div>
                    <div class="dlv-field">
                        <label class="dlv-label" for="aCycle">Accelerator cycle</label>
                        <select class="dlv-control" id="aCycle" name="cycle_id">
                            <option value="">No specific cycle</option>
                            <?php foreach ($cycles as $c): ?>
                            <option value="<?= (int)$c['id'] ?>"><?= h(implode(' — ', array_filter([(string)($c['cohort_name'] ?? 'Cohort'), (string)($c['phase'] ?? ''), (string)($c['theme'] ?? '')], 'strlen'))) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
            </fieldset>

            <fieldset class="dlv-section" data-form-tab="People">
                <legend>Ventures and mentors</legend>
                <div class="dlv-grid dlv-grid-2">
                    <div class="dlv-field">
                        <span class="dlv-label" id="ventureLabel">Ventures<span class="dlv-req" aria-hidden="true">*</span></span>
                        <div class="dlv-picker" data-picker="venture_ids[]" role="group" aria-labelledby="ventureLabel">
                            <div class="dlv-picker-tools">
                                <label class="dlv-sr" for="ventureSearch">Search ventures</label>
                                <input type="search" class="dlv-search" id="ventureSearch" data-picker-search placeholder="Search ventures…" autocomplete="off">
                                <button type="button" class="dlv-link-btn" data-picker-all>Select all</button>
                                <button type="button" class="dlv-link-btn" data-picker-none>Clear</button>
                            </div>
                            <div class="dlv-list">
                                <?php if (!$ventures): ?><p class="dlv-hint" style="padding:8px">No ventures were found.</p><?php endif; ?>
                                <?php foreach ($ventures as $v): ?>
                                <label class="dlv-option" data-search-text="<?= h(mb_strtolower((string)$v['name'])) ?>">
                                    <input type="checkbox" name="venture_ids[]" value="<?= (int)$v['id'] ?>">
                                    <span><?= h($v['name']) ?></span>
                                </label>
                                <?php endforeach; ?>
                            </div>
                            <div class="dlv-picker-foot" aria-live="polite"><span data-picker-count>0</span> selected</div>
                        </div>
                        <p class="dlv-error-text" data-picker-error hidden>Select at least one venture.</p>
                    </div>

                    <div class="dlv-field">
                        <?php if ($canViewAll): ?>
                        <span class="dlv-label" id="mentorLabel">Responsible mentors<span class="dlv-req" aria-hidden="true">*</span></span>
                        <div class="dlv-picker" data-picker="mentor_ids[]" role="group" aria-labelledby="mentorLabel">
                            <div class="dlv-picker-tools">
                                <label class="dlv-sr" for="mentorSearch">Search mentors</label>
                                <input type="search" class="dlv-search" id="mentorSearch" data-picker-search placeholder="Search mentors…" autocomplete="off">
                                <button type="button" class="dlv-link-btn" data-picker-all>Select all</button>
                                <button type="button" class="dlv-link-btn" data-picker-none>Clear</button>
                            </div>
                            <div class="dlv-list">
                                <?php if (!$mentors): ?><p class="dlv-error-text" style="padding:8px"><?= h($mentorsError !== '' ? $mentorsError : 'No available mentor profiles were found.') ?></p><?php endif; ?>
                                <?php foreach ($mentors as $m):
                                    $mentorMeta = implode(' · ', array_filter([(string)($m['job_title'] ?? ''), (string)($m['organisation'] ?? '')], 'strlen'));
                                    $mentorSearch = mb_strtolower(implode(' ', [(string)$m['full_name'], $mentorMeta, (string)($m['email'] ?? '')]));
                                ?>
                                <label class="dlv-option" data-search-text="<?= h($mentorSearch) ?>">
                                    <input type="checkbox" name="mentor_ids[]" value="<?= (int)$m['id'] ?>">
                                    <span><?= h((string)$m['full_name']) ?><?php if ($mentorMeta !== '' || !empty($m['email'])): ?><small><?= h($mentorMeta !== '' ? $mentorMeta : (string)$m['email']) ?></small><?php endif; ?></span>
                                </label>
                                <?php endforeach; ?>
                            </div>
                            <div class="dlv-picker-foot" aria-live="polite"><span data-picker-count>0</span> selected</div>
                        </div>
                        <p class="dlv-error-text" data-picker-error hidden>Select at least one mentor.</p>
                        <?php else:
                            $currentMentorName = 'Current mentor';
                            foreach ($mentors as $m) {
                                if ((int)$m['id'] === $mentorId) {
                                    $currentMentorName = (string)$m['full_name'];
                                    break;
                                }
                            }
                        ?>
                        <span class="dlv-label">Responsible mentor</span>
                        <div class="dlv-solo"><i class="fa-solid fa-user-check" aria-hidden="true"></i> <?= h($currentMentorName) ?></div>
                        <?php if ($mentorId > 0): ?>
                            <input type="hidden" name="mentor_ids[]" value="<?= (int)$mentorId ?>">
                            <p class="dlv-hint">Mentors can only assign deliverables to themselves.</p>
                        <?php else: ?>
                            <p class="dlv-error-text">Your account is not linked to a mentor profile, so you cannot create assignments.</p>
                        <?php endif; ?>
                        <?php endif; ?>
                    </div>
                </div>
            </fieldset>

            <fieldset class="dlv-section" data-form-tab="Schedule">
                <legend>Schedule</legend>
                <div class="dlv-grid dlv-grid-4">
                    <div class="dlv-field">
                        <label class="dlv-label" for="aAssigned">Assigned date<span class="dlv-req" aria-hidden="true">*</span></label>
                        <input class="dlv-control" type="date" id="aAssigned" name="assigned_date" value="<?= date('Y-m-d') ?>" required>
                    </div>
                    <div class="dlv-field">
                        <label class="dlv-label" for="aDue">Due date<span class="dlv-req" aria-hidden="true">*</span></label>
                        <input class="dlv-control" type="date" id="aDue" name="due_date" value="<?= date('Y-m-d', strtotime('+7 days')) ?>" required>
                    </div>
                    <div class="dlv-field">
                        <label class="dlv-label" for="aReminder">Reminder date</label>
                        <input class="dlv-control" type="date" id="aReminder" name="reminder_date" value="<?= date('Y-m-d', strtotime('+4 days')) ?>">
                    </div>
                    <div class="dlv-field">
                        <label class="dlv-label" for="aEscalation">Escalation date</label>
                        <input class="dlv-control" type="date" id="aEscalation" name="escalation_date" value="<?= date('Y-m-d', strtotime('+8 days')) ?>">
                    </div>
                </div>
                <p class="dlv-error-text" id="aDateError" hidden></p>
            </fieldset>

            <fieldset class="dlv-section" data-form-tab="Details">
                <legend>Details</legend>
                <div class="dlv-grid dlv-grid-3">
                    <div class="dlv-field">
                        <label class="dlv-label" for="aPriority">Priority</label>
                        <select class="dlv-control" id="aPriority" name="priority">
                            <option value="low">Low</option>
                            <option value="medium" selected>Medium</option>
                            <option value="high">High</option>
                            <option value="critical">Critical</option>
                        </select>
                    </div>
                    <div class="dlv-field">
                        <label class="dlv-label" for="aStatus">Initial status</label>
                        <select class="dlv-control" id="aStatus" name="status">
                            <option value="not_started">Not started</option>
                            <option value="in_progress">In progress</option>
                        </select>
                    </div>
                    <div class="dlv-field">
                        <label class="dlv-label" for="aCohort">Cohort</label>
                        <select class="dlv-control" id="aCohort" name="cohort_id">
                            <option value="">Use each venture's cohort</option>
                            <?php foreach ($cohorts as $c): ?>
                            <option value="<?= (int)$c['id'] ?>"><?= h($c['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="dlv-field dlv-full">
                        <label class="dlv-label" for="aNotes">Assignment notes</label>
                        <textarea class="dlv-control" id="aNotes" name="notes" rows="3" maxlength="2000" placeholder="Instructions and expected output"></textarea>
                    </div>
                </div>
            </fieldset>
        </div>

        <div class="dlv-modal-foot">
            <span class="dlv-foot-note" id="assignmentSummary" aria-live="polite"></span>
            <button type="button" class="btn btn-secondary" data-dlv-close>Cancel</button>
            <button type="submit" class="btn btn-primary" <?= $assignBlocked ? 'disabled' : '' ?>>
                <i class="fa-solid fa-plus" aria-hidden="true"></i> Create Assignment
            </button>
        </div>
    </form>
</div>
</div>
<?php endif; ?>

<?php if ($canCreateDeliverable): ?>
<!-- ============ ADD DELIVERABLE ============ -->
<div class="dlv-overlay" id="deliverableModal" aria-hidden="true">
<div class="dlv-modal dlv-modal-md" role="dialog" aria-modal="true" aria-labelledby="deliverableModalTitle">
    <div class="dlv-modal-head">
        <div>
            <h2 id="deliverableModalTitle">Add New Deliverable</h2>
            <p>Create a reusable deliverable that can be assigned to ventures.</p>
        </div>
        <button type="button" class="dlv-close" data-dlv-close aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
    </div>

    <form method="post" action="../includes/process-deliverables.php" enctype="multipart/form-data">
        <input type="hidden" name="action" value="create_deliverable">
        <div class="dlv-modal-body">
            <div class="dlv-grid dlv-grid-2">
                <div class="dlv-field dlv-full">
                    <label class="dlv-label" for="dName">Deliverable name<span class="dlv-req" aria-hidden="true">*</span></label>
                    <input placeholder="e.g. Business model canvas" class="dlv-control" type="text" id="dName" name="name" maxlength="180" required>
                </div>
                <div class="dlv-field dlv-full">
                    <label class="dlv-label" for="dTheme">Theme<span class="dlv-req" aria-hidden="true">*</span></label>
                    <input placeholder="e.g. Business model" class="dlv-control" type="text" id="dTheme" name="theme" maxlength="150" list="deliverableThemeList" required autocomplete="off">
                    <datalist id="deliverableThemeList">
                        <?php foreach ($themes as $t): ?><option value="<?= h($t['theme']) ?>"><?php endforeach; ?>
                    </datalist>
                    <p class="dlv-hint">Pick an existing theme or type a new one.</p>
                </div>
                <div class="dlv-field">
                    <label class="dlv-label" for="dFrequency">Frequency</label>
                    <select class="dlv-control" id="dFrequency" name="frequency">
                        <option value="once">Once</option>
                        <option value="weekly">Weekly</option>
                        <option value="biweekly">Every two weeks</option>
                        <option value="monthly">Monthly</option>
                        <option value="per_phase">Per phase</option>
                        <option value="per_sprint">Per sprint</option>
                        <option value="custom">Custom</option>
                    </select>
                </div>
                <div class="dlv-field">
                    <label class="dlv-label" for="dHours">Expected hours</label>
                    <input class="dlv-control" type="number" id="dHours" name="expected_completion_hours" min="0" max="9999" step="0.25" inputmode="decimal" placeholder="e.g. 4">
                </div>
                <div class="dlv-field dlv-full">
                    <label class="dlv-label" for="dTemplate">Template file</label>
                    <input class="dlv-control" type="file" id="dTemplate" name="template_file" accept=".pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx" aria-describedby="dTemplateHint">
                    <p class="dlv-hint" id="dTemplateHint">Optional. PDF, Word, Excel or PowerPoint, up to 20 MB.</p>
                </div>
                <div class="dlv-field dlv-full">
                    <label class="dlv-label" for="dDescription">Description</label>
                    <textarea class="dlv-control" id="dDescription" name="description" rows="4" maxlength="3000" placeholder="Purpose, expected output and completion guidance"></textarea>
                </div>
            </div>
        </div>
        <div class="dlv-modal-foot">
            <button type="button" class="btn btn-secondary" data-dlv-close>Cancel</button>
            <button type="submit" class="btn btn-primary"><i class="fa-solid fa-file-circle-plus" aria-hidden="true"></i> Add Deliverable</button>
        </div>
    </form>
</div>
</div>
<?php endif; ?>

<!-- ============ UPDATE PROGRESS ============ -->
<div class="dlv-overlay" id="progressModal" aria-hidden="true">
<div class="dlv-modal dlv-modal-sm" role="dialog" aria-modal="true" aria-labelledby="progressModalTitle" aria-describedby="progressModalSubtitle">
    <div class="dlv-modal-head">
        <div>
            <h2 id="progressModalTitle">Update Progress</h2>
            <p id="progressModalSubtitle"></p>
        </div>
        <button type="button" class="dlv-close" data-dlv-close aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
    </div>
    <form method="post" action="../includes/process-deliverables.php">
        <input type="hidden" name="action" value="mentor_update">
        <input type="hidden" name="assignment_id" id="progressAssignmentId" value="">
        <div class="dlv-modal-body">
            <div class="dlv-grid">
                <div class="dlv-field">
                    <label class="dlv-label" for="progressStatus">Status</label>
                    <select class="dlv-control" name="status" id="progressStatus">
                        <?php foreach (['not_started', 'in_progress', 'returned_for_revision', 'completed'] as $updateStatus): ?>
                        <option value="<?= h($updateStatus) ?>"><?= h(deliverable_status_label($updateStatus)) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="dlv-field">
                    <label class="dlv-label" for="progressPercent">Progress</label>
                    <div class="dlv-range">
                        <input type="range" id="progressRange" min="0" max="100" step="5" value="0" aria-label="Progress slider" aria-controls="progressPercent">
                        <input placeholder="0 to 100" class="dlv-control" type="number" name="progress_percent" id="progressPercent" min="0" max="100" value="0" inputmode="numeric" aria-describedby="progressPercentHint">
                    </div>
                    <p class="dlv-hint" id="progressPercentHint">Percent complete (0–100). Choosing “Completed” sets it to 100.</p>
                </div>
                <div class="dlv-field">
                    <label class="dlv-label" for="progressNotes">Notes</label>
                    <textarea class="dlv-control" name="notes" id="progressNotes" rows="5" placeholder="What has been done, blockers, next steps…"></textarea>
                </div>
            </div>
        </div>
        <div class="dlv-modal-foot">
            <button type="button" class="btn btn-secondary" data-dlv-close>Cancel</button>
            <button type="submit" class="btn btn-primary"><i class="fa-solid fa-floppy-disk" aria-hidden="true"></i> Save Progress</button>
        </div>
    </form>
</div>
</div>

<script>
(function () {
    'use strict';

    /* ---------- modals ---------- */
    var lastTrigger = null;
    var FOCUSABLE = 'a[href], button:not([disabled]), input:not([type="hidden"]):not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';

    function openModal(id, trigger) {
        var overlay = document.getElementById(id);
        if (!overlay) return;
        lastTrigger = trigger || document.activeElement;
        overlay.classList.add('open');
        overlay.setAttribute('aria-hidden', 'false');
        document.body.classList.add('dlv-modal-open');
        var first = overlay.querySelector('.dlv-modal-body ' + FOCUSABLE) || overlay.querySelector(FOCUSABLE);
        if (first) setTimeout(function () { first.focus(); }, 30);
    }

    function closeModal(overlay) {
        if (!overlay) return;
        overlay.classList.remove('open');
        overlay.setAttribute('aria-hidden', 'true');
        if (!document.querySelector('.dlv-overlay.open')) document.body.classList.remove('dlv-modal-open');
        if (lastTrigger && document.contains(lastTrigger)) lastTrigger.focus();
    }

    document.querySelectorAll('[data-dlv-open]').forEach(function (btn) {
        btn.addEventListener('click', function () { openModal(btn.getAttribute('data-dlv-open'), btn); });
    });
    document.querySelectorAll('[data-dlv-close]').forEach(function (btn) {
        btn.addEventListener('click', function () { closeModal(btn.closest('.dlv-overlay')); });
    });
    document.querySelectorAll('.dlv-overlay').forEach(function (overlay) {
        overlay.addEventListener('mousedown', function (e) { if (e.target === overlay) closeModal(overlay); });
    });
    document.addEventListener('keydown', function (e) {
        var open = document.querySelector('.dlv-overlay.open');
        if (!open) return;
        if (e.key === 'Escape') { closeModal(open); return; }
        if (e.key === 'Tab') {
            var items = Array.prototype.filter.call(open.querySelectorAll(FOCUSABLE), function (el) { return el.offsetParent !== null; });
            if (!items.length) return;
            var first = items[0], last = items[items.length - 1];
            if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
            else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
        }
    });

    /* ---------- searchable checklists ---------- */
    document.querySelectorAll('.dlv-picker').forEach(function (picker) {
        var boxes = picker.querySelectorAll('input[type="checkbox"]');
        var count = picker.querySelector('[data-picker-count]');
        var search = picker.querySelector('[data-picker-search]');
        var visible = function (box) { return box.closest('.dlv-option').style.display !== 'none'; };
        var update = function () {
            var n = picker.querySelectorAll('input[type="checkbox"]:checked').length;
            if (count) count.textContent = n;
            if (n > 0) {
                picker.classList.remove('is-invalid');
                var err = picker.parentElement.querySelector('[data-picker-error]');
                if (err) err.hidden = true;
            }
            updateSummary();
        };
        boxes.forEach(function (b) { b.addEventListener('change', update); });
        var all = picker.querySelector('[data-picker-all]');
        var none = picker.querySelector('[data-picker-none]');
        if (all) all.addEventListener('click', function () { boxes.forEach(function (b) { if (visible(b)) b.checked = true; }); update(); });
        if (none) none.addEventListener('click', function () { boxes.forEach(function (b) { b.checked = false; }); update(); });
        if (search) search.addEventListener('input', function () {
            var q = search.value.trim().toLowerCase();
            picker.querySelectorAll('.dlv-option').forEach(function (opt) {
                opt.style.display = (opt.getAttribute('data-search-text') || '').indexOf(q) !== -1 ? '' : 'none';
            });
        });
        if (search) search.addEventListener('keydown', function (e) { if (e.key === 'Enter') e.preventDefault(); });
        update();
    });

    /* ---------- assignment form: summary + validation ---------- */
    var form = document.getElementById('assignmentForm');
    var summary = document.getElementById('assignmentSummary');

    function pickedCount(name) {
        if (!form) return 0;
        var picker = form.querySelector('.dlv-picker[data-picker="' + name + '"]');
        if (picker) return picker.querySelectorAll('input[type="checkbox"]:checked').length;
        return form.querySelectorAll('input[type="hidden"][name="' + name + '"]').length;
    }

    function updateSummary() {
        if (!summary) return;
        var v = pickedCount('venture_ids[]'), m = pickedCount('mentor_ids[]');
        summary.textContent = (v && m) ? 'Creates ' + (v * m) + ' assignment' + (v * m === 1 ? '' : 's') + ' (' + v + ' venture' + (v === 1 ? '' : 's') + ' × ' + m + ' mentor' + (m === 1 ? '' : 's') + ')' : '';
    }

    function dateError() {
        var get = function (id) { var el = document.getElementById(id); return el && el.value ? el.value : ''; };
        var assigned = get('aAssigned'), due = get('aDue'), reminder = get('aReminder'), escalation = get('aEscalation');
        if (!assigned || !due) return 'Assigned date and due date are required.';
        if (due < assigned) return 'The due date cannot be before the assigned date.';
        if (reminder && (reminder < assigned || reminder > due)) return 'The reminder date should fall between the assigned date and the due date.';
        if (escalation && escalation < due) return 'The escalation date should be on or after the due date.';
        return '';
    }

    if (form) {
        ['aAssigned', 'aDue', 'aReminder', 'aEscalation'].forEach(function (id) {
            var el = document.getElementById(id);
            if (el) el.addEventListener('change', function () {
                var box = document.getElementById('aDateError');
                if (box && !box.hidden) { var msg = dateError(); box.textContent = msg; box.hidden = msg === ''; }
            });
        });

        form.addEventListener('submit', function (e) {
            var firstBad = null;

            var catalogue = document.getElementById('aCatalogue');
            if (catalogue && !catalogue.disabled && !catalogue.value) {
                catalogue.setAttribute('aria-invalid', 'true');
                firstBad = firstBad || catalogue;
            } else if (catalogue) {
                catalogue.removeAttribute('aria-invalid');
            }

            form.querySelectorAll('.dlv-picker').forEach(function (picker) {
                if (picker.querySelectorAll('input[type="checkbox"]:checked').length === 0) {
                    picker.classList.add('is-invalid');
                    var err = picker.parentElement.querySelector('[data-picker-error]');
                    if (err) err.hidden = false;
                    firstBad = firstBad || picker.querySelector('[data-picker-search]') || picker;
                }
            });

            var msg = dateError();
            var box = document.getElementById('aDateError');
            if (box) { box.textContent = msg; box.hidden = msg === ''; }
            if (msg) firstBad = firstBad || document.getElementById('aDue');

            if (firstBad) {
                e.preventDefault();
                firstBad.focus();
                if (firstBad.scrollIntoView) firstBad.scrollIntoView({block: 'center', behavior: 'smooth'});
            }
        });
        updateSummary();
    }

    /* ---------- progress modal ---------- */
    var range = document.getElementById('progressRange');
    var percent = document.getElementById('progressPercent');
    var progressStatus = document.getElementById('progressStatus');
    function syncProgress(value) {
        var v = Math.max(0, Math.min(100, parseInt(value, 10) || 0));
        if (range) range.value = v;
        if (percent) percent.value = v;
    }
    if (range) range.addEventListener('input', function () { syncProgress(range.value); });
    if (percent) {
        percent.addEventListener('input', function () { if (range) range.value = Math.max(0, Math.min(100, parseInt(percent.value, 10) || 0)); });
        percent.addEventListener('change', function () { syncProgress(percent.value); });
    }
    if (progressStatus) progressStatus.addEventListener('change', function () {
        if (progressStatus.value === 'completed') syncProgress(100);
    });

    document.querySelectorAll('[data-progress-update]').forEach(function (button) {
        button.addEventListener('click', function () {
            document.getElementById('progressAssignmentId').value = button.dataset.id || '';
            document.getElementById('progressModalSubtitle').textContent =
                (button.dataset.name || '') + (button.dataset.venture ? ' — ' + button.dataset.venture : '');
            var current = button.dataset.status || 'not_started';
            progressStatus.value = progressStatus.querySelector('option[value="' + current + '"]') ? current : 'in_progress';
            document.getElementById('progressNotes').value = button.dataset.notes || '';
            syncProgress(button.dataset.progress || 0);
            openModal('progressModal', button);
        });
    });

    /* ---------- sidebar toggle ---------- */
    var toggle = document.getElementById('sidebarToggle');
    if (toggle) toggle.addEventListener('click', function () {
        var s = document.getElementById('adminSidebar'), m = document.getElementById('adminMain');
        if (s) s.classList.toggle('collapsed');
        if (m) m.classList.toggle('collapsed');
    });
})();
</script>
</body>
</html>
