<?php
/**
 * Competition-grade portal overview mosaic.
 * Expects: $overviewCards = [ ['href','icon','title','desc','tone'?], ... ]
 * Optional: $overviewTitle, $overviewLede
 */
$overviewTitle = $overviewTitle ?? 'Portal overview';
$overviewLede = $overviewLede ?? 'Everything in your workspace — one clear map.';
$overviewCards = $overviewCards ?? [];
?>
<section class="mc-overview mc-reveal" aria-label="<?= htmlspecialchars($overviewTitle) ?>">
  <div class="mc-overview-head">
    <div>
      <p class="mc-overview-kicker">Workspace map</p>
      <h2><?= htmlspecialchars($overviewTitle) ?></h2>
      <p><?= htmlspecialchars($overviewLede) ?></p>
    </div>
  </div>
  <div class="mc-overview-grid">
    <?php foreach ($overviewCards as $card):
      $tone = $card['tone'] ?? 'teal';
    ?>
      <a class="mc-overview-card tone-<?= htmlspecialchars($tone) ?>" href="<?= htmlspecialchars($card['href']) ?>">
        <span class="mc-overview-ico" aria-hidden="true"><i class="bi <?= htmlspecialchars($card['icon']) ?>"></i></span>
        <span class="mc-overview-copy">
          <strong><?= htmlspecialchars($card['title']) ?></strong>
          <span><?= htmlspecialchars($card['desc']) ?></span>
        </span>
        <span class="mc-overview-go" aria-hidden="true"><i class="bi bi-arrow-right"></i></span>
      </a>
    <?php endforeach; ?>
  </div>
</section>
