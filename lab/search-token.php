<?php
require_once __DIR__ . '/../app/config/app.php';
require_once __DIR__ . '/../app/config/database.php';
require_once __DIR__ . '/../app/middleware/AuthMiddleware.php';
require_once __DIR__ . '/../app/services/AuditService.php';
require_once __DIR__ . '/../app/services/LabCatalogService.php';
require_once __DIR__ . '/../app/views/portal/navs.php';

requireLabContext();

$db         = getDB();
LabCatalogService::ensureSchema($db);
$labId      = (int)$_SESSION['lab_id'];
$hospitalId = (int)$_SESSION['hospital_id'];
$hospitalPriceMap = LabCatalogService::getHospitalPriceMap($db, $hospitalId);

$token  = strtoupper(trim($_GET['token'] ?? $_POST['token'] ?? ''));
$order  = null;
$tests  = [];
$error  = '';
$searched = !empty($token);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['lab_action']) && $token !== '') {
    validateCsrf();
    $action = $_POST['lab_action'];
    $orderIdPost = (int)($_POST['order_id'] ?? 0);
    if ($orderIdPost > 0) {
        if ($action === 'check_in_queue') {
            $res = LabCatalogService::checkInOrderToHospital($db, $orderIdPost, $hospitalId, $labId);
            $_SESSION['flash'] = ['type' => 'success', 'msg' => 'Checked into ' . ($_SESSION['hospital_name'] ?? 'Hospital') . ' Lab Queue as Q-' . str_pad((string)$res['queue_number'], 2, '0', STR_PAD_LEFT) . ' · Total Bill: ৳' . number_format($res['total_amount'], 0)];
        } elseif ($action === 'update_queue_status') {
            $qSt = trim($_POST['queue_status'] ?? 'QUEUED');
            LabCatalogService::updateQueueStatus($db, $orderIdPost, $qSt);
            $_SESSION['flash'] = ['type' => 'success', 'msg' => 'Queue status updated to ' . str_replace('_', ' ', $qSt) . '.'];
        } elseif ($action === 'record_payment') {
            $paid = max(0, (float)($_POST['paid_amount'] ?? 0));
            $method = trim($_POST['payment_method'] ?? 'CASH');
            LabCatalogService::recordPayment($db, $orderIdPost, $paid, $method);
            $_SESSION['flash'] = ['type' => 'success', 'msg' => 'Payment of ৳' . number_format($paid, 0) . ' (' . htmlspecialchars($method) . ') recorded.'];
        }
    }
    header('Location: ' . APP_URL . '/lab/search-token.php?token=' . urlencode($token));
    exit;
}

if (!empty($_GET['error']) && $_GET['error'] === 'not_found') {
    $error = 'Order not found or not accessible.';
}

