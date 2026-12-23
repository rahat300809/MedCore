<?php
require_once __DIR__ . '/../app/config/app.php';
require_once __DIR__ . '/../app/middleware/AuthMiddleware.php';
require_once __DIR__ . '/../app/views/media.php';
initSession();

if (isLoggedIn('LABORATORY')) {
    header('Location: ' . APP_URL . '/lab/dashboard.php');
    exit;
}

$plRole = 'Laboratory';
$plRoleBn = 'ডায়াগনস্টিক ল্যাব';
$plPath = '/lab';
$plKicker = 'Laboratory portal · diagnostics';
$plTitle = 'Short tokens. Instant sync to the record.';
$plLede = 'LT-XXXXX দিয়ে অর্ডার খুঁজুন, রিপোর্ট আপলোড করুন, রোগীর EHR-এ অটো সিঙ্ক — শুধু affiliated labs-এর জন্য।';
$plImage = MC_IMG_LAB;
$plAccent = '#0f766e';
$plAccent2 = '#134e4a';
$plLogin = APP_URL . '/lab/select-hospital.php';
$plLoginLabel = 'Enter lab portal';
$plSecondary = APP_URL . '/docs.php';
$plSecondaryLabel = 'How tokens work';
$plDemo = 'Select any hospital → sign in with its lab account (Demo pass: <code>Demo123!</code>)';
$plHighlights = [
    ['icon' => 'bi-search', 'title' => 'Token search', 'body' => 'Find LT-XXXXX in seconds'],
    ['icon' => 'bi-upload', 'title' => 'Upload results', 'body' => 'PDF / values → patient sync'],
    ['icon' => 'bi-list-ul', 'title' => 'Order list', 'body' => 'Track every token status'],
];
$plFeaturesTitle = 'Lab workflow';
$plFeaturesLede = '/lab লিংক শুধু diagnostics desk — hospital admin tools আলাদা।';
$plFeatures = [
    ['title' => 'Today’s desk', 'body' => 'Pending uploads and completed syncs.'],
    ['title' => 'Token search', 'body' => 'Scan or type LT codes from prescriptions.'],
    ['title' => 'Result upload', 'body' => 'Attach reports that land on the patient portal.'],
    ['title' => 'Order history', 'body' => 'Full token ledger for your lab.'],
];
require __DIR__ . '/../app/views/public/portal_landing.php';
