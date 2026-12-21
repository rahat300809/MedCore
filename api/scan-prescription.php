<?php
/**
 * Public & Patient Prescription Scan API
 * POST /api/scan-prescription.php
 */
if (file_exists(__DIR__ . '/../app/middleware/AuthMiddleware.php')) {
    require_once __DIR__ . '/../app/middleware/AuthMiddleware.php';
    require_once __DIR__ . '/../app/services/PrescriptionScanService.php';
} else {
    require_once __DIR__ . '/../../app/middleware/AuthMiddleware.php';
    require_once __DIR__ . '/../../app/services/PrescriptionScanService.php';
}

initSession();
header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'message' => 'POST request required.']);
    exit;
}

$raw = file_get_contents('php://input');
$body = json_decode($raw, true) ?: $_POST;
$ocrText = trim((string)($body['ocr_text'] ?? $body['text'] ?? ''));

if ($ocrText === '') {
    echo json_encode(['success' => false, 'message' => 'Please provide prescription text or scan an image first.']);
    exit;
}

$result = PrescriptionScanService::structureText($ocrText);
echo json_encode($result, JSON_UNESCAPED_UNICODE);
