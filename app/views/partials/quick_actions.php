<?php
/** Short row of the most common tasks. Expects $quickActions = [['href','icon','title','desc','danger'?], ...] */
?>
<nav class="mc-quick" aria-label="Quick actions">
  <?php foreach ($quickActions as $qa): ?>
    <a href="<?= htmlspecialchars($qa['href']) ?>"<?= !empty($qa['danger']) ? ' class="is-danger"' : '' ?>>
      <i class="bi <?= htmlspecialchars($qa['icon']) ?>" aria-hidden="true"></i>
      <span><strong><?= htmlspecialchars($qa['title']) ?></strong><span><?= htmlspecialchars($qa['desc']) ?></span></span>
    </a>
  <?php endforeach; ?>
</nav>
