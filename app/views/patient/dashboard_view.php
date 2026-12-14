<?php
require_once dirname(__DIR__) . '/portal/navs.php';
$portalRole = 'Patient';
$portalRoleBn = 'Patient portal';
$portalAccent = '#0f766e';
$portalUser = $patient['full_name'] ?? ($_SESSION['name'] ?? 'Patient');
$portalMeta = ($patient['patient_uid'] ?? '') . ' · Blood ' . ($patient['blood_group'] ?? '—');
$portalTitle = 'Health overview';
$portalSubtitle = 'আপনার পোর্টাল — শুধু রোগীর কাজ, এক নজরে';
$portalNav = mc_patient_nav('dashboard');
$portalTopAction = '<a class="mc-btn mc-btn-secondary mc-btn-sm" href="' . APP_URL . '/patient/sidekick.php"><i class="bi bi-shield-heart-fill"></i> Sidekick</a> <a class="mc-btn mc-btn-secondary mc-btn-sm" href="' . APP_URL . '/patient/medications.php"><i class="bi bi-capsule"></i> Medicines</a> <a class="mc-btn mc-btn-primary mc-btn-sm" href="' . APP_URL . '/book-doctor.php"><i class="bi bi-plus-lg"></i> Book serial</a>';
require dirname(__DIR__) . '/layout/portal_shell_start.php';
?>

<?php if (!empty($criticalAllergies)): ?>
  <div class="mc-alert mc-alert-danger">
    Critical allergy:
    <?php foreach ($criticalAllergies as $i => $a): ?>
      <?= $i ? ' · ' : '' ?><?= htmlspecialchars($a['name']) ?> (<?= htmlspecialchars($a['severity']) ?>)
    <?php endforeach; ?>
  </div>
<?php endif; ?>

<?php if ($flash): ?>
  <div class="mc-alert <?= ($flash['type'] ?? '') === 'success' ? 'mc-alert-ok' : (($flash['type'] ?? '') === 'info' ? 'mc-alert-info' : 'mc-alert-danger') ?>">
    <?php if (!empty($flash['title'])): ?><strong><?= htmlspecialchars($flash['title']) ?></strong> — <?php endif; ?>
    <?= htmlspecialchars($flash['msg'] ?? '') ?>
  </div>
<?php endif; ?>

<div class="mc-stats">
  <div class="mc-stat"><div class="l">Prescriptions</div><div class="v"><?= (int)($stats['active_prescriptions'] ?? 0) ?></div></div>
  <div class="mc-stat"><div class="l">Medicines</div><div class="v"><?= (int)($stats['active_medications'] ?? 0) ?></div></div>
  <div class="mc-stat"><div class="l">Lab reports</div><div class="v"><?= (int)($stats['lab_reports'] ?? 0) ?></div></div>
  <div class="mc-stat"><div class="l">Consent waiting</div><div class="v"><?= count($pendingRequests) ?></div></div>
</div>

