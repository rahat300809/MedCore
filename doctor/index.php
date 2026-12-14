<?php
require_once __DIR__ . '/../app/config/app.php';
require_once __DIR__ . '/../app/middleware/AuthMiddleware.php';
initSession();
if (isLoggedIn('DOCTOR')) {
    header('Location: ' . APP_URL . '/doctor/dashboard.php');
} else {
    header('Location: ' . APP_URL . '/doctor/select-hospital.php');
}
exit;
