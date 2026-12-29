<?php
// Buffer output so header()/redirects work even after HTML has been emitted
ob_start();
/**
 * UnitHR - Front Controller (OpenFrame pattern)
 * Loads config, DB, helpers, auth, routes, then either the login page or
 * the requested module inside the shared header/footer layout.
 */

require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/helpers.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/routes.php';

// Front-controller entry marker: modules check this to prevent direct access.
if (!defined('UNITHR_ENTRY')) {
    define('UNITHR_ENTRY', true);
}

// Nested output buffer: adds the CSRF token to every rendered POST form so
// existing forms need no per-form changes. Binary exports are passed through.
ob_start('uhr_csrf_inject');

// CSRF gate for POST requests (the API and installer are separate entry points).
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !csrf_verify()) {
    http_response_code(403);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><html lang="' . htmlspecialchars(lang()) . '" dir="' . dir_attr() . '"><head><meta charset="UTF-8"><title>UnitHR</title></head>'
        . '<body style="font-family:sans-serif;text-align:center;padding:60px">'
        . '<h2>403</h2>'
        . '<p>انتهت صلاحية الجلسة أو أن الطلب غير موثوق. أعد تحميل الصفحة وحاول مرة أخرى.</p>'
        . '<p>Your session expired or the request was not trusted. Reload the page and try again.</p>'
        . '<p><a href="./">UnitHR</a></p></body></html>';
    exit;
}

// CSRF for legacy mutating GET links (?a=del, ?a=toggle, ...): require a
// same-origin request so another site cannot trigger them.
if ($_SERVER['REQUEST_METHOD'] === 'GET' && uhr_is_mutating_get($_GET['a'] ?? '') && !uhr_same_origin_request()) {
    http_response_code(403);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><html><head><meta charset="UTF-8"><title>UnitHR</title></head>'
        . '<body style="font-family:sans-serif;text-align:center;padding:60px">'
        . '<h2>403</h2><p>Cross-site request blocked. / تم حظر طلب من موقع آخر.</p>'
        . '<p><a href="./">UnitHR</a></p></body></html>';
    exit;
}

// Handle language switch
if (!empty($_GET['lang'])) {
    $_SESSION[UHR_SESSION_KEY]['lang'] = in_array($_GET['lang'], ['ar', 'en']) ? $_GET['lang'] : 'ar';
    header('Location: ' . (isset($_GET['module']) ? '?module=' . urlencode($_GET['module']) : './'));
    exit;
}

// Handle devtool toggle (admin only)
if (isset($_GET['toggle_devtool'])) {
    require_login();
    $u = current_user();
    if (is_superadmin() || !empty($u['is_admin'])) {
        $_SESSION[UHR_SESSION_KEY]['devtool_disabled'] = empty($_SESSION[UHR_SESSION_KEY]['devtool_disabled']) ? 1 : 0;
    }
    $redirect = './';
    if (isset($_GET['module'])) $redirect .= '?module=' . urlencode($_GET['module']);
    header('Location: ' . $redirect);
    exit;
}

// Handle actions
$action = $_GET['action'] ?? '';
if ($action === 'login') {
    if (is_logged_in()) {
        header('Location: ?module=home');
        exit;
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $res = attempt_login($_POST['login'] ?? '', $_POST['password'] ?? '', $_POST['otp'] ?? '');
        if ($res['ok']) {
            $_SESSION[UHR_SESSION_KEY]['otp_verified'] = 1;
            // Redirect employees to ESS, admins to dashboard
            $redirectModule = is_app_staff() ? '' : 'ess';
            if ($redirectModule) {
                header('Location: ?module=' . $redirectModule);
            } else {
                header('Location: ./');
            }
            exit;
        }
        if (!empty($res['otp_required'])) {
            $_SESSION[UHR_SESSION_KEY]['login_error'] = $res['error'];
            $_SESSION[UHR_SESSION_KEY]['otp_required'] = 1;
            header('Location: ?action=login');
            exit;
        }
        // OTP pending - redirect to OTP verification page (second step)
        if (!empty($res['otp_pending'])) {
            header('Location: ?action=verify-otp');
            exit;
        }
        $_SESSION[UHR_SESSION_KEY]['login_error'] = $res['error'];
        header('Location: ?action=login');
        exit;
    }
    include __DIR__ . '/includes/header.php';
    include __DIR__ . '/includes/login.php';
    include __DIR__ . '/includes/footer.php';
    exit;
}

