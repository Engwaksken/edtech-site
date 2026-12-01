<?php
require_once '../includes/config.php';
require_once 'includes/auth.php';

if (!isset($conn) || !($conn instanceof mysqli)) {
    die('Database connection not found.');
}

$conn->set_charset('utf8mb4');

function sr_h($v): string
{
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
}

/** Neutralise spreadsheet formulas so exported answers cannot run in Excel. */
function sr_csv_cell($v): string
{
    $v = (string)$v;
    return ($v !== '' && strpbrk($v[0], "=+-@\t\r") !== false) ? "'" . $v : $v;
}

function sr_initials(string $name): string
{
    $parts = preg_split('/\s+/', trim(preg_replace('/[^\p{L}\s]/u', '', $name))) ?: [];
    $out = '';
    foreach (array_slice(array_filter($parts), 0, 2) as $p) {
        $out .= mb_strtoupper(mb_substr($p, 0, 1));
    }
    return $out !== '' ? $out : '?';
}

function sr_page_url(int $survey_id, int $page, string $search, string $date): string
{
    $params = ['id' => $survey_id];
    if ($search !== '') $params['q'] = $search;
    if ($date !== '')   $params['date'] = $date;
    if ($page > 1)      $params['page'] = $page;
    return 'survey-responses?' . http_build_query($params);
}

$survey_id = (int)($_GET['id'] ?? 0);
if ($survey_id <= 0) {
    header('Location: surveys');
    exit;
}

/* -- Survey ---------------------------------------- */
$stmt = $conn->prepare('SELECT * FROM surveys WHERE id = ? LIMIT 1');
$stmt->bind_param('i', $survey_id);
$stmt->execute();
$survey = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$survey) {
    header('Location: surveys');
    exit;
}

/* -- Questions ------------------------------------- */
$questions = [];
$stmt = $conn->prepare('SELECT * FROM survey_questions WHERE survey_id = ? ORDER BY sort_order ASC, id ASC');
$stmt->bind_param('i', $survey_id);
$stmt->execute();
foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $q) {
    $questions[(int)$q['id']] = $q;
}
$stmt->close();
$question_count = count($questions);

/* -- CSV export (before any page work) ------------- */
if (($_GET['export'] ?? '') === 'csv') {
    $all_responses = [];
    $stmt = $conn->prepare('
        SELECT r.*, v.name AS venture_display_name
        FROM survey_responses r
        LEFT JOIN ventures v ON v.id = r.venture_id
        WHERE r.survey_id = ?
        ORDER BY r.submitted_at DESC
    ');
    $stmt->bind_param('i', $survey_id);
    $stmt->execute();
    $all_responses = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    $all_answers = [];
    $stmt = $conn->prepare('
        SELECT a.response_id, a.question_id, a.answer_value
        FROM survey_response_answers a
        JOIN survey_responses r ON r.id = a.response_id
        WHERE r.survey_id = ?
        ORDER BY a.id ASC
    ');
    $stmt->bind_param('i', $survey_id);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($a = $res->fetch_assoc()) {
        $all_answers[(int)$a['response_id']][(int)$a['question_id']][] = $a['answer_value'];
    }
    $stmt->close();

    $slug = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower((string)$survey['title'])), '-') ?: 'survey-' . $survey_id;
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $slug . '-responses-' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM so Excel shows accents correctly

    $head = ['Response ID', 'Submitted At', 'Name', 'Email', 'Venture'];
    foreach ($questions as $q) $head[] = sr_csv_cell($q['question_text']);
    fputcsv($out, $head);

    foreach ($all_responses as $r) {
        $row = [
            $r['id'],
            $r['submitted_at'],
            sr_csv_cell($r['respondent_name'] ?: ($r['venture_display_name'] ?? '')),
            sr_csv_cell($r['respondent_email'] ?? ''),
            sr_csv_cell($r['venture_name'] ?: ($r['venture_display_name'] ?? '')),
        ];
        foreach ($questions as $qid => $q) {
            $row[] = sr_csv_cell(implode('; ', $all_answers[(int)$r['id']][$qid] ?? []));
        }
        fputcsv($out, $row);
    }
    fclose($out);
    exit;
}

/* -- Filters + pagination -------------------------- */
$per_page = 20;
$page     = max(1, (int)($_GET['page'] ?? 1));
$search   = trim(mb_substr((string)($_GET['q'] ?? ''), 0, 120));
$filter_date = (string)($_GET['date'] ?? '');
if ($filter_date !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $filter_date)) {
    $filter_date = '';
}
$is_filtered = $search !== '' || $filter_date !== '';

$where = ['r.survey_id = ?'];
$types = 'i';
$vals  = [$survey_id];
if ($search !== '') {
    $where[] = '(r.respondent_name LIKE ? OR r.respondent_email LIKE ? OR r.venture_name LIKE ? OR v.name LIKE ?)';
    $like = '%' . $search . '%';
    $types .= 'ssss';
    array_push($vals, $like, $like, $like, $like);
}
if ($filter_date !== '') {
    $where[] = 'DATE(r.submitted_at) = ?';
    $types .= 's';
    $vals[] = $filter_date;
}
$where_sql = implode(' AND ', $where);

