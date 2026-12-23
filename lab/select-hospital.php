<?php
require_once __DIR__ . '/../app/config/app.php';
require_once __DIR__ . '/../app/config/database.php';
require_once __DIR__ . '/../app/middleware/AuthMiddleware.php';
require_once __DIR__ . '/../app/services/LabCatalogService.php';
require_once __DIR__ . '/../app/views/media.php';

initSession();

if (isLoggedIn('LABORATORY') && isset($_SESSION['hospital_id']) && !isset($_GET['switch'])) {
    header('Location: ' . APP_URL . '/lab/dashboard.php');
    exit;
}

$db = getDB();
LabCatalogService::ensureSchema($db);

$hospitals = $db->query("
    SELECT h.id, h.hospital_uid, h.name, h.type, h.city,
           (SELECT COUNT(*) FROM hospital_laboratories hl WHERE hl.hospital_id = h.id AND hl.status = 'APPROVED') AS lab_count
    FROM hospitals h
    WHERE h.verification_status = 'VERIFIED'
    ORDER BY h.id ASC
")->fetchAll(PDO::FETCH_ASSOC);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['hospital_id'])) {
    validateCsrf();
    $hospitalId = (int)$_POST['hospital_id'];
    $stmt = $db->prepare("SELECT id, name FROM hospitals WHERE id = ? AND verification_status = 'VERIFIED' LIMIT 1");
    $stmt->execute([$hospitalId]);
    $hosp = $stmt->fetch();
    if ($hosp) {
        $_SESSION['selected_lab_hospital_id'] = (int)$hosp['id'];
        $_SESSION['selected_lab_hospital_name'] = $hosp['name'];
        header('Location: ' . APP_URL . '/lab/login.php');
        exit;
    }
}

$csrf = generateCsrfToken();
$loginTitle = 'Laboratory sign in';
$loginTitleBn = 'হাসপাতাল বেছে নিন';
$loginImage = MC_IMG_LAB;
$demoEmail = 'Select a hospital';
$demoPass = 'then choose its lab';
$demoNote = 'Each hospital manages its own lab(s)';
$backUrl = APP_URL . '/lab';
$backLabel = '← Lab portal';
$registerUrl = APP_URL . '/lab/register.php';

ob_start();
?>
<p style="margin:1rem 0 .55rem;font-size:.88rem;color:var(--muted)">Step 1 of 2 · Choose the hospital your lab operates under</p>

<input type="text" id="hospital-search" placeholder="Search hospitals..." style="width:100%;margin-top:.25rem;border:1px solid var(--line);border-radius:12px;padding:.75rem .95rem;font:inherit;background:#f9fafb">

<form method="POST" id="hospital-form" style="margin-top:.75rem">
  <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
  <input type="hidden" name="hospital_id" id="selected-hospital-id">
  <div id="hospitals-list" style="max-height:290px;overflow:auto;display:grid;gap:.45rem">
    <?php foreach ($hospitals as $hosp): ?>
      <button type="button" class="hospital-card mc-btn mc-btn-ghost" style="justify-content:flex-start;text-align:left;height:auto;padding:.8rem"
        data-id="<?= (int)$hosp['id'] ?>" data-name="<?= htmlspecialchars($hosp['name']) ?>" onclick="selectHospital(this)">
        <span style="display:block;width:100%">
          <strong style="display:block"><?= htmlspecialchars($hosp['name']) ?></strong>
          <span style="font-size:.8rem;color:var(--muted);font-weight:600"><?= htmlspecialchars($hosp['type']) ?> · <?= htmlspecialchars($hosp['city'] ?? '') ?> · <?= (int)$hosp['lab_count'] ?> lab(s)</span>
        </span>
      </button>
    <?php endforeach; ?>
  </div>
</form>

<script>
function selectHospital(btn) {
  document.getElementById('selected-hospital-id').value = btn.getAttribute('data-id');
  document.getElementById('hospital-form').submit();
}
document.getElementById('hospital-search').addEventListener('input', function () {
  const q = this.value.toLowerCase();
  document.querySelectorAll('#hospitals-list .hospital-card').forEach(function (b) {
    b.style.display = b.textContent.toLowerCase().includes(q) ? '' : 'none';
  });
});
</script>
<?php
$loginFormHtml = ob_get_clean();
require __DIR__ . '/../app/views/auth/login_shell.php';
