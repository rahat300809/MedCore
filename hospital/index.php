<?php
require_once __DIR__ . '/../app/config/app.php';
require_once __DIR__ . '/../app/middleware/AuthMiddleware.php';
require_once __DIR__ . '/../app/views/media.php';
initSession();

if (isLoggedIn('HOSPITAL_ADMIN')) {
    header('Location: ' . APP_URL . '/hospital/dashboard.php');
    exit;
}

$plRole = 'Hospital';
$plRoleBn = 'হাসপাতাল কমান্ড';
$plPath = '/hospital';
$plKicker = 'Hospital portal · OPD & ER';
$plTitle = 'One grid for reception and resuscitation.';
$plLede = 'OPD চেক-ইন, ডাক্তার রোস্টার, ল্যাব নেটওয়ার্ক, এবং Code Blue ER AI — registered hospitals-এর নিরাপদ অপারেশন সেন্টার।';
$plImage = MC_IMG_HOSPITAL;
$plAccent = '#1d4ed8';
$plAccent2 = '#1e3a8a';
$plLogin = APP_URL . '/hospital/login.php';
$plLoginLabel = 'Enter hospital portal';
$plSecondary = APP_URL . '/hospital/login.php?redirect=' . urlencode('/hospital/code-blue.php');
$plSecondaryLabel = 'Jump to Code Blue';
$plDemo = 'Demo: <code>admin@abc-hospital.com</code> · <code>Demo123!</code>';
$plHighlights = [
    ['icon' => 'bi-calendar2-check-fill', 'title' => 'Reception', 'body' => 'Serial queue & check-in'],
    ['icon' => 'bi-lightning-charge-fill', 'title' => 'Code Blue ER', 'body' => 'Voice ACLS documentation'],
    ['icon' => 'bi-building-fill-check', 'title' => 'Roster', 'body' => 'Affiliations & departments'],
];
$plFeaturesTitle = 'Hospital command tools';
$plFeaturesLede = 'শুধু /hospital সেকশন — patient login বা lab desk এখানে নেই।';
$plFeatures = [
    ['title' => 'OPD reception', 'body' => 'আজকের অ্যাপয়েন্টমেন্ট ও কিউ ম্যানেজমেন্ট।'],
    ['title' => 'Code Blue co-pilot', 'body' => 'Record audio → structured interventions + timers.'],
    ['title' => 'Doctor roster', 'body' => 'Approve affiliations, assign departments.'],
    ['title' => 'Diagnostics desk', 'body' => 'Imaging & report workflows.'],
    ['title' => 'Lab network', 'body' => 'Approved laboratories on your grid.'],
    ['title' => 'Settings', 'body' => 'Hospital profile & operational prefs.'],
];
require __DIR__ . '/../app/views/public/portal_landing.php';
