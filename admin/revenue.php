<?php
require_once __DIR__ . '/../app/config/app.php';
require_once __DIR__ . '/../app/config/database.php';
require_once __DIR__ . '/../app/middleware/AuthMiddleware.php';
require_once __DIR__ . '/../app/services/AuditService.php';
require_once __DIR__ . '/../app/services/RevenueService.php';

requireAuth('SYSTEM_ADMIN');

$db = getDB();
RevenueService::ensureSchema($db);
RevenueService::syncFromLiveTables($db);

$flashSuccess = '';
$flashError   = '';

// Handle POST actions: update rates, mark collected, record manual entry
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCsrf();
    $action = $_POST['rev_action'] ?? '';

    if ($action === 'update_rates') {
        foreach (['APPOINTMENT', 'LAB_ORDER', 'DIAGNOSTIC', 'SUBSCRIPTION', 'VERIFICATION'] as $st) {
            if (isset($_POST['rate_' . $st])) {
                RevenueService::updateRate($db, $st, (float)$_POST['rate_' . $st]);
            }
        }
        AuditService::log('REVENUE_RATES_UPDATED', [
            'user_id'  => $_SESSION['user_id'],
            'metadata' => [
                'APPOINTMENT'  => $_POST['rate_APPOINTMENT'] ?? null,
                'LAB_ORDER'    => $_POST['rate_LAB_ORDER'] ?? null,
                'DIAGNOSTIC'   => $_POST['rate_DIAGNOSTIC'] ?? null,
                'SUBSCRIPTION' => $_POST['rate_SUBSCRIPTION'] ?? null,
                'VERIFICATION' => $_POST['rate_VERIFICATION'] ?? null,
            ],
        ]);
        $flashSuccess = 'Platform commission rates updated successfully (applies to new transactions).';
    } elseif ($action === 'mark_collected') {
        $entryId = (int)($_POST['entry_id'] ?? 0);
        if ($entryId > 0) {
            $db->prepare("UPDATE platform_revenue_ledger SET settlement_status = 'COLLECTED' WHERE id = ? AND settlement_status = 'PENDING'")
                ->execute([$entryId]);
            AuditService::log('REVENUE_COLLECTED', [
                'user_id'  => $_SESSION['user_id'],
                'metadata' => ['ledger_id' => $entryId],
            ]);
            $flashSuccess = 'Revenue entry marked as COLLECTED.';
        }
    } elseif ($action === 'add_entry') {
        $hospitalId = (int)($_POST['hospital_id'] ?? 0);
        $sourceType = $_POST['source_type'] ?? 'SUBSCRIPTION';
        $origin     = trim($_POST['source_origin'] ?? '');
        $purpose    = trim($_POST['purpose'] ?? '');
        $gross      = (float)($_POST['gross_amount'] ?? 0);
        $rate       = (float)($_POST['commission_rate'] ?? 0);
        $channel    = trim($_POST['payment_channel'] ?? 'Bank EFT / Corporate');
        $status     = in_array($_POST['settlement_status'] ?? '', ['COLLECTED', 'PENDING'], true) ? $_POST['settlement_status'] : 'COLLECTED';

        if (!isset(RevenueService::SOURCE_META[$sourceType])) {
            $sourceType = 'SUBSCRIPTION';
        }
        if ($hospitalId <= 0 || $gross <= 0 || $purpose === '') {
            $flashError = 'Please select a hospital, enter a positive amount, and specify the purpose.';
        } else {
            $stmtH = $db->prepare("SELECT id, name, COALESCE(NULLIF(district,''), city, 'Dhaka') AS district FROM hospitals WHERE id = ? LIMIT 1");
            $stmtH->execute([$hospitalId]);
            $hosp = $stmtH->fetch();
            if (!$hosp) {
                $flashError = 'Selected hospital was not found.';
            } else {
                $ref = 'MAN-' . date('YmdHis') . '-' . random_int(10, 99);
                RevenueService::recordIfMissing($db, [
                    'hospital_id'       => (int)$hosp['id'],
                    'hospital_name'     => $hosp['name'],
                    'hospital_district' => $hosp['district'],
                    'source_type'       => $sourceType,
                    'source_ref'        => $ref,
                    'source_origin'     => $origin !== '' ? $origin : (RevenueService::SOURCE_META[$sourceType]['label'] . ' (' . $hosp['district'] . ')'),
                    'purpose'           => $purpose,
                    'gross_amount'      => $gross,
                    'commission_rate'   => max(0.0, min(100.0, $rate)),
                    'payment_channel'   => $channel,
                    'settlement_status' => $status,
                ]);
                AuditService::log('REVENUE_RECORDED', [
                    'user_id'     => $_SESSION['user_id'],
                    'hospital_id' => (int)$hosp['id'],
                    'metadata'    => ['ref' => $ref, 'gross' => $gross, 'rate' => $rate, 'source' => $sourceType],
                ]);
                $flashSuccess = 'New revenue entry recorded with an official document voucher.';
            }
        }
    }
}

