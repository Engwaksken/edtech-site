<?php
require_once '../includes/config.php';
require_once 'includes/auth.php';

if (!isset($conn) || !($conn instanceof mysqli)) {
    die('Database connection not found.');
}

$conn->set_charset('utf8mb4');

function survey_h($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function survey_base_url(): string
{
    return rtrim(SITE_URL, '/');
}

$search = trim((string)($_GET['q'] ?? ''));
$status_filter = trim((string)($_GET['status'] ?? ''));
$period_filter = trim((string)($_GET['period'] ?? ''));
$page = max(1, (int)($_GET['page'] ?? 1));
$per_page = 10;
$period_sql = [
    '7days' => 'DATE_SUB(NOW(), INTERVAL 7 DAY)',
    '30days' => 'DATE_SUB(NOW(), INTERVAL 30 DAY)',
    '90days' => 'DATE_SUB(NOW(), INTERVAL 90 DAY)',
    'year' => 'DATE_FORMAT(NOW(), "%Y-01-01 00:00:00")',
];

$where = [];
$params = [];
$types = '';
if ($search !== '') {
    $where[] = '(s.title LIKE ? OR s.description LIKE ?)';
    $like = '%' . $search . '%';
    $params[] = $like;
    $params[] = $like;
    $types .= 'ss';
}
if (in_array($status_filter, ['draft', 'published', 'closed'], true)) {
    $where[] = 's.status = ?';
    $params[] = $status_filter;
    $types .= 's';
} else {
    $status_filter = '';
}
if (isset($period_sql[$period_filter])) {
    $where[] = 's.created_at >= ' . $period_sql[$period_filter];
} else {
    $period_filter = '';
}

$responses_filter = trim((string)($_GET['responses'] ?? ''));
if ($responses_filter === 'with') {
    $where[] = 'EXISTS (SELECT 1 FROM survey_responses sr WHERE sr.survey_id = s.id)';
} elseif ($responses_filter === 'none') {
    $where[] = 'NOT EXISTS (SELECT 1 FROM survey_responses sr WHERE sr.survey_id = s.id)';
} else {
    $responses_filter = '';
}

$access_filter = trim((string)($_GET['access'] ?? ''));
if ($access_filter === 'login') {
    $where[] = 's.require_venture_login = 1';
} elseif ($access_filter === 'public') {
    $where[] = '(s.require_venture_login = 0 OR s.require_venture_login IS NULL)';
} else {
    $access_filter = '';
}

$sort_options = [
    'newest'    => ['Newest first', 's.created_at DESC, s.id DESC'],
    'oldest'    => ['Oldest first', 's.created_at ASC, s.id ASC'],
    'responses' => ['Most responses', 'responses_count DESC, s.created_at DESC'],
    'title'     => ['Title A–Z', 's.title ASC'],
];
$sort = (string)($_GET['sort'] ?? '');
if (!isset($sort_options[$sort])) {
    $sort = 'newest';
}

$has_filters = $search !== '' || $status_filter !== '' || $period_filter !== ''
    || $responses_filter !== '' || $access_filter !== '' || $sort !== 'newest';
$where_sql = $where ? ' WHERE ' . implode(' AND ', $where) : '';

/* Headline statistics (all surveys, ignoring filters) */
$survey_stats = ['total' => 0, 'published' => 0, 'draft' => 0, 'closed' => 0, 'open_now' => 0];
$stats_res = $conn->query("
    SELECT COUNT(*) AS total,
           SUM(status = 'published') AS published,
           SUM(status = 'draft') AS draft,
           SUM(status = 'closed') AS closed,
           SUM(status = 'published'
               AND (starts_at IS NULL OR starts_at <= NOW())
               AND (ends_at IS NULL OR ends_at >= NOW())) AS open_now
    FROM surveys
");
if ($stats_res) {
    foreach ((array)$stats_res->fetch_assoc() as $k => $v) {
        $survey_stats[$k] = (int)$v;
    }
}
$response_stats = ['total' => 0, 'last30' => 0];
$stats_res = $conn->query("
    SELECT COUNT(*) AS total,
           SUM(submitted_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)) AS last30
    FROM survey_responses
");
if ($stats_res) {
    foreach ((array)$stats_res->fetch_assoc() as $k => $v) {
        $response_stats[$k] = (int)$v;
    }
}

$count_stmt = $conn->prepare('SELECT COUNT(*) AS total FROM surveys s' . $where_sql);
if ($count_stmt) {
    if ($types !== '') $count_stmt->bind_param($types, ...$params);
    $count_stmt->execute();
    $total_surveys = (int)($count_stmt->get_result()->fetch_assoc()['total'] ?? 0);
    $count_stmt->close();
} else {
    $total_surveys = 0;
}
$total_pages = max(1, (int)ceil($total_surveys / $per_page));
$page = min($page, $total_pages);
$offset = ($page - 1) * $per_page;
$query_params = $params;
$query_types = $types . 'ii';
$query_params[] = $per_page;
$query_params[] = $offset;
$surveys = $conn->prepare("
    SELECT s.*,
        COALESCE(q.questions_count, 0) AS questions_count,
        COALESCE(r.responses_count, 0) AS responses_count,
        COALESCE(q.file_questions_count, 0) AS file_questions_count
    FROM surveys s
    LEFT JOIN (
        SELECT survey_id, COUNT(*) AS questions_count,
            SUM(CASE WHEN field_type = 'file_upload' THEN 1 ELSE 0 END) AS file_questions_count
        FROM survey_questions GROUP BY survey_id
    ) q ON q.survey_id = s.id
    LEFT JOIN (
        SELECT survey_id, COUNT(*) AS responses_count
        FROM survey_responses GROUP BY survey_id
    ) r ON r.survey_id = s.id
    $where_sql
    ORDER BY {$sort_options[$sort][1]}
    LIMIT ? OFFSET ?
");
if ($surveys) {
    $surveys->bind_param($query_types, ...$query_params);
    $surveys->execute();
    $surveys = $surveys->get_result();
}

function survey_page_url(int $page, string $search, string $status, string $period, array $extra = []): string
{
    return '?' . http_build_query(array_filter(array_merge([
        'q' => $search,
        'status' => $status,
        'period' => $period,
    ], $extra, [
        'page' => $page > 1 ? $page : '',
    ]), static fn($value) => $value !== '' && $value !== null));
}
$survey_extra_params = [
    'responses' => $responses_filter,
    'access'    => $access_filter,
    'sort'      => $sort !== 'newest' ? $sort : '',
];

$site_name = function_exists('get_setting')
    ? get_setting($conn, 'site_name', 'EdTech Fellowship')
    : 'EdTech Fellowship';
?>
<!DOCTYPE html>
<html lang="en">
<head>
<?php require_once __DIR__ . '/../includes/favicon.php'; ?>
<meta charset="UTF-8">
<title>Surveys - <?= survey_h($site_name) ?> Admin</title>
<meta name="viewport" content="width=device-width,initial-scale=1">
<link rel="stylesheet" href="assets/css/admin.css">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css">
<style>
  /* Question/response count chips in the surveys table — normal cell size,
     not the oversized stat-card figure. */
  .survey-count {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-width: 34px;
    height: 24px;
    padding: 0 8px;
    border-radius: 999px;
    background: #f1f5f9;
    color: #334155;
    font-size: .8rem;
    font-weight: 700;
    line-height: 1;
    font-variant-numeric: tabular-nums;
    white-space: nowrap;
  }
  .survey-stats { grid-template-columns: repeat(auto-fill, minmax(200px, 1fr)); }
  .survey-stat-link { text-decoration: none; color: inherit; cursor: pointer; }
  .survey-stat-link.is-active { border-color: var(--primary); box-shadow: 0 0 0 3px rgba(252,127,16,.15); }
  .survey-stat-sub { font-size: .72rem; color: var(--text-muted); margin-top: 2px; }
  .survey-filter-form { display: flex; flex-wrap: wrap; gap: 10px; align-items: center; width: 100%; }
  .survey-filter-form .filter-search { flex: 1 1 240px; min-width: 0; }
  .survey-filter-form select.form-control { width: auto; flex: 0 1 auto; }
</style>
</head>
<body class="surveys-page">

<?php include 'includes/sidebar.php'; ?>

<div class="admin-main" id="adminMain">

  <header class="admin-topbar">
    <div class="topbar-left">
      <div class="topbar-breadcrumb">
        <a href="./">Dashboard</a> &rsaquo; <strong>Surveys</strong>
      </div>
    </div>
    <div class="topbar-right">
      <a href="<?= survey_h(survey_base_url()) ?>" target="_blank" rel="noopener" class="btn btn-secondary btn-sm" title="View Site" aria-label="View Site">
        <i class="fa fa-eye" aria-hidden="true"></i>
      </a>
      <form method="POST" action="logout" class="inline-action-form">
        <button type="submit" class="btn btn-secondary btn-sm topbar-logout" title="Logout" aria-label="Logout">
          <i class="fa fa-sign-out-alt" aria-hidden="true"></i>
        </button>
      </form>
    </div>
  </header>

  <div class="admin-content">
    <?php show_flash('surveys'); ?>

    <div class="page-header">
      <div>
        <h1 class="page-title">Survey Manager</h1>
        <p class="page-subtitle">Create surveys, review responses, and manage publication settings.</p>
      </div>
      <button class="btn btn-primary" onclick="openSurveyModal()" type="button">
        <i class="fa fa-plus"></i> New Survey
      </button>
    </div>

    <div class="stats-grid survey-stats">
      <?php foreach ([
          ['',          'orange', 'fa-poll',           $survey_stats['total'],     'Total surveys',   $survey_stats['open_now'] . ' open for responses now'],
          ['published', 'green',  'fa-globe-africa',   $survey_stats['published'], 'Published',       'Live on the public site'],
          ['draft',     'gray',   'fa-pencil-alt',     $survey_stats['draft'],     'Drafts',          'Not yet published'],
          ['closed',    'red',    'fa-lock',           $survey_stats['closed'],    'Closed',          'No longer accepting answers'],
          [null,        'blue',   'fa-inbox',          $response_stats['total'],   'Total responses', number_format($response_stats['last30']) . ' in the last 30 days'],
      ] as [$filter_value, $color, $icon, $value, $label, $sub]):
          $is_link = $filter_value !== null;
          $is_active = $is_link && $filter_value !== '' && $status_filter === $filter_value;
          $tag = $is_link ? 'a' : 'div';
      ?>
        <<?= $tag ?> class="stat-card<?= $is_link ? ' survey-stat-link' : '' ?><?= $is_active ? ' is-active' : '' ?>"<?= $is_link ? ' href="' . survey_h($filter_value === '' ? 'surveys' : 'surveys?status=' . $filter_value) . '" title="Show ' . survey_h(strtolower($label)) . '"' : '' ?>>
          <div class="stat-icon <?= $color ?>"><i class="fa <?= $icon ?>" aria-hidden="true"></i></div>
          <div>
            <div class="stat-val"><?= number_format((int)$value) ?></div>
            <div class="stat-label"><?= survey_h($label) ?></div>
            <div class="survey-stat-sub"><?= survey_h($sub) ?></div>
          </div>
        </<?= $tag ?>>
      <?php endforeach; ?>
    </div>

    <div class="filter-bar">
      <form method="get" action="surveys" class="survey-filter-form">
        <input class="form-control filter-search" type="search" name="q" value="<?= survey_h($search) ?>" placeholder="Search survey title or description" aria-label="Search surveys">
        <select class="form-control" name="status" aria-label="Filter by status">
          <option value="">All statuses</option>
          <?php foreach (['draft' => 'Draft', 'published' => 'Published', 'closed' => 'Closed'] as $value => $label): ?>
            <option value="<?= survey_h($value) ?>" <?= $status_filter === $value ? 'selected' : '' ?>><?= survey_h($label) ?></option>
          <?php endforeach; ?>
        </select>
        <select class="form-control" name="responses" aria-label="Filter by responses">
          <option value="">Any responses</option>
          <option value="with" <?= $responses_filter === 'with' ? 'selected' : '' ?>>Has responses</option>
          <option value="none" <?= $responses_filter === 'none' ? 'selected' : '' ?>>No responses yet</option>
        </select>
        <select class="form-control" name="access" aria-label="Filter by access">
          <option value="">Any access</option>
          <option value="public" <?= $access_filter === 'public' ? 'selected' : '' ?>>Public link</option>
          <option value="login" <?= $access_filter === 'login' ? 'selected' : '' ?>>Venture login required</option>
        </select>
        <select class="form-control" name="period" aria-label="Filter by created date">
          <option value="">Created any time</option>
          <option value="7days" <?= $period_filter === '7days' ? 'selected' : '' ?>>Last 7 days</option>
          <option value="30days" <?= $period_filter === '30days' ? 'selected' : '' ?>>Last 30 days</option>
          <option value="90days" <?= $period_filter === '90days' ? 'selected' : '' ?>>Last 90 days</option>
          <option value="year" <?= $period_filter === 'year' ? 'selected' : '' ?>>This year</option>
        </select>
        <select class="form-control" name="sort" aria-label="Sort surveys">
          <?php foreach ($sort_options as $value => [$label]): ?>
            <option value="<?= survey_h($value) ?>" <?= $sort === $value ? 'selected' : '' ?>><?= survey_h($label) ?></option>
          <?php endforeach; ?>
        </select>
        <button class="btn btn-secondary" type="submit"><i class="fa fa-filter"></i> Apply</button>
        <?php if ($has_filters): ?>
          <a class="btn btn-secondary" href="surveys"><i class="fa fa-times"></i> Clear</a>
        <?php endif; ?>
      </form>
    </div>

    <div class="card">
      <div class="table-wrap">
        <table>
          <thead>
            <tr>
              <th>Survey</th>
              <th class="text-center">Status</th>
              <th class="text-center">Questions</th>
              <th class="text-center">Responses</th>
              <th>Public Page</th>
              <th>Actions</th>
            </tr>
          </thead>
          <tbody>

          <?php
          $has = false;
          if ($surveys):
            while ($s = $surveys->fetch_assoc()):
              $has = true;
              $link        = survey_base_url() . '/survey?t=' . urlencode($s['external_token']);
              $statusClass = 'status-' . survey_h($s['status']);
              $has_files   = (int)$s['file_questions_count'] > 0;
          ?>
            <tr>

              <!-- Survey name + description -->
              <td class="survey-link-cell">
                <div class="survey-title-wrap">
                  <strong><?= survey_h($s['title']) ?></strong>
                  <?php if ($has_files): ?>
                    <span class="file-badge">
                      <i class="fa fa-paperclip"></i>
                      File upload
                    </span>
                  <?php endif; ?>
                </div>
              </td>

              <!-- Status -->
              <td class="text-center">
                <span class="badge <?= $statusClass ?>">
                  <?= survey_h(ucfirst($s['status'])) ?>
                </span>
              </td>

              <!-- Questions count -->
              <td class="text-center">
                <span class="survey-count"><?= (int)$s['questions_count'] ?></span>
              </td>

              <!-- Responses count -->
              <td class="text-center">
                <span class="survey-count"><?= (int)$s['responses_count'] ?></span>
              </td>

              <!-- Public survey page -->
              <td class="survey-link-cell">
                <div class="survey-link-actions">
                  <a href="<?= survey_h($link) ?>" target="_blank" rel="noopener" class="btn btn-sm btn-secondary" title="Open public survey page" aria-label="Open public survey page">
                    <i class="fa fa-external-link-alt" aria-hidden="true"></i>
                  </a>
                </div>
              </td>

              <!-- Actions -->
              <td>
                <div class="tbl-actions">
                  <a href="survey-builder?id=<?= (int)$s['id'] ?>"
                     class="btn btn-sm btn-primary" title="Open Builder" aria-label="Open Builder">
                    <i class="fa fa-tools" aria-hidden="true"></i>
                  </a>

                  <a href="survey-responses?id=<?= (int)$s['id'] ?>"
                     class="btn btn-sm btn-teal" title="View Responses" aria-label="View Responses">
                    <i class="fa fa-chart-bar" aria-hidden="true"></i>
                  </a>

                  <button class="btn btn-sm btn-secondary" type="button" title="Edit Settings"
                           aria-label="Edit Settings" onclick='editSurvey(<?= json_encode($s, JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT) ?>)'>
                    <i class="fa fa-cog" aria-hidden="true"></i>
                  </button>

                  <form method="POST" action="includes/process-surveys.php" class="inline-action-form"
                        onsubmit="return confirm('Delete this survey and ALL its responses? This cannot be undone.')">
                    <input type="hidden" name="action" value="delete_survey">
                    <input type="hidden" name="id" value="<?= (int)$s['id'] ?>">
                    <button class="btn btn-sm btn-danger" title="Delete Survey" aria-label="Delete Survey">
                      <i class="fa fa-trash" aria-hidden="true"></i>
                    </button>
                  </form>
                </div>
              </td>

            </tr>
          <?php
            endwhile;
          endif;
          ?>

          <?php if (!$has): ?>
            <tr>
              <td colspan="6">
                <div class="survey-empty">
                  <div class="empty-icon"><i class="fa fa-poll"></i></div>
                  <h3><?= $survey_stats['total'] > 0 ? 'No surveys match these filters' : 'No surveys yet' ?></h3>
                  <p><?= $survey_stats['total'] > 0 ? 'Try adjusting your search or filters.' : 'Create your first baseline, needs assessment, follow-up, or exit survey.' ?></p>
                  <?php if ($survey_stats['total'] === 0): ?>
                    <button class="btn btn-primary" onclick="openSurveyModal()" type="button"><i class="fa fa-plus"></i> Create Survey</button>
                  <?php endif; ?>
                </div>
              </td>
            </tr>
          <?php endif; ?>

          </tbody>
        </table>
      </div>
    </div>

    <?php if ($total_surveys > 0): ?>
      <div class="pagination-wrap">
        <div class="pagination-info">Showing <?= number_format(min($total_surveys, $offset + 1)) ?>–<?= number_format(min($total_surveys, $offset + ($surveys ? $surveys->num_rows : 0))) ?> of <?= number_format($total_surveys) ?> surveys</div>
        <nav class="pagination" aria-label="Survey pages">
          <?php if ($page > 1): ?><a href="<?= survey_h(survey_page_url($page - 1, $search, $status_filter, $period_filter, $survey_extra_params)) ?>" aria-label="Previous page"><i class="fa fa-chevron-left"></i></a><?php endif; ?>
          <?php for ($page_number = max(1, $page - 2); $page_number <= min($total_pages, $page + 2); $page_number++): ?>
            <?php if ($page_number === $page): ?><span class="current" aria-current="page"><?= $page_number ?></span><?php else: ?><a href="<?= survey_h(survey_page_url($page_number, $search, $status_filter, $period_filter, $survey_extra_params)) ?>"><?= $page_number ?></a><?php endif; ?>
          <?php endfor; ?>
          <?php if ($page < $total_pages): ?><a href="<?= survey_h(survey_page_url($page + 1, $search, $status_filter, $period_filter, $survey_extra_params)) ?>" aria-label="Next page"><i class="fa fa-chevron-right"></i></a><?php endif; ?>
        </nav>
      </div>
    <?php endif; ?>
  </div>
</div>


<div class="modal-overlay" id="surveyModal">
  <div class="modal modal-lg">
    <div class="modal-header">
      <h2 class="modal-title" id="surveyModalTitle">Create Survey</h2>
      <button class="modal-close" onclick="closeSurveyModal()" type="button" aria-label="Close modal"><i class="fa fa-times" aria-hidden="true"></i></button>
    </div>

    <form method="POST" action="includes/process-surveys.php">
      <input type="hidden" name="action" value="save_survey">
      <input type="hidden" name="id" id="survey_id">

      <div class="modal-body">
        <div class="form-grid form-grid-2">

          <!-- Title -->
          <div class="form-group full">
            <label>Survey Title <span class="req">*</span></label>
            <input data-form-tab="Survey" type="text" name="title" id="survey_title" class="form-control"
                   required placeholder="e.g. Q1 Needs Assessment">
          </div>

          <!-- Description -->
          <div class="form-group full">
            <label>Description <em class="field-hint-inline">(shown on survey page)</em></label>
            <textarea name="description" id="survey_description" class="form-control" rows="2"
                      placeholder="Brief overview of what this survey covers..."></textarea>
          </div>

          <!-- Welcome text -->
          <div class="form-group full">
            <label>Welcome Text <em class="field-hint-inline">(shown on start screen)</em></label>
            <textarea data-form-tab="Messages" name="welcome_text" id="survey_welcome" class="form-control" rows="3"
                      placeholder="Introduce the survey to respondents..."></textarea>
          </div>

          <!-- Thank you text -->
          <div class="form-group full">
            <label>Thank You Text <em class="field-hint-inline">(shown after submission)</em></label>
            <textarea name="thank_you_text" id="survey_thank_you" class="form-control" rows="2"
                      placeholder="Thank respondents and tell them what happens next..."></textarea>
          </div>

          <!-- Status -->
          <div class="form-group">
            <label>Status</label>
            <select data-form-tab="Settings" name="status" id="survey_status" class="form-control">
              <option value="draft">Draft</option>
              <option value="published">Published</option>
              <option value="closed">Closed</option>
            </select>
          </div>

          <!-- Access rules -->
          <div class="form-group">
            <label>Access Rules</label>
            <label class="survey-check-row survey-check-row-first">
              <input type="checkbox" name="allow_multiple_responses" id="allow_multiple" value="1">
              <span>Allow multiple responses</span>
            </label>
            <label class="survey-check-row">
              <input type="checkbox" name="require_venture_login" id="require_login" value="1">
              <span>Require venture login</span>
            </label>
          </div>

          <!-- Opens / Closes -->
          <div class="form-group">
            <label>Opens At <em class="field-hint-inline">(optional)</em></label>
            <input type="datetime-local" name="starts_at" id="starts_at" class="form-control">
          </div>
          <div class="form-group">
            <label>Closes At <em class="field-hint-inline">(optional)</em></label>
            <input type="datetime-local" name="ends_at" id="ends_at" class="form-control">
          </div>

          <!-- Theme color (persisted via process-surveys.php save_survey action) -->
          <div class="form-group full">
            <label>Theme Colour</label>
            <div class="color-strip" id="colorStrip">
              <?php
              $swatches = [
                '#6c47ff','#2563eb','#059669','#dc2626',
                '#d97706','#db2777','#0891b2','#7c3aed',
                '#1d4ed8','#15803d','#b91c1c','#374151',
              ];
              foreach ($swatches as $index => $sw):
              ?>
                <button class="color-swatch-sm color-swatch-<?= (int)$index + 1 ?>"
                        type="button"
                        data-color="<?= survey_h($sw) ?>"
                        title="<?= survey_h($sw) ?>"
                        aria-label="Choose theme colour <?= survey_h($sw) ?>"
                        onclick="pickColor('<?= survey_h($sw) ?>', this)"></button>
              <?php endforeach; ?>
            </div>
            <div class="custom-color-row">
              <input type="color" id="customColorPicker" value="#6c47ff"
                     oninput="pickColor(this.value, null)">
              <input type="hidden" name="theme_color" id="theme_color_input" value="#6c47ff">
              <span id="colorHexLabel" class="color-hex-label">#6c47ff</span>
            </div>
          </div>

        </div>
      </div>

      <div class="modal-footer">
        <button class="btn btn-secondary" type="button" onclick="closeSurveyModal()">Cancel</button>
        <button class="btn btn-primary" type="submit">
          <i class="fa fa-save"></i> Save Survey
        </button>
      </div>
    </form>
  </div>
</div>

<script>
/* -- Sidebar toggle ----------------------------------- */
document.getElementById('sidebarToggle')?.addEventListener('click', function () {
  document.getElementById('adminSidebar')?.classList.toggle('collapsed');
  document.getElementById('adminMain')?.classList.toggle('collapsed');
});

/* -- Modal open/close --------------------------------- */
function openSurveyModal() {
  document.getElementById('surveyModalTitle').textContent = 'Create Survey';
  document.getElementById('surveyModal').querySelector('form').reset();
  document.getElementById('survey_id').value = '';
  document.getElementById('survey_status').value = 'draft';
  pickColor('#6c47ff', document.querySelector('[data-color="#6c47ff"]'));
  document.getElementById('surveyModal').classList.add('open');
  document.body.classList.add('modal-open');
  window.setTimeout(function () {
    document.getElementById('survey_title')?.focus();
  }, 50);
}

function closeSurveyModal() {
  document.getElementById('surveyModal').classList.remove('open');
  document.body.classList.remove('modal-open');
}

/* Close on backdrop click */
document.getElementById('surveyModal').addEventListener('click', function (e) {
  if (e.target === this) closeSurveyModal();
});

document.addEventListener('keydown', function (e) {
  if (e.key === 'Escape' && document.getElementById('surveyModal').classList.contains('open')) {
    closeSurveyModal();
  }
});

/* -- Edit survey -------------------------------------- */
function editSurvey(s) {
  openSurveyModal();
  document.getElementById('surveyModalTitle').textContent = 'Edit Survey Settings';
  document.getElementById('survey_id').value          = s.id || '';
  document.getElementById('survey_title').value       = s.title || '';
  document.getElementById('survey_description').value = s.description || '';
  document.getElementById('survey_welcome').value     = s.welcome_text || '';
  document.getElementById('survey_thank_you').value   = s.thank_you_text || '';
  document.getElementById('survey_status').value      = s.status || 'draft';
  document.getElementById('allow_multiple').checked   = String(s.allow_multiple_responses || '0') === '1';
  document.getElementById('require_login').checked    = String(s.require_venture_login || '0') === '1';
  document.getElementById('starts_at').value          = toLocalInput(s.starts_at);
  document.getElementById('ends_at').value            = toLocalInput(s.ends_at);

  const color = s.theme_color || '#6c47ff';
  const swatch = document.querySelector('[data-color="' + color + '"]');
  pickColor(color, swatch || null);
}

/* -- Date/time helper --------------------------------- */
function toLocalInput(v) {
  if (!v) return '';
  return String(v).replace(' ', 'T').slice(0, 16);
}

/* -- Colour picker ------------------------------------ */
function pickColor(hex, swatchEl) {
  document.getElementById('theme_color_input').value = hex;
  document.getElementById('customColorPicker').value = hex;
  document.getElementById('colorHexLabel').textContent = hex;
  document.querySelectorAll('.color-swatch-sm').forEach(s => s.classList.remove('active'));
  if (swatchEl) swatchEl.classList.add('active');
}

</script>
</body>
</html>