<?php
$overviewTitle = 'Your patient workspace';
$overviewLede = 'শুধু আপনার লিংক /patient — অন্য পোর্টাল দেখাবে না। নিচ থেকে যেকোনো কাজ খুলুন।';
$overviewCards = [
  ['href' => APP_URL.'/patient/sidekick.php', 'icon' => 'bi-shield-heart-fill', 'title' => 'Sidekick AI', 'desc' => 'চেম্বার রেকর্ড → সহজ বাংলা ব্যাখ্যা', 'tone' => 'teal'],
  ['href' => APP_URL.'/patient/prescriptions.php', 'icon' => 'bi-file-earmark-medical-fill', 'title' => 'Prescriptions', 'desc' => 'ডাক্তারের দেওয়া Rx তালিকা', 'tone' => 'blue'],
  ['href' => APP_URL.'/patient/medications.php', 'icon' => 'bi-capsule', 'title' => 'Medicines', 'desc' => 'কোন ওষুধ কেন — RAG “why”', 'tone' => 'teal'],
  ['href' => APP_URL.'/patient/lab-reports.php', 'icon' => 'bi-eyedropper', 'title' => 'Lab reports', 'desc' => 'LT টোকেন ও রেজাল্ট', 'tone' => 'blue'],
  ['href' => APP_URL.'/patient/appointments.php', 'icon' => 'bi-calendar2-check-fill', 'title' => 'Appointments', 'desc' => 'সিরিয়াল ও সময়', 'tone' => 'amber'],
  ['href' => APP_URL.'/patient/consent-requests.php', 'icon' => 'bi-shield-check', 'title' => 'Consent', 'desc' => '৩০ মি. OTP অ্যাক্সেস', 'tone' => 'danger'],
  ['href' => APP_URL.'/patient/timeline.php', 'icon' => 'bi-clock-history', 'title' => 'Timeline', 'desc' => 'স্বাস্থ্য ইতিহাস এক লাইনে', 'tone' => 'teal'],
  ['href' => APP_URL.'/emergency.php?uid='.urlencode($patient['patient_uid'] ?? ''), 'icon' => 'bi-heart-pulse-fill', 'title' => 'ICE card', 'desc' => 'জরুরি পাবলিক কার্ড', 'tone' => 'danger'],
];
require dirname(__DIR__) . '/partials/portal_overview.php';
?>

<div class="mc-panel" style="background:linear-gradient(135deg,#ffffff 0%,#f0fdfa 100%);border:1.5px solid #99f6e4">
  <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:1rem">
    <div style="flex:1;min-width:260px">
      <div style="font-size:.75rem;font-weight:800;color:var(--accent);text-transform:uppercase;letter-spacing:.05em">RAG-assisted · chunked clinical context</div>
      <h2 style="margin:.2rem 0 .35rem;font-size:1.1rem">Ask about your record in plain Bangla</h2>
      <p style="margin:0;font-size:.9rem;color:#475569;line-height:1.5">AI pulls sectioned EHR chunks (allergies, meds, labs) — organized answers, not a wall of text.</p>
    </div>
    <button type="button" class="mc-btn mc-btn-primary mc-btn-sm" onclick="if(window.MedCoreChatbot){window.MedCoreChatbot.openWithPrompt('আমার বর্তমান স্বাস্থ্য প্রোফাইল, অ্যালার্জি, চলমান ওষুধ ও সবশেষ রিপোর্টের সারসংক্ষেপ সহজ বাংলায় আলাদা সেকশনে বলুন।');}">
      <i class="bi bi-robot"></i> Ask RAG AI
    </button>
  </div>
</div>

<?php if (!empty($pendingRequests)): ?>
<div class="mc-panel">
  <div class="mc-panel-h">
    <h2>Doctor access requests</h2>
    <span class="mc-btn mc-btn-soft mc-btn-sm"><?= count($pendingRequests) ?> waiting</span>
  </div>
  <div class="mc-list">
    <?php foreach ($pendingRequests as $req): ?>
      <div class="mc-list-item">
        <div>
          <strong>Dr. <?= htmlspecialchars($req['doctor_name']) ?></strong>
          <div style="font-size:.86rem;color:var(--muted)"><?= htmlspecialchars($req['specialization'] ?? '') ?> · <?= htmlspecialchars($req['hospital_name']) ?></div>
        </div>
        <div style="display:flex;gap:.4rem">
          <form method="POST">
            <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
            <input type="hidden" name="action" value="approve">
            <input type="hidden" name="request_id" value="<?= (int)$req['id'] ?>">
            <button class="mc-btn mc-btn-primary mc-btn-sm" type="submit">Approve</button>
          </form>
          <form method="POST">
            <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
            <input type="hidden" name="action" value="deny">
            <input type="hidden" name="request_id" value="<?= (int)$req['id'] ?>">
            <button class="mc-btn mc-btn-ghost mc-btn-sm" type="submit">Deny</button>
          </form>
        </div>
      </div>
    <?php endforeach; ?>
  </div>
