<?php
/**
 * GET /api/patient/live.php — the signed-in patient's own live serial and lab progress.
 * Read only: it never changes the session, so a check in the background cannot undo what another tab did.
 */
define('MC_READ_ONLY_REQUEST', true);
require_once __DIR__ . '/../../app/config/app.php';
require_once __DIR__ . '/../../app/config/database.php';
require_once __DIR__ . '/../../app/middleware/AuthMiddleware.php';
require_once __DIR__ . '/../../app/services/QueueService.php';
require_once __DIR__ . '/../../app/services/LabCatalogService.php';
require_once __DIR__ . '/../../app/views/partials/live_status.php';

initSession();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if (!isLoggedIn('PATIENT') || empty($_SESSION['patient_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false]);
    exit;
}
$patientId = (int)$_SESSION['patient_id'];
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();

$db = getDB();
LabCatalogService::ensureSchema($db);
$labs = [];
foreach (QueueService::labForPatient($db, $patientId, true) as $order) {
    $labs[(string)$order['id']] = mc_lab_steps_html($order);
}
echo json_encode([
    'success' => true,
    'queue'   => mc_live_queue_html(QueueService::forPatient($db, $patientId)),
    'labs'    => (object)$labs,
], JSON_UNESCAPED_UNICODE);
