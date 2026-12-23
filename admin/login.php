<?php
require_once __DIR__ . '/../app/config/app.php';
require_once __DIR__ . '/../app/config/database.php';
require_once __DIR__ . '/../app/middleware/AuthMiddleware.php';
require_once __DIR__ . '/../app/services/AuditService.php';

initSession();

if (isLoggedIn('SYSTEM_ADMIN')) {
    header('Location: ' . APP_URL . '/admin/dashboard.php');
    exit;
}

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCsrf();

    $email    = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';

    if (empty($email) || empty($password)) {
        $error = 'Please enter your administrator email and password.';
    } else {
        $db = getDB();
        $stmt = $db->prepare("
            SELECT * FROM users
            WHERE email = ? AND role = 'SYSTEM_ADMIN'
            LIMIT 1
        ");
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        if ($user && password_verify($password, $user['password_hash'])) {
            if ($user['status'] !== 'ACTIVE') {
                $error = 'Admin account status is ' . htmlspecialchars($user['status']) . '. Access denied.';
            } else {
                $db->prepare("UPDATE users SET last_login_at = NOW() WHERE id = ?")->execute([$user['id']]);
                session_regenerate_id(true);
                $_SESSION['user_id'] = $user['id'];
                $_SESSION['role']    = 'SYSTEM_ADMIN';
                $_SESSION['email']   = $user['email'];
                $_SESSION['name']    = 'System Administrator';
                mc_persist_auth_cookie();

                AuditService::log(AuditService::LOGIN, [
                    'user_id'  => $user['id'],
                    'metadata' => ['portal' => 'admin_console', 'method' => 'password']
                ]);

                header('Location: ' . APP_URL . '/admin/dashboard.php');
                exit;
            }
        } else {
            $error = 'Invalid administrator credentials.';
            AuditService::log(AuditService::FAILED_LOGIN, [
                'metadata' => ['email' => $email, 'role' => 'SYSTEM_ADMIN', 'portal' => 'admin_console']
            ]);
        }
    }
}

$csrf = generateCsrfToken();

require_once __DIR__ . '/../app/views/media.php';
$loginTitle = 'Admin sign in';
$loginTitleBn = 'সিস্টেম অ্যাডমিন';
$loginImage = MC_IMG_HOSPITAL;
$demoEmail = 'admin@medcore.local';
$demoPass = 'Demo123!';
$backUrl = APP_URL . '/admin';
$backLabel = '← Admin portal';

ob_start();
?>
<form method="POST">
  <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
  <label class="mc-field">
    <span>Email</span>
    <input id="email" name="email" type="email" required autocomplete="email" value="<?= htmlspecialchars($_POST['email'] ?? '') ?>">
  </label>
  <label class="mc-field">
    <span>Password</span>
    <input id="password" name="password" type="password" required autocomplete="current-password">
  </label>
  <button type="submit" class="mc-btn mc-btn-primary mc-btn-lg mc-btn-block">Sign in</button>
  <button type="button" onclick="mcFillDemo('admin@medcore.local','Demo123!')" class="mc-btn mc-btn-secondary mc-btn-lg mc-btn-block" style="margin-top:.55rem">Use demo account</button>
</form>
<?php
$loginFormHtml = ob_get_clean();
require __DIR__ . '/../app/views/auth/login_shell.php';
