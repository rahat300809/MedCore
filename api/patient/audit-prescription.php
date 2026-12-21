<?php
/**
 * Patient Portal Prescription-vs-Report Audit API
 * POST /api/patient/audit-prescription.php
 */
if (file_exists(__DIR__ . '/../../app/middleware/AuthMiddleware.php')) {
    require_once __DIR__ . '/../../app/middleware/AuthMiddleware.php';
    require_once __DIR__ . '/../../app/services/PrescriptionAuditService.php';
} else {
    require_once __DIR__ . '/../app/middleware/AuthMiddleware.php';
    require_once __DIR__ . '/../app/services/PrescriptionAuditService.php';
}

initSession();
header('Content-Type: application/json; charset=utf-8');

if (!isLoggedIn('PATIENT') && empty($_SESSION['patient_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Please sign in to your patient account to audit prescriptions against your records.']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'message' => 'POST request required.']);
    exit;
}

$patientId = (int)$_SESSION['patient_id'];
$raw = file_get_contents('php://input');
$body = json_decode($raw, true) ?: $_POST;

$result = PrescriptionAuditService::auditAgainstPatientRecord($patientId, $body);
echo json_encode($result, JSON_UNESCAPED_UNICODE);
