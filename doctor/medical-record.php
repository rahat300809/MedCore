<?php
require_once __DIR__ . '/../app/config/app.php';
require_once __DIR__ . '/../app/config/database.php';
require_once __DIR__ . '/../app/middleware/AuthMiddleware.php';
require_once __DIR__ . '/../app/services/AuditService.php';
require_once __DIR__ . '/../app/services/LabCatalogService.php';
require_once __DIR__ . '/includes/session_bar.php';

requireDoctorHospitalContext();

$db         = getDB();
LabCatalogService::ensureSchema($db);
$doctorId   = (int)$_SESSION['doctor_id'];
$hospitalId = (int)$_SESSION['hospital_id'];
$patientId  = (int)($_GET['patient_id'] ?? $_GET['patient'] ?? 0);

if (!$patientId) {
    header('Location: ' . APP_URL . '/doctor/patient-search.php');
    exit;
}

// 1. Verify Active Access Session (CRITICAL SECURITY CHECK)
$stmtSession = $db->prepare("
    SELECT s.*
    FROM access_sessions s
    WHERE s.doctor_id = ? AND s.patient_id = ? AND s.hospital_id = ?
      AND s.status = 'ACTIVE' AND s.expires_at > NOW()
    ORDER BY s.expires_at DESC
    LIMIT 1
");
$stmtSession->execute([$doctorId, $patientId, $hospitalId]);
$accessSession = $stmtSession->fetch();
if ($accessSession) {
    $accessSession['seconds_remaining'] = max(0, strtotime($accessSession['expires_at']) - time());
}

if (!$accessSession) {
    AuditService::log(AuditService::UNAUTHORIZED_ACCESS, [
        'user_id'    => $_SESSION['user_id'],
        'doctor_id'  => $doctorId,
        'patient_id' => $patientId,
        'hospital_id'=> $hospitalId,
        'severity'   => 'WARNING',
        'metadata'   => ['reason' => 'No active consent session when accessing medical record'],
    ]);
    $_SESSION['flash'] = ['type' => 'error', 'msg' => 'Active consent required. Please search and request patient access first.'];
    header('Location: ' . APP_URL . '/doctor/patient-search.php?q=PT-' . str_pad($patientId, 6, '0', STR_PAD_LEFT));
    exit;
}

// Handle revoke session from doctor side
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['end_session'])) {
    validateCsrf();
    $db->prepare("UPDATE access_sessions SET status = 'EXPIRED', revoked_at = NOW() WHERE id = ?")
       ->execute([$accessSession['id']]);
    require_once __DIR__ . '/../app/services/QueueService.php';
    QueueService::finishVisit($db, $doctorId, $hospitalId, $patientId);
    AuditService::log('SESSION_ENDED_BY_DOCTOR', [
        'user_id'    => $_SESSION['user_id'],
        'doctor_id'  => $doctorId,
        'patient_id' => $patientId,
        'hospital_id'=> $hospitalId,
    ]);
    $_SESSION['flash'] = ['type' => 'info', 'msg' => 'Medical record access session ended safely.'];
    header('Location: ' . APP_URL . '/doctor/patient-search.php');
    exit;
}

