<?php
require_once __DIR__ . '/../app/config/app.php';
require_once __DIR__ . '/../app/middleware/AuthMiddleware.php';
initSession();
if (isLoggedIn('LABORATORY')) {
    header('Location: ' . APP_URL . '/lab/dashboard.php');
} else {
    header('Location: ' . APP_URL . '/lab/login.php');
}
exit;
