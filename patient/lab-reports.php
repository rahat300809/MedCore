<?php
require_once __DIR__ . '/../app/config/app.php';
require_once __DIR__ . '/../app/config/database.php';
require_once __DIR__ . '/../app/middleware/AuthMiddleware.php';
require_once __DIR__ . '/../app/services/AuditService.php';
require_once __DIR__ . '/../app/services/QueueService.php';
require_once __DIR__ . '/../app/views/partials/live_status.php';
require_once __DIR__ . '/../app/services/LabCatalogService.php';

requireAuth('PATIENT');

$db        = getDB();
LabCatalogService::ensureSchema($db);
if (isset($_GET['district'])) {
    $_SESSION['patient_district'] = trim($_GET['district']);
}
$patientDistrict = trim($_SESSION['patient_district'] ?? '');
$dbLabDistricts = $db->query("
    SELECT DISTINCT COALESCE(NULLIF(district, ''), city) AS dist
    FROM hospitals
    WHERE verification_status = 'VERIFIED' AND COALESCE(NULLIF(district, ''), city) IS NOT NULL AND COALESCE(NULLIF(district, ''), city) != ''
    ORDER BY dist ASC
")->fetchAll(PDO::FETCH_COLUMN);
$allLabDistricts = mc_bd_districts($dbLabDistricts);
$patientId = (int)$_SESSION['patient_id'];

// Handle lab report upload by patient
$error = '';
$success = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['upload_report'])) {
    validateCsrf();

    $reportName     = trim($_POST['report_name'] ?? '');
    $laboratoryName = trim($_POST['laboratory_name'] ?? '');
    $testDate       = trim($_POST['test_date'] ?? date('Y-m-d'));
    $summary        = trim($_POST['result_summary'] ?? '');

    $upload    = $_FILES['report_file'] ?? null;
    $hasUpload = $upload && $upload['error'] !== UPLOAD_ERR_NO_FILE;
    $parsed    = DateTime::createFromFormat('!Y-m-d', $testDate);

    if (empty($reportName)) {
        $error = 'Please provide the report or test name.';
    } elseif (!$parsed || $parsed->format('Y-m-d') !== $testDate || $testDate > date('Y-m-d')) {
        $error = 'Please choose a valid test date that is not in the future.';
    } elseif (!$hasUpload && $summary === '') {
        $error = 'Attach the report file or write a short summary of the result.';
    } elseif ($hasUpload && ($problem = mc_upload_problem($upload['name'], (int)$upload['error'], (int)$upload['size']))) {
        $error = $problem;
    } else {
        $filePath = null;
        if ($hasUpload) {
            $file = $_FILES['report_file'];
            $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
            if (in_array($ext, ALLOWED_DOC_EXTENSIONS)) {
                $dir = UPLOAD_PATH . '/lab-reports';
                if (!is_dir($dir)) {
                    mkdir($dir, 0755, true);
                }
                $filename = 'lab_' . $patientId . '_' . bin2hex(random_bytes(8)) . '.' . $ext;
                $target = $dir . '/' . $filename;
                if (move_uploaded_file($file['tmp_name'], $target)) {
                    $filePath = 'lab-reports/' . $filename;
                }
            }
        }

        $stmt = $db->prepare("
            INSERT INTO lab_reports
                (patient_id, report_name, test_date, laboratory_name, result_summary, file_path, uploaded_by, verified)
            VALUES (?, ?, ?, ?, ?, ?, ?, 0)
        ");
        $stmt->execute([
            $patientId, $reportName, $testDate, $laboratoryName, $summary, $filePath, $_SESSION['user_id']
        ]);

        AuditService::log('UPLOAD_LAB_REPORT', [
            'user_id'    => $_SESSION['user_id'],
            'patient_id' => $patientId,
            'metadata'   => ['report_name' => $reportName, 'laboratory' => $laboratoryName],
        ]);

        $success = 'Diagnostic report submitted successfully.';
    }
}

// Fetch official hospital-assigned diagnostics & imaging
$stmtDiag = $db->prepare("
    SELECT pd.*, h.name AS hospital_name, h.type AS hospital_type,
           d.full_name AS doctor_name, d.specialization AS doctor_spec
    FROM patient_diagnostics pd
    JOIN hospitals h ON pd.hospital_id = h.id
    LEFT JOIN doctors d ON pd.ordered_by_doctor_id = d.id
    WHERE pd.patient_id = ?
    ORDER BY pd.test_date DESC, pd.id DESC
");
$stmtDiag->execute([$patientId]);
$diagnostics = $stmtDiag->fetchAll();

// Fetch self-uploaded or legacy lab reports
$stmtLab = $db->prepare("
    SELECT * FROM lab_reports
    WHERE patient_id = ?
    ORDER BY test_date DESC, id DESC
");
$stmtLab->execute([$patientId]);
$legacyReports = $stmtLab->fetchAll();

// Fetch token-tracked prescription lab orders and their lab test results
$stmtLabOrders = $db->prepare("
    SELECT plo.*,
           h.name AS hospital_name, h.city AS hospital_city,
           fh.name AS fulfilling_hospital_name,
           d.full_name AS doctor_name, d.specialization AS doctor_spec,
           l.name AS assigned_lab_name, l.lab_uid AS assigned_lab_uid,
           rx.prescription_uid
    FROM prescription_lab_orders plo
    JOIN hospitals h ON plo.hospital_id = h.id
    LEFT JOIN hospitals fh ON plo.fulfilling_hospital_id = fh.id
    JOIN doctors d ON plo.doctor_id = d.id
    LEFT JOIN laboratories l ON plo.laboratory_id = l.id
    LEFT JOIN prescriptions rx ON plo.prescription_id = rx.id
    WHERE plo.patient_id = ?
    ORDER BY plo.created_at DESC
");
$stmtLabOrders->execute([$patientId]);
$prescriptionLabOrders = $stmtLabOrders->fetchAll();

$labOrdersWithDetails = [];
$labProgress = array_column(QueueService::labForPatient($db, $patientId, true), null, 'id');
$completedOrdersCount = 0;
$allOrderTestNames = [];
foreach ($prescriptionLabOrders as $ord) {
    $stmtTests = $db->prepare("
        SELECT lot.*,
               ltr.id AS result_id, ltr.result_summary, ltr.result_value, ltr.reference_range,
               ltr.result_status, ltr.technician_name, ltr.uploaded_at AS result_uploaded_at,
               res_lab.name AS result_lab_name, res_lab.lab_uid AS result_lab_uid,
               res_hosp.name AS result_hospital_name
        FROM lab_order_tests lot
        LEFT JOIN lab_test_results ltr ON ltr.lab_order_test_id = lot.id
        LEFT JOIN laboratories res_lab ON ltr.laboratory_id = res_lab.id
        LEFT JOIN hospitals res_hosp ON ltr.hospital_id = res_hosp.id
        WHERE lot.lab_order_id = ?
        ORDER BY lot.id ASC
    ");
    $stmtTests->execute([$ord['id']]);
    $tests = $stmtTests->fetchAll();

    foreach ($tests as &$t) {
        $allOrderTestNames[] = $t['test_name'];
        $t['files'] = [];
        if (!empty($t['result_id'])) {
            $stmtFiles = $db->prepare("SELECT * FROM lab_result_files WHERE lab_test_result_id = ? ORDER BY id ASC");
            $stmtFiles->execute([$t['result_id']]);
            $t['files'] = $stmtFiles->fetchAll();
        }
    }
    unset($t);

    $ord['tests'] = $tests;
    if ($ord['status'] === 'COMPLETED') $completedOrdersCount++;
    $labOrdersWithDetails[] = $ord;
}
$availMap = LabCatalogService::getAvailabilityForTests($db, $allOrderTestNames);

$ordersCount  = count($labOrdersWithDetails);
$totalCount   = count($diagnostics) + count($legacyReports) + $ordersCount;
$imagingCount = 0;
$pathCount    = count($legacyReports);

foreach ($diagnostics as $d) {
    if (in_array($d['modality'], ['XRAY','MRI','CT_SCAN','ULTRASOUND','ECG','ECHOCARDIOGRAM','ENDOSCOPY'])) {
        $imagingCount++;
    } else {
        $pathCount++;
    }
}


$activeTab = $_GET['tab'] ?? (isset($_POST['upload_report']) ? 'uploads' : 'orders');
$csrf = generateCsrfToken();
$doctorLabel = static function (?string $name): string {
    if (!$name) return '—';
    return mc_dr($name);
};

require_once __DIR__ . '/../app/views/portal/navs.php';
$portalRole = 'Patient';
$portalRoleBn = 'Patient portal';
$portalUser = $_SESSION['name'] ?? 'Patient';
$portalMeta = ($_SESSION['patient_uid'] ?? '') . ' · Labs';
$portalTitle = 'Lab reports';
$portalSubtitle = 'টোকেন অর্ডার ও ডায়াগনস্টিক রেজাল্ট';
$portalNav = mc_patient_nav('labs');
require __DIR__ . '/../app/views/layout/portal_shell_start.php';
?>

<?php if ($success): ?><div class="mc-alert mc-alert-ok"><?= htmlspecialchars($success) ?></div><?php endif; ?>
<?php if ($error): ?><div class="mc-error"><?= htmlspecialchars($error) ?></div><?php endif; ?>

<div class="mc-stats">
  <div class="mc-stat"><div class="l">Lab tokens</div><div class="v"><?= (int)$ordersCount ?></div></div>
  <div class="mc-stat"><div class="l">Completed</div><div class="v"><?= (int)$completedOrdersCount ?></div></div>
  <div class="mc-stat"><div class="l">Imaging</div><div class="v"><?= (int)$imagingCount ?></div></div>
  <div class="mc-stat"><div class="l">Reports</div><div class="v"><?= (int)$totalCount ?></div></div>
</div>

<div class="mc-panel">
  <div style="display:flex;gap:.35rem;flex-wrap:wrap">
    <?php foreach (['orders' => 'Token orders', 'diagnostics' => 'Hospital diagnostics', 'uploads' => 'My uploads'] as $k => $lbl): ?>
      <a class="mc-btn mc-btn-sm <?= $activeTab === $k ? 'mc-btn-primary' : 'mc-btn-ghost' ?>" href="?tab=<?= $k ?>"><?= $lbl ?></a>
    <?php endforeach; ?>
  </div>
</div>

<?php if ($activeTab === 'orders' || $activeTab === 'all'): ?>
<div class="mc-panel">
  <div class="mc-panel-h" style="flex-wrap:wrap;gap:.5rem">
    <h2>Prescription lab tokens</h2>
    <form method="GET" style="display:flex;align-items:center;gap:.4rem">
      <input type="hidden" name="tab" value="orders">
      <label for="pt-district" style="font-size:.8rem;color:var(--muted);font-weight:700">Your district:</label>
      <select id="pt-district" name="district" onchange="this.form.submit()" style="padding:.35rem .6rem;border:1px solid var(--line);border-radius:8px;font-size:.82rem;background:#fff">
        <option value="">All districts</option>
        <?php foreach ($allLabDistricts as $dist): ?>
          <option value="<?= htmlspecialchars($dist) ?>" <?= strcasecmp($patientDistrict, $dist) === 0 ? 'selected' : '' ?>><?= htmlspecialchars($dist) ?></option>
        <?php endforeach; ?>
      </select>
    </form>
  </div>
  <?php if (empty($labOrdersWithDetails)): ?>
    <p style="margin:0;color:var(--muted)">কোনো ল্যাব টোকেন নেই।</p>
  <?php else: ?>
    <div class="mc-list">
      <?php foreach ($labOrdersWithDetails as $ord): ?>
        <div class="mc-list-item" style="align-items:flex-start;flex-wrap:wrap;gap:.75rem">
          <div style="flex:1;min-width:220px">
            <strong><code class="mc-mono"><?= htmlspecialchars($ord['lab_token']) ?></code></strong>
            <?php if (!empty($ord['fulfilling_hospital_name'])): ?>
              <span class="mc-badge mc-badge-info" style="margin-left:.35rem">
                <?= htmlspecialchars($ord['fulfilling_hospital_name']) ?> · Q-<?= str_pad((string)($ord['queue_number'] ?? 0), 2, '0', STR_PAD_LEFT) ?> (<?= htmlspecialchars($ord['queue_status'] ?? 'QUEUED') ?>)
              </span>
            <?php endif; ?>
            <?php if ((float)($ord['total_amount'] ?? 0) > 0): ?>
              <span class="mc-badge <?= ($ord['payment_status'] ?? '') === 'PAID' ? 'mc-badge-ok' : 'mc-badge-warn' ?>" style="margin-left:.35rem">
                Bill: ৳<?= number_format((float)$ord['total_amount'], 0) ?> · <?= htmlspecialchars($ord['payment_status'] ?? 'UNPAID') ?>
              </span>
            <?php endif; ?>
            <div style="font-size:.86rem;color:var(--muted);margin-top:.25rem">
              <?= htmlspecialchars($doctorLabel($ord['doctor_name'] ?? null)) ?>
              · Prescribed at <?= htmlspecialchars($ord['hospital_name']) ?>
              · <?= date('d M Y', strtotime($ord['created_at'])) ?>
            </div>
            <?php if (isset($labProgress[$ord['id']]) && !in_array($ord['status'], ['CANCELLED', 'EXPIRED'], true)): ?>
              <div data-live-lab="<?= (int)$ord['id'] ?>" aria-live="polite"><?= mc_lab_steps_html($labProgress[$ord['id']]) ?></div>
            <?php endif; ?>
            <?php if (!empty($ord['tests'])): ?>
              <div style="margin-top:.55rem;display:grid;gap:.45rem">
                <?php foreach ($ord['tests'] as $t):
                  $tKey = mb_strtolower(trim($t['test_name']));
                  $avails = $availMap[$tKey] ?? [];
                ?>
                  <div style="font-size:.86rem;padding:.55rem .75rem;border:1px solid var(--line);border-radius:10px;background:#fafbfc">
                    <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:.35rem">
                      <strong><?= htmlspecialchars($t['test_name']) ?></strong>
                      <div>
                        <?php if ((float)($t['unit_price'] ?? 0) > 0): ?>
                          <span style="font-weight:700;color:#0f766e;margin-right:.35rem">৳<?= number_format((float)$t['unit_price'], 0) ?></span>
                        <?php endif; ?>
                        <span class="lab-status"><?= htmlspecialchars($t['status'] ?? ($t['result_status'] ?? 'PENDING')) ?></span>
                      </div>
                    </div>
                    <?php if (!empty($avails) && empty($t['result_id'])):
                      if ($patientDistrict !== '') {
                          usort($avails, function ($a, $b) use ($patientDistrict) {
                              $aMatch = strcasecmp($a['district'] ?? '', $patientDistrict) === 0 ? 0 : 1;
                              $bMatch = strcasecmp($b['district'] ?? '', $patientDistrict) === 0 ? 0 : 1;
                              return ($aMatch !== $bMatch) ? ($aMatch <=> $bMatch) : ($a['price_bdt'] <=> $b['price_bdt']);
                          });
                      }
                      $minAvailPrice = min(array_map(fn($a) => (float)$a['price_bdt'], $avails));
                    ?>
                      <details style="margin-top:.4rem;padding-top:.35rem;border-top:1px dashed #e2e8f0">
                        <summary style="cursor:pointer;font-size:0.78rem;font-weight:700;color:#0f766e;user-select:none;list-style:none">
                          <i class="bi bi-hospital"></i> Available in <?= count($avails) ?> hospital(s) · from ৳<?= number_format($minAvailPrice, 0) ?> <span style="font-weight:500;color:#475569">(click to compare prices)</span>
                        </summary>
                        <div style="display:flex;flex-wrap:wrap;gap:.35rem;margin-top:.4rem">
                          <?php foreach ($avails as $idx => $av):
                            $inDist = ($patientDistrict !== '' && strcasecmp($av['district'] ?? '', $patientDistrict) === 0);
                          ?>
                            <span style="font-size:0.78rem;padding:4px 10px;border-radius:10px;background:<?= $inDist ? '#f0fdfa' : ($idx === 0 ? '#ecfdf5' : '#fff') ?>;border:1px solid <?= $inDist ? '#14b8a6' : ($idx === 0 ? '#6ee7b7' : '#cbd5e1') ?>;color:#0f172a">
                              <strong><?= htmlspecialchars($av['hospital_name']) ?></strong>
                              <?php if (!empty($av['district'])): ?><span style="color:#64748b;font-size:0.72rem">(<?= htmlspecialchars($av['district']) ?>)</span><?php endif; ?>:
                              <strong style="color:#0f766e">৳<?= number_format((float)$av['price_bdt'], 0) ?></strong> · <?= htmlspecialchars($av['turnaround_label']) ?>
                              <?php if ($inDist): ?><span style="color:#0f766e;font-weight:700;margin-left:3px">★ In your district</span><?php endif; ?>
                            </span>
                          <?php endforeach; ?>
                        </div>
                      </details>
                    <?php endif; ?>
                    <?php if (!empty($t['result_id'])): ?>
                      <div style="margin-top:.35rem;padding:.45rem .6rem;border-radius:8px;background:#f0fdf4;border:1px solid #bbf7d0">
                        <div style="display:flex;flex-wrap:wrap;gap:.4rem;align-items:center;margin-bottom:.25rem">
                          <span class="lab-status <?= ($t['result_status'] ?? '') === 'CRITICAL' ? 'danger' : (($t['result_status'] ?? '') === 'ABNORMAL' ? 'warn' : 'ok') ?>"><?= htmlspecialchars($t['result_status'] ?? 'NORMAL') ?></span>
                          <?php if (!empty($t['result_value'])): ?>
                            <span>Result: <b><?= htmlspecialchars($t['result_value']) ?></b><?= !empty($t['reference_range']) ? ' <span style="color:var(--muted)">(Ref: ' . htmlspecialchars($t['reference_range']) . ')</span>' : '' ?></span>
                          <?php endif; ?>
                        </div>
                        <?php if (!empty($t['result_summary'])): ?>
                          <div style="color:#1e293b;margin-top:.15rem"><?= nl2br(htmlspecialchars($t['result_summary'])) ?></div>
                        <?php endif; ?>
                        <div style="font-size:.76rem;color:var(--muted);margin-top:.25rem">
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
          <span class="lab-status"><?= htmlspecialchars($ord['status']) ?></span>
        </div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</div>
<?php endif; ?>

<?php if ($activeTab === 'diagnostics'): ?>
<div class="mc-panel">
  <div class="mc-panel-h"><h2>Hospital diagnostics</h2></div>
  <?php if (empty($diagnostics)): ?>
    <p style="margin:0;color:var(--muted)">কোনো hospital diagnostic নেই।</p>
  <?php else: ?>
    <div style="overflow:auto">
      <table class="lab-table">
        <thead><tr><th>Test and findings</th><th>Type</th><th>Hospital</th><th>Date</th><th>Doctor</th><th>File</th></tr></thead>
        <tbody>
          <?php foreach ($diagnostics as $d): ?>
            <tr>
              <td>
                <strong><?= htmlspecialchars($d['title'] ?: ($d['modality'] ?: 'Diagnostic')) ?></strong>
                <?php foreach (['findings' => 'Findings', 'impression' => 'Impression'] as $k => $lbl): if (!empty($d[$k])): ?>
                  <div class="mc-cell-sub"><b><?= $lbl ?>:</b> <?= nl2br(htmlspecialchars($d[$k])) ?></div>
                <?php endif; endforeach; ?>
              </td>
              <td><?= htmlspecialchars(str_replace('_', ' ', $d['modality'] ?? '—')) ?></td>
              <td><?= htmlspecialchars($d['hospital_name']) ?></td>
              <td><?= !empty($d['test_date']) ? date('d M Y', strtotime($d['test_date'])) : '—' ?></td>
              <td><?= htmlspecialchars($doctorLabel($d['doctor_name'] ?? null)) ?></td>
              <td>
                <?php if (!empty($d['file_path'])): ?>
                  <a class="mc-btn mc-btn-secondary mc-btn-sm" target="_blank" rel="noopener" href="<?= htmlspecialchars(mc_file_url('diag_id', (int)$d['id'])) ?>">Open</a>
                <?php elseif (!empty($d['drive_url']) && preg_match('#^https?://#i', $d['drive_url'])): ?>
                  <a class="mc-btn mc-btn-secondary mc-btn-sm" target="_blank" rel="noopener noreferrer" href="<?= htmlspecialchars($d['drive_url']) ?>">Open link</a>
                <?php else: ?>—<?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</div>
<?php endif; ?>

<?php if ($activeTab === 'uploads'): ?>
<div class="mc-panel">
  <div class="mc-panel-h"><h2>Upload a report</h2></div>
  <form method="POST" enctype="multipart/form-data">
    <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
    <input type="hidden" name="upload_report" value="1">
    <label class="mc-field"><span>Report name</span><input type="text" name="report_name" required></label>
    <label class="mc-field"><span>Laboratory</span><input type="text" name="laboratory_name"></label>
    <label class="mc-field"><span>Test date</span><input type="date" name="test_date" value="<?= date('Y-m-d') ?>"></label>
    <label class="mc-field"><span>Summary</span><textarea name="result_summary" rows="3"></textarea></label>
    <label class="mc-field"><span>File (PDF/JPG/PNG)</span><input type="file" name="report_file" accept=".pdf,.jpg,.jpeg,.png,.webp"></label>
    <button type="submit" class="mc-btn mc-btn-primary" style="margin-top:1rem">Upload</button>
  </form>
</div>
<div class="mc-panel">
  <div class="mc-panel-h"><h2>Uploaded reports</h2></div>
  <?php if (empty($legacyReports)): ?>
    <p style="margin:0;color:var(--muted)">কোনো uploaded report নেই।</p>
  <?php else: ?>
    <div class="mc-list">
      <?php foreach ($legacyReports as $r): ?>
        <div class="mc-list-item">
          <div>
            <strong><?= htmlspecialchars($r['report_name']) ?></strong>
            <div style="font-size:.86rem;color:var(--muted)">
              <?= htmlspecialchars($r['laboratory_name'] ?? '—') ?>
              · <?= !empty($r['test_date']) ? date('d M Y', strtotime($r['test_date'])) : '—' ?>
            </div>
            <?php if (!empty($r['result_summary'])): ?><div class="mc-cell-sub"><?= htmlspecialchars($r['result_summary']) ?></div><?php endif; ?>
          </div>
          <?php if (!empty($r['file_path'])): ?>
            <a class="mc-btn mc-btn-secondary mc-btn-sm" href="<?= htmlspecialchars(mc_file_url('report_id', (int)$r['id'])) ?>">Open</a>
          <?php endif; ?>
        </div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</div>
<?php endif; ?>

<script src="<?= APP_URL ?>/assets/js/live-status.js?v=1" defer></script>
<?php require __DIR__ . '/../app/views/layout/portal_shell_end.php'; ?>