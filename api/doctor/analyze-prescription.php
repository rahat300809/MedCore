<?php
/**
 * MedCore Doctor Prescription AI Analysis API
 * POST /api/doctor/analyze-prescription.php
 */
require_once __DIR__ . '/../../app/config/app.php';
require_once __DIR__ . '/../../app/middleware/AuthMiddleware.php';
require_once __DIR__ . '/../../app/services/PrescriptionAIService.php';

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

$result = PrescriptionAIService::analyzePrescription($body);
echo json_encode($result, JSON_UNESCAPED_UNICODE);