// Change Password: the self-service form now lives in the My Profile
// module so password, email and API-token settings share one page.
if ($action === 'change-password') {
    require_login();
    header('Location: ?module=userprofile#profile-password');
    exit;
}

// OTP verification page (second step of login)
if ($action === 'verify-otp') {
    if (empty($_SESSION[UHR_SESSION_KEY]['otp_pending'])) {
        header('Location: ?action=login');
        exit;
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $code = trim($_POST['otp_code'] ?? '');
        $result = verify_otp_login($code);
        if ($result['ok']) {
            $redirectModule = is_app_staff() ? '' : 'ess';
            if ($redirectModule) {
                header('Location: ?module=' . $redirectModule);
            } else {
                header('Location: ./');
            }
            exit;
        }
        $_SESSION[UHR_SESSION_KEY]['login_error'] = $result['error'];
        header('Location: ?action=login');
        exit;
    }
    include __DIR__ . '/includes/header.php';
    ?>
    <div class="row justify-content-center">
        <div class="col-md-6 col-lg-5">
            <div class="card shadow">
                <div class="card-body p-4">
                    <div class="text-center mb-4">
                        <h2 class="card-title"><i class="bi bi-shield-lock me-2"></i><?= lang() === 'ar' ? 'التحقق من رمز OTP' : 'OTP Verification' ?></h2>
                    </div>
                    <p class="text-center text-muted"><?= lang() === 'ar' ? 'أدخل رمز التحقق من تطبيق المصادقة.' : 'Enter the verification code from your authenticator app.' ?></p>
                    <?php if ($flash = get_flash()): ?>
                    <div class="alert alert-<?= $flash['type'] === 'error' ? 'danger' : $flash['type'] ?>"><?= htmlspecialchars($flash['msg']) ?></div>
                    <?php endif; ?>
                    <form action="?action=verify-otp" method="post" novalidate>
                        <div class="mb-3">
                            <label class="form-label"><?= lang() === 'ar' ? 'رمز التحقق (6 أرقام)' : 'Verification Code (6 digits)' ?></label>
                            <input type="text" name="otp_code" class="form-control" maxlength="6" required autofocus>
                        </div>
                        <div class="d-grid gap-2">
                            <button type="submit" class="btn btn-primary btn-lg"><?= lang() === 'ar' ? 'تحقق' : 'Verify' ?></button>
                            <a href="?action=logout" class="btn btn-secondary"><?= lang() === 'ar' ? 'إلغاء' : 'Cancel' ?></a>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
    <?php
    include __DIR__ . '/includes/footer.php';
    exit;
}

if ($action === 'logout') {
    logout();
    exit;
}

// Legacy 'otp' action: redirect to login (OTP is verified at login time)
if ($action === 'otp') {
    header('Location: ?action=login');
    exit;
}

// OTP setup moved into the My Profile module (per-user opt-in).
if ($action === 'setup-otp') {
    require_login();
    header('Location: ?module=userprofile#profile-otp');
    exit;
}

// Employee Self-Service is open to employees (no admin login required);
// the ESS module is a self-contained page with its own layout.
if (current_module() === 'ess') {
    load_module('ess');
    exit;
}

// Require login for the application
require_login();

// Redirect employees (non-staff) to ESS if trying to access admin modules
// (notifications is available to employees: it is their personal inbox).
if (!is_app_staff() && !in_array(current_module(), ['ess', 'notifications', 'attpermissions', 'userprofile'], true)) {
    header('Location: ?module=ess');
    exit;
}

