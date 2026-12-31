<?php
declare(strict_types=1);
/*
 * Exercises the audit log, sign-in limits, staff logins, directory,
 * opportunities, yearly district data, schools and open data over HTTP.
 * Uses only synthetic data in the isolated MariaDB instance on 127.0.0.1:13317.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$root = dirname(__DIR__);
$name = 'edtech_feature_checks';
$port = 18091;
$password = bin2hex(random_bytes(24));
$db = new mysqli('127.0.0.1', 'root', '', '', 13317);
$db->query("DROP DATABASE IF EXISTS {$name}");
$db->query("CREATE DATABASE {$name} CHARACTER SET utf8mb4");
$db->select_db($name);
$db->query("CREATE USER IF NOT EXISTS 'edtech_features'@'127.0.0.1' IDENTIFIED BY '{$password}'");
$db->query("ALTER USER 'edtech_features'@'127.0.0.1' IDENTIFIED BY '{$password}'");
$db->query("GRANT ALL ON {$name}.* TO 'edtech_features'@'127.0.0.1'");
$id = 'id INT AUTO_INCREMENT PRIMARY KEY';
foreach ([
    'site_settings' => 'setting_key VARCHAR(100) PRIMARY KEY, setting_value TEXT, name VARCHAR(100), value TEXT, updated_at DATETIME NULL',
    'admin_users' => "{$id}, full_name VARCHAR(100), username VARCHAR(100), email VARCHAR(100), password VARCHAR(255), role VARCHAR(100), photo VARCHAR(200), status VARCHAR(30), can_manage_permissions INT DEFAULT 0, last_login DATETIME NULL",
    'roles' => 'role_key VARCHAR(50) PRIMARY KEY, role_name VARCHAR(100), status VARCHAR(20), can_manage_permissions INT DEFAULT 0',
    'role_permissions' => 'role_key VARCHAR(50), page_key VARCHAR(100), page_title VARCHAR(100), page_url VARCHAR(100), can_access INT, PRIMARY KEY (role_key, page_key)',
    'admin_pages' => "{$id}, page_key VARCHAR(100) UNIQUE, page_title VARCHAR(100), page_url VARCHAR(100), group_name VARCHAR(100), icon VARCHAR(50), sort_order INT DEFAULT 0, section_order INT DEFAULT 0, is_active INT DEFAULT 1",
    'staff' => "{$id}, full_name VARCHAR(100), title VARCHAR(100), organization VARCHAR(100), bio TEXT, photo VARCHAR(200), email VARCHAR(100), linkedin VARCHAR(200), twitter VARCHAR(200), category VARCHAR(50), expertise TEXT, status INT, sort_order INT",
    'venture_staff' => 'staff_id INT, venture_id INT',
    'ventures' => "{$id}, name VARCHAR(100), status VARCHAR(30), cohort_id INT DEFAULT 0, email VARCHAR(100), logo VARCHAR(500), slug VARCHAR(100), stage VARCHAR(30), sector VARCHAR(100), country VARCHAR(100)",
    'venture_portal_access' => "{$id}, venture_id INT, email VARCHAR(100), password_hash VARCHAR(255), is_active INT, force_password_change INT DEFAULT 0, last_login DATETIME NULL",
    'cohorts' => "{$id}, name VARCHAR(100), start_date DATE, end_date DATE",
    'venture_messages' => 'venture_id INT, is_read INT',
    'mentors' => "{$id}, user_id INT, email VARCHAR(100), status VARCHAR(30), full_name VARCHAR(100), photo VARCHAR(500), organisation VARCHAR(100), expertise TEXT, location VARCHAR(100)",
    'mentor_assignments' => "{$id}, mentor_id INT, venture_id INT, cohort_id INT",
    'mentor_sessions' => "{$id}, venture_id INT, mentor_id INT, status VARCHAR(30), scheduled_at DATETIME",
    'investors' => "{$id}, name VARCHAR(100), email VARCHAR(100), firm_name VARCHAR(100), investor_type VARCHAR(50), sector_focus VARCHAR(200), website VARCHAR(200), location VARCHAR(100), status VARCHAR(20)",
    'partners' => "{$id}, name VARCHAR(100), logo VARCHAR(200), website VARCHAR(200), description TEXT, sort_order INT, status INT",
    'resources' => "{$id}, title VARCHAR(200), description TEXT, type VARCHAR(30), category VARCHAR(100), tags TEXT, access_level VARCHAR(50), status VARCHAR(30), sort_order INT DEFAULT 0, file_path VARCHAR(500), file_name VARCHAR(200), file_size INT DEFAULT 0, thumbnail VARCHAR(200), uploaded_by INT, download_count INT DEFAULT 0, created_at DATETIME DEFAULT CURRENT_TIMESTAMP",
    'resource_requests' => "{$id}, resource_id INT, venture_id INT, status VARCHAR(30), requester_email VARCHAR(100), requester_name VARCHAR(100), admin_note TEXT, download_token VARCHAR(100), token_expires DATETIME, approved_at DATETIME, created_at DATETIME",
    'eco_districts' => "{$id}, name VARCHAR(120) UNIQUE, region VARCHAR(40) DEFAULT '', sub_region VARCHAR(80) DEFAULT '', population INT UNSIGNED NULL, primary_schools INT UNSIGNED NULL, secondary_schools INT UNSIGNED NULL, learners_enrolled INT UNSIGNED NULL, teachers INT UNSIGNED NULL, literacy_rate DECIMAL(5,2) NULL, internet_access DECIMAL(5,2) NULL, electricity_access DECIMAL(5,2) NULL, mobile_phone_access DECIMAL(5,2) NULL, notes TEXT, data_source VARCHAR(255) DEFAULT '', data_year SMALLINT UNSIGNED NULL",
] as $table => $columns) {
    $db->query("CREATE TABLE {$table} ({$columns})");
}
$hash = password_hash('correct-password', PASSWORD_BCRYPT, ['cost' => 4]);
$db->query("INSERT INTO admin_users (id, full_name, username, email, password, role, status) VALUES
    (1,'Super Admin','super','super@example.test','{$hash}','super-admin','active'),
    (2,'Data Officer','data','data@example.test','{$hash}','data-officer','active'),
    (3,'Data Checker','check','check@example.test','{$hash}','data-officer','active'),
    (4,'Plain Staff','plain','plain@example.test','{$hash}','reviewer','active'),
    (5,'Staff Editor','editor','editor@example.test','{$hash}','staff-editor','active'),
    (6,'User Manager','manager','manager@example.test','{$hash}','user-manager','active')");
$db->query("INSERT INTO roles (role_key, role_name, status) VALUES ('super-admin','Super Admin','active'),('data-officer','Data Officer','active'),('reviewer','Reviewer','active'),('staff-editor','Staff Editor','active'),('user-manager','User Manager','active'),('mentor','Mentor','active')");
$db->query("INSERT INTO admin_pages (page_key, page_title, page_url, group_name) VALUES ('resources','Resources','resources','Content'),('staff','Staff','staff','People'),('users','Users','users','System'),('partners','Partners','partners','Content'),('investors','Investors','investors','Content')");
$db->query("INSERT INTO role_permissions VALUES ('data-officer','resources','','',1),('staff-editor','staff','','',1),('user-manager','staff','','',1),('user-manager','users','','',1)");
$db->query("INSERT INTO ventures (id, name, status, email) VALUES (1,'Synthetic Venture','active','v@example.test')");
$db->query("INSERT INTO venture_portal_access (venture_id, email, password_hash, is_active) VALUES (1,'v@example.test','{$hash}',1)");
$db->query("INSERT INTO partners (name, website, description, sort_order, status) VALUES ('Synthetic Partner','https://partner.example.test','A partner',1,1)");
$db->query("INSERT INTO investors (name, email, firm_name, investor_type, status) VALUES ('Person One','one@example.test','Synthetic Fund','vc','approved'),('Person Two','two@example.test','synthetic fund','vc','approved'),('Person Three','three@example.test','Synthetic Accelerator','accelerator','approved'),('Hidden Person','four@example.test','Unapproved Fund','vc','pending')");
$db->query("INSERT INTO eco_districts (id, name, region, population, data_source, data_year) VALUES (1,'Testville','Central',1000,'Old source',2020),(2,'Sampleton','Northern',500,'',NULL)");
$db->query("INSERT INTO resources (id, title, type, category, access_level, status, file_path, file_name) VALUES (1,'General guide','pdf','Toolkits','public','active','x','x.pdf')");
$db->query("INSERT INTO site_settings (setting_key, setting_value) VALUES ('site_name','Synthetic Site')");

foreach (['DB_HOST' => '127.0.0.1', 'DB_PORT' => '13317', 'DB_USER' => 'edtech_features', 'DB_PASS' => $password, 'DB_NAME' => $name, 'SITE_URL' => "http://127.0.0.1:{$port}", 'APP_ENCRYPTION_KEY' => base64_encode(random_bytes(32)), 'EDTECH_STAGING' => '1'] as $k => $v) {
    putenv("{$k}={$v}");
}

function check(bool $ok, string $what): void
{
    if (!$ok) {
        throw new RuntimeException($what);
    }
}

/** One browser: its own cookie and form token. */
final class Client
{
    private string $cookie = '';
    private string $token = '';
    public string $flash = '';

