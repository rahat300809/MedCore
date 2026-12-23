<?php
require_once __DIR__ . '/../app/config/app.php';
require_once __DIR__ . '/../app/middleware/AuthMiddleware.php';
require_once __DIR__ . '/../app/views/media.php';
initSession();

if (isset($_SESSION['role'])) {
    $map = [
        'SYSTEM_ADMIN' => '/admin/dashboard.php',
        'HOSPITAL_ADMIN' => '/hospital/dashboard.php',
        'DOCTOR' => '/doctor/dashboard.php',
        'PATIENT' => '/patient/dashboard.php',
        'LABORATORY' => '/lab/dashboard.php',
    ];
    if (isset($map[$_SESSION['role']])) {
        header('Location: ' . APP_URL . $map[$_SESSION['role']]);
        exit;
    }
}

$pageTitle = 'Sign in — MedCore';
$bodyClass = 'mc-public';
require __DIR__ . '/../app/views/layout/head.php';
require __DIR__ . '/../app/views/layout/public_header.php';

$portals = [
    ['name' => 'Patient', 'bn' => 'রোগী', 'icon' => 'bi-person-heart', 'desc' => 'See prescriptions, reports and visits, and choose who can open your record.', 'url' => '/patient/login.php', 'demo' => 'rahat@example.com'],
    ['name' => 'Doctor', 'bn' => 'চিকিৎসক', 'icon' => 'bi-clipboard2-pulse', 'desc' => 'Run today’s queue, open records with consent and write prescriptions.', 'url' => '/doctor/select-hospital.php', 'demo' => 'Choose ABC General Hospital, then use OTP 1234'],
    ['name' => 'Hospital', 'bn' => 'হাসপাতাল', 'icon' => 'bi-building', 'desc' => 'Manage reception, doctors, departments and imaging reports.', 'url' => '/hospital/login.php', 'demo' => 'admin@abc-hospital.com'],
    ['name' => 'Laboratory', 'bn' => 'ল্যাব', 'icon' => 'bi-droplet-half', 'desc' => 'Find a test order by its token and send the result.', 'url' => '/lab/login.php', 'demo' => 'lab@apexdiagnostics.com'],
    ['name' => 'Admin', 'bn' => 'অ্যাডমিন', 'icon' => 'bi-shield-lock', 'desc' => 'Approve doctors, hospitals and laboratories.', 'url' => '/admin/login.php', 'demo' => 'admin@medcore.local'],
];
?>

<section class="mc-section">
  <div class="mc-wrap">
    <h1 class="mc-page-title">Who is signing in?</h1>
    <p class="mc-page-lede" lang="bn">আপনার অ্যাকাউন্টের ধরন বেছে নিন।</p>

    <div class="mc-signin-grid">
      <?php foreach ($portals as $p): ?>
        <a class="mc-signin" href="<?= APP_URL . htmlspecialchars($p['url']) ?>">
          <i class="bi <?= $p['icon'] ?>" aria-hidden="true"></i>
          <span>
            <strong><?= htmlspecialchars($p['name']) ?> <span lang="bn"><?= htmlspecialchars($p['bn']) ?></span></strong>
            <span class="mc-signin-desc"><?= htmlspecialchars($p['desc']) ?></span>
            <?php if (OTP_DEV_MODE): ?><span class="mc-signin-demo">Demo: <?= htmlspecialchars($p['demo']) ?></span><?php endif; ?>
          </span>
          <i class="bi bi-chevron-right mc-signin-go" aria-hidden="true"></i>
        </a>
      <?php endforeach; ?>
    </div>

    <?php if (OTP_DEV_MODE): ?>
      <p class="mc-hint">Every demo account uses the password <code>Demo123!</code>.</p>
    <?php endif; ?>
    <p class="mc-hint">New to MedCore? Register as a <a class="mc-link" href="<?= APP_URL ?>/patient/register.php">patient</a>, <a class="mc-link" href="<?= APP_URL ?>/doctor/register.php">doctor</a>, <a class="mc-link" href="<?= APP_URL ?>/hospital/register.php">hospital</a> or <a class="mc-link" href="<?= APP_URL ?>/lab/register.php">laboratory</a>.</p>
  </div>
</section>

<?php require __DIR__ . '/../app/views/layout/public_footer.php'; ?>