// 2. Fetch Patient Details
$stmtPatient = $db->prepare("
    SELECT p.*, u.email, u.phone, u.last_login_at
    FROM patients p
    JOIN users u ON u.id = p.user_id
    WHERE p.id = ?
");
$stmtPatient->execute([$patientId]);
$patient = $stmtPatient->fetch();

if (!$patient) {
    header('Location: ' . APP_URL . '/doctor/patient-search.php');
    exit;
}

$age = date_diff(new DateTime($patient['date_of_birth']), new DateTime())->y;
$clinicalSummary = getPatientExecutiveClinicalSummary($db, $patientId);

// Log authorized access
AuditService::log(AuditService::VIEW_MEDICAL_HISTORY, [
    'user_id'    => $_SESSION['user_id'],
    'doctor_id'  => $doctorId,
    'patient_id' => $patientId,
    'hospital_id'=> $hospitalId,
    'metadata'   => ['session_id' => $accessSession['id']],
]);

// 3. Fetch Medical History (Conditions)
$stmtHistory = $db->prepare("
    SELECT mh.*, d.full_name AS doctor_name
    FROM medical_histories mh
    LEFT JOIN doctors d ON mh.created_by = d.id
    WHERE mh.patient_id = ?
    ORDER BY mh.diagnosed_date DESC, mh.id DESC
");
$stmtHistory->execute([$patientId]);
$conditions = $stmtHistory->fetchAll();

// 4. Fetch Allergies
$stmtAllergies = $db->prepare("
    SELECT pa.*, a.name AS allergy_name, a.type AS allergy_type, a.description AS allergy_desc
    FROM patient_allergies pa
    JOIN allergies a ON a.id = pa.allergy_id
    WHERE pa.patient_id = ?
    ORDER BY FIELD(pa.severity, 'LIFE_THREATENING', 'SEVERE', 'MODERATE', 'MILD')
");
$stmtAllergies->execute([$patientId]);
$allergies = $stmtAllergies->fetchAll();

// 5. Fetch Active & Past Medications
$stmtMeds = $db->prepare("
    SELECT pm.*, m.generic_name, m.brand_name, m.strength, m.dosage_form,
           d.full_name AS doctor_name
    FROM patient_medications pm
    JOIN medications m ON pm.medication_id = m.id
    LEFT JOIN doctors d ON pm.prescribed_by = d.id
    WHERE pm.patient_id = ?
    ORDER BY FIELD(pm.status, 'ACTIVE', 'COMPLETED', 'DISCONTINUED'), pm.started_at DESC
");
$stmtMeds->execute([$patientId]);
$medications = $stmtMeds->fetchAll();

// 6. Fetch Prescriptions
$stmtRx = $db->prepare("
    SELECT rx.*, d.full_name AS doctor_name, d.specialization, h.name AS hospital_name,
           (SELECT COUNT(*) FROM prescription_medicines pm WHERE pm.prescription_id = rx.id) AS medicine_count
    FROM prescriptions rx
    JOIN doctors d ON rx.doctor_id = d.id
    JOIN hospitals h ON rx.hospital_id = h.id
    WHERE rx.patient_id = ?
    ORDER BY rx.created_at DESC
");
$stmtRx->execute([$patientId]);
$prescriptions = $stmtRx->fetchAll();

// 7. Fetch Lab Reports
$stmtLabs = $db->prepare("
    SELECT * FROM lab_reports
    WHERE patient_id = ?
    ORDER BY test_date DESC
");
$stmtLabs->execute([$patientId]);
$labReports = $stmtLabs->fetchAll();

// 7.0 Fetch hospital imaging and diagnostics
$stmtDiag = $db->prepare("
    SELECT pd.*, h.name AS hospital_name
    FROM patient_diagnostics pd
    LEFT JOIN hospitals h ON pd.hospital_id = h.id
    WHERE pd.patient_id = ?
    ORDER BY pd.test_date DESC, pd.id DESC
");
$stmtDiag->execute([$patientId]);
$diagnostics = $stmtDiag->fetchAll();

// 7.1 Fetch Prescription Lab Orders, Tests, Results & Attached Files
$stmtPatientLabOrders = $db->prepare("
    SELECT plo.*, l.name AS lab_name, h.name AS hospital_name, fh.name AS fulfilling_hospital_name, d.full_name AS doctor_name,
           (SELECT COUNT(*) FROM lab_order_tests lot WHERE lot.lab_order_id = plo.id) AS total_tests,
           (SELECT COUNT(*) FROM lab_order_tests lot2 WHERE lot2.lab_order_id = plo.id AND lot2.status = 'COMPLETED') AS done_tests
    FROM prescription_lab_orders plo
    LEFT JOIN laboratories l ON plo.laboratory_id = l.id
    LEFT JOIN hospitals h ON plo.hospital_id = h.id
    LEFT JOIN hospitals fh ON plo.fulfilling_hospital_id = fh.id
    LEFT JOIN doctors d ON plo.doctor_id = d.id
    WHERE plo.patient_id = ?
    ORDER BY plo.created_at DESC
");
$stmtPatientLabOrders->execute([$patientId]);
$patientLabOrders = $stmtPatientLabOrders->fetchAll();

foreach ($patientLabOrders as &$ploItem) {
    $stmtOrdTests = $db->prepare("
        SELECT lot.*,
               ltr.id AS result_id, ltr.result_summary, ltr.result_value, ltr.reference_range,
               ltr.result_status, ltr.technician_name, ltr.uploaded_at AS result_uploaded_at,
               res_lab.name AS result_lab_name, res_hosp.name AS result_hospital_name
        FROM lab_order_tests lot
        LEFT JOIN lab_test_results ltr ON ltr.lab_order_test_id = lot.id
        LEFT JOIN laboratories res_lab ON ltr.laboratory_id = res_lab.id
        LEFT JOIN hospitals res_hosp ON ltr.hospital_id = res_hosp.id
        WHERE lot.lab_order_id = ?
        ORDER BY lot.id ASC
    ");
    $stmtOrdTests->execute([$ploItem['id']]);
    $ordTests = $stmtOrdTests->fetchAll();
    foreach ($ordTests as &$ot) {
        $ot['files'] = [];
        if (!empty($ot['result_id'])) {
            $stF = $db->prepare("SELECT * FROM lab_result_files WHERE lab_test_result_id = ? ORDER BY id ASC");
            $stF->execute([$ot['result_id']]);
            $ot['files'] = $stF->fetchAll();
        }
    }
    unset($ot);
    $ploItem['tests'] = $ordTests;
}
unset($ploItem);

// 8. Fetch Consultations History
$stmtCons = $db->prepare("
    SELECT c.*, d.full_name AS doctor_name, d.specialization, h.name AS hospital_name,
           dept.name AS department_name
    FROM consultations c
    JOIN doctors d ON c.doctor_id = d.id
    JOIN hospitals h ON c.hospital_id = h.id
    LEFT JOIN departments dept ON c.department_id = dept.id
    WHERE c.patient_id = ?
    ORDER BY c.consultation_date DESC
");
$stmtCons->execute([$patientId]);
$consultations = $stmtCons->fetchAll();

$hasCriticalAllergy = false;
foreach ($allergies as $alg) {
    if (in_array($alg['severity'], ['SEVERE', 'LIFE_THREATENING'])) {
        $hasCriticalAllergy = true;
        break;
    }
}
?>
<?php
require_once __DIR__ . '/../app/views/portal/navs.php';
$waitingQueueCount = mc_doctor_shell_setup($db, $doctorId, $hospitalId, $accessSession, 'medical-record');
$portalRole = 'Doctor';
$portalRoleBn = 'Clinical portal';
$portalAccent = '#0f766e';
$portalUser = $_SESSION['name'] ?? 'Doctor';
$portalMeta = ($_SESSION['hospital_name'] ?? '') . ' · Medical record';
$portalTitle = $patient['full_name'] ?? 'Medical record';
$portalSubtitle = ($patient['patient_uid'] ?? '') . ' · Authorized clinical record';
$portalNav = mc_doctor_nav('search', $waitingQueueCount);
ob_start();
?>
<div style="display:flex;gap:.45rem;flex-wrap:wrap;align-items:center">
  <span class="lab-status warn"><i class="bi bi-hourglass-split"></i> <strong id="timer-text" class="mc-mono">--:--</strong></span>
  <a href="<?= APP_URL ?>/doctor/create-prescription.php?patient_id=<?= $patientId ?>" class="mc-btn mc-btn-primary mc-btn-sm">
    <i class="bi bi-plus-circle-fill"></i> New Rx
  </a>
  <form method="POST" style="display:inline;margin:0" onsubmit="return confirm('Are you sure you want to end this medical record session?');">
    <?= csrfField() ?>
    <input type="hidden" name="end_session" value="1">
    <button type="submit" class="mc-btn mc-btn-danger mc-btn-sm"><i class="bi bi-x-circle"></i> End session</button>
  </form>
</div>
<?php
$portalTopAction = ob_get_clean();
$extraHead = <<<'CSS'
<style>
  .tab-pane { display:none; }
  .tab-pane.active { display:block; }
  .active-patient-session-bar { position: relative !important; top: auto !important; z-index: 1 !important; }
  .mc-tabs { flex-wrap: wrap !important; overflow-x: visible !important; gap: .4rem !important; }
  .record-stats { display:grid; gap:.75rem; grid-template-columns:repeat(2,1fr); margin-bottom:1rem; }
  @media (min-width:900px) { .record-stats { grid-template-columns:repeat(5,1fr); } }

  /* 3D Diagnostic AI Modal */
  .ai-lab-modal-overlay {
    position: fixed; inset: 0; background: rgba(15, 23, 42, 0.65); backdrop-filter: blur(8px);
    z-index: 9999; display: flex; align-items: center; justify-content: center; padding: 16px;
  }
  .ai-lab-modal-box {
    background: #ffffff; border-radius: 22px; width: 100%; max-width: 780px; max-height: 88vh;
    display: flex; flex-direction: column; overflow: hidden;
    box-shadow: 0 30px 60px -15px rgba(15, 23, 42, 0.28), inset 0 1px 0 #ffffff;
    border: 1.5px solid #cbd5e1;
  }
  .ai-lab-modal-head {
    display: flex; justify-content: space-between; align-items: center; padding: 16px 22px;
    border-bottom: 1.5px solid var(--line); background: #fafbfc;
  }
  .ai-lab-modal-body {
    padding: 22px; overflow-y: auto; flex: 1;
  }
  .ai-lab-modal-foot {
    display: flex; justify-content: flex-end; gap: 8px; padding: 14px 22px;
    border-top: 1.5px solid var(--line); background: #fafbfc;
  }
  .ai-icon-chip {
    width: 40px; height: 40px; border-radius: 12px; background: linear-gradient(135deg, #0f766e, #0284c7);
    color: #fff; display: inline-flex; align-items: center; justify-content: center; font-size: 1.25rem;
    box-shadow: 0 4px 10px rgba(15, 118, 110, 0.25);
  }
</style>
CSS;
require __DIR__ . '/../app/views/layout/portal_shell_start.php';
?>

<?php if ($hasCriticalAllergy): ?>
  <div class="mc-alert mc-alert-danger">
    <i class="bi bi-exclamation-triangle-fill"></i>
    <strong>CRITICAL CLINICAL ALERT:</strong> Severe/life-threatening allergies documented. Review the Allergies tab before prescribing.
  </div>
<?php endif; ?>

<div class="mc-panel" style="background:linear-gradient(135deg,#0b2538 0%,#0f766e 100%);color:#fff;border:0">
  <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:1rem">
    <div>
      <div style="display:flex;align-items:center;gap:.5rem;flex-wrap:wrap">
        <h2 style="font-size:1.4rem;color:#fff;margin:0"><?= htmlspecialchars($patient['full_name']) ?></h2>
        <span class="mc-mono" style="background:rgba(255,255,255,.18);padding:.2rem .55rem;border-radius:7px;font-size:.82rem"><?= htmlspecialchars($patient['patient_uid']) ?></span>
        <span style="background:#059669;color:#fff;padding:.2rem .55rem;border-radius:999px;font-size:.74rem;font-weight:800"><i class="bi bi-shield-check"></i> Consent verified</span>
      </div>
      <div style="display:flex;flex-wrap:wrap;gap:.5rem 1.2rem;font-size:.88rem;opacity:.92;margin-top:.55rem">
        <span><?= $age ?> yrs (<?= date('d M Y', strtotime($patient['date_of_birth'])) ?>) · <?= ucfirst(strtolower($patient['gender'])) ?></span>
        <span>Blood: <strong><?= htmlspecialchars($patient['blood_group'] ?? 'Unknown') ?></strong></span>
        <span>NID: ●●●● <?= htmlspecialchars($patient['nid_last4']) ?></span>
        <span>Emergency: <?= htmlspecialchars($patient['emergency_contact_name'] ?? 'N/A') ?> (<?= htmlspecialchars($patient['emergency_contact_phone'] ?? 'N/A') ?>)</span>
      </div>
    </div>
    <a href="<?= APP_URL ?>/doctor/create-prescription.php?patient_id=<?= $patientId ?>" class="mc-btn mc-btn-secondary">
      <i class="bi bi-prescription2"></i> Start consultation &amp; Rx
    </a>
  </div>
</div>

<div class="record-stats">
  <div class="mc-stat"><div class="l">Conditions</div><div class="v"><?= count($conditions) ?></div></div>
  <div class="mc-stat"><div class="l">Medications</div><div class="v"><?= count($medications) ?></div></div>
  <div class="mc-stat"><div class="l">Allergies</div><div class="v" style="color:<?= $hasCriticalAllergy ? 'var(--danger)' : 'var(--accent)' ?>"><?= count($allergies) ?></div></div>
  <div class="mc-stat"><div class="l">Prescriptions</div><div class="v"><?= count($prescriptions) ?></div></div>
  <div class="mc-stat"><div class="l">Lab reports</div><div class="v"><?= count($labReports) ?></div></div>
</div>

<div class="mc-tabs" role="tablist">
  <button type="button" class="mc-tab active" onclick="switchTab('tab-summary', this)"><i class="bi bi-stars"></i> Executive summary</button>
  <button type="button" class="mc-tab" onclick="switchTab('tab-conditions', this)"><i class="bi bi-heart-pulse-fill"></i> History <span class="mc-tab-count"><?= count($conditions) ?></span></button>
  <button type="button" class="mc-tab" onclick="switchTab('tab-allergies', this)"><i class="bi bi-exclamation-octagon-fill"></i> Allergies <span class="mc-tab-count"><?= count($allergies) ?></span></button>
  <button type="button" class="mc-tab" onclick="switchTab('tab-medications', this)"><i class="bi bi-capsule-pill"></i> Medications <span class="mc-tab-count"><?= count($medications) ?></span></button>
  <button type="button" class="mc-tab" onclick="switchTab('tab-prescriptions', this)"><i class="bi bi-prescription2"></i> Prescriptions <span class="mc-tab-count"><?= count($prescriptions) ?></span></button>
  <button type="button" class="mc-tab" onclick="switchTab('tab-labs', this)"><i class="bi bi-file-earmark-medical"></i> Lab reports <span class="mc-tab-count"><?= count($labReports) ?></span></button>
  <button type="button" class="mc-tab" onclick="switchTab('tab-imaging', this)"><i class="bi bi-image"></i> Imaging <span class="mc-tab-count"><?= count($diagnostics) ?></span></button>
  <button type="button" class="mc-tab" onclick="switchTab('tab-consultations', this)"><i class="bi bi-journal-medical"></i> Consultations <span class="mc-tab-count"><?= count($consultations) ?></span></button>
</div>

<div id="tab-summary" class="tab-pane active">
  <?php renderExecutiveClinicalSummary($clinicalSummary, false); ?>
</div>

<div id="tab-conditions" class="tab-pane">
  <div class="mc-panel">
    <div class="mc-panel-h"><h2>Chronic illnesses &amp; diagnosed conditions</h2><span class="lab-status info"><?= count($conditions) ?> records</span></div>
    <?php if (empty($conditions)): ?>
      <p style="margin:0;color:var(--muted)">No prior chronic conditions or diagnoses recorded.</p>
    <?php else: ?>
      <div style="overflow-x:auto">
        <table class="lab-table">
          <thead><tr><th>Condition</th><th>ICD</th><th>Status</th><th>Date</th><th>By</th><th>Notes</th></tr></thead>
          <tbody>
            <?php foreach ($conditions as $cond): ?>
              <tr>
                <td>
                  <strong><?= htmlspecialchars($cond['condition_name']) ?></strong>
                  <?php if ($cond['description']): ?><div style="font-size:.82rem;color:var(--muted)"><?= htmlspecialchars($cond['description']) ?></div><?php endif; ?>
                </td>
                <td class="mc-mono"><?= htmlspecialchars($cond['icd_code'] ?? 'N/A') ?></td>
                <td><span class="lab-status <?= in_array($cond['status'], ['ACTIVE','CHRONIC']) ? 'warn' : 'ok' ?>"><?= htmlspecialchars($cond['status']) ?></span></td>
                <td><?= $cond['diagnosed_date'] ? date('d M Y', strtotime($cond['diagnosed_date'])) : 'Undated' ?></td>
                <td><?= htmlspecialchars($cond['doctor_name'] ? mc_dr($cond['doctor_name']) : 'System') ?></td>
                <td><?= htmlspecialchars($cond['notes'] ?? '—') ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </div>
</div>

<div id="tab-allergies" class="tab-pane">
  <div class="mc-panel">
    <div class="mc-panel-h"><h2>Allergies &amp; adverse drug reactions</h2><span class="lab-status danger"><?= count($allergies) ?> documented</span></div>
    <?php if (empty($allergies)): ?>
      <p style="margin:0;color:var(--muted)">No known drug, food, or environmental allergies documented.</p>
    <?php else: ?>
      <div style="overflow-x:auto">
        <table class="lab-table">
          <thead><tr><th>Allergen</th><th>Category</th><th>Severity</th><th>Reaction</th><th>Verification</th></tr></thead>
          <tbody>
            <?php foreach ($allergies as $alg):
              $sev = $alg['severity'] ?? '';
              $sCls = in_array($sev, ['LIFE_THREATENING', 'SEVERE']) ? 'danger' : ($sev === 'MODERATE' ? 'warn' : 'info');
            ?>
              <tr style="<?= $sCls === 'danger' ? 'background:#fef2f2' : '' ?>">
                <td><strong style="<?= $sCls === 'danger' ? 'color:var(--danger)' : '' ?>"><?= htmlspecialchars($alg['allergy_name']) ?></strong></td>
                <td><span class="lab-status"><?= htmlspecialchars($alg['allergy_type']) ?></span></td>
                <td><span class="lab-status <?= $sCls ?>"><?= htmlspecialchars(str_replace('_', ' ', $sev)) ?></span></td>
                <td><?= htmlspecialchars($alg['reaction'] ?? 'General sensitivity') ?></td>
                <td><span class="lab-status <?= $alg['verified'] ? 'ok' : '' ?>"><?= $alg['verified'] ? 'Verified' : 'Patient reported' ?></span></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </div>
</div>

<div id="tab-medications" class="tab-pane">
  <div class="mc-panel">
    <div class="mc-panel-h"><h2>Current &amp; past medications</h2><span class="lab-status info"><?= count($medications) ?> total</span></div>
    <?php if (empty($medications)): ?>
      <p style="margin:0;color:var(--muted)">No medications currently recorded.</p>
    <?php else: ?>
      <div style="overflow-x:auto">
        <table class="lab-table">
          <thead><tr><th>Medicine</th><th>Dosage</th><th>Frequency</th><th>Route</th><th>Status</th><th>Started</th><th>Prescriber</th></tr></thead>
          <tbody>
            <?php foreach ($medications as $med): ?>
              <tr>
                <td>
                  <strong><?= htmlspecialchars($med['brand_name'] ?: $med['generic_name']) ?></strong>
                  <?php if ($med['brand_name'] && $med['generic_name']): ?>
                    <div style="font-size:.82rem;color:var(--muted)"><?= htmlspecialchars($med['generic_name']) ?></div>
                  <?php endif; ?>
                </td>
                <td><?= htmlspecialchars($med['dosage'] ?? $med['strength'] ?? 'Standard') ?> · <?= htmlspecialchars($med['dosage_form']) ?></td>
                <td><span class="lab-status"><?= htmlspecialchars($med['frequency'] ?? 'As directed') ?></span></td>
                <td><?= htmlspecialchars($med['route']) ?></td>
                <td><span class="lab-status <?= $med['status'] === 'ACTIVE' ? 'ok' : ($med['status'] === 'COMPLETED' ? '' : 'danger') ?>"><?= htmlspecialchars($med['status']) ?></span></td>
                <td><?= $med['started_at'] ? date('d M Y', strtotime($med['started_at'])) : '—' ?></td>
                <td><?= $med['prescribed_by'] == $doctorId ? '<strong>' . htmlspecialchars(mc_dr($med['doctor_name'])) . '</strong> (You)' : 'Attending Physician' ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </div>
</div>

<div id="tab-prescriptions" class="tab-pane">
  <div class="mc-panel">
    <div class="mc-panel-h">
      <h2>Prescriptions history</h2>
      <a href="<?= APP_URL ?>/doctor/create-prescription.php?patient_id=<?= $patientId ?>" class="mc-btn mc-btn-primary mc-btn-sm"><i class="bi bi-plus-lg"></i> Issue Rx</a>
    </div>
    <?php if (empty($prescriptions)): ?>
      <p style="margin:0;color:var(--muted)">No past prescriptions found for this patient.</p>
    <?php else: ?>
      <div style="overflow-x:auto">
        <table class="lab-table">
          <thead><tr><th>Rx ID</th><th>Date</th><th>Doctor</th><th>Hospital</th><th>Diagnosis</th><th>Medicines</th><th>Status</th></tr></thead>
          <tbody>
            <?php foreach ($prescriptions as $rx): ?>
              <tr>
                <td class="mc-mono" style="color:var(--accent)"><?= htmlspecialchars($rx['prescription_uid']) ?></td>
                <td><?= date('d M Y, h:i A', strtotime($rx['created_at'])) ?></td>
                <td><?= $rx['doctor_id'] == $doctorId ? '<strong>' . htmlspecialchars(mc_dr($rx['doctor_name'])) . '</strong>' : 'Licensed Physician' ?></td>
                <td><?= htmlspecialchars($rx['hospital_name']) ?></td>
                <td><?= htmlspecialchars($rx['diagnosis'] ?? 'Clinical Evaluation') ?></td>
                <td><span class="lab-status info"><?= (int)$rx['medicine_count'] ?> items</span></td>
                <td><span class="lab-status ok"><?= htmlspecialchars($rx['status']) ?></span></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </div>
</div>

<div id="tab-labs" class="tab-pane">
  <?php if (!empty($patientLabOrders)): ?>
    <div class="mc-panel">
      <div class="mc-panel-h"><h2>Prescribed lab tokens &amp; results (<?= count($patientLabOrders) ?>)</h2></div>
      <div style="display:grid;gap:.85rem">
        <?php foreach ($patientLabOrders as $plo):
          $oCls = $plo['status'] === 'COMPLETED' ? 'ok' : ($plo['status'] === 'IN_PROGRESS' ? 'info' : 'warn');
        ?>
          <div style="padding:.85rem 1rem;border:1px solid var(--line);border-radius:12px;background:#fff">
            <div style="display:flex;justify-content:space-between;align-items:flex-start;flex-wrap:wrap;gap:.5rem;margin-bottom:.5rem">
              <div>
                <strong class="mc-mono" style="color:var(--accent);font-size:1rem"><?= htmlspecialchars($plo['lab_token']) ?></strong>
                <?php if (!empty($plo['fulfilling_hospital_name'])): ?>
                  <span class="mc-badge mc-badge-info" style="margin-left:.35rem">
                    <?= htmlspecialchars($plo['fulfilling_hospital_name']) ?> · Q-<?= str_pad((string)($plo['queue_number'] ?? 0), 2, '0', STR_PAD_LEFT) ?> (<?= htmlspecialchars($plo['queue_status'] ?? 'QUEUED') ?>)
                  </span>
                <?php endif; ?>
                <?php if ((float)($plo['total_amount'] ?? 0) > 0): ?>
                  <span class="mc-badge <?= ($plo['payment_status'] ?? '') === 'PAID' ? 'mc-badge-ok' : 'mc-badge-warn' ?>" style="margin-left:.35rem">
                    Bill: ৳<?= number_format((float)$plo['total_amount'], 0) ?> · <?= htmlspecialchars($plo['payment_status'] ?? 'UNPAID') ?>
                  </span>
                <?php endif; ?>
                <div style="font-size:.82rem;color:var(--muted);margin-top:.2rem">
                  <?= htmlspecialchars(mc_dr($plo['doctor_name'])) ?> · Prescribed at <?= htmlspecialchars($plo['hospital_name']) ?> · <?= date('d M Y', strtotime($plo['created_at'])) ?>
                  · <?= (int)$plo['done_tests'] ?>/<?= (int)$plo['total_tests'] ?> tests done
                </div>
              </div>
              <span class="lab-status <?= $oCls ?>"><?= htmlspecialchars(str_replace('_', ' ', $plo['status'])) ?></span>
            </div>

            <?php if (!empty($plo['tests'])): ?>
              <div style="display:grid;gap:.45rem">
                <?php foreach ($plo['tests'] as $t): ?>
                  <div style="padding:.55rem .75rem;border:1px solid var(--line);border-radius:10px;background:#f8fafc;font-size:.86rem">
                    <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:.35rem">
                      <strong><?= htmlspecialchars($t['test_name']) ?> <span style="font-weight:400;color:var(--muted)">(<?= htmlspecialchars($t['test_category'] ?: 'General') ?>)</span></strong>
                      <div>
                        <?php if ((float)($t['unit_price'] ?? 0) > 0): ?>
                          <span style="font-weight:700;color:#0f766e;margin-right:.35rem">৳<?= number_format((float)$t['unit_price'], 0) ?></span>
                        <?php endif; ?>
                        <span class="lab-status <?= ($t['status'] ?? '') === 'COMPLETED' ? 'ok' : 'warn' ?>"><?= htmlspecialchars($t['status'] ?? 'PENDING') ?></span>
                      </div>
                    </div>
                    <?php if (!empty($t['result_id'])): ?>
                      <div style="margin-top:.35rem;padding:.45rem .6rem;border-radius:8px;background:#f0fdf4;border:1px solid #bbf7d0">
                        <div style="display:flex;flex-wrap:wrap;gap:.4rem;align-items:center">
                          <span class="lab-status <?= ($t['result_status'] ?? '') === 'CRITICAL' ? 'danger' : (($t['result_status'] ?? '') === 'ABNORMAL' ? 'warn' : 'ok') ?>"><?= htmlspecialchars($t['result_status'] ?? 'NORMAL') ?></span>
                          <?php if (!empty($t['result_value'])): ?>
                            <span>Result: <b><?= htmlspecialchars($t['result_value']) ?></b><?= !empty($t['reference_range']) ? ' <span style="color:var(--muted)">(Ref: ' . htmlspecialchars($t['reference_range']) . ')</span>' : '' ?></span>
                          <?php endif; ?>
                        </div>
                        <?php if (!empty($t['result_summary'])): ?>
                          <div style="color:#1e293b;margin-top:.2rem"><?= nl2br(htmlspecialchars($t['result_summary'])) ?></div>
                        <?php endif; ?>
                        <div style="font-size:.76rem;color:var(--muted);margin-top:.2rem">
                          <?php if (!empty($t['result_lab_name'])): ?>Lab: <strong><?= htmlspecialchars($t['result_lab_name']) ?></strong><?php endif; ?>
                          <?php if (!empty($t['result_hospital_name'])): ?> · <?= htmlspecialchars($t['result_hospital_name']) ?><?php endif; ?>
                          <?php if (!empty($t['technician_name'])): ?> · Tech: <?= htmlspecialchars($t['technician_name']) ?><?php endif; ?>
                          <?php if (!empty($t['result_uploaded_at'])): ?> · <?= date('d M Y, h:i A', strtotime($t['result_uploaded_at'])) ?><?php endif; ?>
                        </div>
                        <?php if (!empty($t['files'])): ?>
                          <div style="display:flex;flex-wrap:wrap;gap:.5rem;margin-top:.45rem;align-items:center">
                            <?php foreach ($t['files'] as $f):
                              $fUrl = mc_file_url('result_file_id', (int)$f['id']);
                              $isImg = (($f['file_type'] ?? '') === 'IMAGE') || preg_match('/\.(jpe?g|png|webp)$/i', (string)($f['original_name'] ?? ''));
                            ?>
                              <div style="display:inline-flex;flex-direction:column;gap:.25rem">
                                <?php if ($isImg): ?>
                                  <a target="_blank" rel="noopener" href="<?= htmlspecialchars($fUrl) ?>" title="Click to view full image">
                                    <img src="<?= htmlspecialchars($fUrl) ?>" alt="<?= htmlspecialchars($f['original_name'] ?: 'Lab report') ?>" style="max-width:140px;max-height:95px;border-radius:8px;border:1px solid #cbd5e1;object-fit:cover">
                                  </a>
                                <?php endif; ?>
                                <a class="mc-btn mc-btn-secondary mc-btn-sm" target="_blank" rel="noopener" href="<?= htmlspecialchars($fUrl) ?>"><i class="bi bi-file-earmark-arrow-down"></i> <?= htmlspecialchars($f['original_name'] ?: 'Open report') ?></a>
                              </div>
                            <?php endforeach; ?>
                          </div>
                        <?php endif; ?>
                      </div>
                    <?php endif; ?>
                  </div>
                <?php endforeach; ?>
              </div>
            <?php endif; ?>
          </div>
        <?php endforeach; ?>
      </div>
    </div>
  <?php endif; ?>

  <div class="mc-panel">
    <div class="mc-panel-h">
      <h2>Diagnostic lab reports (<?= count($labReports) ?>)</h2>
      <?php if (!empty($labReports)): ?>
        <button type="button" class="mc-btn mc-btn-primary mc-btn-sm" onclick="runComprehensiveLabAI(<?= $patientId ?>)">
          <i class="bi bi-clipboard2-pulse"></i> Synthesize All Labs
        </button>
      <?php endif; ?>
    </div>
    <?php if (empty($labReports)): ?>
      <p style="margin:0;color:var(--muted)">No diagnostic lab reports uploaded for this patient.</p>
    <?php else: ?>
      <div style="overflow-x:auto">
        <table class="lab-table">
          <thead><tr><th>Test / Report</th><th>Date</th><th>Laboratory</th><th>Result summary</th><th>Status</th><th>AI Actions</th></tr></thead>
          <tbody>
            <?php foreach ($labReports as $lab): ?>
              <tr>
                <td>
                  <strong><?= htmlspecialchars($lab['report_name']) ?></strong>
                  <?php if (!empty($lab['file_path'])): ?>
                    <div><a class="mc-link" target="_blank" rel="noopener" href="<?= htmlspecialchars(mc_file_url('report_id', (int)$lab['id'])) ?>"><i class="bi bi-file-earmark-arrow-down"></i> Open file</a></div>
                  <?php endif; ?>
                </td>
                <td><?= $lab['test_date'] ? date('d M Y', strtotime($lab['test_date'])) : '—' ?></td>
                <td><?= htmlspecialchars($lab['laboratory_name'] ?? 'Diagnostic Center') ?></td>
                <td><?= htmlspecialchars($lab['result_summary'] ?? 'Attached document') ?></td>
                <td><span class="lab-status <?= $lab['verified'] ? 'ok' : 'warn' ?>"><?= $lab['verified'] ? 'Verified' : 'Pending' ?></span></td>
                <td>
                  <button type="button" class="mc-btn mc-btn-soft mc-btn-sm" onclick="analyzeSingleReport(<?= (int)$lab['id'] ?>, '<?= htmlspecialchars(addslashes($lab['report_name'])) ?>')">
                    <i class="bi bi-file-medical"></i> Clinical Review
                  </button>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </div>
</div>

<div id="tab-imaging" class="tab-pane">
  <div class="mc-panel">
    <div class="mc-panel-h"><h2>Imaging and hospital diagnostics (<?= count($diagnostics) ?>)</h2></div>
    <?php if (empty($diagnostics)): ?>
      <p style="margin:0;color:var(--muted)">No imaging or hospital diagnostics recorded for this patient.</p>
    <?php else: ?>
      <div style="overflow-x:auto">
        <table class="lab-table">
          <thead><tr><th>Study and findings</th><th>Type</th><th>Hospital</th><th>Date</th><th>File</th></tr></thead>
          <tbody>
            <?php foreach ($diagnostics as $dg): ?>
              <tr>
                <td>
                  <strong><?= htmlspecialchars($dg['title']) ?></strong>
                  <?php foreach (['findings' => 'Findings', 'impression' => 'Impression'] as $k => $lbl): if (!empty($dg[$k])): ?>
                    <div class="mc-cell-sub"><b><?= $lbl ?>:</b> <?= nl2br(htmlspecialchars($dg[$k])) ?></div>
                  <?php endif; endforeach; ?>
                </td>
                <td><?= htmlspecialchars(str_replace('_', ' ', $dg['modality'])) ?></td>
                <td><?= htmlspecialchars($dg['hospital_name'] ?? '—') ?></td>
                <td><?= $dg['test_date'] ? date('d M Y', strtotime($dg['test_date'])) : '—' ?></td>
                <td>
                  <?php if (!empty($dg['file_path'])): ?>
                    <a class="mc-btn mc-btn-secondary mc-btn-sm" target="_blank" rel="noopener" href="<?= htmlspecialchars(mc_file_url('diag_id', (int)$dg['id'])) ?>">Open</a>
                  <?php elseif (!empty($dg['drive_url']) && preg_match('#^https?://#i', $dg['drive_url'])): ?>
                    <a class="mc-btn mc-btn-secondary mc-btn-sm" target="_blank" rel="noopener noreferrer" href="<?= htmlspecialchars($dg['drive_url']) ?>">Open link</a>
                  <?php else: ?>—<?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </div>
</div>

<!-- 3D Diagnostic AI Modal -->
<div id="aiLabModal" class="ai-lab-modal-overlay" style="display:none">
  <div class="ai-lab-modal-box">
    <div class="ai-lab-modal-head">
      <div style="display:flex;align-items:center;gap:.65rem">
        <span class="ai-icon-chip"><i class="bi bi-cpu-fill"></i></span>
        <div>
          <h3 id="aiLabModalTitle" style="margin:0;font-size:1.12rem;color:#0f172a">Diagnostic Report Interpretation</h3>
          <p style="margin:.15rem 0 0;font-size:.78rem;color:var(--muted)">Reference intervals &amp; patient history summary</p>
        </div>
      </div>
      <button type="button" class="mc-btn mc-btn-ghost mc-btn-sm" onclick="closeAiLabModal()"><i class="bi bi-x-lg"></i></button>
    </div>
    <div class="ai-lab-modal-body">
      <div id="aiLabModalLoading" style="text-align:center;padding:2.5rem">
        <div class="spinner-border text-primary" role="status"></div>
        <p style="margin-top:.75rem;font-weight:700;color:var(--accent)">Cross-analyzing biomarker levels, reference intervals, and clinical risk...</p>
      </div>
      <div id="aiLabModalContent" style="display:none"></div>
    </div>
    <div class="ai-lab-modal-foot">
      <button type="button" class="mc-btn mc-btn-secondary mc-btn-sm" onclick="closeAiLabModal()">Close</button>
      <button type="button" class="mc-btn mc-btn-primary mc-btn-sm" id="btnCopyLabNotes" onclick="copyLabAiNotes()"><i class="bi bi-clipboard"></i> Copy Clinical Notes</button>
    </div>
  </div>
</div>

<div id="tab-consultations" class="tab-pane">
  <div class="mc-panel">
    <div class="mc-panel-h"><h2>Past consultations (<?= count($consultations) ?>)</h2></div>
    <?php if (empty($consultations)): ?>
      <p style="margin:0;color:var(--muted)">No prior consultations recorded.</p>
    <?php else: ?>
      <div style="overflow-x:auto">
        <table class="lab-table">
          <thead><tr><th>ID</th><th>Date</th><th>Doctor</th><th>Hospital / Dept</th><th>Complaint</th><th>Advice</th></tr></thead>
          <tbody>
            <?php foreach ($consultations as $cons): ?>
              <tr>
                <td class="mc-mono"><?= htmlspecialchars($cons['consultation_uid']) ?></td>
                <td><?= date('d M Y', strtotime($cons['consultation_date'])) ?></td>
                <td><?= htmlspecialchars(mc_dr($cons['doctor_name'])) ?></td>
                <td><?= htmlspecialchars($cons['hospital_name']) ?> · <?= htmlspecialchars($cons['department_name'] ?? 'OPD') ?></td>
                <td><?= htmlspecialchars($cons['chief_complaint'] ?? 'General checkup') ?></td>
                <td><?= htmlspecialchars($cons['advice'] ?? '—') ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </div>
</div>

<script>
let secondsLeft = <?= (int)($accessSession['seconds_remaining'] ?? 1800) ?>;
const timerEl = document.getElementById('timer-text');

function updateTimer() {
  if (!timerEl) return;
  if (secondsLeft <= 0) {
    timerEl.textContent = 'Expired';
    alert('Your 30-minute authorized access session has expired. Please re-request consent if needed.');
    window.location.href = '<?= APP_URL ?>/doctor/patient-search.php';
    return;
  }
  const mins = Math.floor(secondsLeft / 60);
  const secs = secondsLeft % 60;
  timerEl.textContent = `${mins.toString().padStart(2, '0')}:${secs.toString().padStart(2, '0')}`;
  secondsLeft--;
}
updateTimer();
setInterval(updateTimer, 1000);

function switchTab(tabId, btn) {
  document.querySelectorAll('.tab-pane').forEach(p => p.classList.remove('active'));
  document.querySelectorAll('.mc-tab').forEach(b => b.classList.remove('active'));
  document.getElementById(tabId).classList.add('active');
  btn.classList.add('active');
}

let lastLabClinicalSummary = '';

function closeAiLabModal() {
  document.getElementById('aiLabModal').style.display = 'none';
}

async function analyzeSingleReport(reportId, reportTitle) {
  const modal = document.getElementById('aiLabModal');
  const loading = document.getElementById('aiLabModalLoading');
  const content = document.getElementById('aiLabModalContent');
  const title = document.getElementById('aiLabModalTitle');

  title.textContent = 'AI Diagnostic Review: ' + reportTitle;
  modal.style.display = 'flex';
  loading.style.display = 'block';
  content.style.display = 'none';
  content.innerHTML = '';

  try {
    const res = await fetch('<?= APP_URL ?>/api/doctor/analyze-report.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ patient_id: <?= $patientId ?>, report_id: reportId })
    });
    const data = await res.json();
    loading.style.display = 'none';
    content.style.display = 'block';

    if (data.success && data.analysis) {
      renderLabAiAnalysis(data.analysis);
    } else {
      content.innerHTML = `<p class="text-danger">${data.error || 'Diagnostic interpretation failed.'}</p>`;
    }
  } catch (err) {
    loading.style.display = 'none';
    content.style.display = 'block';
    content.innerHTML = `<p class="text-danger">Network error connecting to Diagnostic AI engine: ${err.message}</p>`;
  }
}

async function runComprehensiveLabAI(patientId) {
  const modal = document.getElementById('aiLabModal');
  const loading = document.getElementById('aiLabModalLoading');
  const content = document.getElementById('aiLabModalContent');
  const title = document.getElementById('aiLabModalTitle');

  title.textContent = '⚡ Comprehensive Patient Lab Synthesis & Clinical Risk Profile';
  modal.style.display = 'flex';
  loading.style.display = 'block';
  content.style.display = 'none';
  content.innerHTML = '';

  try {
    const res = await fetch('<?= APP_URL ?>/api/doctor/analyze-report.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ patient_id: patientId })
    });
    const data = await res.json();
    loading.style.display = 'none';
    content.style.display = 'block';

    if (data.success && data.analysis) {
      renderLabAiAnalysis(data.analysis);
    } else {
      content.innerHTML = `<p class="text-danger">${data.error || 'Comprehensive lab interpretation failed.'}</p>`;
    }
  } catch (err) {
    loading.style.display = 'none';
    content.style.display = 'block';
    content.innerHTML = `<p class="text-danger">Network error connecting to Diagnostic AI engine: ${err.message}</p>`;
  }
}

function renderLabAiAnalysis(a) {
  const content = document.getElementById('aiLabModalContent');
  lastLabClinicalSummary = (a.diagnostic_summary || '') + "\n" + (a.recommended_clinical_actions || []).join("\n");

  let statusBadgeClass = 'ok';
  if (a.severity === 'CRITICAL' || a.severity === 'HIGH') statusBadgeClass = 'danger';
  else if (a.severity === 'MODERATE' || a.severity === 'ELEVATED') statusBadgeClass = 'warn';

  let html = `
    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:1rem;background:#f8fafc;padding:.75rem 1rem;border-radius:12px;border:1px solid var(--line)">
      <div>
        <span style="font-size:.78rem;font-weight:700;color:var(--muted);text-transform:uppercase">Diagnostic Severity:</span>
        <strong style="margin-left:.35rem;color:#0f172a">${a.severity || 'NORMAL'}</strong>
      </div>
      <span class="lab-status ${statusBadgeClass}">${a.severity || 'EVALUATED'}</span>
    </div>

    <div style="margin-bottom:1rem;padding:1rem;background:#ffffff;border:1.5px solid #e2e8f0;border-radius:12px">
      <h4 style="margin:0 0 .4rem;font-size:.95rem;color:var(--accent)"><i class="bi bi-file-earmark-medical-fill"></i> Clinical Impression &amp; Findings</h4>
      <p style="margin:0;font-size:.9rem;line-height:1.6;color:#1e293b">${a.diagnostic_summary || 'No acute abnormalities found.'}</p>
    </div>
  `;

  if (a.abnormal_markers && a.abnormal_markers.length > 0) {
    html += `
      <div style="margin-bottom:1rem;padding:1rem;background:var(--danger-soft);border:1px solid #fecdca;border-radius:12px">
        <h4 style="margin:0 0 .5rem;font-size:.92rem;color:var(--danger)"><i class="bi bi-exclamation-octagon-fill"></i> Flagged Abnormal Markers</h4>
        <div style="overflow-x:auto">
          <table style="width:100%;font-size:.85rem;border-collapse:collapse">
            <thead>
              <tr style="border-bottom:1px solid #fecdca;text-align:left;color:#991b1b">
                <th style="padding:4px 6px">Biomarker</th>
                <th style="padding:4px 6px">Observed Value</th>
                <th style="padding:4px 6px">Standard Reference</th>
                <th style="padding:4px 6px">Interpretation</th>
              </tr>
            </thead>
            <tbody>
              ${a.abnormal_markers.map(m => `
                <tr style="border-bottom:1px solid rgba(254,205,202,0.5)">
                  <td style="padding:6px;font-weight:700">${m.marker || m.name || ''}</td>
                  <td style="padding:6px;color:#991b1b;font-weight:800">${m.value || ''}</td>
                  <td style="padding:6px;color:#64748b">${m.reference_range || 'Normal'}</td>
                  <td style="padding:6px">${m.clinical_implication || m.note || ''}</td>
                </tr>
              `).join('')}
            </tbody>
          </table>
        </div>
      </div>
    `;
  }

  if (a.differential_diagnoses && a.differential_diagnoses.length > 0) {
    html += `
      <div style="margin-bottom:1rem;padding:1rem;background:#f8fafc;border:1px solid var(--line);border-radius:12px">
        <h4 style="margin:0 0 .4rem;font-size:.92rem;color:#0f172a"><i class="bi bi-diagram-3-fill"></i> Differential Diagnoses Considered</h4>
        <ul style="margin:0.25rem 0 0 1.2rem;padding:0;font-size:.88rem;color:#334155">
          ${a.differential_diagnoses.map(d => `<li><strong>${d.condition || d.name || d}:</strong> ${d.likelihood ? `(${d.likelihood} likelihood) - ` : ''}${d.notes || ''}</li>`).join('')}
        </ul>
      </div>
    `;
  }

  if (a.recommended_clinical_actions && a.recommended_clinical_actions.length > 0) {
    html += `
      <div style="margin-bottom:1rem;padding:1rem;background:#f0fdfa;border:1px solid #99f6e4;border-radius:12px">
        <h4 style="margin:0 0 .4rem;font-size:.92rem;color:#0f766e"><i class="bi bi-check2-circle"></i> Recommended Next Clinical Actions</h4>
        <ul style="margin:0.25rem 0 0 1.2rem;padding:0;font-size:.88rem;color:#115e59">
          ${a.recommended_clinical_actions.map(act => `<li>${act}</li>`).join('')}
        </ul>
      </div>
    `;
  }

  if (a.doctor_to_patient_talking_points_bn) {
    html += `
      <div style="padding:1rem;background:#f0fdf4;border:1.5px solid #86efac;border-radius:12px;color:#166534">
        <h4 style="margin:0 0 .4rem;font-size:.92rem;color:#15803d"><i class="bi bi-chat-quote-fill"></i> রোগীকে সহজে বুঝিয়ে বলার পরামর্শ (বাংলায়):</h4>
        <p style="margin:0;font-size:.9rem;line-height:1.6">${a.doctor_to_patient_talking_points_bn}</p>
      </div>
    `;
  }

  if (a.rag_sources && a.rag_sources.length > 0) {
    html += `
      <div style="margin-top:0.85rem;padding-top:0.75rem;border-top:1px dashed var(--line);display:flex;flex-wrap:wrap;gap:0.35rem;align-items:center">
        <span style="font-size:0.76rem;font-weight:700;color:var(--accent)"><i class="bi bi-journal-medical"></i> Clinical references:</span>
        ${a.rag_sources.map(s => `<span class="lab-status ${s.type === 'patient_ehr' ? 'info' : 'ok'}" style="font-size:0.72rem">${s.title || s.id}</span>`).join('')}
      </div>
    `;
  }

  content.innerHTML = html;
}

function copyLabAiNotes() {
  if (lastLabClinicalSummary) {
    navigator.clipboard.writeText(lastLabClinicalSummary);
    alert('AI Clinical Notes copied to clipboard!');
  } else {
    alert('No report analysis to copy.');
  }
}
</script>
<?php require __DIR__ . '/../app/views/layout/portal_shell_end.php'; ?>