    public function __construct(private string $base, string $identity = '')
    {
        [, $html] = $this->send('/__test/session?' . $identity);
        check(preg_match('~name="site_csrf_token" value="([a-f0-9]+)"~', $html, $m) === 1, 'No form token');
        $this->token = $m[1];
    }

    public function send(string $path, ?string $body = null, string $type = 'application/x-www-form-urlencoded'): array
    {
        $headers = "Cookie: {$this->cookie}\r\nContent-Type: {$type}\r\nOrigin: {$this->base}";
        $context = stream_context_create(['http' => ['method' => $body === null ? 'GET' : 'POST', 'header' => $headers, 'content' => (string)$body, 'ignore_errors' => true, 'timeout' => 30, 'follow_location' => 0]]);
        $html = (string)file_get_contents($this->base . $path, false, $context);
        $status = 0;
        $location = '';
        foreach ($http_response_header as $h) {
            if (preg_match('~^HTTP/\S+ (\d+)~', $h, $m)) $status = (int)$m[1];
            if (preg_match('~^Set-Cookie: ([^;]+)~i', $h, $m)) $this->cookie = $m[1];
            if (preg_match('~^Location: (.+)~i', $h, $m)) $location = trim($m[1]);
        }
        return [$status, $html, $location];
    }

    public function get(string $path): string
    {
        [$status, $html] = $this->send($path);
        check($status === 200, "{$path} answered {$status}: " . substr((string)preg_replace('~\s+~', ' ', strip_tags($html)), 0, 60));
        check(!preg_match('~(Fatal error|Warning|Notice|Deprecated)</b>:|Uncaught ~', $html), "{$path} shows a PHP error");
        return $html;
    }

