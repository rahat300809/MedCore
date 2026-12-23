<?php
require_once dirname(__DIR__) . '/media.php';
$pageTitle = $pageTitle ?? (($portalTitle ?? 'Portal') . ' — MedCore');
$bodyClass = trim(($bodyClass ?? '') . ' mc-app-body');
$accentStyle = !empty($portalAccent) ? '--accent:' . htmlspecialchars($portalAccent) . ';' : '';
$userStr = trim((string)($portalUser ?? 'M'));
$initials = strtoupper(mb_substr(preg_replace('/^(Dr\.?\s+)/i', '', $userStr) ?: $userStr, 0, 1));
require __DIR__ . '/head.php';
?>
<a class="mc-skip" href="#mc-content">Skip to content</a>
<div class="mc-app"<?= $accentStyle ? ' style="' . $accentStyle . '"' : '' ?>>
  <aside class="mc-rail" id="mcRail">
    <?php
      $portalHome = APP_URL . '/';
      if (!empty($_SESSION['role']) && function_exists('mc_role_home')) {
          $portalHome = mc_role_home((string)$_SESSION['role']);
      }
    ?>
    <div class="mc-rail-brand">
      <a class="mc-brand" href="<?= htmlspecialchars($portalHome) ?>">
        <span class="mc-brand-mark"><i class="bi bi-heart-pulse-fill"></i></span>
        <span>
          <span class="mc-brand-name">Med<span>Core</span></span>
          <span class="mc-brand-sub"><?= htmlspecialchars($portalRoleBn ?? $portalRole ?? 'Portal') ?></span>
        </span>
      </a>
      <div class="mc-rail-icons">
        <?php foreach (($portalNav ?? []) as $item): if (($item['key'] ?? '') === 'notifications'): ?>
          <a class="mc-rail-toggle" href="<?= htmlspecialchars($item['href']) ?>" aria-label="Notifications"><i class="bi bi-bell"></i><?php if (!empty($item['badge'])): ?><span class="mc-dot"><?= (int)$item['badge'] ?></span><?php endif; ?></a>
        <?php endif; endforeach; ?>
        <button type="button" class="mc-rail-toggle" id="mcRailToggle" aria-label="Open menu" aria-controls="mcRailBody" aria-expanded="false">
          <i class="bi bi-list"></i>
        </button>
      </div>
    </div>

    <div class="mc-rail-body" id="mcRailBody">
      <div class="mc-rail-user">
        <span class="mc-rail-avatar" aria-hidden="true"><?= htmlspecialchars($initials) ?></span>
        <div style="min-width:0;flex:1">
          <strong style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><?= htmlspecialchars($portalUser ?? '') ?></strong>
          <div style="font-size:.78rem;color:var(--muted);overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><?= htmlspecialchars($portalMeta ?? '') ?></div>
        </div>
      </div>

      <?php if (!empty($portalRailContext)) echo $portalRailContext; ?>

      <nav aria-label="Portal">
        <?php $navGroup = null; foreach (($portalNav ?? []) as $item):
          $active = !empty($item['active']);
          if (($item['group'] ?? '') !== $navGroup):
            $navGroup = $item['group'] ?? '';
            if ($navGroup !== ''): ?><div class="mc-nav-group"><?= htmlspecialchars($navGroup) ?></div><?php endif;
          endif;
        ?>
          <a href="<?= htmlspecialchars($item['href']) ?>" class="<?= $active ? 'active' : '' ?>"<?= $active ? ' aria-current="page"' : '' ?>>
            <i class="bi <?= htmlspecialchars($item['icon']) ?>"></i>
            <span><?= htmlspecialchars($item['label']) ?></span>
            <?php if (!empty($item['bn'])): ?><span class="mc-nav-bn" lang="bn"><?= htmlspecialchars($item['bn']) ?></span><?php endif; ?>
            <?php if (!empty($item['badge'])): ?>
              <span class="mc-nav-badge"><?= htmlspecialchars((string)$item['badge']) ?></span>
            <?php endif; ?>
          </a>
        <?php endforeach; ?>
      </nav>

      <a href="<?= APP_URL ?>/app/helpers/logout.php" class="mc-rail-signout">
        <i class="bi bi-box-arrow-right"></i> Sign out
      </a>
    </div>
  </aside>

  <main class="mc-app-main" id="mc-content">
    <?php if (!empty($portalTopBanner)) echo $portalTopBanner; ?>

    <div class="mc-app-top">
      <div>
        <h1><?= htmlspecialchars($portalTitle ?? '') ?></h1>
        <?php if (!empty($portalSubtitle)): ?>
          <p><?= htmlspecialchars($portalSubtitle) ?></p>
        <?php endif; ?>
      </div>
      <?php if (!empty($portalTopAction)): ?>
        <div class="mc-app-top-actions"><?= $portalTopAction ?></div>
      <?php endif; ?>
    </div>

    <?php
    // Messages a previous page left behind, for pages that do not print their own
    if (!empty($_SESSION['flash']) && is_array($_SESSION['flash'])):
        $shellFlash = $_SESSION['flash'];
        unset($_SESSION['flash']);
        $shellTone = ['success' => 'ok', 'info' => 'info', 'warning' => 'warn'][$shellFlash['type'] ?? ''] ?? 'danger';
    ?>
      <div class="mc-alert mc-alert-<?= $shellTone ?>" role="status"><?= htmlspecialchars($shellFlash['msg'] ?? '') ?></div>
    <?php endif; ?>
