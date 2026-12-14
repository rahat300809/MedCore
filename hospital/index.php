<?php
require_once __DIR__ . '/../app/config/app.php';
require_once __DIR__ . '/../app/middleware/AuthMiddleware.php';
initSession();
if (isLoggedIn('HOSPITAL_ADMIN')) {
    header('Location: ' . APP_URL . '/hospital/dashboard.php');
} else {
    header('Location: ' . APP_URL . '/hospital/login.php');
}
exit;
