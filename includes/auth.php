<?php
/**
 * UnitHR - Authentication
 * Login with username/email + password. Admins & HR staff additionally require
 * a TOTP OTP from an offline authenticator.
 */

require_once __DIR__ . '/helpers.php';

function hash_password($plain) {
    return password_hash($plain, PASSWORD_DEFAULT);
}

function verify_password($plain, $stored) {
    if (!is_string($stored) || $stored === '') {
        return false;
    }
    // Only modern one-way hashes are accepted. The old reversible RC4
    // fallback was removed: it allowed password recovery from the database.
    return password_verify((string)$plain, $stored);
}

/**
 * Failed logins for this username/IP in the last 15 minutes (brute-force
 * protection). Failures are recorded in the access log.
 */
function login_failures($username) {
    $row = fetchRow("SELECT COUNT(*) AS c FROM " . table('accesslog') . "
        WHERE success = 0 AND login_time >= (NOW() - INTERVAL 15 MINUTE)
          AND (username = ? OR ip = ?)",
        [(string)$username, $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0']);
    return (int)($row['c'] ?? 0);
}

function log_login_failure($username, $reason = 'Failed login') {
    $now = date('Y-m-d H:i:s');
    q("INSERT INTO " . table('accesslog') . "
        (rguid, username, ip, useragent, login_time, success, reason, dtadded, omitted)
        VALUES (?,?,?,?,?,0,?,?,0)",
        [
            bin2hex(random_bytes(16)),
            mb_substr((string)$username, 0, 200),
            $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0',
            mb_substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 500),
            $now,
            $reason,
            $now,
        ]);
}

/**
 * Process a login attempt. Returns ['ok'=>true,'user'=>..] or ['ok'=>false,'error'=>..]
 */
function attempt_login($login, $password, $otp = '') {
    $pdo = db();
    if (!$pdo) {
        return ['ok' => false, 'error' => 'Database connection is not available. Configure MySQL and run install.'];
    }
    $login = trim($login);
    if ($login === '' || $password === '') {
        return ['ok' => false, 'error' => 'Please enter username/email and password.'];
    }
    if (login_failures($login) >= 10) {
        return ['ok' => false, 'error' => 'Too many failed attempts. Please try again later.'];
    }

    $stmt = $pdo->prepare("SELECT * FROM " . table('users') . " WHERE (username = ? OR email = ?) AND omitted = 0 LIMIT 1");
    $stmt->execute([$login, $login]);
    $user = $stmt->fetch();
    if (!$user) {
        log_login_failure($login, 'Failed login: unknown user');
        return ['ok' => false, 'error' => 'Invalid username/email or password.'];
    }

    if (!verify_password($password, $user['password'])) {
        log_login_failure($login, 'Failed login');
        return ['ok' => false, 'error' => 'Invalid username/email or password.'];
    }

    // Determine permissions record(s). A user may hold multiple permission
    // records (uhr_user_permissions); effective access is the OR-merge of all
    // selected records. Falls back to the legacy permissionid column.
    $perms = [];
    $isAdmin = !empty($user['is_admin']);
    $isSuper = !empty($user['is_superadmin']);
    $hrAdmin = 0;
    $hrUser = 0;
    $anyAdminPerm = 0;

    $junctionRows = fetchAll(
        "SELECT p.* FROM " . table('permissions') . " p
         JOIN " . table('user_permissions') . " up ON up.permission_id = p.id
         WHERE up.user_id = ? AND up.omitted = 0 AND p.omitted = 0
         ORDER BY p.id ASC",
        [(int)$user['id']]
    );
    if (empty($junctionRows) && !empty($user['permissionid'])) {
        // Legacy single permission: use it and backfill the junction table.
        $pStmt = $pdo->prepare("SELECT * FROM " . table('permissions') . " WHERE id = ? AND omitted = 0 LIMIT 1");
        $pStmt->execute([(int)$user['permissionid']]);
        $p = $pStmt->fetch();
        if ($p) {
            $junctionRows = [$p];
            q("INSERT INTO " . table('user_permissions') . "
                (rguid,user_id,permission_id,dtadded,addedbyid,addedby,addedbyname,addedbynamear,omitted)
                VALUES (?,?,?,NOW(),?,?,?,?,0)",
                [bin2hex(random_bytes(16)), (int)$user['id'], (int)$user['permissionid'], 1, 'System', 'System', 'System']);
        }
    }

    foreach ($junctionRows as $p) {
        $mod = $p['modulename'];
        $rec = [
            'isadmin' => !empty($p['isadmin']),
            'canadd'  => !empty($p['canadd']),
            'canedit' => !empty($p['canedit']),
            'candel'  => !empty($p['candel']),
        ];
        if (!isset($perms[$mod])) {
            $perms[$mod] = $rec;
        } else {
            $perms[$mod]['isadmin'] = $perms[$mod]['isadmin'] || $rec['isadmin'];
            $perms[$mod]['canadd']  = $perms[$mod]['canadd']  || $rec['canadd'];
            $perms[$mod]['canedit'] = $perms[$mod]['canedit'] || $rec['canedit'];
            $perms[$mod]['candel']  = $perms[$mod]['candel']  || $rec['candel'];
        }
        if (!empty($p['isadmin'])) $anyAdminPerm = 1;
        if (!empty($p['ishradmin'])) $hrAdmin = 1;
        if (!empty($p['ishruser']))  $hrUser = 1;
    }

    $isAdmin = $isAdmin || $isSuper || $anyAdminPerm;

    if ($isAdmin) {
        $perms['all_modules'] = true;
        $perms['_is_admin'] = 1;
        $perms['_is_superadmin'] = $isSuper ? 1 : 0;
        $perms['_is_hradmin'] = 1;
        $perms['_is_hruser'] = 1;
    } else {
        $perms['_is_admin'] = 0;
        $perms['_is_superadmin'] = 0;
        $perms['_is_hradmin'] = $hrAdmin;
        $perms['_is_hruser'] = $hrUser;
    }

    // OTP is optional per user: it is required at login only when the account
    // has OTP enabled AND a secret configured. Each user decides from My Profile.
    $needsOtp = !empty($user['otp_enabled']) && trim((string)($user['otp_secret'] ?? '')) !== '';

    if ($needsOtp) {
        // Password correct but OTP needed - store pending state, do NOT complete login yet
        $_SESSION[UHR_SESSION_KEY]['otp_pending'] = 1;
        $_SESSION[UHR_SESSION_KEY]['otp_pending_user'] = $user;
        $_SESSION[UHR_SESSION_KEY]['otp_pending_perms'] = $perms;
        $_SESSION[UHR_SESSION_KEY]['otp_pending_needsOtp'] = true;
        return ['ok' => false, 'otp_pending' => true, 'error' => ''];
    }

    // OTP not enabled for this account - complete login directly
    return complete_login($user, $perms, false);
}

/**
 * Complete the login process after password (and OTP if needed) verification.
 */
function complete_login($user, $perms, $needsOtp) {
    $pdo = db();
    $now = date('Y-m-d H:i:s');
    $isAdmin = !empty($user['is_admin']);
    $isSuper = !empty($user['is_superadmin']);

    $pdo->prepare("UPDATE " . table('users') . " SET lastedit = ?, lastlogin = ? WHERE id = ?")
        ->execute([$now, $now, (int)$user['id']]);
    $pdo->prepare("INSERT INTO " . table('accesslog') . "
        (rguid, username, ip, useragent, login_time, success, reason, dtadded, addedbyid, addedby, addedbyname, addedbynamear, lastedit, editedbyid, editedby, editedbyname, editedbynamear, omitted)
        VALUES (?,?,?,?,?,1,'Successful login',?,?,?,?,?,?,?,?,?,?,0)")
        ->execute([
            bin2hex(random_bytes(16)),
            $user['username'],
            $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0',
            $_SERVER['HTTP_USER_AGENT'] ?? '',
            $now,
            $now,
            (int)$user['id'],
            $user['username'],
            $user['addedbyname'] ?? $user['username'],
            $user['addedbynamear'] ?? $user['username'],
            $now,
            (int)$user['id'],
            $user['username'],
            $user['editedbyname'] ?? $user['username'],
            $user['editedbynamear'] ?? $user['username'],
        ]);

    $_SESSION[UHR_SESSION_KEY]['user_id'] = (int)$user['id'];
    $_SESSION[UHR_SESSION_KEY]['user'] = [
        'id' => (int)$user['id'],
        'username' => $user['username'],
        'username_ar' => $user['addedbynamear'] ?? $user['username'],
        'email' => $user['email'],
        'departmentid' => $user['departmentid'] ?? null,
        'departmentname' => $user['departmentname'] ?? '',
        'departmentnamear' => $user['departmentnamear'] ?? '',
        'permissionid' => $user['permissionid'] ?? null,
        'is_admin' => $isAdmin ? 1 : 0,
        'is_superadmin' => $isSuper ? 1 : 0,
        'is_hradmin' => !empty($perms['_is_hradmin']) ? 1 : 0,
        'is_hruser' => !empty($perms['_is_hruser']) ? 1 : 0,
        'otp_enabled' => !empty($user['otp_enabled']) ? 1 : 0,
    ];
    $_SESSION[UHR_SESSION_KEY]['user_permissions'] = $perms;
    // OTP, when enabled on the account, was already verified before this
    // point (verify_otp_login), so the session is fully authenticated here.
    $_SESSION[UHR_SESSION_KEY]['otp_verified'] = 1;

    // Clear pending state
    unset($_SESSION[UHR_SESSION_KEY]['otp_pending'], $_SESSION[UHR_SESSION_KEY]['otp_pending_user'], $_SESSION[UHR_SESSION_KEY]['otp_pending_perms'], $_SESSION[UHR_SESSION_KEY]['otp_pending_needsOtp']);

    return ['ok' => true, 'user' => $_SESSION[UHR_SESSION_KEY]['user']];
}

/**
 * Verify OTP for pending login. Returns ['ok'=>true] or ['ok'=>false, 'error'=>...].
 * On failure, logs the attempt and clears the session.
 */
function verify_otp_login($code) {
    if (empty($_SESSION[UHR_SESSION_KEY]['otp_pending']) || empty($_SESSION[UHR_SESSION_KEY]['otp_pending_user'])) {
        return ['ok' => false, 'error' => 'No pending login. Please start over.'];
    }

    $user = $_SESSION[UHR_SESSION_KEY]['otp_pending_user'];
    $perms = $_SESSION[UHR_SESSION_KEY]['otp_pending_perms'] ?? [];
    $needsOtp = !empty($_SESSION[UHR_SESSION_KEY]['otp_pending_needsOtp']);

    // Single-use codes: accept the code only for a time step newer than the
    // last one already used by this account (prevents replay within the window).
    $step = otp_verify_step($user['otp_secret'] ?? '', $code);
    $fresh = $step !== null
        ? fetchRow("SELECT otp_last_step FROM " . table('users') . " WHERE id = ? LIMIT 1", [(int)$user['id']])
        : null;
    if ($step !== null && $fresh && $step <= (int)($fresh['otp_last_step'] ?? 0)) {
        $step = null; // replayed code
    }

    if (empty($user['otp_secret']) || $step === null) {
        // OTP failed - log the attempt
        $pdo = db();
        $now = date('Y-m-d H:i:s');
        $pdo->prepare("INSERT INTO " . table('accesslog') . "
            (rguid, username, ip, useragent, login_time, success, reason, dtadded, addedbyid, addedby, addedbyname, addedbynamear, lastedit, editedbyid, editedby, editedbyname, editedbynamear, omitted)
            VALUES (?,?,?,?,?,0,'Failed OTP verification',?,?,?,?,?,?,?,?,?,?,0)")
            ->execute([
                bin2hex(random_bytes(16)),
                $user['username'],
                $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0',
                $_SERVER['HTTP_USER_AGENT'] ?? '',
                $now,
                $now,
                (int)$user['id'],
                $user['username'],
                $user['addedbyname'] ?? $user['username'],
                $user['addedbynamear'] ?? $user['username'],
                $now,
                (int)$user['id'],
                $user['username'],
                $user['editedbyname'] ?? $user['username'],
                $user['editedbynamear'] ?? $user['username'],
            ]);

        unset($_SESSION[UHR_SESSION_KEY]['otp_pending'], $_SESSION[UHR_SESSION_KEY]['otp_pending_user'], $_SESSION[UHR_SESSION_KEY]['otp_pending_perms'], $_SESSION[UHR_SESSION_KEY]['otp_pending_needsOtp']);
        return ['ok' => false, 'error' => 'Invalid OTP code. Please try again.'];
    }

    // OTP correct - remember the used time step, then complete login
    q("UPDATE " . table('users') . " SET otp_last_step = ? WHERE id = ?", [$step, (int)$user['id']]);
    return complete_login($user, $perms, $needsOtp);
}

function logout() {
    $u = current_user();
    if ($u && db_available()) {
        q("INSERT INTO " . table('accesslog') . "
            (rguid, username, ip, useragent, login_time, success, reason, dtadded, addedbyid, addedby, addedbyname, addedbynamear, lastedit, editedbyid, editedby, editedbyname, editedbynamear, omitted)
            VALUES (?,?,?,?,?,1,'Logout',?,?,?,?,?,?,?,?,?,?,0)",
            [
                bin2hex(random_bytes(16)),
                $u['username'],
                $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0',
                $_SERVER['HTTP_USER_AGENT'] ?? '',
                date('Y-m-d H:i:s'),
                date('Y-m-d H:i:s'),
                (int)$u['id'],
                $u['username'],
                $u['username_ar'],
                $u['username_ar'],
                date('Y-m-d H:i:s'),
                (int)$u['id'],
                $u['username'],
                $u['username_ar'],
                $u['username_ar'],
            ]);
    }
    // Clear only this application's namespace. One server may host several
    // OpenFrame apps that share a single PHP session; other apps must keep
    // working. session_regenerate_id(true) rotates the session id so nothing
    // of this app survives, while preserving the other apps' namespaces.
    unset($_SESSION[UHR_SESSION_KEY]);
    session_regenerate_id(true);
    header('Location: ./');
    exit;
}
