<?php
require_once __DIR__ . '/../app/config/app.php';
require_once __DIR__ . '/../app/config/database.php';
require_once __DIR__ . '/../app/middleware/AuthMiddleware.php';
require_once __DIR__ . '/../app/services/LabCatalogService.php';
require_once __DIR__ . '/../app/views/portal/navs.php';

requireAuth('HOSPITAL_ADMIN');

$db = getDB();
$hospitalId = (int)($_SESSION['hospital_id'] ?? 0);
LabCatalogService::ensureSchema($db);

$stmtHosp = $db->prepare("SELECT * FROM hospitals WHERE id = ?");
$stmtHosp->execute([$hospitalId]);
$hospital = $stmtHosp->fetch();
if (!$hospital) {
    header('Location: ' . APP_URL . '/hospital/login.php');
    exit;
}

$success = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCsrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'save_price') {
        $testName  = trim($_POST['test_name'] ?? '');
        $category  = trim($_POST['category'] ?? 'Biochemistry');
        $priceBdt  = max(0, (float)($_POST['price_bdt'] ?? 0));
        $hours     = max(1, (int)($_POST['turnaround_hours'] ?? 24));
        $label     = trim($_POST['turnaround_label'] ?? '');
        $available = isset($_POST['is_available']) ? 1 : 0;

        if ($testName === '' || $priceBdt <= 0) {
            $error = 'Please enter a valid test name and price in BDT.';
        } else {
            LabCatalogService::upsertHospitalTest($db, $hospitalId, $testName, $category, $priceBdt, $hours, $label, $available);
            $success = 'Saved pricing for "' . htmlspecialchars($testName) . '" (৳' . number_format($priceBdt, 0) . ').';
        }
    } elseif ($action === 'add_custom_test') {
        $testName = trim($_POST['new_test_name'] ?? '');
        $category = trim($_POST['new_category'] ?? 'Biochemistry');
        $priceBdt = max(0, (float)($_POST['new_price_bdt'] ?? 0));
        $hours    = max(1, (int)($_POST['new_turnaround_hours'] ?? 24));
        $label    = trim($_POST['new_turnaround_label'] ?? '');

        if ($testName === '' || $priceBdt <= 0) {
            $error = 'Enter a test name and positive price (BDT).';
        } else {
            LabCatalogService::upsertHospitalTest($db, $hospitalId, $testName, $category, $priceBdt, $hours, $label, 1);
            $success = 'Added "' . htmlspecialchars($testName) . '" to ' . htmlspecialchars($hospital['name']) . ' lab catalog.';
        }
    }
}

$catalog = LabCatalogService::getHospitalCatalog($db, $hospitalId);