// Filters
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

$stmtEntries = $db->prepare("
    SELECT * FROM platform_revenue_ledger
    {$whereSql}
    ORDER BY recorded_at DESC, id DESC
    " . (($_GET['export'] ?? '') === 'csv' ? '' : 'LIMIT 300') . "
");
$stmtEntries->execute($params);
$entries = $stmtEntries->fetchAll();

// CSV Export
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="medcore-revenue-statement-' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF)); // UTF-8 BOM for Excel
    fputcsv($out, [
        'Document / Voucher No', 'Date', 'Hospital', 'District', 'Source Type',
        'Source Origin', 'Reference ID', 'Purpose', 'Gross Amount (BDT)',
        'Platform Share (%)', 'MedCore Revenue (BDT)', 'Hospital Net (BDT)',
        'Payment Channel', 'Status',
    ]);
    foreach ($entries as $e) {
        fputcsv($out, [
            $e['voucher_no'], $e['recorded_at'], $e['hospital_name'], $e['hospital_district'],
            RevenueService::SOURCE_META[$e['source_type']]['label'] ?? $e['source_type'],
            $e['source_origin'], $e['source_ref'], $e['purpose'],
            number_format((float)$e['gross_amount'], 2, '.', ''),
            number_format((float)$e['commission_rate'], 2, '.', ''),
            number_format((float)$e['revenue_amount'], 2, '.', ''),
            number_format((float)$e['hospital_net_amount'], 2, '.', ''),
            $e['payment_channel'], $e['settlement_status'],
        ]);
    }
    fclose($out);
    exit;
}

