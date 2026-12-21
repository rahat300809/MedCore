<?php
/**
 * Public & Patient Prescription Scan API
 * POST /api/scan-prescription.php
 * Supports:
 *  - image_base64 (Vision AI for handwritten/printed Rx)
 *  - ocr_text (Text structuring fallback)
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

$imageBase64 = trim((string)($body['image_base64'] ?? ''));
$ocrText     = trim((string)($body['ocr_text'] ?? $body['text'] ?? ''));

if ($imageBase64 !== '') {
    $visionRes = PrescriptionScanService::scanImage($imageBase64);
    if (!empty($visionRes['success']) && !empty($visionRes['prescription']['medicines'])) {
        echo json_encode($visionRes, JSON_UNESCAPED_UNICODE);
        exit;
    }
    if ($ocrText === '') {
        echo json_encode($visionRes, JSON_UNESCAPED_UNICODE);
        exit;
    }
}

if ($ocrText === '') {
    echo json_encode(['success' => false, 'message' => 'Please upload a prescription image or paste prescription text.']);
    exit;
}

$result = PrescriptionScanService::structureText($ocrText);
echo json_encode($result, JSON_UNESCAPED_UNICODE);