if ($searched) {
    $stmtOrder = $db->prepare("
        SELECT plo.*,
               p.full_name AS patient_name, p.patient_uid, p.gender, p.date_of_birth,
               p.blood_group,
               d.full_name AS doctor_name, d.specialization,
               h.name AS hospital_name,
               rx.prescription_uid
        FROM prescription_lab_orders plo
        JOIN patients p ON plo.patient_id = p.id
        JOIN doctors d ON plo.doctor_id = d.id
        JOIN hospitals h ON plo.hospital_id = h.id
        LEFT JOIN prescriptions rx ON plo.prescription_id = rx.id
        WHERE plo.lab_token = ?
        LIMIT 1
    ");
    $stmtOrder->execute([$token]);
    $order = $stmtOrder->fetch();

    if (!$order) {
        $error = 'No diagnostic order found for token ' . htmlspecialchars($token) . '. Verify the token or contact the prescribing doctor.';
    } elseif ($order['status'] === 'EXPIRED' || strtotime($order['expires_at']) < time()) {
        $error = 'This token has expired. The lab order is no longer valid.';
        $order = null;
    } elseif ($order['status'] === 'CANCELLED') {
        $error = 'This lab order has been cancelled by the doctor.';
        $order = null;
    } else {
        $stmtTests = $db->prepare("
            SELECT lot.*,
                   ltr.id AS result_id, ltr.result_summary, ltr.result_value,
                   ltr.reference_range, ltr.result_status, ltr.technician_name,
                   ltr.uploaded_at AS result_uploaded_at,
                   l.name AS uploaded_by_lab,
                   (SELECT COUNT(*) FROM lab_result_files lrf WHERE lrf.lab_test_result_id = ltr.id) AS file_count
            FROM lab_order_tests lot
            LEFT JOIN lab_test_results ltr ON ltr.lab_order_test_id = lot.id
            LEFT JOIN laboratories l ON ltr.laboratory_id = l.id
            WHERE lot.lab_order_id = ?
            ORDER BY lot.id ASC
        ");
        $stmtTests->execute([$order['id']]);
        $tests = $stmtTests->fetchAll();

        if ($order['status'] === 'PENDING') {
            $db->prepare("UPDATE prescription_lab_orders SET status='IN_PROGRESS', laboratory_id=? WHERE id=?")->execute([$labId, $order['id']]);
            $order['status'] = 'IN_PROGRESS';
        } elseif (empty($order['laboratory_id'])) {
            $db->prepare("UPDATE prescription_lab_orders SET laboratory_id=? WHERE id=?")->execute([$labId, $order['id']]);
            $order['laboratory_id'] = $labId;
        }

        AuditService::log(AuditService::LAB_TOKEN_SEARCHED, [
            'user_id'     => $_SESSION['user_id'],
            'hospital_id' => $hospitalId,
            'metadata'    => ['lab_token' => $token, 'lab_id' => $labId, 'order_id' => $order['id']],
        ]);
    }
}

$portalRole = 'Laboratory';
$portalRoleBn = 'Lab portal';
$portalUser = $_SESSION['lab_name'] ?? 'Lab';
$portalMeta = ($_SESSION['lab_uid'] ?? '') . ' · Token search';
$portalTitle = 'Token search';
$portalSubtitle = 'LT টোকেন দিয়ে টেস্ট অর্ডার খুলুন';
$portalNav = mc_lab_nav('search');
$bodyClass = 'lab-desk';
require __DIR__ . '/../app/views/layout/portal_shell_start.php';

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);
?>

<?php if ($flash): ?>
  <div class="mc-alert <?= ($flash['type'] ?? '') === 'success' ? 'mc-alert-ok' : 'mc-alert-danger' ?>">
    <?= htmlspecialchars($flash['msg'] ?? '') ?>
  </div>
<?php endif; ?>

<div class="lab-token-bar">
  <label for="token">Lab token</label>
  <form method="GET" class="lab-token-form">
    <input id="token" type="text" name="token" maxlength="12" autocomplete="off" autofocus
           value="<?= htmlspecialchars($token) ?>" placeholder="LT-XXXXX">
    <button class="mc-btn mc-btn-primary" type="submit">Search</button>
  </form>
</div>

<?php if ($searched && $error): ?>
  <div class="mc-alert mc-alert-danger"><?= $error ?></div>
<?php endif; ?>

<?php if ($order):
  $age = !empty($order['date_of_birth']) ? date_diff(new DateTime($order['date_of_birth']), new DateTime())->y : '—';
  $doc = preg_replace('/^Dr\.?\s+/i', '', (string)$order['doctor_name']);
  $csrf = generateCsrfToken();
  $isCheckedInHere = ((int)($order['fulfilling_hospital_id'] ?? 0) === $hospitalId);
  $estTotal = 0.0;
  foreach ($tests as $tItem) {
      $uPrice = (float)($tItem['unit_price'] ?? 0);
      if ($uPrice > 0) {
          $estTotal += $uPrice;
      } else {
          $k = mb_strtolower(trim($tItem['test_name']));
          $estTotal += isset($hospitalPriceMap[$k]) ? (float)$hospitalPriceMap[$k]['price_bdt'] : 500.0;
      }
  }
  $billTotal = ((float)($order['total_amount'] ?? 0) > 0) ? (float)$order['total_amount'] : $estTotal;
?>
  <div class="mc-panel" style="border-color:#99f6e4;background:#f0fdfa;margin-bottom:1rem">
    <div style="display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:1rem">
      <div>
        <div style="font-size:.78rem;font-weight:700;color:#0f766e;text-transform:uppercase">
          <?= htmlspecialchars($_SESSION['hospital_name'] ?? 'Hospital') ?> Lab Queue &amp; Billing
        </div>
        <?php if ($isCheckedInHere): ?>
          <div style="font-size:1.1rem;font-weight:800;color:#0f172a;margin-top:.2rem">
            Queue #Q-<?= str_pad((string)($order['queue_number'] ?? 1), 2, '0', STR_PAD_LEFT) ?>
            · <span style="color:#0f766e"><?= htmlspecialchars(str_replace('_', ' ', $order['queue_status'] ?? 'QUEUED')) ?></span>
          </div>
          <div style="font-size:.86rem;color:#334155;margin-top:.2rem">
            Total Bill: <strong>৳<?= number_format($billTotal, 0) ?></strong>
            · Paid: <strong>৳<?= number_format((float)($order['paid_amount'] ?? 0), 0) ?></strong>
            (<strong><?= htmlspecialchars($order['payment_status'] ?? 'UNPAID') ?></strong><?= !empty($order['payment_method']) ? ' via ' . htmlspecialchars($order['payment_method']) : '' ?>)
          </div>
        <?php else: ?>
          <div style="font-size:1rem;font-weight:700;color:#0f172a;margin-top:.2rem">
            Cross-Hospital Token Ready · Estimated Bill Here: <span style="color:#0f766e">৳<?= number_format($estTotal, 0) ?></span>
          </div>
          <div style="font-size:.84rem;color:#475569">Check this patient into your hospital's lab queue to lock prices, collect payment, and upload results.</div>
        <?php endif; ?>
      </div>

      <div style="display:flex;flex-wrap:wrap;gap:.6rem;align-items:center">
        <?php if (!$isCheckedInHere): ?>
          <form method="POST">
            <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
            <input type="hidden" name="token" value="<?= htmlspecialchars($order['lab_token']) ?>">
            <input type="hidden" name="order_id" value="<?= (int)$order['id'] ?>">
            <input type="hidden" name="lab_action" value="check_in_queue">
            <button type="submit" class="mc-btn mc-btn-primary"><i class="bi bi-person-check-fill"></i> Check-In to Queue</button>
          </form>
        <?php else: ?>
          <form method="POST" style="display:flex;gap:.35rem;align-items:center">
            <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
            <input type="hidden" name="token" value="<?= htmlspecialchars($order['lab_token']) ?>">
            <input type="hidden" name="order_id" value="<?= (int)$order['id'] ?>">
            <input type="hidden" name="lab_action" value="update_queue_status">
            <select name="queue_status" style="padding:.42rem .6rem;border:1px solid #cbd5e1;border-radius:8px;font-size:.84rem">
              <?php foreach (['QUEUED' => 'Queued', 'SAMPLE_COLLECTED' => 'Sample Collected', 'PROCESSING' => 'Processing', 'COMPLETED' => 'Completed'] as $qk => $ql): ?>
                <option value="<?= $qk ?>" <?= ($order['queue_status'] ?? '') === $qk ? 'selected' : '' ?>><?= $ql ?></option>
              <?php endforeach; ?>
            </select>
            <button type="submit" class="mc-btn mc-btn-secondary mc-btn-sm">Update Queue</button>
          </form>
          <?php if (($order['payment_status'] ?? 'UNPAID') !== 'PAID'): ?>
            <form method="POST" style="display:flex;gap:.35rem;align-items:center">
              <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
              <input type="hidden" name="token" value="<?= htmlspecialchars($order['lab_token']) ?>">
              <input type="hidden" name="order_id" value="<?= (int)$order['id'] ?>">
              <input type="hidden" name="lab_action" value="record_payment">
              <input type="number" step="10" min="0" name="paid_amount" value="<?= number_format($billTotal, 0, '.', '') ?>" style="width:90px;padding:.42rem .6rem;border:1px solid #cbd5e1;border-radius:8px;font-size:.84rem;font-weight:700">
              <select name="payment_method" style="padding:.42rem .55rem;border:1px solid #cbd5e1;border-radius:8px;font-size:.84rem">
                <option value="CASH">Cash</option>
                <option value="BKASH">bKash</option>
                <option value="NAGAD">Nagad</option>
                <option value="CARD">Card</option>
              </select>
              <button type="submit" class="mc-btn mc-btn-primary mc-btn-sm"><i class="bi bi-cash-coin"></i> Collect ৳</button>
            </form>
          <?php endif; ?>
        <?php endif; ?>
      </div>
    </div>
  </div>

  <div class="mc-panel">
    <div class="mc-panel-h">
      <div>
        <div class="mc-mono" style="color:var(--accent)"><?= htmlspecialchars($order['lab_token']) ?></div>
        <h2 style="margin-top:.15rem;font-size:1.2rem"><?= htmlspecialchars($order['patient_name']) ?></h2>
      </div>
      <span class="lab-status"><?= htmlspecialchars(str_replace('_', ' ', $order['status'])) ?></span>
    </div>

    <div class="lab-meta-row">
      <span>UID <strong><?= htmlspecialchars($order['patient_uid']) ?></strong></span>
      <span><?= htmlspecialchars((string)$age) ?> yrs · <?= htmlspecialchars($order['gender'] ?? '—') ?></span>
      <span>Blood <strong style="color:#b42318"><?= htmlspecialchars($order['blood_group'] ?: '—') ?></strong></span>
      <span><?= htmlspecialchars(mc_dr($doc)) ?></span>
      <span><?= htmlspecialchars($order['hospital_name']) ?></span>
      <span>Expires <?= date('d M Y', strtotime($order['expires_at'])) ?></span>
      <?php if (!empty($order['prescription_uid'])): ?>
        <span>Rx <strong class="mc-mono"><?= htmlspecialchars($order['prescription_uid']) ?></strong></span>
      <?php endif; ?>
    </div>

    <?php if (!empty($order['test_notes'])): ?>
      <p style="margin:0 0 1rem;font-size:.9rem"><strong>Doctor notes:</strong> <?= nl2br(htmlspecialchars($order['test_notes'])) ?></p>
    <?php endif; ?>

    <?php if (empty($tests)): ?>
      <p style="color:var(--muted);margin:0">No tests on this order.</p>
    <?php else: ?>
      <div style="overflow-x:auto">
        <table class="lab-table">
          <thead>
            <tr>
              <th>Test</th>
              <th>Fee (৳)</th>
              <th>Urgency</th>
              <th>Status</th>
              <th>Result</th>
              <th></th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($tests as $test):
              $urg = $test['urgency'] ?? 'ROUTINE';
              $uCls = $urg === 'STAT' ? 'danger' : ($urg === 'URGENT' ? 'warn' : '');
              $tSt = $test['status'] ?? 'PENDING';
              $tCls = $tSt === 'COMPLETED' ? 'ok' : ($tSt === 'IN_PROGRESS' ? 'info' : 'warn');
              $rSt = $test['result_status'] ?? '';
              $rCls = $rSt === 'NORMAL' ? 'ok' : ($rSt === 'CRITICAL' ? 'danger' : ($rSt === 'ABNORMAL' ? 'warn' : 'info'));
              $tKey = mb_strtolower(trim($test['test_name']));
              $tFee = ((float)($test['unit_price'] ?? 0) > 0) ? (float)$test['unit_price'] : (isset($hospitalPriceMap[$tKey]) ? (float)$hospitalPriceMap[$tKey]['price_bdt'] : 500.0);
            ?>
              <tr>
                <td>
                  <strong><?= htmlspecialchars($test['test_name']) ?></strong>
                  <div style="font-size:.8rem;color:var(--muted)"><?= htmlspecialchars($test['test_category'] ?: 'General') ?></div>
                  <?php if (!empty($test['instructions'])): ?>
                    <div style="font-size:.8rem;color:var(--muted)"><?= htmlspecialchars($test['instructions']) ?></div>
                  <?php endif; ?>
                </td>
                <td><strong style="color:#0f766e">৳<?= number_format($tFee, 0) ?></strong></td>
                <td><span class="lab-status <?= $uCls ?>"><?= htmlspecialchars($urg) ?></span></td>
                <td><span class="lab-status <?= $tCls ?>"><?= htmlspecialchars(str_replace('_', ' ', $tSt)) ?></span></td>
                <td style="max-width:220px">
                  <?php if (!empty($test['result_id'])): ?>
                    <span class="lab-status <?= $rCls ?>"><?= htmlspecialchars(str_replace('_', ' ', $rSt)) ?></span>
                    <?php if (!empty($test['result_value'])): ?> · <strong><?= htmlspecialchars($test['result_value']) ?></strong><?php endif; ?>
                  <?php else: ?>
                    <span style="color:var(--muted)">—</span>
                  <?php endif; ?>
                </td>
                <td style="white-space:nowrap">
                  <?php if (!empty($test['result_id'])): ?>
                    <a class="mc-btn mc-btn-secondary mc-btn-sm" href="<?= APP_URL ?>/lab/upload-results.php?order_id=<?= (int)$order['id'] ?>&test_id=<?= (int)$test['id'] ?>">Update</a>
                  <?php else: ?>
                    <a class="mc-btn mc-btn-primary mc-btn-sm" href="<?= APP_URL ?>/lab/upload-results.php?order_id=<?= (int)$order['id'] ?>&test_id=<?= (int)$test['id'] ?>">Enter result</a>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </div>
<?php endif; ?>

<?php require __DIR__ . '/../app/views/layout/portal_shell_end.php'; ?>
