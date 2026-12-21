<?php
/**
 * Eye-catching portal section landing (guest).
 * Vars: $plRole, $plRoleBn, $plKicker, $plTitle, $plLede, $plImage,
 *       $plAccent, $plLogin, $plLoginLabel, $plSecondary?, $plSecondaryLabel?,
 *       $plHighlights[], $plFeatures[], $plDemo?, $plPath
 */
$isolatedPortal = strtolower((string)($plRole ?? 'patient'));
if ($isolatedPortal === 'laboratory') {
    $isolatedPortal = 'lab';
}
$pageTitle = ($plTitle ?? 'Portal') . ' — MedCore';
$pageDescription = $plLede ?? 'MedCore clinical portal';
$bodyClass = 'mc-public mc-portal-landing';
$extraHead = ($extraHead ?? '') . '<style>:root{--pl-accent:' . htmlspecialchars($plAccent ?? '#0b6e7a') . ';--pl-accent-2:' . htmlspecialchars($plAccent2 ?? '#0a3d62') . '}</style>';
require __DIR__ . '/../layout/head.php';
require __DIR__ . '/../layout/public_header.php';
?>

<section class="pl-hero" aria-label="<?= htmlspecialchars($plRole ?? 'Portal') ?> landing">
  <div class="pl-hero-media" aria-hidden="true">
    <img src="<?= htmlspecialchars($plImage) ?>" alt="">
  </div>
  <div class="pl-hero-veil" aria-hidden="true"></div>
  <div class="mc-wrap pl-hero-copy">
    <p class="pl-path"><?= htmlspecialchars($plPath ?? '') ?></p>
    <p class="mc-brand-hero pl-brand">Med<span>Core</span></p>
    <p class="pl-kicker"><?= htmlspecialchars($plKicker ?? '') ?></p>
    <h1><?= htmlspecialchars($plTitle ?? '') ?></h1>
    <p class="pl-lede"><?= htmlspecialchars($plLede ?? '') ?></p>
    <div class="mc-stage-cta pl-cta">
      <a class="mc-btn mc-btn-primary mc-btn-lg pl-btn-main" href="<?= htmlspecialchars($plLogin) ?>">
        <?= htmlspecialchars($plLoginLabel ?? 'Enter portal') ?>
      </a>
      <?php if (!empty($plSecondary)): ?>
        <a class="mc-btn mc-btn-ghost-light mc-btn-lg" href="<?= htmlspecialchars($plSecondary) ?>">
          <?= htmlspecialchars($plSecondaryLabel ?? 'Learn more') ?>
        </a>
      <?php endif; ?>
    </div>
    <?php if (!empty($plDemo)): ?>
      <p class="pl-demo"><?= $plDemo ?></p>
    <?php endif; ?>
  </div>
</section>

<?php if (!empty($plHighlights)): ?>
<section class="pl-highlights" aria-label="Highlights">
  <div class="mc-wrap pl-highlights-row">
    <?php foreach ($plHighlights as $h): ?>
      <div class="pl-hi mc-reveal">
        <i class="bi <?= htmlspecialchars($h['icon']) ?>" aria-hidden="true"></i>
        <strong><?= htmlspecialchars($h['title']) ?></strong>
        <span><?= htmlspecialchars($h['body']) ?></span>
      </div>
    <?php endforeach; ?>
  </div>
</section>
<?php endif; ?>

<section class="mc-section pl-features">
  <div class="mc-wrap">
    <div class="mc-section-head mc-reveal">
      <h2><?= htmlspecialchars($plFeaturesTitle ?? 'Inside this portal') ?></h2>
      <p><?= htmlspecialchars($plFeaturesLede ?? 'Clear tools for your role — nothing from other portals.') ?></p>
    </div>
    <div class="pl-feature-grid mc-reveal">
      <?php foreach (($plFeatures ?? []) as $i => $f): ?>
        <article class="pl-feature-card">
          <span class="pl-feature-num"><?= str_pad((string)($i + 1), 2, '0', STR_PAD_LEFT) ?></span>
          <h3><?= htmlspecialchars($f['title']) ?></h3>
          <p><?= htmlspecialchars($f['body']) ?></p>
        </article>
      <?php endforeach; ?>
    </div>
    <div class="pl-bottom-cta mc-reveal">
      <a class="mc-btn mc-btn-primary mc-btn-lg" href="<?= htmlspecialchars($plLogin) ?>">
        <?= htmlspecialchars($plLoginLabel ?? 'Enter portal') ?>
      </a>
      <?php if (!empty($plSecondary)): ?>
        <a class="mc-btn mc-btn-secondary mc-btn-lg" href="<?= htmlspecialchars($plSecondary) ?>">
          <?= htmlspecialchars($plSecondaryLabel ?? 'Learn more') ?>
        </a>
      <?php endif; ?>
    </div>
  </div>
</section>

<?php require __DIR__ . '/../layout/public_footer.php'; ?>
