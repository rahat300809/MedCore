<?php
require_once __DIR__ . '/../app/config/app.php';
require_once __DIR__ . '/../app/middleware/AuthMiddleware.php';
require_once __DIR__ . '/../app/views/media.php';
initSession();

if (isLoggedIn('DOCTOR')) {
    header('Location: ' . APP_URL . '/doctor/dashboard.php');
    exit;
}

$plRole = 'Doctor';
$plRoleBn = 'চিকিৎসক ডেস্ক';
$plPath = '/doctor';
$plKicker = 'Doctor portal · clinical desk';
$plTitle = 'Bedside clarity. Seconds, not scrolls.';
$plLede = 'OTP-unlocked EMR, AI bedside brief, live queue, digital Rx, এবং Code Blue ACLS co-pilot — শুধু verified doctors-এর জন্য।';
$plImage = MC_IMG_DOCTOR;
$plAccent = '#0f766e';
$plAccent2 = '#115e59';
$plLogin = APP_URL . '/doctor/select-hospital.php';
$plLoginLabel = 'Enter doctor portal';
$plSecondary = APP_URL . '/docs.php';
$plSecondaryLabel = 'Architecture docs';
$plDemo = 'Demo: ABC Hospital → verify → OTP <code>1234</code>';
$plHighlights = [
    ['icon' => 'bi-lightning-charge-fill', 'title' => 'Code Blue', 'body' => 'Record → Whisper → ACLS ledger'],
    ['icon' => 'bi-file-earmark-medical-fill', 'title' => 'AI brief', 'body' => 'Consented history in short bullets'],
    ['icon' => 'bi-people-fill', 'title' => 'Live queue', 'body' => 'Chamber flow without paper chaos'],
];
$plFeaturesTitle = 'Inside the doctor desk';
$plFeaturesLede = '/doctor লিংক শুধু clinical tools খোলে — patient/admin UI মিশবে না।';
$plFeatures = [
    ['title' => 'Hospital context', 'body' => 'Approved affiliation বেছে চেম্বার শুরু করুন।'],
    ['title' => 'Patient search + OTP', 'body' => 'UID/phone/NID → patient consent → 30-min session.'],
    ['title' => 'Clinical bedside brief', 'body' => 'অতীত অসুখ, চলমান ওষুধ ও অ্যালার্জির সারসংক্ষেপ।'],
    ['title' => 'Code Blue ACLS', 'body' => 'ER voice log, timers, run sheet.'],
    ['title' => 'Prescriptions', 'body' => 'Digital pad + lab tokens.'],
    ['title' => 'Practice reports', 'body' => 'Consult analytics at a glance.'],
];
require __DIR__ . '/../app/views/public/portal_landing.php';