// Hospital's own lab queue summary
$stmtQ = $db->prepare("
    SELECT plo.lab_token, plo.queue_number, plo.queue_status, plo.total_amount, plo.paid_amount, plo.payment_status,
           p.full_name AS patient_name, p.patient_uid
    FROM prescription_lab_orders plo
    JOIN patients p ON p.id = plo.patient_id
    WHERE plo.fulfilling_hospital_id = ?
    ORDER BY CASE plo.queue_status WHEN 'QUEUED' THEN 1 WHEN 'SAMPLE_COLLECTED' THEN 2 WHEN 'PROCESSING' THEN 3 ELSE 4 END,
             plo.queue_number ASC, plo.updated_at DESC
    LIMIT 15
");
$stmtQ->execute([$hospitalId]);
$hospQueue = $stmtQ->fetchAll(PDO::FETCH_ASSOC);

$csrf = generateCsrfToken();
$portalRole = 'Hospital';
$portalRoleBn = 'Hospital portal';
$portalUser = $hospital['name'] ?? 'Hospital';
$portalMeta = ($hospital['hospital_uid'] ?? '') . ' · Lab pricing';
$portalTitle = 'Lab test pricing & turnaround';
$portalSubtitle = 'আপনার হাসপাতালের ল্যাবে প্রতিটি টেস্টের ফি (৳) এবং রিপোর্ট দেওয়ার সময় নির্ধারণ করুন';
$portalNav = mc_hospital_nav('lab_pricing');

require __DIR__ . '/../app/views/layout/portal_shell_start.php';
?>

<?php if ($success): ?>
  <div class="mc-alert mc-alert-ok" style="margin-bottom:1rem"><i class="bi bi-check-circle-fill"></i> <?= $success ?></div>
<?php endif; ?>
<?php if ($error): ?>
  <div class="mc-alert mc-alert-bad" style="margin-bottom:1rem"><i class="bi bi-exclamation-triangle-fill"></i> <?= htmlspecialchars($error) ?></div>
<?php endif; ?>

<div class="mc-card mc-mb">
  <div class="mc-card-head">
    <div>
      <h2>Add a new lab test to <?= htmlspecialchars($hospital['name']) ?></h2>
      <p>নতুন টেস্ট যোগ করলে ডাক্তাররা প্রেসক্রিপশনে সেটি সিলেক্ট করতে পারবেন এবং রোগীরা মূল্য তুলনা দেখতে পাবেন।</p>
    </div>
    <a href="<?= APP_URL ?>/lab-prices.php" target="_blank" class="mc-btn mc-btn-secondary mc-btn-sm"><i class="bi bi-box-arrow-up-right"></i> Public price tracker</a>
  </div>
  <form method="POST" class="mc-form-grid" style="display:grid;grid-template-columns:2fr 1.2fr 1fr 1fr 1.2fr auto;gap:.75rem;align-items:end">
    <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
    <input type="hidden" name="action" value="add_custom_test">
    <label class="mc-field" style="margin:0">
      <span>Test name</span>
      <input name="new_test_name" required placeholder="e.g. Troponin-I (Quantitative)">
    </label>
    <label class="mc-field" style="margin:0">
      <span>Category</span>
      <select name="new_category">
        <option>Biochemistry</option>
        <option>Hematology</option>
        <option>Cardiology</option>
        <option>Radiology</option>
        <option>Microbiology</option>
        <option>Pathology</option>
        <option>Endocrinology</option>
        <option>Immunology</option>
      </select>
    </label>
    <label class="mc-field" style="margin:0">
      <span>Price (৳ BDT)</span>
      <input type="number" step="10" min="10" name="new_price_bdt" required placeholder="1200">
    </label>
    <label class="mc-field" style="margin:0">
      <span>Hours</span>
      <input type="number" min="1" max="720" name="new_turnaround_hours" value="6" required>
    </label>
    <label class="mc-field" style="margin:0">
      <span>Turnaround label</span>
      <input name="new_turnaround_label" placeholder="Same day (6 hrs)">
    </label>
    <button type="submit" class="mc-btn mc-btn-primary"><i class="bi bi-plus-lg"></i> Add test</button>
  </form>
</div>

<div class="mc-card mc-mb">
  <div class="mc-card-head">
    <div>
      <h2>Hospital lab test fees &amp; delivery time</h2>
      <p><?= count($catalog) ?> tests available in catalog · Changes immediately update Patient Comparison &amp; Public Tracker</p>
    </div>
  </div>
  <div class="mc-table-wrap">
    <table class="mc-table">
      <thead>
        <tr>
          <th>Test &amp; category</th>
          <th>Fee (৳ BDT)</th>
          <th>Hours</th>
          <th>Delivery label</th>
          <th>Available</th>
          <th></th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($catalog as $row):
          $price = $row['price_bdt'] !== null ? (float)$row['price_bdt'] : 500;
          $hours = $row['turnaround_hours'] !== null ? (int)$row['turnaround_hours'] : 24;
          $label = $row['turnaround_label'] ?: '1 day';
          $avail = $row['hlt_id'] !== null ? (int)$row['is_available'] : 0;
        ?>
        <tr>
          <form method="POST">
            <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
            <input type="hidden" name="action" value="save_price">
            <input type="hidden" name="test_name" value="<?= htmlspecialchars($row['test_name']) ?>">
            <input type="hidden" name="category" value="<?= htmlspecialchars($row['category']) ?>">
            <td>
              <strong><?= htmlspecialchars($row['test_name']) ?></strong><br>
              <span style="font-size:0.78rem;color:var(--muted)"><?= htmlspecialchars($row['category']) ?> · <?= htmlspecialchars($row['test_code'] ?? '') ?></span>
            </td>
            <td style="width:120px">
              <input type="number" step="10" min="10" name="price_bdt" value="<?= htmlspecialchars((string)$price) ?>" style="width:105px;padding:6px 8px;border:1px solid var(--border);border-radius:8px;font-weight:700">
            </td>
            <td style="width:90px">
              <input type="number" min="1" max="720" name="turnaround_hours" value="<?= $hours ?>" style="width:75px;padding:6px 8px;border:1px solid var(--border);border-radius:8px">
            </td>
            <td style="width:160px">
              <input type="text" name="turnaround_label" value="<?= htmlspecialchars($label) ?>" style="width:145px;padding:6px 8px;border:1px solid var(--border);border-radius:8px">
            </td>
            <td style="width:90px;text-align:center">
              <input type="checkbox" name="is_available" value="1" <?= $avail ? 'checked' : '' ?> style="width:18px;height:18px;accent-color:var(--accent)">
            </td>
            <td style="width:95px">
              <button type="submit" class="mc-btn mc-btn-secondary mc-btn-sm">Save</button>
            </td>
          </form>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<?php if (!empty($hospQueue)): ?>
<div class="mc-card">
  <div class="mc-card-head">
    <div>
      <h2>Hospital lab queue (live)</h2>
      <p>Orders checked into <?= htmlspecialchars($hospital['name']) ?> lab</p>
    </div>
  </div>
  <div class="mc-table-wrap">
    <table class="mc-table">
      <thead><tr><th>Queue #</th><th>Token</th><th>Patient</th><th>Status</th><th>Bill / Paid</th></tr></thead>
      <tbody>
        <?php foreach ($hospQueue as $q): ?>
        <tr>
          <td><strong>Q-<?= str_pad((string)($q['queue_number'] ?? 0), 2, '0', STR_PAD_LEFT) ?></strong></td>
          <td class="mc-mono" style="color:var(--accent)"><?= htmlspecialchars($q['lab_token']) ?></td>
          <td><?= htmlspecialchars($q['patient_name']) ?> <span class="mc-mono" style="color:var(--muted);font-size:0.75rem"><?= htmlspecialchars($q['patient_uid']) ?></span></td>
          <td><span class="mc-badge mc-badge-info"><?= htmlspecialchars($q['queue_status']) ?></span></td>
          <td>৳<?= number_format((float)$q['total_amount'], 0) ?> / <strong>৳<?= number_format((float)$q['paid_amount'], 0) ?></strong> (<?= htmlspecialchars($q['payment_status']) ?>)</td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>
<?php endif; ?>

<?php require __DIR__ . '/../app/views/layout/portal_shell_end.php'; ?>
