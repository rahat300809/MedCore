<?php
$portalScope = $isolatedPortal ?? null;
?>
<footer class="mc-footer mc-footer-v2">
  <div class="mc-wrap mc-footer-grid">
    <div>
      <div class="mc-brand-name" style="margin-bottom:.65rem">Med<span>Core</span></div>
      <p class="mc-footer-lede">
        <?= $portalScope === 'patient'
          ? 'Your personal digital health record, prescriptions, lab reports, and appointments in one secure place.'
          : 'Consent-driven national health records for Bangladesh — citizens, clinicians, hospitals, and labs.' ?>
      </p>
    </div>

    <?php if ($portalScope === 'patient'): ?>
      <div>
        <h4>Patient services</h4>
        <ul>
          <li><a href="<?= APP_URL ?>/patient">Patient home</a></li>
          <li><a href="<?= APP_URL ?>/patient/login.php">Patient sign in</a></li>
          <li><a href="<?= APP_URL ?>/patient/register.php">Create account</a></li>
          <li><a href="<?= APP_URL ?>/book-doctor.php?portal=patient">Book doctor serial</a></li>
          <li><a href="<?= APP_URL ?>/scan-prescription.php?portal=patient">Scan prescription</a></li>
        </ul>
      </div>
      <div>
        <h4>Safety</h4>
        <ul>
          <li><a href="<?= APP_URL ?>/emergency.php?portal=patient">ICE emergency card</a></li>
          <li><a href="<?= APP_URL ?>/security.php?portal=patient">Consent &amp; privacy</a></li>
        </ul>
      </div>
    <?php elseif ($portalScope === 'doctor'): ?>
      <div>
        <h4>Doctor desk</h4>
        <ul>
          <li><a href="<?= APP_URL ?>/doctor">Doctor home</a></li>
          <li><a href="<?= APP_URL ?>/doctor/select-hospital.php">Sign in with hospital</a></li>
        </ul>
      </div>
      <div>
        <h4>Clinical standards</h4>
        <ul>
          <li><a href="<?= APP_URL ?>/security.php?portal=doctor">OTP consent &amp; audit</a></li>
        </ul>
      </div>
    <?php elseif ($portalScope === 'hospital'): ?>
      <div>
        <h4>Hospital operations</h4>
        <ul>
          <li><a href="<?= APP_URL ?>/hospital">Hospital home</a></li>
          <li><a href="<?= APP_URL ?>/hospital/login.php">Admin sign in</a></li>
          <li><a href="<?= APP_URL ?>/hospital/register.php">Register hospital</a></li>
        </ul>
      </div>
      <div>
        <h4>Support</h4>
        <ul>
          <li><a href="<?= APP_URL ?>/security.php?portal=hospital">Access controls</a></li>
        </ul>
      </div>
    <?php elseif ($portalScope === 'lab'): ?>
      <div>
        <h4>Laboratory desk</h4>
        <ul>
          <li><a href="<?= APP_URL ?>/lab">Lab home</a></li>
          <li><a href="<?= APP_URL ?>/lab/select-hospital.php">Lab sign in</a></li>
          <li><a href="<?= APP_URL ?>/lab/register.php">Register laboratory</a></li>
        </ul>
      </div>
      <div>
        <h4>Integration</h4>
        <ul>
          <li><a href="<?= APP_URL ?>/security.php?portal=lab">Token privacy</a></li>
        </ul>
      </div>
    <?php elseif ($portalScope === 'admin'): ?>
      <div>
        <h4>Governance</h4>
        <ul>
          <li><a href="<?= APP_URL ?>/admin">Admin home</a></li>
          <li><a href="<?= APP_URL ?>/admin/login.php">Admin sign in</a></li>
        </ul>
      </div>
      <div>
        <h4>Security</h4>
        <ul>
          <li><a href="<?= APP_URL ?>/security.php?portal=admin">Audit &amp; compliance</a></li>
        </ul>
      </div>
    <?php else: ?>
      <div>
        <h4>Portals</h4>
        <ul>
          <li><a href="<?= APP_URL ?>/patient">Patient</a></li>
          <li><a href="<?= APP_URL ?>/doctor">Doctor</a></li>
          <li><a href="<?= APP_URL ?>/hospital">Hospital</a></li>
          <li><a href="<?= APP_URL ?>/lab">Laboratory</a></li>
        </ul>
      </div>
      <div>
        <h4>Care</h4>
        <ul>
          <li><a href="<?= APP_URL ?>/book-doctor.php">Book serial</a></li>
          <li><a href="<?= APP_URL ?>/scan-prescription.php">Scan prescription</a></li>
          <li><a href="<?= APP_URL ?>/docs.php">Docs</a></li>
          <li><a href="<?= APP_URL ?>/emergency.php">ICE emergency</a></li>
          <li><a href="<?= APP_URL ?>/security.php">Security</a></li>
          <li><a href="<?= APP_URL ?>/role-selection.php">All gateways</a></li>
        </ul>
      </div>
    <?php endif; ?>

    <div>
      <h4>Hotlines</h4>
      <p class="mc-footer-hotline">999 · 16263</p>
      <p class="mc-footer-demo">Demo password <code>Demo123!</code> · OTP <code>1234</code></p>
    </div>
  </div>
  <div class="mc-footer-bottom">
    <div class="mc-wrap" style="display:flex;justify-content:space-between;gap:1rem;flex-wrap:wrap;width:100%">
      <span>© <?= date('Y') ?> MedCore</span>
      <span>DGHS-aligned digital health grid</span>
    </div>
  </div>
</footer>
<script src="<?= APP_URL ?>/assets/js/competition.js?v=66" defer></script>
<?php
$shouldShowChatbot = (!$portalScope || $portalScope === 'patient') && (!isset($includeChatbot) || $includeChatbot);
if ($shouldShowChatbot):
?>
<link rel="stylesheet" href="<?= APP_URL ?>/assets/css/chatbot.css?v=76">
<script src="<?= APP_URL ?>/assets/js/chatbot.js?v=78" defer></script>
<?php endif; ?>
</body>
</html>
