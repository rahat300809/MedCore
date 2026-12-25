<?php
require_once __DIR__ . '/../app/config/app.php';
require_once __DIR__ . '/../app/config/database.php';
require_once __DIR__ . '/../app/middleware/AuthMiddleware.php';
require_once __DIR__ . '/../app/services/RevenueService.php';

requireAuth('SYSTEM_ADMIN');

$db = getDB();
RevenueService::ensureSchema($db);

$mode = ($_GET['mode'] ?? '') === 'statement' ? 'statement' : 'voucher';
$entry = null;
$entries = [];
$hospitalInfo = null;

if ($mode === 'voucher') {
    $id = (int)($_GET['id'] ?? 0);
    $stmt = $db->prepare('SELECT * FROM platform_revenue_ledger WHERE id = ? LIMIT 1');
    $stmt->execute([$id]);
    $entry = $stmt->fetch();
    if (!$entry) {
        http_response_code(404);
        echo 'Revenue voucher document not found.';
        exit;
    }
    if (!empty($entry['hospital_id'])) {
        $stmtH = $db->prepare('SELECT hospital_uid, name, address, city, district, phone, email, registration_number FROM hospitals WHERE id = ? LIMIT 1');
        $stmtH->execute([(int)$entry['hospital_id']]);
        $hospitalInfo = $stmtH->fetch();
    }
} else {
    $hospitalFilter = (int)($_GET['hospital_id'] ?? 0);
    $districtFilter = trim($_GET['district'] ?? '');
    $sourceFilter   = trim($_GET['source'] ?? 'all');
    $statusFilter   = trim($_GET['status'] ?? 'all');
    $searchQuery    = trim($_GET['q'] ?? '');

    $where = [];
    $params = [];
    if ($hospitalFilter > 0) {
        $where[] = 'hospital_id = ?';
        $params[] = $hospitalFilter;
        $stmtH = $db->prepare('SELECT hospital_uid, name, address, city, district, phone, email, registration_number FROM hospitals WHERE id = ? LIMIT 1');
        $stmtH->execute([$hospitalFilter]);
        $hospitalInfo = $stmtH->fetch();
    }
    if ($districtFilter !== '') {
        $where[] = 'LOWER(hospital_district) = LOWER(?)';
        $params[] = $districtFilter;
    }
    if ($sourceFilter !== 'all' && isset(RevenueService::SOURCE_META[$sourceFilter])) {
        $where[] = 'source_type = ?';
        $params[] = $sourceFilter;
    }
    if (in_array($statusFilter, ['COLLECTED', 'PENDING'], true)) {
        $where[] = 'settlement_status = ?';
        $params[] = $statusFilter;
    }
    if ($searchQuery !== '') {
        $where[] = '(voucher_no LIKE ? OR hospital_name LIKE ? OR source_ref LIKE ? OR source_origin LIKE ? OR purpose LIKE ?)';
        $term = '%' . $searchQuery . '%';
        array_push($params, $term, $term, $term, $term, $term);
    }

    $whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';
    $stmt = $db->prepare("SELECT * FROM platform_revenue_ledger {$whereSql} ORDER BY recorded_at DESC, id DESC LIMIT 5000");
    $stmt->execute($params);
    $entries = $stmt->fetchAll();
}

