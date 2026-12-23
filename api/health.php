<?php
/** Health check: is the app up and is the database answering? */
require_once __DIR__ . '/../app/config/app.php';
require_once __DIR__ . '/../app/config/database.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$res = ['status' => 'OK', 'time' => date('c'), 'db_status' => 'OK', 'db_driver' => null];
try {
    $db = getDB();
    $res['db_driver'] = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
    $db->query('SELECT COUNT(*) FROM users')->fetchColumn();
} catch (\Throwable $e) {
    error_log('MedCore health check: ' . $e->getMessage());
    http_response_code(503);
    $res['status'] = 'DEGRADED';
    $res['db_status'] = 'FAILED';
}
echo json_encode($res);
