<?php
require_once __DIR__ . '/../app/config/app.php';
require_once __DIR__ . '/../app/config/database.php';
require_once __DIR__ . '/../app/middleware/AuthMiddleware.php';
require_once __DIR__ . '/../app/services/LabCatalogService.php';

initSession();
$isolatedPortal = (($_GET['portal'] ?? '') === 'patient') ? 'patient' : null;
$db = getDB();
$search = trim($_GET['q'] ?? '');
$catFilter = trim($_GET['category'] ?? '');

$district = trim($_GET['district'] ?? '');

$matrix = LabCatalogService::getComparisonMatrix($db, $catFilter, $search, $district);
$categories = $db->query("SELECT DISTINCT category FROM hospital_lab_tests WHERE is_available = 1 ORDER BY category ASC")->fetchAll(PDO::FETCH_COLUMN);

$pageTitle = 'Lab Test Price & Turnaround Tracker — MedCore';
$pageDescription = 'Compare diagnostic test fees (BDT) and report turnaround times across accredited hospitals in Bangladesh.';
require __DIR__ . '/../app/views/layout/head.php';
require __DIR__ . '/../app/views/layout/public_header.php';
?>

<section class="mc-page-hero" style="padding:3.2rem 0 2.2rem;background:linear-gradient(135deg,#ffffff 0%,#f0fdfa 42%,#e0f2fe 100%);border-bottom:1px solid #e2e8f0">
  <div class="mc-wrap">
    <span class="mc-badge" style="background:#ecfdf8;color:#0f766e;border:1px solid #a7f3d0;margin-bottom:.75rem;display:inline-flex">
      <i class="bi bi-tags-fill" style="margin-right:6px"></i> Hospital-Wise Lab Price Tracker
    </span>
    <h1 style="margin:0 0 .5rem;font-size:clamp(1.7rem,3vw,2.4rem);font-weight:800;letter-spacing:-0.02em">
      Compare Lab Test Fees Across Hospitals
    </h1>
    <p style="margin:0 0 1.4rem;color:#475569;max-width:660px;font-size:0.98rem">
      কোন হাসপাতালে কোন টেস্টের ফি কত টাকা এবং রিপোর্ট পেতে কত সময় লাগে তা আগে থেকেই দেখুন। ডাক্তারের দেওয়া <code style="color:#0f766e">LT-</code> টোকেন নিয়ে আপনার পছন্দের যেকোনো হাসপাতালে গিয়ে টেস্ট করাতে পারবেন।
    </p>

    <form method="GET" style="display:flex;flex-wrap:wrap;gap:.65rem;background:#fff;border:1px solid #e2e8f0;padding:.75rem;border-radius:14px;box-shadow:0 10px 30px rgba(15,35,50,.08)">
      <?php if ($isolatedPortal): ?><input type="hidden" name="portal" value="patient"><?php endif; ?>
      <input type="text" name="q" value="<?= htmlspecialchars($search) ?>" placeholder="Search test or hospital (e.g. CBC, Lipid Profile, Dengue, ABC General)..." style="flex:1;min-width:220px;padding:.65rem .9rem;border:1px solid #cbd5e1;border-radius:10px;color:#0f172a;font-size:0.95rem">
      <select name="category" style="padding:.65rem .9rem;border:1px solid #cbd5e1;border-radius:10px;color:#0f172a;font-size:0.95rem;min-width:170px">
        <option value="">All categories</option>
        <?php foreach ($categories as $cat): ?>
          <option value="<?= htmlspecialchars($cat) ?>" <?= $catFilter === $cat ? 'selected' : '' ?>><?= htmlspecialchars($cat) ?></option>
        <?php endforeach; ?>
      </select>
      <select name="district" aria-label="District" style="padding:.65rem .9rem;border:1px solid #cbd5e1;border-radius:10px;color:#0f172a;font-size:0.95rem;min-width:150px">
        <option value="">All districts</option>
        <?php foreach (mc_bd_districts() as $d): ?>
          <option value="<?= htmlspecialchars($d) ?>" <?= $district === $d ? 'selected' : '' ?>><?= htmlspecialchars($d) ?></option>
        <?php endforeach; ?>
      </select>
      <button type="submit" class="mc-btn mc-btn-primary"><i class="bi bi-search"></i> Compare prices</button>
      <?php if ($search || $catFilter || $district): ?>
        <a href="<?= APP_URL ?>/lab-prices.php<?= $isolatedPortal ? '?portal=patient' : '' ?>" class="mc-btn mc-btn-ghost" style="color:#0f172a">Reset</a>
      <?php endif; ?>
    </form>
  </div>
