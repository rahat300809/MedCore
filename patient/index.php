<?php
require_once __DIR__ . '/../app/config/app.php';
require_once __DIR__ . '/../app/middleware/AuthMiddleware.php';
require_once __DIR__ . '/../app/views/media.php';
initSession();

if (isLoggedIn('PATIENT')) {
    header('Location: ' . APP_URL . '/patient/dashboard.php');
    exit;
}

$plRole = 'Patient';
$plRoleBn = 'নাগরিক পোর্টাল';
$plPath = '/patient';
$plKicker = 'Patient portal · নাগরিক স্বাস্থ্য';
$plTitle = 'Your health record. Your control.';
$plLede = 'প্রেসক্রিপশন, ওষুধের “কেন”, Sidekick AI, ল্যাব টোকেন ও ICE — এক UID-তে, শুধু আপনার জন্য।';
$plImage = MC_IMG_PATIENT;
$plAccent = '#0b6e7a';
$plAccent2 = '#0a3d62';
$plLogin = APP_URL . '/patient/login.php';
$plLoginLabel = 'Enter patient portal';
$plSecondary = APP_URL . '/book-doctor.php?portal=patient';
$plSecondaryLabel = 'Book serial';
$plDemo = 'Demo: <code>rahat@example.com</code> · <code>Demo123!</code> · OTP <code>1234</code>';
$plHighlights = [
    ['icon' => 'bi-shield-lock-fill', 'title' => 'Consent-first', 'body' => 'OTP ছাড়া কেউ রেকর্ড খুলতে পারে না'],
    ['icon' => 'bi-shield-heart-fill', 'title' => 'Sidekick AI', 'body' => 'রেকর্ড → টেক্সট → সহজ বাংলা ব্যাখ্যা'],
    ['icon' => 'bi-heart-pulse-fill', 'title' => 'ICE card', 'body' => 'জরুরি তথ্য লগইন ছাড়াই শেয়ার'],
];
$plFeaturesTitle = 'What patients can do';
$plFeaturesLede = 'এই লিংকে শুধু patient tools — doctor/hospital portal দেখাবে না।';
$plFeatures = [
    ['title' => 'Health overview', 'body' => 'এক নজরে Rx, ওষুধ, ল্যাব, সম্মতি অনুরোধ।'],
    ['title' => 'Sidekick advocate', 'body' => 'চেম্বার অডিও রেকর্ড করে টার্ম ও প্রশ্ন সাজেস্ট।'],
    ['title' => 'Medicine “why”', 'body' => 'সহজ বাংলা ও ইংরেজিতে ওষুধের ব্যাখ্যা।'],
    ['title' => 'Lab tokens', 'body' => 'LT-XXXXX দেখুন, রিপোর্ট সিঙ্ক ট্র্যাক করুন।'],
    ['title' => 'Appointments', 'body' => 'সিরিয়াল ও সময় এক জায়গায়।'],
    ['title' => 'Timeline & ICE', 'body' => 'ইতিহাস + জরুরি কার্ড।'],
];
require __DIR__ . '/../app/views/public/portal_landing.php';
