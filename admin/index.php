<?php
require_once __DIR__ . '/../app/config/app.php';
require_once __DIR__ . '/../app/middleware/AuthMiddleware.php';
initSession();
if (isLoggedIn('SYSTEM_ADMIN')) {
    header('Location: ' . APP_URL . '/admin/dashboard.php');
} else {
    header('Location: ' . APP_URL . '/admin/login.php');
}
exit;