</div>
<?php endif; ?>

<?php if (!empty($activeLabTokens)): ?>
<div class="mc-panel">
  <div class="mc-panel-h"><h2>Active lab tokens</h2></div>
  <div class="mc-list">
    <?php foreach ($activeLabTokens as $tok): ?>
      <div class="mc-list-item">
        <div>
          <div class="mc-mono" style="font-size:1.1rem;color:var(--warn)"><?= htmlspecialchars($tok['lab_token'] ?? 'LT-XXXXX') ?></div>
          <div style="font-size:.86rem;color:var(--muted)"><?= htmlspecialchars($tok['doctor_name']) ?> · <?= htmlspecialchars($tok['hospital_name']) ?></div>
        </div>
        <div style="font-size:.85rem;font-weight:700;color:var(--muted)"><?= (int)($tok['done_tests'] ?? 0) ?>/<?= (int)($tok['total_tests'] ?? 0) ?> done</div>
      </div>
    <?php endforeach; ?>
  </div>
</div>
<?php endif; ?>

<?php if (!empty($upcomingAppointments)): ?>
<div class="mc-panel">
  <div class="mc-panel-h">
    <h2>Upcoming appointments</h2>
    <a href="<?= APP_URL ?>/patient/appointments.php" style="font-weight:800;color:var(--accent);font-size:.9rem">View all</a>
  </div>
  <div class="mc-list">
    <?php foreach ($upcomingAppointments as $apt): ?>
      <div class="mc-list-item">
        <div>
          <strong>#<?= htmlspecialchars((string)($apt['serial_number'] ?? '-')) ?> · Dr. <?= htmlspecialchars($apt['doctor_name']) ?></strong>
          <div style="font-size:.86rem;color:var(--muted)"><?= htmlspecialchars($apt['specialization'] ?? '') ?> · <?= htmlspecialchars($apt['hospital_name']) ?> · <?= htmlspecialchars($apt['appointment_date']) ?></div>
        </div>
      </div>
    <?php endforeach; ?>
  </div>
</div>
<?php endif; ?>

<div class="mc-panel">
  <div class="mc-panel-h">
    <h2>Recent prescriptions</h2>
    <a href="<?= APP_URL ?>/patient/prescriptions.php" style="font-weight:800;color:var(--accent);font-size:.9rem">All prescriptions</a>
  </div>
  <?php if (empty($recentRx)): ?>
    <p style="margin:0;color:var(--muted);font-size:.92rem">এখনো কোনো প্রেসক্রিপশন নেই।</p>
  <?php else: ?>
    <div class="mc-list">
      <?php foreach ($recentRx as $rx): ?>
        <a class="mc-list-item" href="<?= APP_URL ?>/patient/prescriptions.php?rx=<?= urlencode($rx['prescription_uid']) ?>">
          <div>
            <strong class="mc-mono"><?= htmlspecialchars($rx['prescription_uid']) ?></strong>
            <div style="font-size:.86rem;color:var(--muted)">Dr. <?= htmlspecialchars($rx['doctor_name']) ?> · <?= (int)$rx['medicines_count'] ?> medicines</div>
          </div>
          <span style="font-weight:800;color:var(--accent)">Open →</span>
        </a>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</div>

<?php if (!empty($dashMedications)): ?>
<div class="mc-panel" id="medicine-guide">
  <div class="mc-panel-h">
    <h2>ওষুধ কেন খাচ্ছেন</h2>
    <a href="<?= APP_URL ?>/patient/medications.php" style="font-weight:800;color:var(--accent);font-size:.9rem">Full guide</a>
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

<?php require dirname(__DIR__) . '/layout/portal_shell_end.php'; ?>
