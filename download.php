<?php
/**
 * MedCore Secure File Download Controller
 * Streams a medical file only after checking that the signed-in user may see that record.
 *
 *   ?report_id=       lab_reports        (patient uploads and synced lab results)
 *   ?diag_id=         patient_diagnostics (hospital imaging)
 *   ?result_file_id=  lab_result_files   (files attached by a laboratory)
 */
require_once __DIR__ . '/app/config/app.php';
require_once __DIR__ . '/app/config/database.php';
require_once __DIR__ . '/app/middleware/AuthMiddleware.php';
require_once __DIR__ . '/app/services/AuditService.php';
require_once __DIR__ . '/app/services/LabCatalogService.php';

initSession();

function mc_download_fail(int $code): void {
    http_response_code($code);
    require __DIR__ . '/errors/' . $code . '.php';
    exit;
}

if (empty($_SESSION['user_id']) || empty($_SESSION['role'])) {
    mc_download_fail(403);
}

$db = getDB();
$record = null;

if (!empty($_GET['report_id'])) {
    $stmt = $db->prepare("SELECT patient_id, file_path, report_name AS label, uploaded_by, NULL AS hospital_id, NULL AS laboratory_id FROM lab_reports WHERE id = ?");
    $stmt->execute([(int)$_GET['report_id']]);
    $record = $stmt->fetch();
} elseif (!empty($_GET['diag_id'])) {
    $stmt = $db->prepare("SELECT patient_id, file_path, file_name AS label, verified_by AS uploaded_by, hospital_id, NULL AS laboratory_id FROM patient_diagnostics WHERE id = ?");
    $stmt->execute([(int)$_GET['diag_id']]);
    $record = $stmt->fetch();
} elseif (!empty($_GET['result_file_id'])) {
    LabCatalogService::ensureSchema($db);
    $stmt = $db->prepare("
        SELECT plo.patient_id, f.file_path, f.original_name AS label, f.file_base64, r.uploaded_by, plo.hospital_id, r.laboratory_id
        FROM lab_result_files f
        JOIN lab_test_results r ON r.id = f.lab_test_result_id
        JOIN lab_order_tests t ON t.id = r.lab_order_test_id
        JOIN prescription_lab_orders plo ON plo.id = t.lab_order_id
        WHERE f.id = ?
    ");
    $stmt->execute([(int)$_GET['result_file_id']]);
    $record = $stmt->fetch();
}

if (!$record || empty($record['file_path'])) {
    mc_download_fail(404);
}

$patientId = (int)$record['patient_id'];
$allowed = false;
switch ($_SESSION['role']) {
    case 'PATIENT':
        $allowed = (int)($_SESSION['patient_id'] ?? 0) === $patientId;
        break;
    case 'DOCTOR':
        $stmt = $db->prepare("SELECT id FROM access_sessions WHERE doctor_id = ? AND patient_id = ? AND hospital_id = ? AND status = 'ACTIVE' AND expires_at > NOW() LIMIT 1");
        $stmt->execute([(int)($_SESSION['doctor_id'] ?? 0), $patientId, (int)($_SESSION['hospital_id'] ?? 0)]);
        $allowed = (bool)$stmt->fetch();
        break;
    case 'HOSPITAL_ADMIN':
        $allowed = $record['hospital_id'] !== null && (int)$record['hospital_id'] === (int)($_SESSION['hospital_id'] ?? 0);
        break;
    case 'LABORATORY':
        $allowed = ($record['laboratory_id'] !== null && (int)$record['laboratory_id'] === (int)($_SESSION['lab_id'] ?? 0))
            || (int)$record['uploaded_by'] === (int)$_SESSION['user_id'];
        break;
}
if (!$allowed) {
    AuditService::log(AuditService::UNAUTHORIZED_ACCESS, [
        'user_id' => $_SESSION['user_id'], 'patient_id' => $patientId, 'severity' => 'WARNING',
        'metadata' => ['url' => $_SERVER['REQUEST_URI'] ?? ''],
    ]);
    mc_download_fail(403);
}

// Older hospital imaging was saved under public/uploads/
$relative = ltrim(str_replace('\\', '/', (string)$record['file_path']), '/');
$target = null;
foreach ([UPLOAD_PATH, __DIR__ . '/storage/uploads', __DIR__ . '/public/uploads'] as $root) {
    $rootReal = realpath($root);
    $full = $rootReal ? realpath($rootReal . '/' . preg_replace('#^uploads/#', '', $relative)) : false;
    if ($full && is_file($full) && str_starts_with($full, $rootReal . DIRECTORY_SEPARATOR)) {
        $target = $full;
        break;
    }
}
$inlineBytes = null;
if (!$target && !empty($record['file_base64'])) {
    $decoded = base64_decode((string)$record['file_base64'], true);
    if ($decoded !== false && $decoded !== '') {
        $inlineBytes = $decoded;
    }
}
if (!$target && $inlineBytes === null) {
    mc_download_fail(404);
}

AuditService::log(AuditService::DOWNLOAD_REPORT, [
    'user_id' => $_SESSION['user_id'], 'patient_id' => $patientId,
    'metadata' => ['file' => $target ? basename($target) : ($record['label'] ?? 'db_file')],
]);

$ext = strtolower(pathinfo($target ?: ($record['label'] ?: $relative), PATHINFO_EXTENSION));
$mimes = ['pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
$name = preg_replace('/[^A-Za-z0-9._ -]+/', '_', (string)($record['label'] ?: 'medcore_document'));
if ($ext && strtolower(pathinfo($name, PATHINFO_EXTENSION)) !== $ext) {
    $name .= '.' . $ext;
}

while (ob_get_level()) {
    ob_end_clean();
}
header('Content-Type: ' . ($mimes[$ext] ?? 'application/octet-stream'));
header('Content-Disposition: ' . (isset($mimes[$ext]) ? 'inline' : 'attachment') . '; filename="' . $name . '"');
header('Content-Length: ' . ($target ? filesize($target) : strlen($inlineBytes)));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
if ($target) {
    readfile($target);
} else {
    echo $inlineBytes;
}
exit;
