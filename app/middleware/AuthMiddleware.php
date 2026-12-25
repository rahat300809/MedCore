<?php
/**
 * MedCore Authentication Middleware
 * Role-based access control for all portals
 */

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../services/AuditService.php';

/**
 * Stable signing secret for stateless cross-Lambda session continuity on Vercel
 */
function mc_auth_secret(): string {
    static $secret = null;
    if ($secret !== null) return $secret;

    $seed = (string)getenv('MEDCORE_AUTH_SECRET');
    if ($seed === '' && !getenv('VERCEL')) {
        // Each installation gets its own random key, kept out of git and blocked from the web
        $file = dirname(__DIR__, 2) . '/storage/logs/.auth_secret';
        $seed = is_file($file) ? trim((string)file_get_contents($file)) : '';
        if (strlen($seed) < 32) {
            $seed = bin2hex(random_bytes(32));
            if (!is_dir(dirname($file))) @mkdir(dirname($file), 0755, true);
            if (@file_put_contents($file, $seed, LOCK_EX) === false) $seed = '';
        }
    }
    if ($seed === '') {
        $seed = getenv('OPENROUTER_API_KEY') . '|' . getenv('GROQ_API_KEY') . '|' . getenv('DB_PASS') . '|' . getenv('DB_PASSWORD');
        error_log('MedCore: set MEDCORE_AUTH_SECRET. Sign-in cookies are signed with a weak key until you do.');
    }
    return $secret = hash('sha256', 'medcore_ctx_v1|' . SESSION_NAME . '|' . $seed . '|' . __DIR__);
}

