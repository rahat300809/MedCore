<?php
require_once dirname(__DIR__) . '/media.php';
$portalScope = $isolatedPortal ?? null; // 'patient' | 'doctor' | 'hospital' | 'lab' | 'admin' | null
$portalMetaMap = [
    'patient'  => ['label' => 'Patient Portal', 'home' => APP_URL . '/patient', 'login' => APP_URL . '/patient/login.php'],
    'doctor'   => ['label' => 'Doctor Portal',  'home' => APP_URL . '/doctor',  'login' => APP_URL . '/doctor/select-hospital.php'],
    'hospital' => ['label' => 'Hospital Portal','home' => APP_URL . '/hospital','login' => APP_URL . '/hospital/login.php'],
    'lab'      => ['label' => 'Lab Portal',     'home' => APP_URL . '/lab',     'login' => APP_URL . '/lab/login.php'],
    'admin'    => ['label' => 'Admin Console',  'home' => APP_URL . '/admin',   'login' => APP_URL . '/admin/login.php'],
];
$scopeInfo = ($portalScope && isset($portalMetaMap[$portalScope])) ? $portalMetaMap[$portalScope] : null;
$brandHref = $scopeInfo ? $scopeInfo['home'] : (APP_URL . '/');
?>
<header class="mc-nav mc-nav-v2" id="mc-nav">
  <div class="mc-wrap mc-nav-inner">
    <a class="mc-brand" href="<?= htmlspecialchars($brandHref) ?>">
      <span class="mc-brand-mark" aria-hidden="true"><i class="bi bi-heart-pulse-fill"></i></span>
      <span class="mc-brand-text">
        <span class="mc-brand-name">Med<span>Core</span></span>
        <?php if ($scopeInfo): ?>
          <span class="mc-scope-pill"><?= htmlspecialchars($scopeInfo['label']) ?></span>
        <?php endif; ?>
      </span>
    </a>

    <?php if ($scopeInfo): ?>
      <ul class="mc-nav-links">
        <li><a href="<?= htmlspecialchars($scopeInfo['home']) ?>">Overview</a></li>
        <?php if ($portalScope === 'patient'): ?>
          <li><a href="<?= APP_URL ?>/book-doctor.php?portal=patient">Book a doctor</a></li>
          <li><a href="<?= APP_URL ?>/lab-prices.php?portal=patient">Lab prices</a></li>
          <li><a href="<?= APP_URL ?>/scan-prescription.php?portal=patient">Scan prescription</a></li>
          <li><a href="<?= APP_URL ?>/patient/register.php">Register</a></li>
        <?php elseif ($portalScope === 'doctor'): ?>
          <li><a href="<?= APP_URL ?>/doctor/select-hospital.php">Select hospital</a></li>
        <?php elseif ($portalScope === 'hospital'): ?>
          <li><a href="<?= APP_URL ?>/hospital/register.php">Register hospital</a></li>
        <?php elseif ($portalScope === 'lab'): ?>
          <li><a href="<?= APP_URL ?>/lab/register.php">Register lab</a></li>
        <?php endif; ?>
      </ul>

      <div class="mc-nav-actions">
        <?php if ($portalScope === 'patient'): ?>
          <a class="mc-btn mc-btn-ghost mc-btn-sm mc-hide-sm" href="<?= APP_URL ?>/emergency.php?portal=patient">Emergency card</a>
        <?php endif; ?>
        <a class="mc-btn mc-btn-primary mc-btn-sm" href="<?= htmlspecialchars($scopeInfo['login']) ?>">Sign in</a>
        <button type="button" class="mc-menu-btn" id="mc-menu-btn" aria-label="Menu" aria-controls="mc-menu" aria-expanded="false"><i class="bi bi-list"></i></button>
      </div>
    <?php else: ?>
      <ul class="mc-nav-links">
        <li><a href="<?= APP_URL ?>/patient">Patients</a></li>
        <li><a href="<?= APP_URL ?>/doctor">Doctors</a></li>
        <li><a href="<?= APP_URL ?>/hospital">Hospitals</a></li>
        <li><a href="<?= APP_URL ?>/lab">Labs</a></li>
        <li><a href="<?= APP_URL ?>/lab-prices.php">Lab prices</a></li>
        <li><a href="<?= APP_URL ?>/scan-prescription.php">Scan prescription</a></li>
        <li><a href="<?= APP_URL ?>/book-doctor.php">Book a doctor</a></li>
        <li><a href="<?= APP_URL ?>/docs.php">Help</a></li>
      </ul>

      <div class="mc-nav-actions">
        <a class="mc-btn mc-btn-ghost mc-btn-sm mc-hide-sm" href="<?= APP_URL ?>/emergency.php">Emergency card</a>
        <a class="mc-btn mc-btn-primary mc-btn-sm" href="<?= APP_URL ?>/role-selection.php">Sign in</a>
        <button type="button" class="mc-menu-btn" id="mc-menu-btn" aria-label="Menu" aria-controls="mc-menu" aria-expanded="false"><i class="bi bi-list"></i></button>
      </div>
    <?php endif; ?>
  </div>

  <div class="mc-drawer" id="mc-menu" hidden>
    <?php if ($scopeInfo): ?>
      <a href="<?= htmlspecialchars($scopeInfo['home']) ?>">Overview</a>
      <?php if ($portalScope === 'patient'): ?>
        <a href="<?= APP_URL ?>/book-doctor.php?portal=patient">Book a doctor</a>
        <a href="<?= APP_URL ?>/emergency.php?portal=patient">Emergency card</a>
        <a href="<?= APP_URL ?>/patient/register.php">Create account</a>
      <?php endif; ?>
      <a href="<?= htmlspecialchars($scopeInfo['login']) ?>">Sign in</a>
    <?php else: ?>
      <a href="<?= APP_URL ?>/patient">Patients</a>
      <a href="<?= APP_URL ?>/doctor">Doctors</a>
      <a href="<?= APP_URL ?>/hospital">Hospitals</a>
      <a href="<?= APP_URL ?>/lab">Labs</a>
      <a href="<?= APP_URL ?>/scan-prescription.php">Scan prescription</a>
      <a href="<?= APP_URL ?>/book-doctor.php">Book a doctor</a>
      <a href="<?= APP_URL ?>/docs.php">Help</a>
      <a href="<?= APP_URL ?>/emergency.php">Emergency card</a>
      <a href="<?= APP_URL ?>/role-selection.php">Sign in</a>
    <?php endif; ?>
  </div>
</header>
