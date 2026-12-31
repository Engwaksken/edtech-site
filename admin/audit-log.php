<?php
require_once '../includes/config.php';
require_once 'includes/auth.php';
require_once __DIR__ . '/../includes/ecosystem.php';

$conn->set_charset('utf8mb4');
eco_register_admin_pages($conn);

$date = static fn(string $k): string => preg_match('~^\d{4}-\d{2}-\d{2}$~', (string)($_GET[$k] ?? '')) ? (string)$_GET[$k] : '';
$q      = trim((string)($_GET['q'] ?? ''));
$user   = (int)($_GET['user'] ?? 0);
$result = in_array($_GET['result'] ?? '', ['ok', 'error', 'submitted'], true) ? (string)$_GET['result'] : '';
$from   = $date('from');
$to     = $date('to');

$where = ['1=1'];
$types = '';
$params = [];
if ($q !== '') {
    $where[] = '(action LIKE ? OR area LIKE ? OR details LIKE ? OR user_name LIKE ?)';
    $types .= 'ssss';
    array_push($params, ...array_fill(0, 4, '%' . $q . '%'));
}
if ($user > 0) {
    $where[] = 'user_id = ?';
    $types .= 'i';
    $params[] = $user;
}
if ($result !== '') {
    $where[] = 'result = ?';
    $types .= 's';
    $params[] = $result;
}
if ($from !== '') {
    $where[] = 'created_at >= ?';
    $types .= 's';
    $params[] = $from . ' 00:00:00';
}
if ($to !== '') {
    $where[] = 'created_at <= ?';
    $types .= 's';
    $params[] = $to . ' 23:59:59';
}
$ws = implode(' AND ', $where);

$run = static function (string $sql, string $types, array $params) use ($conn): mysqli_result {
    $stmt = $conn->prepare($sql);
    if ($types !== '') {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    return $stmt->get_result();
};

$perPage = 50;
$total = (int)$run("SELECT COUNT(*) FROM audit_log WHERE {$ws}", $types, $params)->fetch_row()[0];
$pages = max(1, (int)ceil($total / $perPage));
$page  = min(max(1, (int)($_GET['page'] ?? 1)), $pages);
$rows  = $run("SELECT * FROM audit_log WHERE {$ws} ORDER BY id DESC LIMIT ? OFFSET ?", $types . 'ii', array_merge($params, [$perPage, ($page - 1) * $perPage]))->fetch_all(MYSQLI_ASSOC);
$people = $conn->query('SELECT user_id, MAX(user_name) AS user_name FROM audit_log WHERE user_id IS NOT NULL GROUP BY user_id ORDER BY user_name')->fetch_all(MYSQLI_ASSOC);

$results = ['ok' => ['No error reported', 'badge-success'], 'error' => ['Error', 'badge-danger'], 'submitted' => ['Not finished', 'badge-gray']];
$link = static function (int $p) use ($q, $user, $result, $from, $to): string {
    return '?' . http_build_query(array_filter(['q' => $q, 'user' => $user, 'result' => $result, 'from' => $from, 'to' => $to, 'page' => $p]));
};
$page_heading = 'Audit Log';
$page_subtitle = 'Every form submitted in the admin area, admin sign-ins and blocked sign-ins. Submitted values are not stored, only the names of the fields.';
include 'includes/eco-page-top.php';
?>

<form class="ea-filters" method="GET">
    <label>Search<input type="search" name="q" class="form-control" value="<?= h($q) ?>" placeholder="Action, page or person"></label>
    <label>Person<select name="user" class="form-control"><option value="">Everyone</option>
        <?php foreach ($people as $p): ?><option value="<?= (int)$p['user_id'] ?>" <?= $user === (int)$p['user_id'] ? 'selected' : '' ?>><?= h($p['user_name']) ?></option><?php endforeach; ?>
    </select></label>
    <label>Result<select name="result" class="form-control"><option value="">Any</option>
        <?php foreach ($results as $k => [$l]): ?><option value="<?= h($k) ?>" <?= $result === $k ? 'selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?>
    </select></label>
    <label>From<input type="date" name="from" class="form-control" value="<?= h($from) ?>"></label>
    <label>To<input type="date" name="to" class="form-control" value="<?= h($to) ?>"></label>
    <button type="submit" class="btn btn-primary"><i class="fa fa-filter"></i> Filter</button>
    <a class="btn btn-secondary" href="audit-log">Clear</a>
</form>

<div class="card"><div class="table-wrap"><table>
    <thead><tr><th>When</th><th>Who</th><th>What</th><th>Where</th><th>Record</th><th>Result</th><th>Address</th></tr></thead>
    <tbody>
    <?php if (!$rows): ?><tr><td colspan="7"><div class="empty-state"><i class="fa fa-clipboard-list"></i><h3>No entries</h3><p>Nothing matches these filters yet.</p></div></td></tr><?php endif; ?>
    <?php foreach ($rows as $r): [$rl, $rb] = $results[$r['result']]; ?>
        <tr>
            <td class="ea-nowrap"><?= h(date('j M Y, H:i', strtotime($r['created_at']))) ?></td>
            <td><strong><?= h($r['user_name'] ?: 'Unknown') ?></strong><div class="ea-muted"><?= h($r['user_role']) ?></div></td>
            <td><?= h($r['action']) ?><?php if ($r['details'] !== ''): ?><div class="ea-muted"><?= h(truncate($r['details'], 160)) ?></div><?php endif; ?></td>
            <td><?= h($r['area']) ?></td>
            <td><?= $r['record_id'] ? '#' . (int)$r['record_id'] : '—' ?></td>
            <td><span class="badge <?= h($rb) ?>"><?= h($rl) ?></span></td>
            <td class="ea-muted"><?= h($r['ip_address']) ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table></div></div>

<div class="ea-pager">
    <span class="ea-muted"><?= number_format($total) ?> entries · page <?= $page ?> of <?= $pages ?></span>
    <span>
        <?php if ($page > 1): ?><a class="btn btn-secondary btn-sm" href="<?= h($link($page - 1)) ?>">Newer</a><?php endif; ?>
        <?php if ($page < $pages): ?><a class="btn btn-secondary btn-sm" href="<?= h($link($page + 1)) ?>">Older</a><?php endif; ?>
    </span>
</div>

<?php include 'includes/eco-page-bottom.php'; ?>
