<?php
require_once dirname(__DIR__) . '/portal/navs.php';
require_once dirname(__DIR__) . '/partials/live_status.php';
$portalRole = 'Patient';
$portalRoleBn = 'Patient portal';
$portalAccent = '#0f766e';
$portalUser = $patient['full_name'] ?? ($_SESSION['name'] ?? 'Patient');
$portalMeta = ($patient['patient_uid'] ?? '') . ' · Blood ' . ($patient['blood_group'] ?? '—');
$portalTitle = 'Hello, ' . explode(' ', trim((string)$portalUser))[0];
$portalSubtitle = 'আপনার স্বাস্থ্য তথ্য ও আজকের কাজ';
$portalNav = mc_patient_nav('dashboard');
$portalTopAction = '<a class="mc-btn mc-btn-primary" href="' . APP_URL . '/book-doctor.php?portal=patient"><i class="bi bi-calendar2-plus"></i> Book a doctor</a>';
require dirname(__DIR__) . '/layout/portal_shell_start.php';
?>

<?php if (!empty($criticalAllergies)): ?>
  <div class="mc-alert mc-alert-danger">
    <i class="bi bi-exclamation-triangle-fill"></i>
    <div><strong>Serious allergy:</strong>
    <?php foreach ($criticalAllergies as $i => $a): ?>
      <?= $i ? ' · ' : '' ?><?= htmlspecialchars($a['name']) ?> (<?= htmlspecialchars(strtolower(str_replace('_', ' ', $a['severity']))) ?>)
    <?php endforeach; ?></div>
  </div>
<?php endif; ?>

<?php if ($flash): ?>
  <div class="mc-alert <?= ($flash['type'] ?? '') === 'success' ? 'mc-alert-ok' : (($flash['type'] ?? '') === 'info' ? 'mc-alert-info' : 'mc-alert-danger') ?>">
    <?php if (!empty($flash['title'])): ?><strong><?= htmlspecialchars($flash['title']) ?></strong> — <?php endif; ?>
    <?= htmlspecialchars($flash['msg'] ?? '') ?>
  </div>
<?php endif; ?>

<?php if (!empty($pendingRequests)): ?>
<div class="mc-panel mc-panel-ask" id="doctor-requests">
  <div class="mc-panel-h">
    <h2>A doctor is asking to see your record</h2>
    <span class="lab-status warn"><?= count($pendingRequests) ?> waiting</span>
  </div>
  <div class="mc-list">
    <?php foreach ($pendingRequests as $req): ?>
      <div class="mc-list-item">
        <div>
          <strong><?= htmlspecialchars(mc_dr($req['doctor_name'])) ?></strong>
          <div style="font-size:.86rem;color:var(--muted)"><?= htmlspecialchars($req['specialization'] ?? '') ?> · <?= htmlspecialchars($req['hospital_name']) ?></div>
        </div>
        <div style="display:flex;gap:.4rem">
          <form method="POST">
            <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
            <input type="hidden" name="action" value="approve">
            <input type="hidden" name="request_id" value="<?= (int)$req['id'] ?>">
            <button class="mc-btn mc-btn-primary mc-btn-sm" type="submit">Allow access</button>
          </form>
          <form method="POST">
            <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
            <input type="hidden" name="action" value="deny">
            <input type="hidden" name="request_id" value="<?= (int)$req['id'] ?>">
            <button class="mc-btn mc-btn-secondary mc-btn-sm" type="submit">Deny</button>
          </form>
        </div>
      </div>
    <?php endforeach; ?>
  </div>
</div>
<?php endif; ?>

<div data-live-queue aria-live="polite"><?= mc_live_queue_html(QueueService::forPatient($db, $patientId)) ?></div>

