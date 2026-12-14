<?php
require_once __DIR__ . '/../app/config/app.php';
require_once __DIR__ . '/../app/middleware/AuthMiddleware.php';
require_once __DIR__ . '/../app/views/media.php';
initSession();

if (isLoggedIn('SYSTEM_ADMIN')) {
    header('Location: ' . APP_URL . '/admin/dashboard.php');
    exit;
}

$plRole = 'Admin';
$plRoleBn = 'সিস্টেম অ্যাডমিন';
$plPath = '/admin';
$plKicker = 'System admin · governance';
$plTitle = 'Verify the grid. Protect the record.';
$plLede = 'Doctors, hospitals, labs, affiliations, audit logs ও chatbot policy — national MedCore governance desk.';
$plImage = MC_IMG_ADMIN;
$plAccent = '#0c1f1a';
$plAccent2 = '#052e26';
$plLogin = APP_URL . '/admin/login.php';
$plLoginLabel = 'Enter admin portal';
$plSecondary = APP_URL . '/docs.php';
$plSecondaryLabel = 'System docs';
$plDemo = 'Demo: <code>admin@medcore.local</code> · <code>Demo123!</code>';
$plHighlights = [
    ['icon' => 'bi-person-badge-fill', 'title' => 'Verify doctors', 'body' => 'BMDC-linked credential checks'],
    ['icon' => 'bi-building-fill-check', 'title' => 'Hospitals & labs', 'body' => 'Approve facilities on the grid'],
    ['icon' => 'bi-shield-check', 'title' => 'Audit trail', 'body' => 'Who accessed what, when'],
];
$plFeaturesTitle = 'Governance tools';
$plFeaturesLede = '/admin শুধু system operators — clinical portals আলাদা লিংক।';
$plFeatures = [
    ['title' => 'System dashboard', 'body' => 'Pending verifications at a glance.'],
    ['title' => 'Doctors & hospitals', 'body' => 'Approve or reject registrations.'],
    ['title' => 'Laboratories', 'body' => 'Keep diagnostic partners trusted.'],
    ['title' => 'Affiliations', 'body' => 'Doctor–hospital link oversight.'],
    ['title' => 'Patients & audit', 'body' => 'Privacy-aware operational review.'],
    ['title' => 'Chatbot AI policy', 'body' => 'Tune public assistant prompts safely.'],
];
require __DIR__ . '/../app/views/public/portal_landing.php';
