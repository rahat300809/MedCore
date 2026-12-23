<?php
require_once __DIR__ . '/../app/config/app.php';
require_once __DIR__ . '/../app/config/database.php';
require_once __DIR__ . '/../app/middleware/AuthMiddleware.php';
require_once __DIR__ . '/../app/services/AuditService.php';
require_once __DIR__ . '/../app/services/LabCatalogService.php';
require_once __DIR__ . '/../app/views/media.php';

initSession();

if (isLoggedIn('LABORATORY') && isset($_SESSION['lab_id']) && !isset($_GET['switch'])) {
    header('Location: ' . APP_URL . '/lab/dashboard.php');
    exit;
}

$db = getDB();
LabCatalogService::ensureSchema($db);

if (!empty($_GET['hospital_id'])) {
    $hid = (int)$_GET['hospital_id'];
    $stH = $db->prepare("SELECT id, name FROM hospitals WHERE id = ? AND verification_status = 'VERIFIED' LIMIT 1");
    $stH->execute([$hid]);
    if ($hRow = $stH->fetch()) {
        $_SESSION['selected_lab_hospital_id'] = (int)$hRow['id'];
        $_SESSION['selected_lab_hospital_name'] = $hRow['name'];
    }
}

$selectedHospitalId = (int)($_SESSION['selected_lab_hospital_id'] ?? 0);
$selectedHospitalName = (string)($_SESSION['selected_lab_hospital_name'] ?? '');
if ($selectedHospitalId <= 0) {
    header('Location: ' . APP_URL . '/lab/select-hospital.php');
    exit;
}

$stHospitalLabs = $db->prepare("
    SELECT l.id, l.lab_uid, l.name, u.email
    FROM hospital_laboratories hl
    JOIN laboratories l ON l.id = hl.laboratory_id
    JOIN users u ON u.id = l.user_id
    WHERE hl.hospital_id = ? AND hl.status = 'APPROVED' AND l.verification_status = 'VERIFIED'
    ORDER BY l.id ASC
");
$stHospitalLabs->execute([$selectedHospitalId]);
$hospitalLabs = $stHospitalLabs->fetchAll(PDO::FETCH_ASSOC);

$error = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['login'])) {
    validateCsrf();
    $email    = trim($_POST['email'] ?? '');
    $password = trim($_POST['password'] ?? '');

    if (empty($email) || empty($password)) {
        $error = 'Please enter your email and password.';
    } else {
        $db = getDB();
        $stmt = $db->prepare("
            SELECT u.*, l.id AS lab_id, l.name AS lab_name, l.lab_uid,
                   l.verification_status AS lab_status
            FROM users u
            JOIN laboratories l ON l.user_id = u.id
            WHERE u.email = ? AND u.role = 'LABORATORY'
            LIMIT 1
        ");
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        if (!$user || !password_verify($password, $user['password_hash'])) {
            AuditService::log(AuditService::FAILED_LOGIN, [
                'metadata' => ['email' => $email, 'role' => 'LABORATORY']
            ]);
            $error = 'Invalid email or password.';
        } elseif ($user['status'] !== 'ACTIVE') {
            $error = 'Your account is ' . strtolower($user['status']) . '. Contact support.';
        } elseif ($user['lab_status'] !== 'VERIFIED') {
            $error = 'Your laboratory is pending verification by the system administrator.';
        } else {
            $stmtHosp = $db->prepare("
                SELECT hl.*, h.name AS hospital_name, h.hospital_uid
                FROM hospital_laboratories hl
                JOIN hospitals h ON hl.hospital_id = h.id
                WHERE hl.laboratory_id = ? AND hl.hospital_id = ? AND hl.status = 'APPROVED'
                LIMIT 1
            ");
            $stmtHosp->execute([$user['lab_id'], $selectedHospitalId]);
            $affiliation = $stmtHosp->fetch();

            if (!$affiliation) {
                $error = 'This lab account is not affiliated with ' . htmlspecialchars($selectedHospitalName) . '. Switch hospital or use a lab under this hospital.';
            } else {
                session_regenerate_id(true);
                $_SESSION['user_id']       = $user['id'];
                $_SESSION['role']          = 'LABORATORY';
                $_SESSION['lab_id']        = $user['lab_id'];
                $_SESSION['lab_uid']       = $user['lab_uid'];
                $_SESSION['lab_name']      = $user['lab_name'];
                $_SESSION['hospital_id']   = $affiliation['hospital_id'];
                $_SESSION['hospital_name'] = $affiliation['hospital_name'];
                $_SESSION['name']          = $user['lab_name'];
                mc_persist_auth_cookie();

                $db->prepare("UPDATE users SET last_login_at = NOW() WHERE id = ?")->execute([$user['id']]);

                AuditService::log(AuditService::LOGIN, [
                    'user_id'     => $user['id'],
                    'hospital_id' => $affiliation['hospital_id'],
                    'metadata'    => ['role' => 'LABORATORY', 'lab_uid' => $user['lab_uid']],
                ]);

                header('Location: ' . APP_URL . '/lab/dashboard.php');
                exit;
            }
        }
    }
}

$firstLab = $hospitalLabs[0] ?? null;
$csrf = generateCsrfToken();
$loginTitle = $selectedHospitalName . ' — Lab sign in';
$loginTitleBn = 'ল্যাব লগইন';
$loginImage = MC_IMG_LAB;
$demoEmail = $firstLab ? $firstLab['email'] : 'lab@apexdiagnostics.com';
$demoPass = 'Demo123!';
$demoNote = $firstLab ? ($firstLab['name'] . ' · ' . $firstLab['lab_uid']) : 'Hospital Lab';
$registerUrl = APP_URL . '/lab/register.php';
$backUrl = APP_URL . '/lab/select-hospital.php?switch=1';
$backLabel = '← Change hospital';

ob_start();
?>
<p style="margin:.75rem 0 .5rem;font-size:.85rem;color:var(--muted)">
  Hospital: <strong><?= htmlspecialchars($selectedHospitalName) ?></strong> · Step 2 of 2
</p>
<?php if (!empty($hospitalLabs)): ?>
  <div style="display:grid;gap:.35rem;margin-bottom:.75rem">
    <?php foreach ($hospitalLabs as $hl): ?>
      <button type="button" onclick="mcFillDemo('<?= htmlspecialchars($hl['email']) ?>','Demo123!')" class="mc-btn mc-btn-secondary mc-btn-sm" style="justify-content:space-between;text-align:left">
        <span><strong><?= htmlspecialchars($hl['name']) ?></strong> <span class="mc-mono" style="font-size:.75rem;color:var(--muted)">(<?= htmlspecialchars($hl['email']) ?>)</span></span>
        <span style="font-size:.75rem;color:var(--accent)">Fill demo</span>
      </button>
    <?php endforeach; ?>
  </div>
<?php endif; ?>
<form method="POST" id="login-form">
  <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
  <input type="hidden" name="login" value="1">

  <label class="mc-field">
    <span>Lab email</span>
    <input id="email" name="email" type="email" required autocomplete="email" value="<?= htmlspecialchars($_POST['email'] ?? '') ?>">
  </label>

  <label class="mc-field">
    <span>Password</span>
    <input id="password" name="password" type="password" required autocomplete="current-password">
  </label>

  <button type="submit" class="mc-btn mc-btn-primary mc-btn-lg mc-btn-block" style="margin-top:1.1rem">Sign in to <?= htmlspecialchars($selectedHospitalName) ?> Lab</button>
</form>
<?php
$loginFormHtml = ob_get_clean();
require __DIR__ . '/../app/views/auth/login_shell.php';