<?php
$quickActions = [
  ['href' => APP_URL . '/scan-prescription.php?portal=patient', 'icon' => 'bi-camera', 'title' => 'Scan a prescription', 'desc' => 'হাতের লেখা থেকে পরিষ্কার কপি'],
  ['href' => APP_URL . '/patient/lab-reports.php?tab=uploads', 'icon' => 'bi-upload', 'title' => 'Add a lab report', 'desc' => 'নিজের রিপোর্ট আপলোড করুন'],
  ['href' => APP_URL . '/patient/sidekick.php', 'icon' => 'bi-chat-heart', 'title' => 'Visit helper', 'desc' => 'ডাক্তারের কথা সহজ বাংলায়'],
  ['href' => APP_URL . '/emergency.php?uid=' . urlencode($patient['patient_uid'] ?? ''), 'icon' => 'bi-heart-pulse', 'title' => 'Emergency card', 'desc' => 'জরুরি তথ্য দেখান', 'danger' => true],
];
require dirname(__DIR__) . '/partials/quick_actions.php';
?>

<div class="mc-stats">
  <a class="mc-stat" href="<?= APP_URL ?>/patient/prescriptions.php"><div class="l">Prescriptions</div><div class="v"><?= (int)($stats['active_prescriptions'] ?? 0) ?></div></a>
  <a class="mc-stat" href="<?= APP_URL ?>/patient/medications.php"><div class="l">Medicines</div><div class="v"><?= (int)($stats['active_medications'] ?? 0) ?></div></a>
  <a class="mc-stat" href="<?= APP_URL ?>/patient/lab-reports.php"><div class="l">Lab reports</div><div class="v"><?= (int)($stats['lab_reports'] ?? 0) ?></div></a>
  <a class="mc-stat" href="<?= APP_URL ?>/patient/consent-requests.php"><div class="l">Access requests</div><div class="v"><?= count($pendingRequests) ?></div></a>
</div>

<div class="mc-two">
<div class="mc-panel">
  <div class="mc-panel-h">
    <h2>Upcoming appointments</h2>
    <a href="<?= APP_URL ?>/patient/appointments.php" class="mc-link">View all</a>
  </div>
  <?php if (empty($upcomingAppointments)): ?>
    <div class="mc-empty"><i class="bi bi-calendar2-plus"></i><strong>No visits booked</strong>কোনো অ্যাপয়েন্টমেন্ট নেই।<br><a class="mc-btn mc-btn-secondary mc-btn-sm" href="<?= APP_URL ?>/book-doctor.php?portal=patient">Book a doctor</a></div>
  <?php else: ?>
  <div class="mc-list">
    <?php foreach ($upcomingAppointments as $apt): ?>
      <div class="mc-list-item">
        <div>
          <strong>#<?= htmlspecialchars((string)($apt['serial_number'] ?? '-')) ?> · <?= htmlspecialchars(mc_dr($apt['doctor_name'])) ?></strong>
          <div style="font-size:.86rem;color:var(--muted)"><?= htmlspecialchars($apt['specialization'] ?? '') ?> · <?= htmlspecialchars($apt['hospital_name']) ?> · <?= date('D, d M Y', strtotime($apt['appointment_date'])) ?></div>
        </div>
      </div>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
</div>
<div class="mc-panel">
  <div class="mc-panel-h">
    <h2>Recent prescriptions</h2>
    <a href="<?= APP_URL ?>/patient/prescriptions.php" class="mc-link">All prescriptions</a>
  </div>
  <?php if (empty($recentRx)): ?>
    <p style="margin:0;color:var(--muted);font-size:.92rem">এখনো কোনো প্রেসক্রিপশন নেই।</p>
  <?php else: ?>
    <div class="mc-list">
      <?php foreach ($recentRx as $rx): ?>
        <a class="mc-list-item" href="<?= APP_URL ?>/patient/prescriptions.php?rx=<?= urlencode($rx['prescription_uid']) ?>">
          <div>
            <strong><?= htmlspecialchars(mc_dr($rx['doctor_name'])) ?></strong>
            <div style="font-size:.86rem;color:var(--muted)"><span class="mc-mono"><?= htmlspecialchars($rx['prescription_uid']) ?></span> · <?= (int)$rx['medicines_count'] ?> medicine<?= (int)$rx['medicines_count'] === 1 ? '' : 's' ?></div>
          </div>
          <span style="font-weight:800;color:var(--accent)">Open →</span>
        </a>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</div>