function mc_is_https(): bool {
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https')
        || (isset($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443)
        || !empty(getenv('VERCEL'));
}

function mc_b64url_encode(string $data): string {
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function mc_b64url_decode(string $data): string {
    $pad = strlen($data) % 4;
    if ($pad) {
        $data .= str_repeat('=', 4 - $pad);
    }
    return (string)base64_decode(strtr($data, '-_', '+/'), true);
}

/**
 * Persist signed auth context cookie so Vercel serverless Lambdas never lose login state
 */
function mc_persist_auth_cookie(): void {
    if (headers_sent() || empty($_SESSION['user_id']) || empty($_SESSION['role'])) {
        return;
    }
    $keys = [
        'user_id', 'role', 'name', 'email',
        'patient_id', 'patient_uid',
        'doctor_id', 'hospital_id', 'hospital_name', 'hospital_uid', 'department_id',
        'lab_id', 'lab_uid', 'lab_name'
    ];
    $payload = ['exp' => time() + SESSION_LIFETIME];
    foreach ($keys as $k) {
        if (isset($_SESSION[$k]) && $_SESSION[$k] !== null && $_SESSION[$k] !== '') {
            $payload[$k] = $_SESSION[$k];
        }
    }
    $encoded = mc_b64url_encode((string)json_encode($payload, JSON_UNESCAPED_UNICODE));
    $sig = hash_hmac('sha256', $encoded, mc_auth_secret());
    $token = $encoded . '.' . $sig;
    setcookie('medcore_ctx', $token, [
        'expires'  => time() + SESSION_LIFETIME,
        'path'     => '/',
        'secure'   => mc_is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    $_COOKIE['medcore_ctx'] = $token;
}

function mc_clear_auth_cookie(): void {
    if (!headers_sent()) {
        setcookie('medcore_ctx', '', [
            'expires'  => time() - 3600,
            'path'     => '/',
            'secure'   => mc_is_https(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }
    unset($_COOKIE['medcore_ctx']);
}

function mc_restore_session_from_cookie(): void {
    if (!empty($_SESSION['user_id']) && !empty($_SESSION['role'])) {
        return;
    }
    $raw = $_COOKIE['medcore_ctx'] ?? '';
    if (!is_string($raw) || strpos($raw, '.') === false) {
        return;
    }
    [$encoded, $sig] = explode('.', $raw, 2);
    $expected = hash_hmac('sha256', $encoded, mc_auth_secret());
    if (!hash_equals($expected, $sig)) {
        return;
    }
    $data = json_decode(mc_b64url_decode($encoded), true);
    if (!is_array($data) || empty($data['user_id']) || empty($data['role'])) {
        return;
    }
    if ((int)($data['exp'] ?? 0) < time()) {
        mc_clear_auth_cookie();
        return;
    }
    foreach ($data as $k => $v) {
        if ($k !== 'exp') {
            $_SESSION[$k] = $v;
        }
    }
}

/**
 * On Vercel every instance has its own disk, so a PHP session saved by one is missing on the next.
 * There, the session travels in an encrypted cookie instead.
 */
const MC_SESSION_COOKIE = 'medcore_state';

function mc_load_session_cookie(): void {
    $_SESSION = []; // a file left on this instance may belong to a signed-out session
    $raw = $_COOKIE[MC_SESSION_COOKIE] ?? '';
    if (!is_string($raw) || $raw === '') return;
    $bin = mc_b64url_decode($raw);
    if (strlen($bin) < 29) return;
    $json = openssl_decrypt(substr($bin, 28), 'aes-256-gcm', hash('sha256', 'state|' . mc_auth_secret(), true), OPENSSL_RAW_DATA, substr($bin, 0, 12), substr($bin, 12, 16));
    if ($json === false) return;
    $data = json_decode((string)@gzinflate($json), true);
    if (!is_array($data) || ($data['exp'] ?? 0) < time() || !is_array($data['s'] ?? null)) return;
    $_SESSION = $data['s'];
}

function mc_save_session_cookie(): void {
    if (defined('MC_READ_ONLY_REQUEST')) return; // background checks must not overwrite a newer session
    $value = '';
    if (!empty($_SESSION)) {
        $keep = $_SESSION;
        do {
            $iv = random_bytes(12);
            $tag = '';
            $plain = gzdeflate((string)json_encode(['exp' => time() + SESSION_LIFETIME, 's' => $keep], JSON_UNESCAPED_UNICODE));
            $enc = openssl_encrypt($plain, 'aes-256-gcm', hash('sha256', 'state|' . mc_auth_secret(), true), OPENSSL_RAW_DATA, $iv, $tag);
            $value = mc_b64url_encode($iv . $tag . $enc);
            if (strlen($value) <= 3600) break;
            // Browsers drop cookies over 4 KB: leave out the largest entry and try again
            $sizes = array_map(static fn($v) => strlen((string)json_encode($v)), $keep);
            arsort($sizes);
            $drop = array_key_first($sizes);
            error_log('MedCore: session value "' . $drop . '" is too large for the session cookie.');
            unset($keep[$drop]);
        } while ($keep);
    }
    if ($value === '' && empty($_COOKIE[MC_SESSION_COOKIE])) return;
    setcookie(MC_SESSION_COOKIE, $value, [
        'expires'  => $value === '' ? time() - 3600 : time() + SESSION_LIFETIME,
        'path'     => '/',
        'secure'   => mc_is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

/**
 * Initialize session securely
 */
function initSession(): void {
    if (session_status() === PHP_SESSION_NONE) {
        $tempDir = sys_get_temp_dir();
        if ($tempDir && is_dir($tempDir) && is_writable($tempDir)) {
            @session_save_path($tempDir);
        }
        session_name(SESSION_NAME);
        session_set_cookie_params([
            'lifetime' => SESSION_LIFETIME,
            'path'     => '/',
            'secure'   => mc_is_https(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        @session_start();
        if (getenv('VERCEL')) {
            ob_start();
            mc_load_session_cookie();
            header_register_callback('mc_save_session_cookie');
        }
    }
    mc_restore_session_from_cookie();
}

/**
 * Require authentication as a specific role
 * Redirects to appropriate login if not authenticated
 */
/**
 * Map session role → URL section prefix (/patient, /doctor, …)
 */
function mc_role_section(string $role): string {
    return match ($role) {
        'PATIENT' => 'patient',
        'DOCTOR' => 'doctor',
        'HOSPITAL_ADMIN' => 'hospital',
        'LABORATORY' => 'lab',
        'SYSTEM_ADMIN' => 'admin',
        default => '',
    };
}

/**
 * Home dashboard URL for a role (single-link portal entry).
 */
function mc_role_home(string $role): string {
    $section = mc_role_section($role);
    return $section !== '' ? (APP_URL . '/' . $section . '/dashboard.php') : (APP_URL . '/');
}

/**
 * Enforce that a logged-in role only uses its own /section/* URLs.
 */
function mc_enforce_portal_section(string $role): void {
    $expected = mc_role_section($role);
    if ($expected === '') {
        return;
    }
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
    $path = preg_replace('#^/medcore#', '', $path) ?: '/';
    $segments = array_values(array_filter(explode('/', trim($path, '/'))));
    $first = strtolower($segments[0] ?? '');

    // Shared public/API paths stay allowed (ICE, booking, assets, APIs)
    $shared = ['api', 'assets', 'emergency.php', 'book-doctor.php', 'audio-transcribe.php', 'app', 'public', 'docs.php', 'security.php', 'role-selection.php', 'index.php', ''];
    if ($first === '' || in_array($first, $shared, true) || str_ends_with($first, '.php') && !in_array($first, ['patient', 'doctor', 'hospital', 'lab', 'admin'], true)) {
        // If first segment is another portal folder, block
    }
    $portalRoots = ['patient', 'doctor', 'hospital', 'lab', 'admin'];
    if (in_array($first, $portalRoots, true) && $first !== $expected) {
        header('Location: ' . mc_role_home($role));
        exit;
    }
}

function requireAuth(string $role): void {
    initSession();

    if (!isset($_SESSION['user_id']) || !isset($_SESSION['role'])) {
        AuditService::log(AuditService::UNAUTHORIZED_ACCESS, [
            'metadata' => ['required_role' => $role, 'url' => $_SERVER['REQUEST_URI'] ?? '']
        ]);
        redirectToLogin($role);
    }

    if ($_SESSION['role'] !== $role) {
        AuditService::log(AuditService::UNAUTHORIZED_ACCESS, [
            'user_id' => $_SESSION['user_id'],
            'metadata' => ['required_role' => $role, 'actual_role' => $_SESSION['role']]
        ]);
        // Wrong portal link → send them to THEIR section, not a generic 403 wall
        header('Location: ' . mc_role_home((string)$_SESSION['role']));
        exit;
    }

    mc_enforce_portal_section($role);
}

/**
 * Require doctor to have active hospital context
 * CRITICAL: Called on every doctor portal page
 */
function requireDoctorHospitalContext(): void {
    requireAuth('DOCTOR');

    if (!isset($_SESSION['doctor_id']) || !isset($_SESSION['hospital_id'])) {
        mc_clear_auth_cookie();
        $_SESSION = [];
        session_destroy();
        header('Location: ' . APP_URL . '/doctor/select-hospital.php');
        exit;
    }

    $db = getDB();
    $stmt = $db->prepare("
        SELECT dh.id FROM doctor_hospitals dh
        JOIN doctors d ON dh.doctor_id = d.id
        JOIN hospitals h ON dh.hospital_id = h.id
        WHERE dh.doctor_id = ?
          AND dh.hospital_id = ?
          AND dh.status = 'APPROVED'
          AND d.verification_status = 'VERIFIED'
          AND h.verification_status = 'VERIFIED'
        LIMIT 1
    ");
    $stmt->execute([$_SESSION['doctor_id'], $_SESSION['hospital_id']]);

    if (!$stmt->fetch()) {
        // Affiliation no longer valid — force re-authentication
        mc_clear_auth_cookie();
        $_SESSION = [];
        session_destroy();
        header('Location: ' . APP_URL . '/doctor/select-hospital.php?error=affiliation_revoked');
        exit;
    }
}

/**
 * Require laboratory to have active hospital affiliation context
 * Called on every lab portal page
 */
function requireLabContext(): void {
    requireAuth('LABORATORY');

    if (!isset($_SESSION['lab_id']) || !isset($_SESSION['hospital_id'])) {
        mc_clear_auth_cookie();
        $_SESSION = [];
        session_destroy();
        header('Location: ' . APP_URL . '/lab/login.php');
        exit;
    }

    $db = getDB();
    $stmt = $db->prepare("
        SELECT hl.id FROM hospital_laboratories hl
        JOIN laboratories l ON hl.laboratory_id = l.id
        JOIN hospitals h ON hl.hospital_id = h.id
        WHERE hl.laboratory_id = ?
          AND hl.hospital_id = ?
          AND hl.status = 'APPROVED'
          AND l.verification_status = 'VERIFIED'
          AND h.verification_status = 'VERIFIED'
        LIMIT 1
    ");
    $stmt->execute([$_SESSION['lab_id'], $_SESSION['hospital_id']]);

    if (!$stmt->fetch()) {
        mc_clear_auth_cookie();
        $_SESSION = [];
        session_destroy();
        header('Location: ' . APP_URL . '/lab/login.php?error=affiliation_revoked');
        exit;
    }
}

/**
 * Require valid patient ownership
 * Patient can only access their own records
 */
function requirePatientOwnership(int $patientId): void {
    requireAuth('PATIENT');

    if (!isset($_SESSION['patient_id']) || (int)$_SESSION['patient_id'] !== $patientId) {
        http_response_code(403);
        include __DIR__ . '/../../errors/403.php';
        exit;
    }
}

/**
 * Require valid doctor access session for a specific patient
 * Checks active access_session with time validity
 */
function requireDoctorAccessSession(int $patientId): array {
    requireDoctorHospitalContext();

    $db = getDB();
    $stmt = $db->prepare("
        SELECT * FROM access_sessions
        WHERE doctor_id = ?
          AND patient_id = ?
          AND hospital_id = ?
          AND status = 'ACTIVE'
          AND expires_at > NOW()
        ORDER BY started_at DESC
        LIMIT 1
    ");
    $stmt->execute([$_SESSION['doctor_id'], $patientId, $_SESSION['hospital_id']]);
    $session = $stmt->fetch();

    if (!$session) {
        header('Location: ' . APP_URL . '/doctor/patient-search.php?error=no_access&patient=' . $patientId);
        exit;
    }

    return $session;
}

/**
 * Generate CSRF token
 */
function generateCsrfToken(): string {
    initSession();
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/**
 * Output CSRF hidden input HTML
 */
function csrfField(): string {
    return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(generateCsrfToken()) . '">';
}

/**
 * Validate CSRF token
 */
function validateCsrf(): void {
    initSession();
    if (!isset($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'] ?? '', $_POST['csrf_token'])) {
        http_response_code(419);
        $isAjax = (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest')
            || str_contains(strtolower($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json');
        if ($isAjax) {
            header('Content-Type: application/json; charset=utf-8');
            die(json_encode(['error' => 'CSRF token mismatch. Please refresh and try again.']));
        }
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        $back = htmlspecialchars($_SERVER['REQUEST_URI'] ?? (APP_URL . '/'));
        die('<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Session Expired — MedCore</title><style>body{font-family:system-ui,sans-serif;background:#f8fafc;color:#0f172a;display:grid;place-items:center;min-height:100vh;margin:0;padding:1rem}.card{background:#fff;border:1px solid #e2e8f0;border-radius:16px;padding:2rem;max-width:440px;text-align:center;box-shadow:0 12px 30px rgba(15,23,42,.08)}a{display:inline-block;margin-top:1rem;padding:.65rem 1.25rem;background:#0f766e;color:#fff;text-decoration:none;border-radius:10px;font-weight:700}</style></head><body><div class="card"><h2>Session refreshed</h2><p style="color:#475569">Your form session expired before submission. Please reload the page and try again.</p><a href="' . $back . '">Reload &amp; try again</a></div></body></html>');
    }
    // Regenerate token after use
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

/**
 * Redirect based on role
 */
function redirectToLogin(string $role): void {
    $routes = [
        'PATIENT'       => APP_URL . '/patient/login.php',
        'DOCTOR'        => APP_URL . '/doctor/select-hospital.php',
        'HOSPITAL_ADMIN'=> APP_URL . '/hospital/login.php',
        'SYSTEM_ADMIN'  => APP_URL . '/admin/login.php',
        'LABORATORY'    => APP_URL . '/lab/login.php',
    ];
    header('Location: ' . ($routes[$role] ?? APP_URL . '/role-selection.php'));
    exit;
}

/**
 * Logout the current user
 */
function logout(): void {
    initSession();
    $userId = $_SESSION['user_id'] ?? null;
    $role   = $_SESSION['role'] ?? '';
    AuditService::log(AuditService::LOGOUT, ['user_id' => $userId]);
    mc_clear_auth_cookie();
    session_unset();
    session_destroy();

    $roleHomes = [
        'PATIENT'        => '/patient?logged_out=1',
        'DOCTOR'         => '/doctor?logged_out=1',
        'HOSPITAL_ADMIN' => '/hospital?logged_out=1',
        'LABORATORY'     => '/lab?logged_out=1',
        'SYSTEM_ADMIN'   => '/admin?logged_out=1',
    ];
    $dest = $roleHomes[$role] ?? '/?logged_out=1';
    header('Location: ' . APP_URL . $dest);
    exit;
}

/**
 * Check if user is logged in as specific role (no redirect)
 */
function isLoggedIn(string $role): bool {
    initSession();
    return isset($_SESSION['user_id']) && isset($_SESSION['role']) && $_SESSION['role'] === $role;
}