$stmt = $conn->prepare("SELECT COUNT(*) FROM survey_responses r LEFT JOIN ventures v ON v.id = r.venture_id WHERE {$where_sql}");
$stmt->bind_param($types, ...$vals);
$stmt->execute();
$total_responses = (int)$stmt->get_result()->fetch_row()[0];
$stmt->close();

$total_pages = max(1, (int)ceil($total_responses / $per_page));
$page   = min($page, $total_pages);
$offset = ($page - 1) * $per_page;

$stmt = $conn->prepare("
    SELECT r.*, v.name AS venture_display_name
    FROM survey_responses r
    LEFT JOIN ventures v ON v.id = r.venture_id
    WHERE {$where_sql}
    ORDER BY r.submitted_at DESC, r.id DESC
    LIMIT ? OFFSET ?
");
$pg_types = $types . 'ii';
$pg_vals  = array_merge($vals, [$per_page, $offset]);
$stmt->bind_param($pg_types, ...$pg_vals);
$stmt->execute();
$responses = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

/* -- Answers for the listed responses -------------- */
$answers_map = [];
if ($responses) {
    $rids = implode(',', array_map(static fn($r) => (int)$r['id'], $responses));
    $res = $conn->query("SELECT response_id, question_id, answer_value FROM survey_response_answers WHERE response_id IN ({$rids}) ORDER BY id ASC");
    while ($a = $res->fetch_assoc()) {
        $answers_map[(int)$a['response_id']][(int)$a['question_id']][] = $a['answer_value'];
    }
}

/* -- Headline stats (unfiltered) ------------------- */
$stmt = $conn->prepare('
    SELECT COUNT(*) AS total,
           SUM(submitted_at >= (NOW() - INTERVAL 7 DAY)) AS last7,
           COUNT(DISTINCT DATE(submitted_at)) AS active_days,
           MIN(submitted_at) AS first_at,
           MAX(submitted_at) AS last_at
    FROM survey_responses WHERE survey_id = ?
');
$stmt->bind_param('i', $survey_id);
$stmt->execute();
$stats = $stmt->get_result()->fetch_assoc();
$stmt->close();
$stats_total = (int)($stats['total'] ?? 0);

/* -- Per-question summaries (one query) ------------ */
$q_stats = [];
foreach ($questions as $qid => $q) {
    $q_stats[$qid] = ['counts' => [], 'total' => 0, 'sum' => 0.0, 'numeric' => 0, 'samples' => []];
}
$stmt = $conn->prepare("
    SELECT a.question_id, a.answer_value
    FROM survey_response_answers a
    JOIN survey_responses r ON r.id = a.response_id
    WHERE r.survey_id = ? AND a.answer_value <> ''
    ORDER BY r.submitted_at DESC, a.id DESC
");
$stmt->bind_param('i', $survey_id);
$stmt->execute();
$res = $stmt->get_result();
while ($row = $res->fetch_assoc()) {
    $qid = (int)$row['question_id'];
    if (!isset($q_stats[$qid])) continue;
    $val = (string)$row['answer_value'];
    $q_stats[$qid]['counts'][$val] = ($q_stats[$qid]['counts'][$val] ?? 0) + 1;
    $q_stats[$qid]['total']++;
    if (is_numeric($val)) {
        $q_stats[$qid]['sum'] += (float)$val;
        $q_stats[$qid]['numeric']++;
    }
    if (count($q_stats[$qid]['samples']) < 3) {
        $q_stats[$qid]['samples'][] = $val;
    }
}
$stmt->close();
foreach ($q_stats as &$qs) {
    arsort($qs['counts']);
}
unset($qs);

/* Average completion: answered (response, question) pairs over the maximum possible. */
$answered_pct = 0;
if ($stats_total > 0 && $question_count > 0) {
    $stmt = $conn->prepare("
        SELECT COUNT(DISTINCT a.response_id, a.question_id)
        FROM survey_response_answers a
        JOIN survey_responses r ON r.id = a.response_id
        WHERE r.survey_id = ? AND a.answer_value <> ''
    ");
    $stmt->bind_param('i', $survey_id);
    $stmt->execute();
    $answered_pairs = (int)$stmt->get_result()->fetch_row()[0];
    $stmt->close();
    $answered_pct = (int)min(100, round($answered_pairs / ($stats_total * $question_count) * 100));
}

$choice_types = ['single_choice', 'multiple_choice', 'dropdown', 'yes_no'];
$scale_types  = ['rating', 'linear_scale'];
$field_type_meta = [
    'short_text' => ['fa-font', 'Short text'], 'long_text' => ['fa-align-left', 'Paragraph'],
    'email' => ['fa-envelope', 'Email'], 'phone' => ['fa-phone', 'Phone'],
    'number' => ['fa-hashtag', 'Number'], 'currency' => ['fa-coins', 'Currency'],
    'date' => ['fa-calendar', 'Date'], 'single_choice' => ['fa-dot-circle', 'Single choice'],
    'multiple_choice' => ['fa-check-square', 'Multiple choice'], 'dropdown' => ['fa-caret-square-down', 'Dropdown'],
    'yes_no' => ['fa-toggle-on', 'Yes / No'], 'rating' => ['fa-star', 'Rating'],
    'linear_scale' => ['fa-sliders-h', 'Linear scale'], 'consent' => ['fa-shield-alt', 'Consent'],
    'file_upload' => ['fa-paperclip', 'File upload'],
];
$status_badge = [
    'published' => 'badge-success', 'draft' => 'badge-warning', 'closed' => 'badge-gray',
];

$site_url      = rtrim(SITE_URL, '/');
$external_link = $site_url . '/survey?t=' . urlencode((string)$survey['external_token']);
$site_name     = function_exists('get_setting') ? get_setting($conn, 'site_name', 'EdTech Fellowship') : 'Admin';
?>
<!DOCTYPE html>
<html lang="en">
<head>
<?php require_once __DIR__ . '/../includes/favicon.php'; ?>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Responses - <?= sr_h($survey['title']) ?> - <?= sr_h($site_name) ?> Admin</title>
<link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css">
<link rel="stylesheet" href="assets/css/admin.css">
<style>
/* Survey responses: page-specific layout on top of the global admin styles. */
.sr-back{display:inline-flex;align-items:center;gap:6px;font-size:.8rem;font-weight:600;color:var(--text-muted);text-decoration:none;margin-bottom:6px}
.sr-back:hover{color:var(--primary)}
.sr-meta{display:flex;flex-wrap:wrap;align-items:center;gap:8px;margin-top:6px;font-size:.82rem;color:var(--text-muted)}
.sr-meta .sr-dot{width:4px;height:4px;border-radius:50%;background:#cbd5e1}
.sr-stat-sub{font-size:.72rem;color:var(--text-muted);margin-top:2px}
.sr-stat-val-sm{font-size:1.15rem}
.sr-layout{display:grid;grid-template-columns:minmax(0,1.65fr) minmax(320px,1fr);gap:20px;align-items:start}
.sr-layout .card-header{gap:12px;flex-wrap:wrap}
.sr-count{display:inline-flex;align-items:center;justify-content:center;min-width:26px;height:22px;padding:0 8px;margin-left:8px;border-radius:999px;background:#f1f5f9;color:#334155;font-size:.74rem;font-weight:700}
.sr-filters{display:flex;flex-wrap:wrap;gap:8px;padding:14px 20px;border-bottom:1px solid var(--border);background:#fafbfc}
.sr-filters .form-control{width:auto;flex:1 1 200px;min-width:0}
.sr-filters input[type=date]{flex:0 1 170px}
.sr-table{width:100%;border-collapse:collapse}
.sr-table th{font-size:.72rem;text-transform:uppercase;letter-spacing:.05em;color:var(--text-muted);font-weight:700;text-align:left;padding:10px 16px;border-bottom:1px solid var(--border);white-space:nowrap;background:#fff}
.sr-table td{padding:12px 16px;border-bottom:1px solid #eef1f4;vertical-align:middle;font-size:.86rem}
.sr-table tbody tr{cursor:pointer;transition:background .15s}
.sr-table tbody tr:hover td{background:#f8fafc}
.sr-table tbody tr:last-child td{border-bottom:none}
.sr-person{display:flex;align-items:center;gap:10px;min-width:0}
.sr-avatar{width:34px;height:34px;border-radius:50%;flex:0 0 34px;display:flex;align-items:center;justify-content:center;background:var(--teal-light);color:var(--teal);font-weight:700;font-size:.78rem}
.sr-name{font-weight:600;color:var(--text);overflow-wrap:anywhere}
.sr-sub{font-size:.75rem;color:var(--text-muted);overflow-wrap:anywhere}
.sr-progress{display:flex;align-items:center;gap:8px;min-width:110px}
.sr-progress-track{flex:1;height:6px;border-radius:999px;background:#eef1f4;overflow:hidden}
.sr-progress-fill{height:100%;border-radius:999px;background:var(--teal)}
.sr-progress span{font-size:.74rem;font-weight:600;color:var(--text-muted);white-space:nowrap;font-variant-numeric:tabular-nums}
.sr-time{white-space:nowrap}
.sr-row-actions{justify-content:flex-end}
.sr-summaries{position:sticky;top:calc(var(--topbar-h, 64px) + 16px)}
.sr-summary-list{max-height:calc(100vh - var(--topbar-h, 64px) - 120px);overflow-y:auto}
.sr-q{padding:16px 20px;border-bottom:1px solid #eef1f4}
.sr-q:last-child{border-bottom:none}
.sr-q-head{display:flex;gap:10px;align-items:flex-start;justify-content:space-between}
.sr-q-text{font-size:.86rem;font-weight:600;color:var(--text);line-height:1.45}
.sr-q-num{color:var(--text-muted);font-weight:700;margin-right:4px}
.sr-q-type{flex:0 0 auto;display:inline-flex;align-items:center;gap:5px;font-size:.68rem;font-weight:600;color:var(--text-muted);background:#f1f5f9;border-radius:999px;padding:3px 8px;white-space:nowrap}
.sr-q-count{font-size:.74rem;color:var(--text-muted);margin:4px 0 10px}
.sr-avg{display:inline-flex;align-items:baseline;gap:4px;font-size:1.25rem;font-weight:800;color:var(--text);margin-bottom:8px}
.sr-avg small{font-size:.72rem;font-weight:600;color:var(--text-muted)}
.sr-bar{margin-bottom:8px}
.sr-bar-row{display:flex;justify-content:space-between;gap:10px;font-size:.78rem;margin-bottom:4px}
.sr-bar-label{color:var(--text);overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.sr-bar-val{color:var(--text-muted);font-weight:600;white-space:nowrap;font-variant-numeric:tabular-nums}
.sr-bar-track{height:7px;border-radius:999px;background:#eef1f4;overflow:hidden}
.sr-bar-fill{height:100%;border-radius:999px;background:var(--primary);transition:width .6s ease}
.sr-scale{display:flex;gap:4px;align-items:flex-end;height:64px;margin-top:4px}
.sr-scale-col{flex:1;display:flex;flex-direction:column;align-items:center;justify-content:flex-end;height:100%;gap:3px}
.sr-scale-bar{width:100%;border-radius:4px 4px 0 0;background:var(--teal);min-height:3px}
.sr-scale-bar.is-zero{background:#e2e8f0}
.sr-scale-lbl{font-size:.68rem;color:var(--text-muted);font-weight:600}
.sr-samples{list-style:none;margin:0;padding:0;display:flex;flex-direction:column;gap:6px}
.sr-samples li{font-size:.8rem;color:var(--text);background:#f8fafc;border:1px solid #eef1f4;border-radius:6px;padding:7px 10px;overflow-wrap:anywhere}
.sr-muted{font-size:.78rem;color:var(--text-muted);font-style:italic}
.sr-more{font-size:.74rem;color:var(--text-muted);margin-top:2px}
.sr-detail-meta{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px 20px;padding:14px 16px;margin:0 0 20px;background:#f8fafc;border:1px solid var(--border);border-radius:8px}
.sr-detail-meta dt{font-size:.68rem;font-weight:700;text-transform:uppercase;letter-spacing:.06em;color:var(--text-muted)}
.sr-detail-meta dd{margin:2px 0 0;font-size:.86rem;font-weight:600;color:var(--text);overflow-wrap:anywhere}
.sr-section{font-size:.72rem;font-weight:700;text-transform:uppercase;letter-spacing:.06em;color:var(--primary);margin:22px 0 10px;padding-bottom:6px;border-bottom:1px solid var(--border)}
.sr-answer-block{margin-bottom:16px}
.sr-answer-q{font-size:.82rem;font-weight:600;color:var(--text-muted);margin-bottom:6px}
.sr-answer{font-size:.9rem;color:var(--text);background:#fff;border:1px solid var(--border);border-radius:7px;padding:10px 12px;white-space:pre-wrap;overflow-wrap:anywhere}
.sr-answer.is-empty{color:var(--text-muted);font-style:italic;background:#f8fafc}
.sr-chips{display:flex;flex-wrap:wrap;gap:6px}
.sr-chip{display:inline-flex;align-items:center;gap:6px;font-size:.8rem;font-weight:600;padding:5px 10px;border-radius:999px;background:var(--teal-light);color:var(--teal)}
.sr-modal-sub{font-size:.78rem;color:var(--text-muted);margin-top:2px}
.sr-modal-footer{justify-content:space-between}
@media (max-width:1200px){
  .sr-layout{grid-template-columns:1fr}
  .sr-summaries{position:static}
  .sr-summary-list{max-height:none}
}
@media (max-width:720px){
  .sr-col-hide{display:none}
  .sr-detail-meta{grid-template-columns:1fr}
}
</style>
</head>
<body class="survey-responses-page">

<?php include 'includes/sidebar.php'; ?>

<div class="admin-main" id="adminMain">
<?php $global_topbar_title = 'Survey Responses'; require __DIR__ . '/includes/topbar.php'; ?>

  <div class="admin-content">
    <?php show_flash('surveys'); ?>

    <div class="page-header">
      <div>
        <a href="surveys" class="sr-back"><i class="fa fa-arrow-left" aria-hidden="true"></i> All surveys</a>
        <h1 class="page-title"><?= sr_h($survey['title']) ?></h1>
        <div class="sr-meta">
          <span class="badge <?= $status_badge[$survey['status']] ?? 'badge-gray' ?>"><?= sr_h(ucfirst((string)$survey['status'])) ?></span>
          <span class="sr-dot" aria-hidden="true"></span>
          <span><?= $question_count ?> question<?= $question_count === 1 ? '' : 's' ?></span>
          <span class="sr-dot" aria-hidden="true"></span>
          <span><?= number_format($stats_total) ?> response<?= $stats_total === 1 ? '' : 's' ?></span>
        </div>
      </div>
      <div class="page-actions">
        <a href="survey-builder?id=<?= $survey_id ?>" class="btn btn-secondary"><i class="fa fa-tools" aria-hidden="true"></i> Builder</a>
        <a href="<?= sr_h($external_link) ?>" target="_blank" rel="noopener" class="btn btn-secondary"><i class="fa fa-external-link-alt" aria-hidden="true"></i> Public page</a>
        <?php if ($stats_total > 0): ?>
          <a href="<?= sr_h('survey-responses?' . http_build_query(['id' => $survey_id, 'export' => 'csv'])) ?>" class="btn btn-primary"><i class="fa fa-download" aria-hidden="true"></i> Export CSV</a>
        <?php endif; ?>
      </div>
    </div>

    <div class="stats-grid">
      <div class="stat-card">
        <div class="stat-icon orange"><i class="fa fa-inbox" aria-hidden="true"></i></div>
        <div>
          <div class="stat-val"><?= number_format($stats_total) ?></div>
          <div class="stat-label">Total responses</div>
        </div>
      </div>
      <div class="stat-card">
        <div class="stat-icon teal"><i class="fa fa-chart-line" aria-hidden="true"></i></div>
        <div>
          <div class="stat-val"><?= number_format((int)($stats['last7'] ?? 0)) ?></div>
          <div class="stat-label">Last 7 days</div>
          <div class="sr-stat-sub">Across <?= (int)($stats['active_days'] ?? 0) ?> active day<?= (int)($stats['active_days'] ?? 0) === 1 ? '' : 's' ?></div>
        </div>
      </div>
      <div class="stat-card">
        <div class="stat-icon blue"><i class="fa fa-tasks" aria-hidden="true"></i></div>
        <div>
          <div class="stat-val"><?= $answered_pct ?>%</div>
          <div class="stat-label">Average completion</div>
          <div class="sr-stat-sub">Questions answered per response</div>
        </div>
      </div>
      <div class="stat-card">
        <div class="stat-icon purple"><i class="fa fa-clock" aria-hidden="true"></i></div>
        <div>
          <div class="stat-val sr-stat-val-sm"><?= !empty($stats['last_at']) ? sr_h(date('j M Y', strtotime($stats['last_at']))) : '—' ?></div>
          <div class="stat-label">Latest response</div>
          <div class="sr-stat-sub"><?= !empty($stats['first_at']) ? 'First on ' . sr_h(date('j M Y', strtotime($stats['first_at']))) : 'No responses yet' ?></div>
        </div>
      </div>
    </div>

    <div class="sr-layout">

      <!-- Individual responses -->
      <section class="card" aria-labelledby="srRespTitle">
        <div class="card-header">
          <h2 class="card-title" id="srRespTitle">Responses<span class="sr-count"><?= number_format($total_responses) ?></span></h2>
          <?php if ($is_filtered): ?><span class="sr-sub">Filtered results</span><?php endif; ?>
        </div>

        <form method="GET" action="survey-responses" class="sr-filters" role="search">
          <input type="hidden" name="id" value="<?= $survey_id ?>">
          <input type="search" name="q" class="form-control" placeholder="Search name, email or venture" value="<?= sr_h($search) ?>" aria-label="Search responses">
          <input type="date" name="date" class="form-control" value="<?= sr_h($filter_date) ?>" aria-label="Submitted on date">
          <button class="btn btn-secondary" type="submit"><i class="fa fa-search" aria-hidden="true"></i> Apply</button>
          <?php if ($is_filtered): ?>
            <a href="survey-responses?id=<?= $survey_id ?>" class="btn btn-secondary"><i class="fa fa-times" aria-hidden="true"></i> Clear</a>
          <?php endif; ?>
        </form>

        <?php if (!$responses): ?>
          <div class="empty-state">
            <i class="fa fa-inbox" aria-hidden="true"></i>
            <h3><?= $is_filtered ? 'No matching responses' : 'No responses yet' ?></h3>
            <p><?= $is_filtered ? 'Try a different search or clear the filters.' : 'Share the public survey link to start collecting responses.' ?></p>
            <?php if (!$is_filtered): ?>
              <a href="<?= sr_h($external_link) ?>" target="_blank" rel="noopener" class="btn btn-secondary"><i class="fa fa-external-link-alt" aria-hidden="true"></i> Open public page</a>
            <?php endif; ?>
          </div>
        <?php else: ?>
          <div class="table-wrap">
            <table class="sr-table">
              <thead>
                <tr>
                  <th scope="col">Respondent</th>
                  <th scope="col" class="sr-col-hide">Venture</th>
                  <th scope="col" class="sr-col-hide">Completion</th>
                  <th scope="col">Submitted</th>
                  <th scope="col" aria-label="Actions"></th>
                </tr>
              </thead>
              <tbody>
              <?php foreach ($responses as $r):
                  $rid           = (int)$r['id'];
                  $display_name  = $r['respondent_name'] ?: ($r['venture_display_name'] ?? '') ?: 'Anonymous';
                  $display_email = (string)($r['respondent_email'] ?? '');
                  $venture_label = $r['venture_name'] ?: ($r['venture_display_name'] ?? '');
                  $ans_count     = isset($answers_map[$rid]) ? count($answers_map[$rid]) : 0;
                  $pct           = $question_count > 0 ? (int)round(min($ans_count, $question_count) / $question_count * 100) : 0;
                  $ts            = strtotime((string)$r['submitted_at']);
              ?>
                <tr data-rid="<?= $rid ?>">
                  <td>
                    <div class="sr-person">
                      <div class="sr-avatar" aria-hidden="true"><?= sr_h(sr_initials((string)$display_name)) ?></div>
                      <div>
                        <div class="sr-name"><?= sr_h($display_name) ?></div>
                        <?php if ($display_email !== ''): ?><div class="sr-sub"><?= sr_h($display_email) ?></div><?php endif; ?>
                      </div>
                    </div>
                  </td>
                  <td class="sr-col-hide"><?= $venture_label !== '' ? sr_h($venture_label) : '<span class="sr-sub">—</span>' ?></td>
                  <td class="sr-col-hide">
                    <div class="sr-progress" title="<?= $ans_count ?> of <?= $question_count ?> questions answered">
                      <div class="sr-progress-track"><div class="sr-progress-fill" style="width:<?= $pct ?>%"></div></div>
                      <span><?= $ans_count ?>/<?= $question_count ?></span>
                    </div>
                  </td>
                  <td class="sr-time">
                    <?= $ts ? sr_h(date('j M Y', $ts)) : '—' ?>
                    <div class="sr-sub"><?= $ts ? sr_h(date('g:i A', $ts)) : '' ?></div>
                  </td>
                  <td>
                    <div class="tbl-actions sr-row-actions">
                      <button type="button" class="btn btn-sm btn-secondary" data-view="<?= $rid ?>" title="View response" aria-label="View response from <?= sr_h($display_name) ?>">
                        <i class="fa fa-eye" aria-hidden="true"></i>
                      </button>
                      <form method="POST" action="includes/process-surveys.php" class="inline-action-form"
                            onsubmit="return confirm('Delete this response? This cannot be undone.')">
                        <input type="hidden" name="action" value="delete_response">
                        <input type="hidden" name="survey_id" value="<?= $survey_id ?>">
                        <input type="hidden" name="id" value="<?= $rid ?>">
                        <button class="btn btn-sm btn-danger" type="submit" title="Delete response" aria-label="Delete response from <?= sr_h($display_name) ?>">
                          <i class="fa fa-trash" aria-hidden="true"></i>
                        </button>
                      </form>
                    </div>
                  </td>
                </tr>
              <?php endforeach; ?>
              </tbody>
            </table>
          </div>

          <div class="pagination-wrap">
            <div class="pagination-info">Showing <?= number_format($offset + 1) ?>–<?= number_format(min($offset + $per_page, $total_responses)) ?> of <?= number_format($total_responses) ?></div>
            <?php if ($total_pages > 1): ?>
            <nav class="pagination" aria-label="Response pages">
              <?php if ($page > 1): ?><a href="<?= sr_h(sr_page_url($survey_id, $page - 1, $search, $filter_date)) ?>" aria-label="Previous page"><i class="fa fa-chevron-left"></i></a><?php endif; ?>
              <?php for ($p = max(1, $page - 2); $p <= min($total_pages, $page + 2); $p++): ?>
                <?php if ($p === $page): ?><span class="current" aria-current="page"><?= $p ?></span><?php else: ?><a href="<?= sr_h(sr_page_url($survey_id, $p, $search, $filter_date)) ?>"><?= $p ?></a><?php endif; ?>
              <?php endfor; ?>
              <?php if ($page < $total_pages): ?><a href="<?= sr_h(sr_page_url($survey_id, $page + 1, $search, $filter_date)) ?>" aria-label="Next page"><i class="fa fa-chevron-right"></i></a><?php endif; ?>
            </nav>
            <?php endif; ?>
          </div>
        <?php endif; ?>
      </section>

      <!-- Question summaries -->
      <aside class="card sr-summaries" aria-labelledby="srSumTitle">
        <div class="card-header">
          <h2 class="card-title" id="srSumTitle">Question summaries</h2>
          <span class="sr-sub">All responses</span>
        </div>
        <?php if (!$questions): ?>
          <div class="empty-state">
            <i class="fa fa-question-circle" aria-hidden="true"></i>
            <h3>No questions yet</h3>
            <p>Add questions in the survey builder.</p>
            <a href="survey-builder?id=<?= $survey_id ?>" class="btn btn-secondary"><i class="fa fa-tools" aria-hidden="true"></i> Open builder</a>
          </div>
        <?php else: ?>
          <div class="sr-summary-list">
          <?php $n = 0; foreach ($questions as $qid => $q):
              $n++;
              $qs = $q_stats[$qid];
              $total_q = $qs['total'];
              $ft = (string)$q['field_type'];
              [$icon, $type_label] = $field_type_meta[$ft] ?? ['fa-question', ucfirst(str_replace('_', ' ', $ft))];
          ?>
            <div class="sr-q">
              <div class="sr-q-head">
                <div class="sr-q-text"><span class="sr-q-num"><?= $n ?>.</span><?= sr_h($q['question_text']) ?></div>
                <span class="sr-q-type"><i class="fa <?= sr_h($icon) ?>" aria-hidden="true"></i> <?= sr_h($type_label) ?></span>
              </div>
              <div class="sr-q-count"><?= number_format($total_q) ?> answer<?= $total_q === 1 ? '' : 's' ?></div>

              <?php if ($total_q === 0): ?>
                <div class="sr-muted">No answers yet</div>

              <?php elseif (in_array($ft, $choice_types, true)): ?>
                <?php $shown = 0; foreach ($qs['counts'] as $label => $cnt):
                    if ($shown++ >= 6) break;
                    $pct = (int)round($cnt / $total_q * 100); ?>
                  <div class="sr-bar">
                    <div class="sr-bar-row">
                      <span class="sr-bar-label" title="<?= sr_h($label) ?>"><?= sr_h($label) ?></span>
                      <span class="sr-bar-val"><?= $cnt ?> · <?= $pct ?>%</span>
                    </div>
                    <div class="sr-bar-track"><div class="sr-bar-fill" style="width:<?= $pct ?>%"></div></div>
                  </div>
                <?php endforeach; ?>
                <?php if (count($qs['counts']) > 6): ?><div class="sr-more">+<?= count($qs['counts']) - 6 ?> more options</div><?php endif; ?>

              <?php elseif (in_array($ft, $scale_types, true)): ?>
                <?php
                  $min_s = (int)($q['scale_min'] ?? 0) ?: 1;
                  $max_s = (int)($q['scale_max'] ?? 0) ?: 5;
                  if ($max_s < $min_s || $max_s - $min_s > 20) { $min_s = 1; $max_s = 5; }
                  $peak = 0;
                  for ($s = $min_s; $s <= $max_s; $s++) $peak = max($peak, $qs['counts'][(string)$s] ?? 0);
                ?>
                <?php if ($qs['numeric'] > 0): ?>
                  <div class="sr-avg"><?= round($qs['sum'] / $qs['numeric'], 1) ?> <small>average of <?= $max_s ?></small></div>
                <?php endif; ?>
                <div class="sr-scale" role="img" aria-label="Distribution of answers from <?= $min_s ?> to <?= $max_s ?>">
                  <?php for ($s = $min_s; $s <= $max_s; $s++):
                      $cnt = $qs['counts'][(string)$s] ?? 0;
                      $h = $peak > 0 ? max(4, (int)round($cnt / $peak * 100)) : 4; ?>
                    <div class="sr-scale-col" title="<?= $s ?>: <?= $cnt ?> answer<?= $cnt === 1 ? '' : 's' ?>">
                      <div class="sr-scale-bar<?= $cnt === 0 ? ' is-zero' : '' ?>" style="height:<?= $h ?>%"></div>
                      <span class="sr-scale-lbl"><?= $s ?></span>
                    </div>
                  <?php endfor; ?>
                </div>

              <?php elseif (in_array($ft, ['number', 'currency'], true) && $qs['numeric'] > 0): ?>
                <div class="sr-avg"><?= number_format($qs['sum'] / $qs['numeric'], 1) ?> <small>average</small></div>

              <?php elseif ($ft === 'file_upload'): ?>
                <div class="sr-muted"><?= number_format($total_q) ?> file<?= $total_q === 1 ? '' : 's' ?> uploaded — open a response to view them.</div>

              <?php else: ?>
                <ul class="sr-samples" aria-label="Latest answers">
                  <?php foreach ($qs['samples'] as $sample): ?>
                    <li><?= sr_h(mb_strimwidth($sample, 0, 180, '…')) ?></li>
                  <?php endforeach; ?>
                </ul>
                <?php if ($total_q > count($qs['samples'])): ?><div class="sr-more">Showing the latest <?= count($qs['samples']) ?> of <?= number_format($total_q) ?></div><?php endif; ?>
              <?php endif; ?>
            </div>
          <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </aside>

    </div>
  </div>
</div>

<!-- Response detail -->
<div class="modal-overlay" id="responseModal" role="dialog" aria-modal="true" aria-labelledby="responseModalTitle">
  <div class="modal modal-lg">
    <div class="modal-header">
      <div>
        <h2 class="modal-title" id="responseModalTitle">Response</h2>
        <div class="sr-modal-sub" id="responseModalSub"></div>
      </div>
      <button type="button" class="modal-close" data-close aria-label="Close"><i class="fa fa-times" aria-hidden="true"></i></button>
    </div>
    <div class="modal-body" id="responseModalBody"></div>
    <div class="modal-footer sr-modal-footer">
      <div class="tbl-actions">
        <button type="button" class="btn btn-secondary btn-sm" id="srPrev"><i class="fa fa-chevron-left" aria-hidden="true"></i> Previous</button>
        <button type="button" class="btn btn-secondary btn-sm" id="srNext">Next <i class="fa fa-chevron-right" aria-hidden="true"></i></button>
      </div>
      <button type="button" class="btn btn-secondary" data-close>Close</button>
    </div>
  </div>
</div>

<script>
const SR_SITE_URL = <?= json_encode($site_url, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
const RESPONSES_DATA = <?= json_encode(array_map(static function ($r) use ($answers_map) {
    return [
        'id'           => (int)$r['id'],
        'name'         => $r['respondent_name'] ?: ($r['venture_display_name'] ?? '') ?: 'Anonymous',
        'email'        => (string)($r['respondent_email'] ?? ''),
        'venture'      => (string)($r['venture_name'] ?: ($r['venture_display_name'] ?? '')),
        'submitted_at' => (string)$r['submitted_at'],
        'answers'      => (object)($answers_map[(int)$r['id']] ?? []),
    ];
}, $responses), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
const QUESTIONS_DATA = <?= json_encode(array_values(array_map(static fn($q) => [
    'id'            => (int)$q['id'],
    'question_text' => (string)$q['question_text'],
    'field_type'    => (string)$q['field_type'],
    'section_title' => (string)($q['section_title'] ?? ''),
], $questions)), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;

(function () {
  const modal = document.getElementById('responseModal');
  const body  = document.getElementById('responseModalBody');
  const title = document.getElementById('responseModalTitle');
  const sub   = document.getElementById('responseModalSub');
  const prev  = document.getElementById('srPrev');
  const next  = document.getElementById('srNext');
  let current = -1;
  let lastFocus = null;

  const esc = v => String(v ?? '').replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'})[m]);
  const fileName = v => decodeURIComponent(String(v).split('/').pop() || 'file');

  function renderAnswer(q, vals) {
    if (!vals || vals.length === 0) return '<div class="sr-answer is-empty">No answer</div>';
    if (q.field_type === 'file_upload') {
      return '<div class="sr-chips">' + vals.map(v => {
        const url = /^uploads\//.test(v) ? SR_SITE_URL + '/' + v : v;
        return /^(https?:)?\/\//.test(url) || /^uploads\//.test(v)
          ? `<a class="sr-chip" href="${esc(url)}" target="_blank" rel="noopener"><i class="fa fa-paperclip" aria-hidden="true"></i>${esc(fileName(v))}</a>`
          : `<span class="sr-chip">${esc(v)}</span>`;
      }).join('') + '</div>';
    }
    if (vals.length > 1 || q.field_type === 'multiple_choice') {
      return '<div class="sr-chips">' + vals.map(v => `<span class="sr-chip"><i class="fa fa-check" aria-hidden="true"></i>${esc(v)}</span>`).join('') + '</div>';
    }
    return `<div class="sr-answer">${esc(vals[0])}</div>`;
  }

  function open(index) {
    const resp = RESPONSES_DATA[index];
    if (!resp) return;
    current = index;
    const d = new Date(String(resp.submitted_at).replace(' ', 'T'));
    const when = isNaN(d) ? resp.submitted_at
      : d.toLocaleDateString('en-GB', {day:'numeric', month:'long', year:'numeric'}) + ', ' + d.toLocaleTimeString('en-US', {hour:'numeric', minute:'2-digit'});

    title.textContent = resp.name || 'Response';
    sub.textContent = `Response #${resp.id} · ${index + 1} of ${RESPONSES_DATA.length} on this page`;

    let html = '<dl class="sr-detail-meta">'
      + `<div><dt>Respondent</dt><dd>${esc(resp.name)}</dd></div>`
      + `<div><dt>Submitted</dt><dd>${esc(when)}</dd></div>`
      + (resp.email ? `<div><dt>Email</dt><dd><a href="mailto:${esc(resp.email)}">${esc(resp.email)}</a></dd></div>` : '')
      + (resp.venture ? `<div><dt>Venture</dt><dd>${esc(resp.venture)}</dd></div>` : '')
      + '</dl>';

    let section = null;
    QUESTIONS_DATA.forEach((q, i) => {
      if (q.section_title && q.section_title !== section) {
        section = q.section_title;
        html += `<div class="sr-section">${esc(section)}</div>`;
      }
      html += `<div class="sr-answer-block"><div class="sr-answer-q">${i + 1}. ${esc(q.question_text)}</div>${renderAnswer(q, resp.answers[q.id])}</div>`;
    });

    body.innerHTML = html;
    body.scrollTop = 0;
    prev.disabled = index <= 0;
    next.disabled = index >= RESPONSES_DATA.length - 1;
    if (!modal.classList.contains('open')) {
      lastFocus = document.activeElement;
      modal.classList.add('open');
      document.body.style.overflow = 'hidden';
      modal.querySelector('.modal-close').focus();
    }
  }

  function close() {
    modal.classList.remove('open');
    document.body.style.overflow = '';
    current = -1;
    lastFocus?.focus();
  }

  const indexOf = rid => RESPONSES_DATA.findIndex(r => r.id === rid);

  document.querySelectorAll('.sr-table tbody tr[data-rid]').forEach(tr => {
    tr.addEventListener('click', e => {
      if (e.target.closest('form, a, button:not([data-view])')) return;
      open(indexOf(Number(tr.dataset.rid)));
    });
  });
  modal.querySelectorAll('[data-close]').forEach(b => b.addEventListener('click', close));
  modal.addEventListener('click', e => { if (e.target === modal) close(); });
  prev.addEventListener('click', () => open(current - 1));
  next.addEventListener('click', () => open(current + 1));
  document.addEventListener('keydown', e => {
    if (!modal.classList.contains('open')) return;
    if (e.key === 'Escape') close();
    if (e.key === 'ArrowLeft' && current > 0) open(current - 1);
    if (e.key === 'ArrowRight' && current < RESPONSES_DATA.length - 1) open(current + 1);
  });

  document.getElementById('sidebarToggle')?.addEventListener('click', () => {
    document.getElementById('adminSidebar')?.classList.toggle('collapsed');
    document.getElementById('adminMain')?.classList.toggle('collapsed');
  });
})();
</script>
</body>
</html>