// Permission gate: non-admin users may only open modules they have view
// permission for (admins / superadmins have full access). Modules that are
// always available to signed-in users (dashboard, ESS, personal inbox,
// attendance self-service) bypass this check.
$alwaysVisibleModules = ['home', 'ess', 'notifications', 'attpermissions', 'userprofile'];
if (!is_superadmin() && !(current_user() && !empty(current_user()['is_admin']))) {
    $cm = current_module();
    if (!in_array($cm, $alwaysVisibleModules, true) && !user_can($cm, 'view')) {
        set_flash('error', 'You do not have permission to access this module.');
        header('Location: ?module=home');
        exit;
    }
}

// Disabled modules are hidden from the menu; also block direct URLs.
// "home" is never blocked here, otherwise a disabled dashboard would loop.
// System modules (info.php 'system' => true) cannot be disabled.
$cm = current_module();
if ($cm !== 'home') {
    $cmInfo = get_module($cm);
    if ($cmInfo !== null && empty($cmInfo['system']) && array_key_exists('enabled', $cmInfo) && empty($cmInfo['enabled'])) {
        set_flash('error', lang() === 'ar' ? 'هذه الوحدة معطلة.' : 'This module is disabled.');
        header('Location: ?module=home');
        exit;
    }
}

// Action-level authorization: a module view permission alone must not allow
// add/edit/delete actions. Self-service modules manage their own scoping.
$selfServiceModules = ['ess', 'notifications', 'attpermissions', 'userprofile', 'home'];
$actionName = strtolower((string)($_GET['a'] ?? ''));
$isPostRequest = $_SERVER['REQUEST_METHOD'] === 'POST';
if (($isPostRequest || $actionName !== '') && !in_array(current_module(), $selfServiceModules, true)) {
    $needed = null;
    if (preg_match('/^(add|.*_add)$/', $actionName)) {
        $needed = 'add';
    } elseif (preg_match('/^(edit|.*_edit)$/', $actionName)) {
        $needed = 'edit';
    } elseif (preg_match('/^(del|delete|omit|remove|.*_del|.*_delete|.*_omit)$/', $actionName)) {
        $needed = 'del';
    }
    $gateModule = current_module();
    if ($needed !== null) {
        $denied = !user_can($gateModule, $needed);
    } elseif ($isPostRequest) {
        // Custom mutation action: require at least one mutation permission.
        $denied = !user_can($gateModule, 'add') && !user_can($gateModule, 'edit')
            && !user_can($gateModule, 'del') && !user_can($gateModule, 'admin');
    } else {
        $denied = false;
    }
    if ($denied) {
        set_flash('error', lang() === 'ar' ? 'ليس لديك صلاحية لهذا الإجراء.' : 'You do not have permission for this action.');
        header('Location: ?module=home');
        exit;
    }
}

// OTP gate for admins & HR staff
require_otp();

// AJAX endpoints must not be wrapped in the layout
if (isset($_GET['a']) && in_array($_GET['a'], ['retire_dor', 'superior'], true)) {
    load_module(current_module());
    exit;
}

include __DIR__ . '/includes/header.php';
load_module(current_module());
?>
<button type="button" id="uhrScrollTop" class="btn btn-primary shadow uhr-scroll-top"
        aria-label="<?= lang() === 'ar' ? 'العودة إلى الأعلى' : 'Back to top' ?>"
        title="<?= lang() === 'ar' ? 'العودة إلى الأعلى' : 'Back to top' ?>">
    <i class="bi bi-arrow-up"></i>
</button>
<script>
(function () {
    var btn = document.getElementById('uhrScrollTop');
    if (!btn) return;
    var content = document.querySelector('.content-wrapper');
    function scrollTopValue() {
        return Math.max(window.pageYOffset || 0, content ? content.scrollTop : 0);
    }
    function updateButton() {
        btn.classList.toggle('show', scrollTopValue() > 240);
    }
    window.addEventListener('scroll', updateButton, { passive: true });
    if (content) content.addEventListener('scroll', updateButton, { passive: true });
    btn.addEventListener('click', function () {
        if (content) content.scrollTo({ top: 0, behavior: 'smooth' });
        window.scrollTo({ top: 0, behavior: 'smooth' });
    });
    updateButton();
})();
</script>
<?php
include __DIR__ . '/includes/footer.php';
