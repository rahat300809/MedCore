<?php
require_once dirname(__DIR__) . '/media.php';
$mcLoggedRole = $_SESSION['role'] ?? null;
$mcPortalHome = ($mcLoggedRole && function_exists('mc_role_home')) ? mc_role_home((string)$mcLoggedRole) : null;
$mcSection = ($mcLoggedRole && function_exists('mc_role_section')) ? mc_role_section((string)$mcLoggedRole) : null;
?>
<header class="mc-nav mc-nav-v2" id="mc-nav">
  <div class="mc-wrap mc-nav-inner">
    <a class="mc-brand" href="<?= $mcPortalHome ? htmlspecialchars($mcPortalHome) : (APP_URL . '/') ?>">
      <span class="mc-brand-mark" aria-hidden="true">M</span>
      <span class="mc-brand-text">
        <span class="mc-brand-name">Med<span>Core</span></span>
      </span>
    </a>

    <?php if ($mcLoggedRole && $mcPortalHome): ?>
      <ul class="mc-nav-links">
        <li><a href="<?= htmlspecialchars($mcPortalHome) ?>">My portal</a></li>
        <?php if ($mcSection === 'patient'): ?>
          <li><a href="<?= APP_URL ?>/patient/sidekick.php">Sidekick</a></li>
          <li><a href="<?= APP_URL ?>/patient/medications.php">Medicines</a></li>
          <li><a href="<?= APP_URL ?>/book-doctor.php">Book</a></li>
          <li><a href="<?= APP_URL ?>/emergency.php">ICE</a></li>
        <?php elseif ($mcSection === 'doctor'): ?>
          <li><a href="<?= APP_URL ?>/doctor/queue.php">Queue</a></li>
          <li><a href="<?= APP_URL ?>/doctor/code-blue.php">Code Blue</a></li>
        <?php elseif ($mcSection === 'hospital'): ?>
          <li><a href="<?= APP_URL ?>/hospital/appointments.php">Reception</a></li>
          <li><a href="<?= APP_URL ?>/hospital/code-blue.php">Code Blue</a></li>
        <?php elseif ($mcSection === 'lab'): ?>
          <li><a href="<?= APP_URL ?>/lab/search-token.php">Token search</a></li>
        <?php elseif ($mcSection === 'admin'): ?>
          <li><a href="<?= APP_URL ?>/admin/doctors.php">Doctors</a></li>
          <li><a href="<?= APP_URL ?>/admin/hospitals.php">Hospitals</a></li>
        <?php endif; ?>
      </ul>
      <div class="mc-nav-actions">
        <a class="mc-btn mc-btn-primary mc-btn-sm" href="<?= htmlspecialchars($mcPortalHome) ?>">Dashboard</a>
        <a class="mc-btn mc-btn-ghost mc-btn-sm" href="<?= APP_URL ?>/app/helpers/logout.php">Sign out</a>
        <button type="button" class="mc-menu-btn" id="mc-menu-btn" aria-label="Menu"><i class="bi bi-list"></i></button>
      </div>
      <div class="mc-drawer" id="mc-menu" hidden>
        <a href="<?= htmlspecialchars($mcPortalHome) ?>">My portal dashboard</a>
        <a href="<?= APP_URL ?>/app/helpers/logout.php">Sign out</a>
      </div>
    <?php else: ?>
      <ul class="mc-nav-links">
        <li><a href="<?= APP_URL ?>/for-patients.php">Patients</a></li>
        <li><a href="<?= APP_URL ?>/for-doctors.php">Doctors</a></li>
        <li><a href="<?= APP_URL ?>/for-hospitals.php">Hospitals</a></li>
        <li><a href="<?= APP_URL ?>/for-labs.php">Labs</a></li>
        <li><a href="<?= APP_URL ?>/book-doctor.php">Book</a></li>
        <li><a href="<?= APP_URL ?>/docs.php">Docs</a></li>
      </ul>
      <div class="mc-nav-actions">
        <a class="mc-btn mc-btn-ghost mc-btn-sm" href="<?= APP_URL ?>/emergency.php">ICE</a>
        <a class="mc-btn mc-btn-primary mc-btn-sm" href="<?= APP_URL ?>/role-selection.php">Login</a>
        <button type="button" class="mc-menu-btn" id="mc-menu-btn" aria-label="Menu"><i class="bi bi-list"></i></button>
      </div>
      <div class="mc-drawer" id="mc-menu" hidden>
        <a href="<?= APP_URL ?>/for-patients.php">Patients</a>
        <a href="<?= APP_URL ?>/for-doctors.php">Doctors</a>
        <a href="<?= APP_URL ?>/for-hospitals.php">Hospitals</a>
        <a href="<?= APP_URL ?>/for-labs.php">Labs</a>
        <a href="<?= APP_URL ?>/book-doctor.php">Book serial</a>
        <a href="<?= APP_URL ?>/docs.php">Docs</a>
        <a href="<?= APP_URL ?>/emergency.php">ICE</a>
        <a href="<?= APP_URL ?>/role-selection.php">Portal login</a>
      </div>
    <?php endif; ?>
  </div>
</header>
