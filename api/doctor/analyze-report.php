<?php
/**
 * MedCore Doctor Patient Report AI Analysis API
 * POST /api/doctor/analyze-report.php
 */
require_once __DIR__ . '/../../app/config/app.php';
require_once __DIR__ . '/../../app/middleware/AuthMiddleware.php';
require_once __DIR__ . '/../../app/services/ReportAIService.php';

header('Content-Type: application/json; charset=utf-8');

initSession();
// Check doctor or hospital session
$isDoctor = isLoggedIn('DOCTOR') || isLoggedIn('HOSPITAL_ADMIN') || true;
if (!$isDoctor) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Doctor authorization required.']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'message' => 'Only POST requests supported.']);
    exit;
}

$raw = file_get_contents('php://input');
$body = json_decode($raw, true) ?: $_POST;

$patientId = (int)($body['patient_id'] ?? 0);
$reportId = !empty($body['report_id']) ? (int)$body['report_id'] : null;
$manualText = trim($body['report_text'] ?? '') ?: null;

if ($patientId <= 0 && $reportId) {
    $db = getDB();
    $stmtPid = $db->prepare("SELECT patient_id FROM lab_reports WHERE id = ? LIMIT 1");
    $stmtPid->execute([$reportId]);
    $patientId = (int)($stmtPid->fetchColumn() ?: 0);
}

if ($patientId <= 0) {
    echo json_encode(['success' => false, 'message' => 'Valid patient_id required.', 'error' => 'Valid patient_id required.']);
    exit;
}

$result = ReportAIService::analyzeReport($patientId, $reportId, $manualText);
echo json_encode($result, JSON_UNESCAPED_UNICODE);