$docTitle = $mode === 'voucher'
    ? ('Revenue Voucher ' . $entry['voucher_no'] . ' — MedCore')
    : ('Revenue Statement — MedCore');
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title><?= htmlspecialchars($docTitle) ?></title>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
  <style>
    * { box-sizing: border-box; }
    body { font-family: 'Inter', system-ui, sans-serif; background: #f1f5f9; color: #0f172a; margin: 0; padding: 24px; }
    .toolbar { max-width: 860px; margin: 0 auto 16px; display: flex; justify-content: space-between; align-items: center; gap: 12px; }
    .btn { display: inline-flex; align-items: center; gap: 6px; padding: 9px 16px; border-radius: 8px; font-size: 13px; font-weight: 700; text-decoration: none; border: 1px solid #cbd5e1; background: #fff; color: #0f172a; cursor: pointer; }
    .btn-primary { background: #0f766e; color: #fff; border-color: #0f766e; }
    .sheet { max-width: 860px; margin: 0 auto; background: #fff; border: 1px solid #cbd5e1; border-radius: 12px; padding: 36px 40px; box-shadow: 0 8px 30px rgba(15,23,42,.06); }
    .doc-header { display: flex; justify-content: space-between; align-items: flex-start; border-bottom: 2px solid #0f766e; padding-bottom: 18px; margin-bottom: 24px; }
    .brand h1 { margin: 0; font-size: 22px; color: #0f766e; letter-spacing: -.02em; }
    .brand p { margin: 4px 0 0; font-size: 12px; color: #64748b; }
    .doc-meta { text-align: right; font-size: 12.5px; }
    .doc-meta .v-no { font-size: 15px; font-weight: 800; color: #0f172a; font-family: monospace; }
    .pill { display: inline-block; padding: 3px 10px; border-radius: 999px; font-size: 11px; font-weight: 800; margin-top: 6px; }
    .pill.ok { background: #dcfce7; color: #15803d; }
    .pill.warn { background: #fef3c7; color: #b45309; }
    .info-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 18px; margin-bottom: 24px; }
    .info-box { background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 10px; padding: 14px 16px; font-size: 13px; line-height: 1.55; }
    .info-box h3 { margin: 0 0 6px; font-size: 11px; text-transform: uppercase; letter-spacing: .06em; color: #64748b; }
    table { width: 100%; border-collapse: collapse; margin: 14px 0 22px; font-size: 13px; }
    th, td { border: 1px solid #e2e8f0; padding: 10px 12px; text-align: left; vertical-align: top; }
    th { background: #f8fafc; font-size: 11.5px; text-transform: uppercase; letter-spacing: .04em; color: #475569; }
    .num { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
    .total-row td { background: #f0fdfa; font-weight: 800; font-size: 14px; color: #0f766e; }
    .doc-footer { margin-top: 32px; padding-top: 16px; border-top: 1px dashed #cbd5e1; display: flex; justify-content: space-between; align-items: flex-end; font-size: 12px; color: #64748b; }
    .sig-box { text-align: center; min-width: 210px; }
    .sig-line { border-top: 1px solid #0f172a; margin-top: 34px; padding-top: 6px; font-weight: 700; color: #0f172a; }
    .table-scroll { overflow-x: auto; }
    @media (max-width: 640px) {
      body { padding: 12px; }
      .sheet { padding: 20px 16px; }
      .doc-header, .doc-footer { flex-direction: column; align-items: flex-start; gap: 14px; }
      .doc-meta { text-align: left; }
      .info-grid { grid-template-columns: 1fr; }
      .table-scroll table { min-width: 620px; }
    }
    @media print {
      body { background: #fff; padding: 0; }
      .toolbar { display: none; }
      .sheet { border: none; box-shadow: none; padding: 12px; max-width: 100%; }
    }
  </style>
</head>
<body>
  <div class="toolbar">
    <a href="<?= APP_URL ?>/admin/revenue.php" class="btn">← Back to Revenue Portal</a>
    <button onclick="window.print()" class="btn btn-primary">🖨 Print / Save as PDF</button>
  </div>

  <div class="sheet">
    <div class="doc-header">
      <div class="brand">
        <h1>MedCore Revenue Statement</h1>
        <p>One Record. Every Care.</p>
        <p>Platform share by hospital and service</p>
      </div>
      <div class="doc-meta">
        <?php if ($mode === 'voucher'): ?>
          <div class="v-no"><?= htmlspecialchars($entry['voucher_no']) ?></div>
          <div>Recorded: <?= date('d M Y, h:i A', strtotime($entry['recorded_at'])) ?></div>
          <span class="pill <?= $entry['settlement_status'] === 'COLLECTED' ? 'ok' : 'warn' ?>"><?= htmlspecialchars($entry['settlement_status']) ?></span>
        <?php else: ?>
          <div class="v-no">STMT-<?= date('Ymd-His') ?></div>
          <div>Generated: <?= date('d M Y, h:i A') ?></div>
          <div>Generated by: <?= htmlspecialchars($_SESSION['email'] ?? 'admin@medcore.local') ?></div>
        <?php endif; ?>
      </div>
    </div>

    <?php if ($mode === 'voucher'):
      $meta = RevenueService::SOURCE_META[$entry['source_type']] ?? ['label' => $entry['source_type'], 'bn' => ''];
    ?>
      <div class="info-grid">
        <div class="info-box">
          <h3>Source Hospital (কোন হাসপাতাল থেকে আসছে)</h3>
          <strong><?= htmlspecialchars($entry['hospital_name']) ?></strong><br>
          District: <?= htmlspecialchars($entry['hospital_district'] ?: ($hospitalInfo['district'] ?? '-')) ?><br>
          <?php if ($hospitalInfo): ?>
            Hospital UID: <code><?= htmlspecialchars($hospitalInfo['hospital_uid']) ?></code><br>
            DGHS Reg: <?= htmlspecialchars($hospitalInfo['registration_number'] ?: '-') ?><br>
            Address: <?= htmlspecialchars($hospitalInfo['address'] ?: '-') ?><br>
            Phone: <?= htmlspecialchars($hospitalInfo['phone'] ?: '-') ?>
          <?php endif; ?>
        </div>
        <div class="info-box">
          <h3>Revenue Origin &amp; Reference (কোথা থেকে আসছে)</h3>
          <strong><?= htmlspecialchars($meta['label']) ?></strong> (<?= htmlspecialchars($meta['bn']) ?>)<br>
          Origin: <?= htmlspecialchars($entry['source_origin']) ?><br>
          Reference ID: <code><?= htmlspecialchars($entry['source_ref']) ?></code><br>
          Payment Channel: <?= htmlspecialchars($entry['payment_channel']) ?><br>
          Settlement Status: <strong><?= htmlspecialchars($entry['settlement_status']) ?></strong>
        </div>
      </div>

      <div class="info-box" style="margin-bottom:20px;">
        <h3>Purpose / Service Description (কিসের জন্য)</h3>
        <div><?= htmlspecialchars($entry['purpose']) ?></div>
      </div>

      <div class="table-scroll"><table>
        <thead>
          <tr>
            <th>Description</th>
            <th class="num">Gross Bill (BDT)</th>
            <th class="num">Platform Share (%)</th>
            <th class="num">MedCore Revenue (BDT)</th>
            <th class="num">Hospital Net (BDT)</th>
          </tr>
        </thead>
        <tbody>
          <tr>
            <td><?= htmlspecialchars($meta['label']) ?> — <?= htmlspecialchars($entry['source_ref']) ?></td>
            <td class="num">৳<?= number_format((float)$entry['gross_amount'], 2) ?></td>
            <td class="num"><?= number_format((float)$entry['commission_rate'], 2) ?>%</td>
            <td class="num"><strong>৳<?= number_format((float)$entry['revenue_amount'], 2) ?></strong></td>
            <td class="num">৳<?= number_format((float)$entry['hospital_net_amount'], 2) ?></td>
          </tr>
          <tr class="total-row">
            <td colspan="3">Total MedCore Platform Revenue (মোট প্ল্যাটফর্ম রেভিনিউ)</td>
            <td class="num">৳<?= number_format((float)$entry['revenue_amount'], 2) ?></td>
            <td class="num">৳<?= number_format((float)$entry['hospital_net_amount'], 2) ?></td>
          </tr>
        </tbody>
      </table></div>
    <?php else:
      $sumGross = 0.0; $sumRev = 0.0; $sumNet = 0.0; $sumCollected = 0.0; $sumPending = 0.0;
      foreach ($entries as $e) {
          $sumGross += (float)$e['gross_amount'];
          $sumRev   += (float)$e['revenue_amount'];
          $sumNet   += (float)$e['hospital_net_amount'];
          if ($e['settlement_status'] === 'COLLECTED') $sumCollected += (float)$e['revenue_amount'];
          else $sumPending += (float)$e['revenue_amount'];
      }
    ?>
      <div class="info-grid">
        <div class="info-box">
          <h3>Statement Scope</h3>
          <?php if ($hospitalInfo): ?>
            <strong><?= htmlspecialchars($hospitalInfo['name']) ?></strong> (<code><?= htmlspecialchars($hospitalInfo['hospital_uid']) ?></code>)<br>
            District: <?= htmlspecialchars($hospitalInfo['district'] ?: $hospitalInfo['city']) ?><br>
            Address: <?= htmlspecialchars($hospitalInfo['address'] ?: '-') ?>
          <?php else: ?>
            <strong>All Verified MedCore Network Hospitals</strong><br>
            Total Entries Included: <?= count($entries) ?>
          <?php endif; ?>
        </div>
        <div class="info-box">
          <h3>Financial Summary (আর্থিক সারসংক্ষেপ)</h3>
          Gross Volume: <strong>৳<?= number_format($sumGross, 2) ?></strong><br>
          MedCore Total Revenue: <strong style="color:#0f766e;">৳<?= number_format($sumRev, 2) ?></strong><br>
          Collected: <strong style="color:#15803d;">৳<?= number_format($sumCollected, 2) ?></strong> · Pending: <strong style="color:#b45309;">৳<?= number_format($sumPending, 2) ?></strong>
        </div>
      </div>

      <div class="table-scroll"><table>
        <thead>
          <tr>
            <th>Voucher &amp; Date</th>
            <th>Hospital (District)</th>
            <th>Source &amp; Purpose</th>
            <th class="num">Gross (৳)</th>
            <th class="num">Share</th>
            <th class="num">Revenue (৳)</th>
            <th>Status</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($entries as $e):
            $meta = RevenueService::SOURCE_META[$e['source_type']] ?? ['label' => $e['source_type']];
          ?>
            <tr>
              <td style="white-space:nowrap;">
                <code><?= htmlspecialchars($e['voucher_no']) ?></code><br>
                <span style="font-size:11px;color:#64748b;"><?= date('d M Y', strtotime($e['recorded_at'])) ?></span>
              </td>
              <td>
                <strong><?= htmlspecialchars($e['hospital_name']) ?></strong><br>
                <span style="font-size:11px;color:#64748b;"><?= htmlspecialchars($e['hospital_district'] ?: '-') ?></span>
              </td>
              <td>
                <strong><?= htmlspecialchars($meta['label']) ?></strong> (<code><?= htmlspecialchars($e['source_ref']) ?></code>)<br>
                <span style="font-size:11.5px;color:#475569;"><?= htmlspecialchars($e['purpose']) ?></span>
              </td>
              <td class="num">৳<?= number_format((float)$e['gross_amount'], 2) ?></td>
              <td class="num"><?= number_format((float)$e['commission_rate'], 1) ?>%</td>
              <td class="num"><strong>৳<?= number_format((float)$e['revenue_amount'], 2) ?></strong></td>
              <td><?= htmlspecialchars($e['settlement_status']) ?></td>
            </tr>
          <?php endforeach; ?>
          <tr class="total-row">
            <td colspan="3">Grand Total (<?= count($entries) ?> entries)</td>
            <td class="num">৳<?= number_format($sumGross, 2) ?></td>
            <td class="num">—</td>
            <td class="num">৳<?= number_format($sumRev, 2) ?></td>
            <td>—</td>
          </tr>
        </tbody>
      </table></div>
    <?php endif; ?>

    <div class="doc-footer">
      <div>
        <strong>MedCore Audit Verification</strong><br>
        This is a system-generated revenue record from the MedCore Central Administration Portal.<br>
        Printed on <?= date('d M Y, h:i A') ?> (Asia/Dhaka)
      </div>
      <div class="sig-box">
        <div class="sig-line">Authorized System Administrator</div>
        MedCore Finance &amp; Governance
      </div>
    </div>
  </div>
</body>
</html>
