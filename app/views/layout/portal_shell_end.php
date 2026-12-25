  </main>
</div>
<?php $tabItems = array_slice(array_values(array_filter($portalNav ?? [], fn($i) => !empty($i['tab']))), 0, 4); ?>
<?php if ($tabItems): ?>
<nav class="mc-tabbar" aria-label="Main sections">
  <?php foreach ($tabItems as $item): ?>
    <a href="<?= htmlspecialchars($item['href']) ?>" class="<?= !empty($item['active']) ? 'active' : '' ?>"<?= !empty($item['active']) ? ' aria-current="page"' : '' ?>>
      <i class="bi <?= htmlspecialchars($item['icon']) ?>"></i><?= htmlspecialchars($item['tab']) ?>
      <?php if (!empty($item['badge'])): ?><span class="mc-dot"><?= (int)$item['badge'] ?></span><?php endif; ?>
    </a>
  <?php endforeach; ?>
  <button type="button" id="mcTabMore" aria-controls="mcRailBody" aria-expanded="false"><i class="bi bi-three-dots"></i>More</button>
</nav>
<?php endif; ?>
<script src="<?= APP_URL ?>/assets/js/audio-to-text.js?v=6"></script>
<script src="<?= APP_URL ?>/assets/js/competition.js?v=66" defer></script>
<script src="<?= APP_URL ?>/assets/js/medcore.js" defer></script>
<?php
$mcCurrentScript = basename($_SERVER['SCRIPT_NAME'] ?? '');
if (($_SESSION['role'] ?? '') === 'PATIENT' && $mcCurrentScript !== 'sidekick.php'):
?>
<link rel="stylesheet" href="<?= APP_URL ?>/assets/css/chatbot.css?v=75">
<script src="<?= APP_URL ?>/assets/js/chatbot.js?v=78" defer></script>
<?php endif; ?>
</body>
</html>
