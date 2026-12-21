<?php
require_once __DIR__ . '/../app/config/app.php';
header('Location: ' . APP_URL . '/doctor', true, 302);
exit;
