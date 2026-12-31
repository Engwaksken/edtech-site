<?php
declare(strict_types=1);

/** Admin sign-in accounts for people on the Staff page. */

/** Same people who may manage accounts on the Users page. */
function staff_can_manage_logins(mysqli $conn): bool
{
    return admin_is_super()
        || ms_current_role() === 'admin'
        || admin_can_manage_permissions($conn)
        || admin_has_permission($conn, 'users');
}

/** @return array<string,string> active role key => name */
function staff_login_roles(mysqli $conn): array
{
    $roles = [];
    $res = $conn->query("SELECT DISTINCT role_key, role_name FROM roles WHERE status = 'active' ORDER BY role_name, role_key");
    while ($res && ($row = $res->fetch_assoc())) {
        $key = (string)$row['role_key'];
        if ($key !== '' && (admin_is_super() || !staff_is_super_role($key))) {
            $roles[$key] = trim((string)$row['role_name']) ?: ucwords(str_replace(['-', '_'], ' ', $key));
        }
    }
    return $roles;
}

function staff_is_super_role(string $role): bool
{
    return in_array(auth_normalize_role($role), ['super-admin', 'superadmin', 'sup-admin', 'supper-admin', 'supperadmin'], true);
}

/**
 * Create or update the admin account of a staff member. Runs inside the
 * caller's transaction. An existing account keeps its active/inactive status,
 * which is managed on the Users page.
 *
 * @return array{ok:bool,message:string}
 */
function staff_sync_admin_user(mysqli $conn, array $d, int $staffId): array
{
    $fail = static fn(string $m): array => ['ok' => false, 'message' => $m];

    if (!staff_can_manage_logins($conn)) {
        return $fail('Your role is not allowed to manage login accounts.');
    }
    $email = trim((string)$d['email']);
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return $fail('A login account needs a valid email address, because the sign-in code is sent there.');
    }

    $hasStaffId = false;
    $res = $conn->query("SHOW COLUMNS FROM admin_users LIKE 'staff_id'");
    if ($res && $res->num_rows > 0) {
        $hasStaffId = true;
    }

    $user = null;
    if ($hasStaffId) {
        $stmt = $conn->prepare('SELECT id, username, email, role FROM admin_users WHERE staff_id = ? LIMIT 1');
        $stmt->bind_param('i', $staffId);
        $stmt->execute();
        $user = $stmt->get_result()->fetch_assoc() ?: null;
        $stmt->close();
    }
    $stmt = $conn->prepare('SELECT id, username, email, role FROM admin_users WHERE email = ? LIMIT 1');
    $stmt->bind_param('s', $email);
    $stmt->execute();
    $byEmail = $stmt->get_result()->fetch_assoc() ?: null;
    $stmt->close();
    if ($user && $byEmail && (int)$user['id'] !== (int)$byEmail['id']) {
        return $fail('Another login account already uses this email address.');
    }
    $user = $user ?: $byEmail;

    $role = trim((string)$d['login_role']);
    if ($user && $role !== (string)$user['role'] && auth_normalize_role($role) === auth_normalize_role((string)$user['role'])) {
        $role = (string)$user['role'];
    }
    $keepsRole = $user && $role === (string)$user['role'];
    if (!$keepsRole && !isset(staff_login_roles($conn)[$role])) {
        return $fail('Choose a valid admin role for the login account.');
    }
    if (!admin_is_super() && (staff_is_super_role($role) || ($user && staff_is_super_role((string)$user['role'])))) {
        return $fail('Only a super admin can change a super admin account.');
    }
    if ($user && !$keepsRole && (int)$user['id'] === (int)($_SESSION['admin_id'] ?? 0)) {
        return $fail('You cannot change your own role.');
    }

    $password = (string)$d['login_password'];
    if (!$user && $password === '') {
        return $fail('Enter a password for the new login account.');
    }
    if ($password !== '' && strlen($password) < 8) {
        return $fail('The login password must be at least 8 characters.');
    }

    $clean = static fn(string $v): string => substr((string)preg_replace('/[^a-z0-9_.\-]/', '', strtolower(trim($v))), 0, 50);
    $taken = static function (string $name) use ($conn, $user): bool {
        $uid = (int)($user['id'] ?? 0);
        $stmt = $conn->prepare('SELECT 1 FROM admin_users WHERE username = ? AND id <> ? LIMIT 1');
        $stmt->bind_param('si', $name, $uid);
        $stmt->execute();
        $found = $stmt->get_result()->num_rows > 0;
        $stmt->close();
        return $found;
    };
    $username = $clean((string)$d['username']);
    if ($username !== '') {
        if ($taken($username)) {
            return $fail('That username is already taken.');
        }
    } elseif ($user && (string)$user['username'] !== '') {
        $username = (string)$user['username'];
    } else {
        $base = $clean(strstr($email, '@', true) ?: '') ?: 'user';
        $username = $base;
        for ($i = 2; $taken($username); $i++) {
            $username = $base . $i;
        }
    }

    $name = (string)$d['full_name'];
    if ($user) {
        $sql = 'UPDATE admin_users SET full_name = ?, username = ?, email = ?, role = ?';
        $types = 'ssss';
        $params = [$name, $username, $email, $role];
        if ($password !== '') {
            $sql .= ', password = ?';
            $types .= 's';
            $params[] = password_hash($password, PASSWORD_BCRYPT);
        }
        if ($hasStaffId) {
            $sql .= ', staff_id = ?';
            $types .= 'i';
            $params[] = $staffId;
        }
        $stmt = $conn->prepare($sql . ' WHERE id = ?');
        $types .= 'i';
        $params[] = (int)$user['id'];
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $stmt->close();
        log_action((int)($_SESSION['admin_id'] ?? 0), 'Update staff login', 'admin_users', (int)$user['id'],
            'Role: ' . $role . ($password !== '' ? '; password reset' : ''));
        return ['ok' => true, 'message' => 'Staff member and login account saved. Username: ' . $username . '.'];
    }

    $col = $conn->query("SHOW COLUMNS FROM admin_users LIKE 'status'")->fetch_assoc();
    $status = str_contains(strtolower((string)($col['Type'] ?? '')), 'int') ? '1' : 'active';
    $hash = password_hash($password, PASSWORD_BCRYPT);
    $photo = (string)$d['photo'];
    $cols = 'full_name, username, email, password, role, photo, status';
    $types = 'sssssss';
    $params = [$name, $username, $email, $hash, $role, $photo, $status];
    if ($hasStaffId) {
        $cols .= ', staff_id';
        $types .= 'i';
        $params[] = $staffId;
    }
    $stmt = $conn->prepare("INSERT INTO admin_users ({$cols}) VALUES (" . implode(',', array_fill(0, count($params), '?')) . ')');
    $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $newId = (int)$stmt->insert_id;
    $stmt->close();
    log_action((int)($_SESSION['admin_id'] ?? 0), 'Create staff login', 'admin_users', $newId, 'Role: ' . $role);
    return ['ok' => true, 'message' => 'Staff member saved and login account created. Username: ' . $username . '. Give them the password in person or by phone.'];
}