</div>

<?php if (!empty($activeLabTokens)): ?>
<div class="mc-panel">
  <div class="mc-panel-h"><h2>Lab tests</h2><a class="mc-link" href="<?= APP_URL ?>/patient/lab-reports.php">Open reports</a></div>
  <div class="mc-list">
    <?php foreach ($activeLabTokens as $tok): ?>
      <div class="mc-list-item" style="display:block">
        <div>
          <div class="mc-mono" style="font-size:1.1rem"><?= htmlspecialchars($tok['lab_token'] ?? 'LT-XXXXX') ?></div>
          <div style="font-size:.86rem;color:var(--muted)"><?= htmlspecialchars(mc_dr($tok['doctor_name'])) ?> · <?= htmlspecialchars($tok['hospital_name']) ?></div>
        </div>
        <div data-live-lab="<?= (int)$tok['id'] ?>" aria-live="polite"><?= mc_lab_steps_html($tok) ?></div>
      </div>
    <?php endforeach; ?>
  </div>
</div>
<?php endif; ?>

<?php if (!empty($dashMedications)): ?>
<div class="mc-panel" id="medicine-guide">
  <div class="mc-panel-h">
    <h2>ওষুধ কেন খাচ্ছেন</h2>
    <a href="<?= APP_URL ?>/patient/medications.php" class="mc-link">Full guide</a>
  </div>
  <p style="margin:0 0 1rem;color:var(--muted);font-size:.9rem">Sidekick AI — ডাক্তার কোন ওষুধ কোন কাজের জন্য দিয়েছেন।</p>
  <ul class="mc-med-bullets">
    <?php foreach ($dashMedications as $m):
      $displayName = $m['brand_name'] ?: $m['generic_name'];
      $lookup = strtolower(trim($displayName));
      $ex = $dashMedExplanations[$lookup] ?? null;
      if (!$ex) {
        foreach ($dashMedExplanations as $k => $v) {
          if (str_contains($lookup, $k) || str_contains($k, $lookup)) { $ex = $v; break; }
        }
      }
      $why = $ex['purpose_bn'] ?? ($ex['purpose_en'] ?? 'ডাক্তারের নির্দেশ অনুযায়ী চিকিৎসার অংশ।');
    ?>
      <li>
        <strong><?= htmlspecialchars($displayName) ?></strong>
        <?php if (!empty($m['frequency'])): ?>
          <span class="mc-med-freq"><?= htmlspecialchars($m['frequency']) ?></span>
        <?php endif; ?>
        <span class="mc-med-why-line"><?= htmlspecialchars($why) ?></span>
      </li>
    <?php endforeach; ?>
  </ul>
</div>
<?php endif; ?>

<div class="mc-panel">
  <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:1rem">
    <div style="flex:1;min-width:260px">
      <h2 style="margin:0 0 .35rem;font-size:1.08rem">সহজ বাংলায় আপনার স্বাস্থ্য রেকর্ড বুঝুন</h2>
      <p style="margin:0;font-size:.9rem;color:#475569;line-height:1.5">অ্যালার্জি, চলমান ওষুধ ও সবশেষ ল্যাব রিপোর্টের সারসংক্ষেপ এক ক্লিকেই জেনে নিন।</p>
    </div>
    <button type="button" class="mc-btn mc-btn-primary mc-btn-sm" onclick="if(window.MedCoreChatbot){window.MedCoreChatbot.openWithPrompt('আমার বর্তমান স্বাস্থ্য প্রোফাইল, অ্যালার্জি, চলমান ওষুধ ও সবশেষ রিপোর্টের সারসংক্ষেপ সহজ বাংলায় আলাদা সেকশনে বলুন।');}">
      <i class="bi bi-chat-dots-fill"></i> Ask Care Assistant
    </button>
  </div>
</div>

<script src="<?= APP_URL ?>/assets/js/live-status.js?v=1" defer></script>
<?php require dirname(__DIR__) . '/layout/portal_shell_end.php'; ?>