    public function post(string $path, array $data, string $csv = ''): array
    {
        $data['site_csrf_token'] = $this->token;
        if ($csv === '') {
            return $this->send($path, http_build_query($data));
        }
        $b = 'x' . bin2hex(random_bytes(8));
        $body = '';
        foreach ($data as $k => $v) {
            $body .= "--{$b}\r\nContent-Disposition: form-data; name=\"{$k}\"\r\n\r\n{$v}\r\n";
        }
        $body .= "--{$b}\r\nContent-Disposition: form-data; name=\"csv_file\"; filename=\"t.csv\"\r\nContent-Type: text/csv\r\n\r\n{$csv}\r\n--{$b}--\r\n";
        return $this->send($path, $body, "multipart/form-data; boundary={$b}");
    }
}

$value = static fn(string $sql) => $db->query($sql)->fetch_row()[0] ?? null;
$base = "http://127.0.0.1:{$port}";
$log = tempnam(sys_get_temp_dir(), 'edtech-feature');
$pipes = [];
$server = proc_open([PHP_BINARY, '-d', 'display_errors=1', '-d', 'log_errors=1', '-d', 'error_log=' . $log, '-S', "127.0.0.1:{$port}", '-t', $root, __DIR__ . '/feature-router.php'], [['pipe', 'r'], ['file', $log, 'a'], ['file', $log, 'a']], $pipes, $root);
$failed = false;
try {
    for ($i = 0; $i < 50 && !($s = @fsockopen('127.0.0.1', $port)); $i++) usleep(100000);
    $super = new Client($base, 'admin=1');
    $entry = new Client($base, 'admin=2');
    $checker = new Client($base, 'admin=3');
    $plain = new Client($base, 'admin=4');
    $public = new Client($base);
    $venture = new Client($base, 'venture=1');

    /* New pages follow Role Permissions */
    $super->get('/admin/audit-log');
    foreach (['organisations', 'opportunities', 'schools', 'market-intelligence'] as $page) {
        $super->get("/admin/{$page}");
        $entry->get("/admin/{$page}");
        check($plain->send("/admin/{$page}")[0] === 403, "{$page} must be closed to other roles");
        check($public->send("/admin/{$page}")[0] === 302, "{$page} must need sign-in");
    }
    check($entry->send('/admin/audit-log')[0] === 403, 'Audit log must be closed to roles without Users access');
    check((new Client($base, 'admin=6'))->send('/admin/audit-log')[0] === 200, 'Audit log must open for user managers');
    foreach (['organisations', 'opportunities', 'schools'] as $h) {
        [$status, $html] = $plain->post("/admin/includes/process-{$h}.php", ['action' => 'delete', 'id' => 1]);
        check($status === 403 && str_contains($html, 'Your role is not allowed'), "{$h} handler must be closed to other roles");
        check($entry->send("/admin/includes/process-{$h}.php", 'action=delete&id=1')[0] === 403, "{$h} handler must need a form token");
    }
    echo "PASS: new pages and handlers follow Role Permissions\n";

    /* Organisations */
    check((int)$value("SELECT COUNT(*) FROM eco_organisations") === 3, 'One partner, one fund and one accelerator expected');
    check($value("SELECT type FROM eco_organisations WHERE name = 'Synthetic Accelerator'") === 'accelerator', 'Accelerators keep their type');
    $html = $public->get('/directory');
    check(str_contains($html, 'Synthetic Partner') && !str_contains($html, 'Synthetic Fund'), 'Visitors see public entries only');
    check(str_contains($venture->get('/directory'), 'Synthetic Fund'), 'Ventures see private entries');
    $entry->post('/admin/includes/process-organisations.php', ['action' => 'save', 'name' => 'Synthetic <b>University</b>', 'type' => 'university', 'email' => 'contact@uni.example.test', 'visibility' => 'public']);
    $html = $public->get('/directory');
    check(str_contains($html, 'Synthetic &lt;b&gt;University') && !str_contains($html, 'contact@uni.example.test'), 'Names are escaped and contacts hidden from visitors');
    check(str_contains($venture->get('/directory?type=university'), 'contact@uni.example.test'), 'Ventures see contacts');
    $partner = (int)$value("SELECT id FROM eco_organisations WHERE source_table = 'partners'");
    $entry->post('/admin/includes/process-organisations.php', ['action' => 'save', 'id' => $partner, 'name' => 'Renamed', 'type' => 'government', 'visibility' => 'private']);
    $super->post('/admin/includes/process-partners.php', ['action' => 'save', 'id' => 1, 'name' => 'Partner New Name', 'status' => 1]);
    $row = $db->query("SELECT name, type, visibility FROM eco_organisations WHERE id = {$partner}")->fetch_assoc();
    check($row === ['name' => 'Partner New Name', 'type' => 'government', 'visibility' => 'private'], 'Linked entries follow their page but keep directory choices: ' . json_encode($row));
    check((int)$value('SELECT COUNT(*) FROM investors') === 4 && (int)$value('SELECT COUNT(*) FROM partners') === 1, 'Investors and partners are untouched');
    echo "PASS: organisation directory, visibility and links to investors and partners\n";

    /* Opportunities */
    $opp = static fn(array $o) => $entry->post('/admin/includes/process-opportunities.php', $o + ['action' => 'save', 'type' => 'funding', 'organisation_name' => 'Org', 'link' => 'https://example.test/call', 'status' => 'published']);
    $opp(['title' => 'Closes today', 'deadline' => date('Y-m-d')]);
    $opp(['title' => 'Closed yesterday', 'deadline' => date('Y-m-d', time() - 86400)]);
    $opp(['title' => 'Still a draft', 'deadline' => date('Y-m-d', time() + 86400 * 9), 'status' => 'draft']);
    $opp(['title' => 'Bad link', 'deadline' => date('Y-m-d'), 'link' => 'javascript:alert(1)']);
    $opp(['title' => 'Bad date', 'deadline' => '2026-02-31']);
    check((int)$value('SELECT COUNT(*) FROM eco_opportunities') === 3, 'Invalid links and dates are refused');
    foreach ([$public, $venture] as $who) {
        $html = $who->get('/opportunities');
        check(str_contains($html, 'Closes today') && !str_contains($html, 'Closed yesterday') && !str_contains($html, 'Still a draft'), 'Only open, published opportunities are listed');
    }
    check(!str_contains($public->get('/opportunities?type=tender'), 'Closes today'), 'Type filter works');
    echo "PASS: opportunities board hides drafts and passed deadlines\n";

    /* Yearly district data */
    $mi = '/admin/includes/process-market-intelligence.php';
    check((int)$value('SELECT COUNT(*) FROM eco_district_years') === 1, 'Existing figures with a source and year become history');
    $entry->post($mi, ['action' => 'save_district', 'id' => 1, 'name' => 'Testville', 'region' => 'Central', 'population' => 1500]);
    check((int)$value('SELECT COUNT(*) FROM eco_district_years') === 1, 'Figures without a source and year are refused');
    $entry->post($mi, ['action' => 'save_district', 'id' => 1, 'name' => 'Testville', 'region' => 'Central', 'population' => 1500, 'data_source' => 'New source', 'data_year' => 2024]);
    check((int)$value('SELECT COUNT(*) FROM eco_district_years WHERE district_id = 1') === 2, 'A new year is added next to the old one');
    check((int)$value('SELECT population FROM eco_districts WHERE id = 1') === 1000, 'Unverified figures are not published');
    $new = (int)$value('SELECT id FROM eco_district_years WHERE data_year = 2024');
    $entry->post($mi, ['action' => 'verify_year', 'id' => $new]);
    check($value("SELECT status FROM eco_district_years WHERE id = {$new}") === 'unverified', 'People cannot verify their own figures');
    $checker->post($mi, ['action' => 'verify_year', 'id' => $new]);
    check((int)$value('SELECT population FROM eco_districts WHERE id = 1') === 1500, 'Verified figures are published');
    $checker->post($mi, ['action' => 'verify_all_years', 'data_year' => 2020]);
    check((int)$value('SELECT data_year FROM eco_districts WHERE id = 1') === 2024, 'Verifying an older year keeps the newest on display');
    $html = $public->get('/market-insights?district=1');
    check(str_contains($html, 'Change over time') && str_contains($html, 'Verified'), 'The public page shows the trend');
    check(str_contains($venture->get('/market-intelligence?district=1'), 'Change over time'), 'The portal shows the trend');
    $csv = "name,region,population,literacy_rate,data_source,data_year\nTestville,Central,,70,New source,2024\nSampleton,Northern,900,,Census,2024\nNo Source,Central,5,,,2024\nTestville,Central,1000,,Old source,2020";
    $entry->post($mi, ['action' => 'import_districts'], $csv);
    check((int)$value("SELECT population FROM eco_district_years WHERE id = {$new}") === 1500 && (float)$value("SELECT literacy_rate FROM eco_district_years WHERE id = {$new}") === 70.0, 'Blank cells keep the stored figure');
    check($value("SELECT status FROM eco_district_years WHERE id = {$new}") === 'unverified', 'A changed record must be verified again');
    check($value('SELECT status FROM eco_district_years WHERE district_id = 1 AND data_year = 2020') === 'verified', 'An unchanged record stays verified');
    check((int)$value("SELECT COUNT(*) FROM eco_districts WHERE name = 'No Source'") === 0, 'Rows without a source are skipped');
    check((int)$value('SELECT population FROM eco_districts WHERE id = 1') === 1500 && (int)$value('SELECT population FROM eco_districts WHERE id = 2') === 500, 'Published figures stay until the change is verified');
    $checker->post($mi, ['action' => 'verify_all_years', 'data_year' => 2024]);
    check((int)$value('SELECT population FROM eco_districts WHERE id = 2') === 900, 'Verify all publishes each district');
    $checker->post($mi, ['action' => 'delete_year', 'id' => $new]);
    check((int)$value('SELECT data_year FROM eco_districts WHERE id = 1') === 2020 && (int)$value('SELECT population FROM eco_districts WHERE id = 1') === 1000, 'Deleting the newest year falls back to the one before');
    echo "PASS: district figures per year, verification and publishing\n";

    /* Schools */
    $sch = '/admin/includes/process-schools.php';
    $csv = "name,code,level,ownership,district,sub_county,latitude,longitude,data_source,data_year\n=Alpha School,T1,Primary,government,Testville,Sub,0.35,32.58,EMIS,2024\nBeta School,,secondary,private,testville,Sub,,,EMIS,2024\nSwapped,T3,primary,,Testville,,32.58,0.35,EMIS,2024\nNowhere,T4,primary,,Unknown,,,,EMIS,2024";
    $entry->post($sch, ['action' => 'import'], $csv);
    check((int)$value('SELECT COUNT(*) FROM eco_schools') === 2, 'Valid schools are imported, others skipped');
    $html = $entry->get('/admin/schools');
    check(str_contains($html, 'coordinates are outside Uganda') && str_contains($html, 'district is not in District Data'), 'Skipped rows are explained');
    $entry->post($sch, ['action' => 'verify_batch', 'data_source' => 'EMIS', 'data_year' => 2024]);
    check((int)$value("SELECT COUNT(*) FROM eco_schools WHERE status = 'verified'") === 0, 'Importers cannot verify their own schools');
    check(!str_contains($public->get('/market-insights?district=1'), 'schoolMap'), 'Unverified schools are not mapped');
    $checker->post($sch, ['action' => 'verify_batch', 'data_source' => 'EMIS', 'data_year' => 2024]);
    check(str_contains($public->get('/market-insights?district=1'), 'id="schoolMap"'), 'Verified schools are mapped');
    $entry->post($sch, ['action' => 'import'], $csv);
    check((int)$value('SELECT COUNT(*) FROM eco_schools') === 2 && (int)$value("SELECT COUNT(*) FROM eco_schools WHERE status = 'verified'") === 2, 'Importing the same file changes nothing');
    $entry->post($mi, ['action' => 'delete_district', 'id' => 1]);
    check((int)$value('SELECT COUNT(*) FROM eco_districts WHERE id = 1') === 1, 'A district with schools cannot be deleted');
    echo "PASS: school import, verification and map\n";

    /* Open data */
    check($public->send('/open-data?download=districts')[0] === 302, 'No download before a licence is chosen');
    $entry->post($mi, ['action' => 'save_licence', 'licence' => 'CC BY 4.0']);
    $db->query("INSERT INTO eco_district_years (district_id, data_year, population, data_source) VALUES (1, 2025, 7777, 'Unchecked')");
    $rows = array_map('str_getcsv', explode("\n", trim($public->get('/open-data?download=districts'))));
    $head = array_flip($rows[0]);
    check(count($rows) === 3 && $rows[1][$head['data_source']] === 'Census' && $rows[1][$head['data_year']] === '2024' && $rows[1][$head['licence']] === 'CC BY 4.0', 'CSV has verified rows with source, year and licence');
    check(!str_contains($public->get('/open-data?download=districts'), '7777'), 'CSV leaves out unverified figures');
    check(str_contains($public->get('/open-data?download=schools'), "'=Alpha School"), 'CSV text cannot run as a formula');
    $public->get('/open-data');
    echo "PASS: open data needs a licence and contains verified rows only\n";

    /* Resources */
    $res = static fn(array $r) => $entry->post('/admin/includes/process-resources.php', $r + ['action' => 'save', 'id' => 1, 'title' => 'General guide', 'type' => 'pdf', 'access_level' => 'public', 'status' => 'active', 'existing_file' => 'x']);
    $res(['category' => 'Research Reports']);
    check($value('SELECT category FROM resources WHERE id = 1') === 'Toolkits', 'Research reports need publication details');
    $res(['category' => 'Research Reports', 'author' => 'A. Writer', 'publisher' => 'Press', 'published_on' => '2025-05-01', 'lifecycle_stages' => ['seed', 'bogus', 'idea']]);
    check($value('SELECT lifecycle_stages FROM resources WHERE id = 1') === 'idea,seed', 'Only known stages are stored');
    check(str_contains($public->get('/resources?stage=seed'), 'By A. Writer · Press · 1 May 2025'), 'Publication details and stage filter work');
    check(!str_contains($public->get('/resources?stage=growth'), 'A. Writer'), 'Other stages leave the resource out');
    check(str_contains($venture->get('/venture_resources?stage=seed'), 'A. Writer'), 'The portal has the stage filter');
    echo "PASS: research categories, publication details and venture stages\n";

    /* Staff logins */
    $staff = static fn(Client $c, array $s) => $c->post('/admin/includes/process-staff.php', $s + ['action' => 'save', 'full_name' => 'New Person', 'email' => 'new@example.test', 'category' => 'program_staff', 'status' => 1, 'create_login' => 1, 'login_role' => 'reviewer', 'login_password' => 'long-enough']);
    $editor = new Client($base, 'admin=5');
    $manager = new Client($base, 'admin=6');
    $staff($editor, []);
    check((int)$value('SELECT COUNT(*) FROM staff') === 0 && (int)$value("SELECT COUNT(*) FROM admin_users WHERE email = 'new@example.test'") === 0, 'Staff editors cannot create logins');
    $staff($manager, ['login_role' => 'super-admin']);
    $staff($manager, ['email' => 'super@example.test', 'login_role' => 'reviewer']);
    $staff($manager, ['login_password' => 'short']);
    check((int)$value('SELECT COUNT(*) FROM staff') === 0 && $value('SELECT role FROM admin_users WHERE id = 1') === 'super-admin', 'Unsafe login changes are refused and nothing is saved');
    $staff($manager, []);
    $user = $db->query("SELECT * FROM admin_users WHERE email = 'new@example.test'")->fetch_assoc();
    check($user && $user['username'] === 'new' && $user['role'] === 'reviewer' && $user['status'] === 'active' && password_verify('long-enough', $user['password']), 'A login is created');
    $staff($manager, ['id' => (int)$value('SELECT MAX(id) FROM staff'), 'full_name' => 'Changed Name', 'login_password' => '']);
    $after = $db->query("SELECT * FROM admin_users WHERE email = 'new@example.test'")->fetch_assoc();
    check($after['full_name'] === 'Changed Name' && $after['password'] === $user['password'], 'Updating keeps the password when it is left blank');
    check(str_contains($manager->get('/admin/staff'), 'name="create_login"') && preg_match('~<fieldset disabled~', $editor->get('/admin/staff')) === 1, 'The login form is disabled for staff editors');
    echo "PASS: staff logins\n";

    /* Audit log */
    $row = $db->query("SELECT * FROM audit_log WHERE area = 'process-staff' ORDER BY id DESC LIMIT 1")->fetch_assoc();
    check($row['user_name'] === 'User Manager' && $row['action'] === 'Save' && $row['result'] === 'ok' && str_contains($row['details'], 'login_password'), 'Submissions are logged with the person and result: ' . json_encode($row));
    check((int)$value("SELECT COUNT(*) FROM audit_log WHERE result = 'error' AND area = 'process-staff'") === 4, 'Refused changes are logged as errors');
    check((int)$value("SELECT COUNT(*) FROM audit_log WHERE action = 'Create staff login' AND area = 'admin_users'") === 1, 'log_action entries are stored');
    check((int)$value("SELECT COUNT(*) FROM audit_log WHERE details LIKE '%long-enough%' OR details LIKE '%new@example.test%'") === 0, 'Submitted values are never stored');
    check(str_contains($super->get('/admin/audit-log?q=staff&result=error'), 'User Manager'), 'The audit log can be filtered');
    echo "PASS: audit log\n";

    /* Sign-in limits */
    $try = static function (string $area, string $login, string $pw) use ($base): string {
        $c = new Client($base);
        $area === 'admin'
            ? $c->post('/admin/includes/process-login.php', ['username' => $login, 'password' => $pw])
            : $c->post('/includes/process-login.php', ['email' => $login, 'password' => $pw]);
        return html_entity_decode(strip_tags($c->get($area === 'admin' ? '/admin/login' : '/login')));
    };
    foreach ([['admin', 'data', 'data@example.test'], ['venture', 'v@example.test', 'V@example.test']] as [$area, $login, $alias]) {
        for ($i = 0; $i < 5; $i++) {
            check(!str_contains($try($area, $i % 2 ? $login : $alias, 'wrong'), 'Too many'), "{$area}: attempt " . ($i + 1) . ' is still allowed');
        }
        check(str_contains($try($area, $login, 'correct-password'), 'Too many sign-in attempts'), "{$area}: the sixth attempt is refused even with the right password");
        $db->query('UPDATE login_attempts SET created_at = created_at - INTERVAL 16 MINUTE');
        check(!str_contains($try($area, $login, 'correct-password'), 'Too many'), "{$area}: sign-in works again after the wait");
        check((int)$value('SELECT COUNT(*) FROM login_attempts') === 0, "{$area}: a correct password clears the count");
    }
    for ($i = 0; $i < 30; $i++) {
        $db->query("INSERT INTO login_attempts (account_key, ip_address, created_at) VALUES (SHA2('{$i}',256), '127.0.0.1', NOW())");
    }
    check(str_contains($try('admin', 'nobody', 'x'), 'Too many'), 'One address trying many accounts is refused');
    check((int)$value("SELECT COUNT(*) FROM audit_log WHERE action = 'Sign-in blocked'") === 3, 'Blocked sign-ins are logged');
    echo "PASS: sign-in limits\n";
} catch (Throwable $e) {
    $failed = true;
    echo 'FAIL: ' . $e->getMessage() . ' (line ' . $e->getLine() . ")\n";
} finally {
    proc_terminate($server);
    proc_close($server);
    $errors = array_filter(file($log) ?: [], static fn($l) => preg_match('~PHP |failed:|[Ee]xception~', $l) && !str_contains($l, 'mail') && !str_contains($l, 'Development Server'));
    @unlink($log);
    $db->query("DROP DATABASE IF EXISTS {$name}");
    $db->query("DROP USER IF EXISTS 'edtech_features'@'127.0.0.1'");
}
foreach (array_slice(array_unique($errors), 0, 15) as $line) {
    echo 'LOG: ' . trim(substr($line, 0, 400)) . "\n";
}
echo $failed || $errors ? "Feature checks failed.\n" : "All feature checks passed.\n";
exit($failed || $errors ? 1 : 0);
