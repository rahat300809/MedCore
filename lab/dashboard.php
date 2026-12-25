<?php
require_once __DIR__ . '/../app/config/app.php';
require_once __DIR__ . '/../app/config/database.php';
require_once __DIR__ . '/../app/middleware/AuthMiddleware.php';
require_once __DIR__ . '/../app/services/AuditService.php';
require_once __DIR__ . '/../app/services/QueueService.php';
require_once __DIR__ . '/../app/services/LabCatalogService.php';
require_once __DIR__ . '/../app/views/portal/navs.php';

requireLabContext();

$db         = getDB();
LabCatalogService::ensureSchema($db);
$labId      = (int)$_SESSION['lab_id'];
$hospitalId = (int)$_SESSION['hospital_id'];

$stmtLab = $db->prepare("
    SELECT l.*, h.name AS hospital_name
    FROM laboratories l
    JOIN hospital_laboratories hl ON hl.laboratory_id = l.id
    JOIN hospitals h ON h.id = hl.hospital_id
    WHERE l.id = ? AND hl.hospital_id = ?
");
$stmtLab->execute([$labId, $hospitalId]);
$lab = $stmtLab->fetch();

$stmtStats = $db->prepare("
    SELECT
        (SELECT COUNT(*) FROM prescription_lab_orders WHERE hospital_id = :h1 AND status = 'PENDING' AND expires_at > NOW()) AS pending_orders,
        (SELECT COUNT(*) FROM prescription_lab_orders WHERE hospital_id = :h2 AND status IN ('IN_PROGRESS','PARTIAL') AND expires_at > NOW()) AS in_progress,
        (SELECT COUNT(*) FROM prescription_lab_orders WHERE laboratory_id = :l1 AND status = 'COMPLETED') AS completed_by_lab,
        (SELECT COUNT(*) FROM prescription_lab_orders WHERE hospital_id = :h3 AND DATE(created_at) = CURDATE()) AS today_orders,
        (SELECT COUNT(*) FROM lab_test_results WHERE laboratory_id = :l2 AND DATE(uploaded_at) = CURDATE()) AS today_uploads
");
$stmtStats->execute([':h1'=>$hospitalId,':h2'=>$hospitalId,':l1'=>$labId,':h3'=>$hospitalId,':l2'=>$labId]);
$stats = $stmtStats->fetch() ?: [];

$stmtQueue = $db->prepare("
    SELECT plo.*, p.full_name AS patient_name, p.patient_uid,
           COUNT(lot.id) AS test_count
    FROM prescription_lab_orders plo
    JOIN patients p ON plo.patient_id = p.id
    LEFT JOIN lab_order_tests lot ON lot.lab_order_id = plo.id
    WHERE plo.fulfilling_hospital_id = ? AND plo.queue_status IN ('QUEUED','SAMPLE_COLLECTED','PROCESSING')
    GROUP BY plo.id
    ORDER BY CASE plo.queue_status WHEN 'PROCESSING' THEN 1 WHEN 'SAMPLE_COLLECTED' THEN 2 ELSE 3 END,
             plo.queue_number ASC, plo.updated_at ASC
    LIMIT 12
");
$stmtQueue->execute([$hospitalId]);
$labQueue = $stmtQueue->fetchAll();

$stmtOrders = $db->prepare("
    SELECT plo.*, p.full_name AS patient_name, p.patient_uid,
           d.full_name AS doctor_name,
           COUNT(lot.id) AS test_count
    FROM prescription_lab_orders plo
    JOIN patients p ON plo.patient_id = p.id
    JOIN doctors d ON plo.doctor_id = d.id
    LEFT JOIN lab_order_tests lot ON lot.lab_order_id = plo.id
    WHERE plo.hospital_id = ? AND plo.status IN ('PENDING','IN_PROGRESS','PARTIAL')
      AND plo.expires_at > NOW()
    GROUP BY plo.id
    ORDER BY plo.created_at DESC
    LIMIT 8
");
$stmtOrders->execute([$hospitalId]);
$pendingOrders = $stmtOrders->fetchAll();

$stmtRecent = $db->prepare("
    SELECT ltr.*, lot.test_name, lot.test_category,
           p.full_name AS patient_name, p.patient_uid,
           plo.lab_token
    FROM lab_test_results ltr
    JOIN lab_order_tests lot ON ltr.lab_order_test_id = lot.id
    JOIN prescription_lab_orders plo ON lot.lab_order_id = plo.id
    JOIN patients p ON plo.patient_id = p.id
    WHERE ltr.laboratory_id = ?
    ORDER BY ltr.uploaded_at DESC
    LIMIT 6
");
$stmtRecent->execute([$labId]);
$recentUploads = $stmtRecent->fetchAll();

$portalRole = 'Laboratory';
$portalRoleBn = 'Lab portal';
$portalUser = $lab['name'] ?? ($_SESSION['lab_name'] ?? 'Lab');
$portalMeta = ($_SESSION['lab_uid'] ?? '') . ' · ' . ($_SESSION['hospital_name'] ?? '');
$portalTitle = 'Today at the lab';
$portalSubtitle = 'টোকেন খুঁজুন, টেস্ট দেখুন, রিপোর্ট আপলোড করুন';
$portalNav = mc_lab_nav('dashboard');
$bodyClass = 'lab-desk';
require __DIR__ . '/../app/views/layout/portal_shell_start.php';
?>

<div class="lab-token-bar">
  <label for="dash-token">Enter ANY patient's lab token (even from another hospital)</label>
  <form method="GET" action="<?= APP_URL ?>/lab/search-token.php" class="lab-token-form">
    <input id="dash-token" type="text" name="token" required maxlength="12" placeholder="LT-XXXXX">
    <button class="mc-btn mc-btn-primary" type="submit">Look up &amp; Check-In</button>
    <a class="mc-btn mc-btn-secondary" href="<?= APP_URL ?>/lab/reports.php">All orders</a>
  </form>
</div>

<?php if (!empty($labQueue)): ?>
<div class="mc-panel" style="border-color:#99f6e4;background:#f0fdfa">
  <div class="mc-panel-h">
    <h2>Active lab queue (<?= htmlspecialchars($_SESSION['hospital_name'] ?? 'Hospital') ?>)</h2>
    <span class="lab-status info"><?= count($labQueue) ?> in queue</span>
  </div>
  <div style="overflow-x:auto">
    <table class="lab-table">
      <thead><tr><th>Queue #</th><th>Token</th><th>Patient</th><th>Tests</th><th>Bill / Paid</th><th>Stage</th><th></th></tr></thead>
      <tbody>
        <?php foreach ($labQueue as $q): ?>
          <tr>
            <td><strong>Q-<?= str_pad((string)($q['queue_number'] ?? 1), 2, '0', STR_PAD_LEFT) ?></strong></td>
            <td class="mc-mono" style="color:var(--accent)"><?= htmlspecialchars($q['lab_token']) ?></td>
            <td><strong><?= htmlspecialchars($q['patient_name']) ?></strong> <span class="mc-mono" style="font-size:.75rem;color:var(--muted)"><?= htmlspecialchars($q['patient_uid']) ?></span></td>
            <td><?= (int)$q['test_count'] ?></td>
            <td>৳<?= number_format((float)($q['total_amount'] ?? 0), 0) ?> / <strong>৳<?= number_format((float)($q['paid_amount'] ?? 0), 0) ?></strong> (<?= htmlspecialchars($q['payment_status'] ?? 'UNPAID') ?>)</td>
            <td><span class="lab-status info"><?= htmlspecialchars(str_replace('_', ' ', $q['queue_status'])) ?></span></td>
            <td><a class="mc-btn mc-btn-primary mc-btn-sm" href="<?= APP_URL ?>/lab/search-token.php?token=<?= urlencode($q['lab_token']) ?>">Process</a></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>
<?php endif; ?>

<div class="mc-stats">
  <div class="mc-stat"><div class="l">Pending</div><div class="v"><?= (int)($stats['pending_orders'] ?? 0) ?></div></div>
  <div class="mc-stat"><div class="l">In progress</div><div class="v"><?= (int)($stats['in_progress'] ?? 0) ?></div></div>
  <div class="mc-stat"><div class="l">Completed</div><div class="v"><?= (int)($stats['completed_by_lab'] ?? 0) ?></div></div>
  <div class="mc-stat"><div class="l">Average report time</div><div class="v"><?= QueueService::label(QueueService::reportMinutes($db, $hospitalId)) ?></div></div>
  <div class="mc-stat"><div class="l">Uploads today</div><div class="v"><?= (int)($stats['today_uploads'] ?? 0) ?></div></div>
</div>

<div class="mc-panel">
  <div class="mc-panel-h">
    <h2>Open orders</h2>
    <a href="<?= APP_URL ?>/lab/reports.php" class="mc-link">View all</a>
  </div>
  <?php if (empty($pendingOrders)): ?>
    <p style="color:var(--muted);margin:0">No open orders right now.</p>
  <?php else: ?>
    <div style="overflow-x:auto">
      <table class="lab-table">
        <thead>
          <tr>
            <th>Token</th>
            <th>Patient</th>
            <th>Doctor</th>
            <th>Tests</th>
            <th>Status</th>
            <th></th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($pendingOrders as $order):
            $oCls = $order['status'] === 'COMPLETED' ? 'ok' : ($order['status'] === 'IN_PROGRESS' ? 'info' : 'warn');
          ?>
            <tr>
              <td class="mc-mono" style="color:var(--accent)"><?= htmlspecialchars($order['lab_token']) ?></td>
              <td>
                <strong><?= htmlspecialchars($order['patient_name']) ?></strong>
                <div style="font-size:.8rem;color:var(--muted)"><?= htmlspecialchars($order['patient_uid']) ?></div>
              </td>
              <td>Dr. <?= htmlspecialchars(preg_replace('/^Dr\.?\s+/i', '', (string)$order['doctor_name'])) ?></td>
              <td><?= (int)$order['test_count'] ?></td>
              <td><span class="lab-status <?= $oCls ?>"><?= htmlspecialchars(str_replace('_', ' ', $order['status'])) ?></span></td>
              <td><a class="mc-btn mc-btn-secondary mc-btn-sm" href="<?= APP_URL ?>/lab/search-token.php?token=<?= urlencode($order['lab_token']) ?>">Open</a></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</div>

<div class="mc-panel">
  <div class="mc-panel-h">
    <h2>Recent uploads</h2>
  </div>
  <?php if (empty($recentUploads)): ?>
    <p style="color:var(--muted);margin:0">No uploads yet.</p>
  <?php else: ?>
    <div style="overflow-x:auto">
      <table class="lab-table">
        <thead>
          <tr>
            <th>Test</th>
            <th>Patient</th>
            <th>Token</th>
            <th>Status</th>
            <th>When</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($recentUploads as $upload):
            $rs = $upload['result_status'] ?? '';
            $rCls = $rs === 'NORMAL' ? 'ok' : ($rs === 'CRITICAL' ? 'danger' : ($rs === 'ABNORMAL' ? 'warn' : 'info'));
          ?>
            <tr>
              <td><strong><?= htmlspecialchars($upload['test_name']) ?></strong></td>
              <td><?= htmlspecialchars($upload['patient_name']) ?></td>
              <td class="mc-mono"><?= htmlspecialchars($upload['lab_token']) ?></td>
              <td><span class="lab-status <?= $rCls ?>"><?= htmlspecialchars(str_replace('_', ' ', $rs ?: '—')) ?></span></td>
              <td style="color:var(--muted);font-size:.85rem"><?= date('d M, g:i A', strtotime($upload['uploaded_at'])) ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</div>

<?php require __DIR__ . '/../app/views/layout/portal_shell_end.php'; ?>