</section>

<section class="mc-section" style="padding:2.4rem 0 4rem;background:#f8fafc">
  <div class="mc-wrap">
    <?php if (empty($matrix)): ?>
      <div class="mc-card" style="text-align:center;padding:3rem">
        <p style="font-size:1.05rem;color:#475569;margin:0">No matching lab tests found. Try another keyword or category.</p>
      </div>
    <?php else: ?>
      <div style="display:grid;gap:1.15rem">
        <?php foreach ($matrix as $item): ?>
          <div class="mc-card" style="padding:1.25rem 1.4rem;border-radius:16px;background:#fff;border:1px solid #e2e8f0">
            <div style="display:flex;flex-wrap:wrap;justify-content:space-between;align-items:flex-start;gap:.75rem;margin-bottom:1rem">
              <div>
                <div style="display:flex;align-items:center;gap:.5rem;flex-wrap:wrap">
                  <h2 style="margin:0;font-size:1.12rem;font-weight:700;color:#0f172a"><?= htmlspecialchars($item['test_name']) ?></h2>
                  <span style="font-size:0.75rem;font-weight:600;padding:3px 9px;border-radius:999px;background:#ecfeff;color:#0e7490;border:1px solid #cffafe"><?= htmlspecialchars($item['category']) ?></span>
                </div>
                <p style="margin:.25rem 0 0;font-size:0.84rem;color:#64748b">
                  Sample: <?= htmlspecialchars($item['sample_type']) ?>
                  <?php if ($item['default_instructions']): ?> · Prep: <?= htmlspecialchars($item['default_instructions']) ?><?php endif; ?>
                </p>
              </div>
              <div style="text-align:right">
                <span style="font-size:0.76rem;color:#64748b;display:block">Starts from</span>
                <strong style="font-size:1.2rem;color:#0f766e">৳<?= number_format($item['min_price'], 0) ?></strong>
              </div>
            </div>

            <div data-show-first="4" data-show-word="hospitals" style="display:grid;grid-template-columns:repeat(auto-fill,minmax(230px,1fr));gap:.75rem">
              <?php foreach ($item['hospitals'] as $h):
                $isCheapest = ((float)$h['price_bdt'] <= $item['min_price']);
                $isFastest = ((int)$h['turnaround_hours'] <= $item['min_hours']);
              ?>
                <div style="padding:.8rem .95rem;border-radius:12px;border:1px solid <?= $isCheapest ? '#5eead4' : '#e2e8f0' ?>;background:<?= $isCheapest ? '#f0fdfa' : '#f8fafc' ?>">
                  <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:.5rem">
                    <strong style="font-size:0.9rem;color:#0f172a"><?= htmlspecialchars($h['hospital_name']) ?></strong>
                    <strong style="font-size:1rem;color:#0f766e;white-space:nowrap">৳<?= number_format((float)$h['price_bdt'], 0) ?></strong>
                  </div>
                  <div style="display:flex;justify-content:space-between;align-items:center;margin-top:.4rem;font-size:0.78rem;color:#475569">
                    <span><i class="bi bi-clock"></i> <?= htmlspecialchars($h['turnaround_label']) ?> · <?= htmlspecialchars($h['district'] ?? '') ?></span>
                    <span>
                      <?php if ($isCheapest): ?><span style="color:#0f766e;font-weight:700">Best price</span><?php endif; ?>
                      <?php if ($isCheapest && $isFastest): ?> · <?php endif; ?>
                      <?php if ($isFastest): ?><span style="color:#0284c7;font-weight:700">Fastest</span><?php endif; ?>
                    </span>
                  </div>
                </div>
              <?php endforeach; ?>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </div>
</section>

<?php require __DIR__ . '/../app/views/layout/public_footer.php'; ?>
