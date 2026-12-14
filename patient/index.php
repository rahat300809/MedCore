<?php
require_once __DIR__ . '/../app/config/app.php';
require_once __DIR__ . '/../app/middleware/AuthMiddleware.php';
initSession();
if (isLoggedIn('PATIENT')) {
    header('Location: ' . APP_URL . '/patient/dashboard.php');
} else {
    header('Location: ' . APP_URL . '/patient/login.php');
}
exit;