// Totals cover every matching entry, not only the rows listed below
$totals = ['gross' => 0.0, 'revenue' => 0.0, 'collected' => 0.0, 'pending' => 0.0, 'count' => 0];
$bySource = [];
foreach (RevenueService::SOURCE_META as $k => $m) {
    $bySource[$k] = ['count' => 0, 'gross' => 0.0, 'revenue' => 0.0];
}
$stmtTotals = $db->prepare("
    SELECT source_type, settlement_status, COUNT(*) AS n, SUM(gross_amount) AS gross, SUM(revenue_amount) AS revenue
    FROM platform_revenue_ledger
    {$whereSql}
    GROUP BY source_type, settlement_status
");
$stmtTotals->execute($params);
foreach ($stmtTotals->fetchAll() as $t) {
    $totals['count']   += (int)$t['n'];
    $totals['gross']   += (float)$t['gross'];
    $totals['revenue'] += (float)$t['revenue'];
    $totals[$t['settlement_status'] === 'COLLECTED' ? 'collected' : 'pending'] += (float)$t['revenue'];
    if (isset($bySource[$t['source_type']])) {
        $bySource[$t['source_type']]['count']   += (int)$t['n'];
        $bySource[$t['source_type']]['gross']   += (float)$t['gross'];
        $bySource[$t['source_type']]['revenue'] += (float)$t['revenue'];
    }
}

// Hospital-wise revenue summary (top contributing hospitals)
$stmtHospSummary = $db->prepare("
    SELECT hospital_id, hospital_name, hospital_district,
           COUNT(*) AS tx_count,
           SUM(gross_amount) AS total_gross,
           SUM(revenue_amount) AS total_revenue,
           SUM(CASE WHEN settlement_status = 'COLLECTED' THEN revenue_amount ELSE 0 END) AS collected_revenue,
           SUM(CASE WHEN settlement_status != 'COLLECTED' THEN revenue_amount ELSE 0 END) AS pending_revenue
    FROM platform_revenue_ledger
    {$whereSql}
    GROUP BY hospital_id, hospital_name, hospital_district
    ORDER BY total_revenue DESC
    LIMIT 20
");
$stmtHospSummary->execute($params);
$hospitalSummary = $stmtHospSummary->fetchAll();

// Dropdown options
$allHospitals = $db->query("SELECT id, name, COALESCE(NULLIF(district,''), city, 'Dhaka') AS district FROM hospitals WHERE verification_status = 'VERIFIED' ORDER BY name ASC")->fetchAll();
$allDistricts = $db->query("SELECT DISTINCT hospital_district FROM platform_revenue_ledger WHERE hospital_district IS NOT NULL AND hospital_district != '' ORDER BY hospital_district ASC")->fetchAll(PDO::FETCH_COLUMN);
$rates = RevenueService::getRates($db);

$queryString = http_build_query([
    'hospital_id' => $hospitalFilter ?: '',
    'district'    => $districtFilter,
    'source'      => $sourceFilter,
    'status'      => $statusFilter,
    'q'           => $searchQuery,
]);

$csrf = generateCsrfToken();
require_once __DIR__ . '/../app/views/portal/navs.php';
$portalRole     = 'Admin';
$portalRoleBn   = 'Central Administration';
$portalAccent   = '#1e40af';
$portalUser     = $_SESSION['name'] ?? 'System Admin';
$portalMeta     = $_SESSION['email'] ?? 'admin@medcore.local';
$portalTitle    = 'Platform Revenue & Documents';
$portalSubtitle = 'সব সার্ভিস থেকে প্ল্যাটফর্ম রেভিনিউ, হাসপাতাল-ভিত্তিক হিসাব ও অফিশিয়াল ডকুমেন্ট';
$portalNav      = mc_admin_nav('revenue');
$bodyClass      = 'lab-desk';
require __DIR__ . '/../app/views/layout/portal_shell_start.php';
?>

<style>
  .rev-kpi-grid { display:grid; grid-template-columns:repeat(auto-fit, minmax(210px, 1fr)); gap:1rem; margin-bottom:1.15rem; }
  .rev-kpi { background:#fff; border:1px solid var(--line); border-radius:14px; padding:1.05rem 1.15rem; }
  .rev-kpi .k-label { font-size:.76rem; font-weight:700; text-transform:uppercase; letter-spacing:.04em; color:var(--muted); }
  .rev-kpi .k-val { font-size:1.55rem; font-weight:800; color:#0f172a; margin-top:.25rem; }
  .rev-kpi .k-sub { font-size:.78rem; color:var(--muted); margin-top:.2rem; }
  .rev-kpi.accent { background:linear-gradient(135deg,#0f766e 0%,#115e59 100%); color:#fff; border-color:#0f766e; }
  .rev-kpi.accent .k-label, .rev-kpi.accent .k-sub { color:rgba(255,255,255,.82); }
  .rev-kpi.accent .k-val { color:#fff; }
  .rev-source-grid { display:grid; grid-template-columns:repeat(auto-fit, minmax(185px, 1fr)); gap:.75rem; margin-bottom:1.15rem; }
  .rev-source-card { background:#f8fafc; border:1px solid var(--line); border-radius:12px; padding:.85rem 1rem; }
  .rev-source-card .rev-badge { white-space:normal; }
  .rev-source-card .s-meta strong { display:inline; font-size:inherit; }
  .rev-source-card strong { display:block; font-size:.86rem; color:#0f172a; }
  .rev-source-card .s-amt { font-size:1.15rem; font-weight:800; color:#0f766e; margin-top:.2rem; }
  .rev-source-card .s-meta { font-size:.75rem; color:var(--muted); margin-top:.15rem; }
  .rev-badge { display:inline-flex; align-items:center; gap:.25rem; font-size:.73rem; font-weight:700; padding:.2rem .55rem; border-radius:999px; white-space:nowrap; }
  .rev-badge.info { background:#dbeafe; color:#1d4ed8; }
  .rev-badge.ok { background:#dcfce7; color:#15803d; }
  .rev-badge.warn { background:#fef3c7; color:#b45309; }
  .rev-badge.purple { background:#f3e8ff; color:#7e22ce; }
  .rev-badge.neutral { background:#e2e8f0; color:#334155; }
  .rev-actions-bar { display:flex; flex-wrap:wrap; gap:.5rem; align-items:center; justify-content:space-between; margin-bottom:1rem; }
  details.rev-drawer { background:#fff; border:1px solid var(--line); border-radius:12px; padding:.85rem 1rem; margin-bottom:1rem; }
  details.rev-drawer summary { cursor:pointer; font-weight:700; color:#0f172a; font-size:.92rem; }
</style>

<?php if ($flashSuccess): ?>
  <div class="mc-alert mc-alert-ok" style="margin-bottom:1rem;"><?= htmlspecialchars($flashSuccess) ?></div>
<?php endif; ?>
<?php if ($flashError): ?>
  <div class="mc-alert mc-alert-err" style="margin-bottom:1rem;"><?= htmlspecialchars($flashError) ?></div>
<?php endif; ?>

<!-- Top Action Bar -->
<div class="rev-actions-bar">
  <div style="font-size:.86rem;color:var(--muted);">
    Showing <strong><?= $totals['count'] ?></strong> documented revenue entries across verified hospitals
  </div>
  <div style="display:flex;flex-wrap:wrap;gap:.5rem;">
    <a href="<?= APP_URL ?>/admin/revenue-document.php?mode=statement&<?= htmlspecialchars($queryString) ?>" target="_blank" class="mc-btn mc-btn-primary mc-btn-sm">
      <i class="bi bi-printer"></i> Print statement
    </a>
    <a href="<?= APP_URL ?>/admin/revenue.php?export=csv&<?= htmlspecialchars($queryString) ?>" class="mc-btn mc-btn-secondary mc-btn-sm">
      <i class="bi bi-download"></i> Export CSV
    </a>
  </div>
</div>

<!-- KPI Summary Cards -->
<div class="rev-kpi-grid">
  <div class="rev-kpi accent">
    <div class="k-label">Total MedCore Revenue (মোট আয়)</div>
    <div class="k-val">৳<?= number_format($totals['revenue'], 2) ?></div>
    <div class="k-sub">From <?= $totals['count'] ?> recorded bills</div>
  </div>
  <div class="rev-kpi">
    <div class="k-label">Collected (আদায় হয়েছে)</div>
    <div class="k-val" style="color:#15803d;">৳<?= number_format($totals['collected'], 2) ?></div>
    <div class="k-sub">Paid to MedCore</div>
  </div>
  <div class="rev-kpi">
    <div class="k-label">Pending Settlement (বকেয়া)</div>
    <div class="k-val" style="color:#b45309;">৳<?= number_format($totals['pending'], 2) ?></div>
    <div class="k-sub">Awaiting hospital settlement</div>
  </div>
  <div class="rev-kpi">
    <div class="k-label">Gross Ecosystem Volume</div>
    <div class="k-val">৳<?= number_format($totals['gross'], 2) ?></div>
    <div class="k-sub">Total bills processed across hospitals</div>
  </div>
</div>

<!-- Revenue by Source Breakdown -->
<section class="mc-panel" style="margin-bottom:1rem;">
  <div class="mc-panel-h">
    <h2>Revenue by Source (কোথা থেকে কত টাকা আসছে)</h2>
  </div>
  <div class="rev-source-grid">
    <?php foreach (RevenueService::SOURCE_META as $key => $meta):
      $s = $bySource[$key];
      $rateVal = $rates[$key] ?? 0;
    ?>
      <div class="rev-source-card">
        <span class="rev-badge <?= $meta['badge'] ?>"><i class="bi <?= $meta['icon'] ?>"></i> <?= htmlspecialchars($meta['label']) ?></span>
        <div class="s-amt">৳<?= number_format($s['revenue'], 2) ?></div>
        <div class="s-meta"><?= htmlspecialchars($meta['bn']) ?> · Rate: <strong><?= $rateVal ?>%</strong></div>
        <div class="s-meta"><?= $s['count'] ?> entries · Gross ৳<?= number_format($s['gross'], 0) ?></div>
      </div>
    <?php endforeach; ?>
  </div>
</section>

<!-- Collapsible Controls: Commission Rates & Manual Entry -->
<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:1rem;margin-bottom:1rem;">
  <details class="rev-drawer">
    <summary><i class="bi bi-sliders"></i> Configure Platform Share % (কমিশন রেট পরিবর্তন)</summary>
    <form method="POST" style="margin-top:.85rem;">
      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
      <input type="hidden" name="rev_action" value="update_rates">
      <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(120px,1fr));gap:.65rem;">
        <label class="mc-field" style="margin:0;">
          <span>Doctor Booking (%)</span>
          <input type="number" step="0.5" min="0" max="30" name="rate_APPOINTMENT" value="<?= htmlspecialchars((string)$rates['APPOINTMENT']) ?>" required>
        </label>
        <label class="mc-field" style="margin:0;">
          <span>Lab Token (%)</span>
          <input type="number" step="0.5" min="0" max="30" name="rate_LAB_ORDER" value="<?= htmlspecialchars((string)$rates['LAB_ORDER']) ?>" required>
        </label>
        <label class="mc-field" style="margin:0;">
          <span>Imaging (%)</span>
          <input type="number" step="0.5" min="0" max="30" name="rate_DIAGNOSTIC" value="<?= htmlspecialchars((string)$rates['DIAGNOSTIC']) ?>" required>
        </label>
        <label class="mc-field" style="margin:0;">
          <span>Hospital OPD (%)</span>
          <input type="number" step="0.5" min="0" max="30" name="rate_SUBSCRIPTION" value="<?= htmlspecialchars((string)$rates['SUBSCRIPTION']) ?>" required>
        </label>
        <label class="mc-field" style="margin:0;">
          <span>Emergency Desk (%)</span>
          <input type="number" step="0.5" min="0" max="30" name="rate_VERIFICATION" value="<?= htmlspecialchars((string)$rates['VERIFICATION']) ?>" required>
        </label>
      </div>
      <div style="margin-top:.75rem;">
        <button type="submit" class="mc-btn mc-btn-primary mc-btn-sm">Save Commission Rates</button>
      </div>
    </form>
  </details>

  <details class="rev-drawer">
    <summary><i class="bi bi-plus-circle"></i> Record New Revenue Entry (নতুন রেভিনিউ এন্ট্রি)</summary>
    <form method="POST" style="margin-top:.85rem;">
      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
      <input type="hidden" name="rev_action" value="add_entry">
      <div style="display:grid;grid-template-columns:1fr 1fr;gap:.65rem;">
        <label class="mc-field" style="margin:0;">
          <span>Hospital (কোন হাসপাতাল)</span>
          <select name="hospital_id" required>
            <option value="">Select hospital...</option>
            <?php foreach ($allHospitals as $h): ?>
              <option value="<?= (int)$h['id'] ?>"><?= htmlspecialchars($h['name']) ?> (<?= htmlspecialchars($h['district']) ?>)</option>
            <?php endforeach; ?>
          </select>
        </label>
        <label class="mc-field" style="margin:0;">
          <span>Source (কোথা থেকে)</span>
          <select name="source_type" required>
            <?php foreach (RevenueService::SOURCE_META as $k => $m): ?>
              <option value="<?= $k ?>"><?= htmlspecialchars($m['label']) ?> (<?= htmlspecialchars($m['bn']) ?>)</option>
            <?php endforeach; ?>
          </select>
        </label>
        <label class="mc-field" style="margin:0;">
          <span>Gross Amount (৳)</span>
          <input type="number" step="0.01" min="1" name="gross_amount" placeholder="e.g. 2500" required>
        </label>
        <label class="mc-field" style="margin:0;">
          <span>MedCore Share (%)</span>
          <input type="number" step="0.5" min="0" max="30" name="commission_rate" value="5" required>
        </label>
        <label class="mc-field" style="margin:0;">
          <span>Payment Channel</span>
          <input type="text" name="payment_channel" value="Bank EFT / bKash" required>
        </label>
        <label class="mc-field" style="margin:0;">
          <span>Status</span>
          <select name="settlement_status">
            <option value="COLLECTED">COLLECTED</option>
            <option value="PENDING">PENDING</option>
          </select>
        </label>
      </div>
      <label class="mc-field" style="margin-top:.65rem;">
        <span>Purpose / Description (কিসের জন্য)</span>
        <input type="text" name="purpose" placeholder="e.g. Monthly Hospital EHR & Code Blue Subscription" required>
      </label>
      <div style="margin-top:.75rem;">
        <button type="submit" class="mc-btn mc-btn-primary mc-btn-sm">Save &amp; Generate Document</button>
      </div>
    </form>
  </details>
</div>

<!-- Hospital-wise Revenue Summary -->
<section class="mc-panel" style="margin-bottom:1rem;">
  <div class="mc-panel-h">
    <h2>Hospital-wise Revenue Summary (কোন হাসপাতাল থেকে কত টাকা)</h2>
  </div>
  <div style="overflow-x:auto;">
    <table class="lab-table">
      <thead>
        <tr>
          <th>Hospital &amp; District</th>
          <th>Transactions</th>
          <th>Gross Billed</th>
          <th>MedCore Revenue</th>
          <th>Collected</th>
          <th>Pending</th>
          <th>Statement Document</th>
        </tr>
      </thead>
      <tbody data-show-first="8" data-show-word="hospitals">
        <?php if (empty($hospitalSummary)): ?>
          <tr><td colspan="7" style="text-align:center;padding:1.5rem;color:var(--muted);">No hospital revenue records match the current filter.</td></tr>
        <?php endif; ?>
        <?php foreach ($hospitalSummary as $hs): ?>
          <tr>
            <td>
              <strong><?= htmlspecialchars($hs['hospital_name']) ?></strong>
              <div style="font-size:.76rem;color:var(--muted);"><?= htmlspecialchars($hs['hospital_district'] ?: '-') ?></div>
            </td>
            <td><?= (int)$hs['tx_count'] ?></td>
            <td>৳<?= number_format((float)$hs['total_gross'], 2) ?></td>
            <td><strong style="color:#0f766e;">৳<?= number_format((float)$hs['total_revenue'], 2) ?></strong></td>
            <td style="color:#15803d;">৳<?= number_format((float)$hs['collected_revenue'], 2) ?></td>
            <td style="color:#b45309;">৳<?= number_format((float)$hs['pending_revenue'], 2) ?></td>
            <td>
              <a href="<?= APP_URL ?>/admin/revenue-document.php?mode=statement&hospital_id=<?= (int)$hs['hospital_id'] ?>" target="_blank" class="mc-btn mc-btn-secondary mc-btn-sm">
                <i class="bi bi-file-earmark-text"></i> Hospital Statement
              </a>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</section>

<!-- Filter Bar for Detailed Ledger -->
<section class="mc-panel" style="margin-bottom:1rem;">
  <form method="GET">
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(165px,1fr));gap:.65rem;align-items:end;">
      <label class="mc-field" style="margin:0;">
        <span>Hospital</span>
        <select name="hospital_id">
          <option value="0">All Hospitals</option>
          <?php foreach ($allHospitals as $h): ?>
            <option value="<?= (int)$h['id'] ?>" <?= $hospitalFilter === (int)$h['id'] ? 'selected' : '' ?>>
              <?= htmlspecialchars($h['name']) ?> (<?= htmlspecialchars($h['district']) ?>)
            </option>
          <?php endforeach; ?>
        </select>
      </label>

      <label class="mc-field" style="margin:0;">
        <span>District</span>
        <select name="district">
          <option value="">All Districts</option>
          <?php foreach ($allDistricts as $dist): ?>
            <option value="<?= htmlspecialchars($dist) ?>" <?= strcasecmp($districtFilter, $dist) === 0 ? 'selected' : '' ?>><?= htmlspecialchars($dist) ?></option>
          <?php endforeach; ?>
        </select>
      </label>

      <label class="mc-field" style="margin:0;">
        <span>Revenue Source</span>
        <select name="source">
          <option value="all">All Sources</option>
          <?php foreach (RevenueService::SOURCE_META as $k => $m): ?>
            <option value="<?= $k ?>" <?= $sourceFilter === $k ? 'selected' : '' ?>><?= htmlspecialchars($m['label']) ?></option>
          <?php endforeach; ?>
        </select>
      </label>

      <label class="mc-field" style="margin:0;">
        <span>Status</span>
        <select name="status">
          <option value="all">All Statuses</option>
          <option value="COLLECTED" <?= $statusFilter === 'COLLECTED' ? 'selected' : '' ?>>COLLECTED</option>
          <option value="PENDING" <?= $statusFilter === 'PENDING' ? 'selected' : '' ?>>PENDING</option>
        </select>
      </label>

      <label class="mc-field" style="margin:0;">
        <span>Search Voucher / Ref / Purpose</span>
        <input type="text" name="q" value="<?= htmlspecialchars($searchQuery) ?>" placeholder="REV-, hospital, doctor...">
      </label>

      <div style="display:flex;gap:.45rem;">
        <button type="submit" class="mc-btn mc-btn-primary mc-btn-sm">Filter</button>
        <a href="<?= APP_URL ?>/admin/revenue.php" class="mc-btn mc-btn-secondary mc-btn-sm">Reset</a>
      </div>
    </div>
  </form>
</section>

<!-- Detailed Revenue Ledger Table -->
<section class="mc-panel">
  <div class="mc-panel-h">
    <h2>Detailed Revenue Ledger &amp; Vouchers (বিস্তারিত হিসাব ও ডকুমেন্ট)</h2>
  </div>
  <div style="overflow-x:auto;">
    <table class="lab-table">
      <thead>
        <tr>
          <th>Voucher / Date</th>
          <th>Hospital (কোন হাসপাতাল)</th>
          <th>Source (কোথা থেকে)</th>
          <th>Purpose (কিসের জন্য)</th>
          <th>Gross / Share</th>
          <th>MedCore Revenue (কত টাকা)</th>
          <th>Status</th>
          <th>Document</th>
        </tr>
      </thead>
      <tbody data-show-first="20" data-show-word="entries">
        <?php if (empty($entries)): ?>
          <tr><td colspan="8" style="text-align:center;padding:2rem;color:var(--muted);">No revenue entries match your filters.</td></tr>
        <?php endif; ?>
        <?php foreach ($entries as $e):
          $meta = RevenueService::SOURCE_META[$e['source_type']] ?? ['label' => $e['source_type'], 'badge' => 'neutral', 'icon' => 'bi-cash'];
        ?>
          <tr>
            <td style="white-space:nowrap;">
              <strong class="mc-mono" style="font-size:.82rem;"><?= htmlspecialchars($e['voucher_no']) ?></strong>
              <div style="font-size:.74rem;color:var(--muted);"><?= date('d M Y, h:i A', strtotime($e['recorded_at'])) ?></div>
            </td>
            <td>
              <strong><?= htmlspecialchars($e['hospital_name']) ?></strong>
              <div style="font-size:.75rem;color:var(--muted);"><?= htmlspecialchars($e['hospital_district'] ?: '-') ?></div>
            </td>
            <td>
              <span class="rev-badge <?= $meta['badge'] ?>"><i class="bi <?= $meta['icon'] ?>"></i> <?= htmlspecialchars($meta['label']) ?></span>
              <div style="font-size:.75rem;color:var(--muted);margin-top:.2rem;"><?= htmlspecialchars($e['source_origin']) ?></div>
              <div class="mc-mono" style="font-size:.72rem;color:#475569;">Ref: <?= htmlspecialchars($e['source_ref']) ?></div>
            </td>
            <td style="max-width:270px;font-size:.82rem;line-height:1.4;">
              <?= htmlspecialchars($e['purpose']) ?>
              <div style="font-size:.73rem;color:var(--muted);margin-top:.15rem;">Via: <?= htmlspecialchars($e['payment_channel']) ?></div>
            </td>
            <td style="white-space:nowrap;font-size:.82rem;">
              <div>৳<?= number_format((float)$e['gross_amount'], 2) ?></div>
              <div style="font-size:.74rem;color:var(--muted);">Share: <strong><?= number_format((float)$e['commission_rate'], 1) ?>%</strong></div>
            </td>
            <td style="white-space:nowrap;">
              <strong style="font-size:.95rem;color:#0f766e;">৳<?= number_format((float)$e['revenue_amount'], 2) ?></strong>
              <div style="font-size:.72rem;color:var(--muted);">Hosp Net: ৳<?= number_format((float)$e['hospital_net_amount'], 0) ?></div>
            </td>
            <td style="white-space:nowrap;">
              <?php if ($e['settlement_status'] === 'COLLECTED'): ?>
                <span class="lab-status ok">COLLECTED</span>
              <?php elseif ($e['settlement_status'] === 'CANCELLED'): ?>
                <span class="lab-status">CANCELLED</span>
              <?php else: ?>
                <span class="lab-status warn">PENDING</span>
                <form method="POST" style="margin-top:.3rem;">
                  <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
                  <input type="hidden" name="rev_action" value="mark_collected">
                  <input type="hidden" name="entry_id" value="<?= (int)$e['id'] ?>">
                  <button type="submit" class="mc-btn mc-btn-secondary mc-btn-sm" style="font-size:.7rem;padding:.18rem .45rem;">Mark Paid</button>
                </form>
              <?php endif; ?>
            </td>
            <td style="white-space:nowrap;">
              <a href="<?= APP_URL ?>/admin/revenue-document.php?id=<?= (int)$e['id'] ?>" target="_blank" class="mc-btn mc-btn-secondary mc-btn-sm">
                <i class="bi bi-file-earmark-pdf"></i> Voucher
              </a>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</section>

<?php require __DIR__ . '/../app/views/layout/portal_shell_end.php'; ?>
