<?php
require_once __DIR__ . '/../app/config/app.php';
header('Location: ' . APP_URL . '/patient', true, 302);
exit;
