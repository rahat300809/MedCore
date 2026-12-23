<?php
require_once dirname(__DIR__) . '/media.php';
$pageTitle = ($loginTitle ?? 'Login') . ' — MedCore';
$bodyClass = 'mc-public mc-auth-body';
require dirname(__DIR__) . '/layout/head.php';
?>
<div class="mc-auth">
  <div class="mc-auth-bg" aria-hidden="true"><img src="<?= htmlspecialchars($loginImage) ?>" alt=""></div>
  <div class="mc-auth-veil" aria-hidden="true"></div>
  <div class="mc-auth-card mc-reveal is-in">
    <a class="mc-auth-back" href="<?= htmlspecialchars($backUrl ?? (APP_URL . '/')) ?>"><?= htmlspecialchars($backLabel ?? '← Back to portal') ?></a>
    <h1 style="margin-top:.85rem"><?= htmlspecialchars($loginTitle ?? 'Sign in') ?></h1>
    <?php if (!empty($loginTitleBn)): ?><p class="sub" lang="bn"><?= htmlspecialchars($loginTitleBn) ?></p><?php endif; ?>

    <?php if (!empty($error)): ?><div class="mc-error" role="alert"><?= htmlspecialchars($error) ?></div><?php endif; ?>
    <?php if (!empty($success)): ?><div class="mc-alert mc-alert-ok" style="margin-top:.85rem"><?= htmlspecialchars($success) ?></div><?php endif; ?>

    <?= $loginFormHtml ?>

    <div class="mc-demo">
      <strong>Demo account</strong><br>
      <?= htmlspecialchars($demoEmail) ?> · <?= htmlspecialchars($demoPass) ?>
      <?php if (!empty($demoNote)): ?><br><?= htmlspecialchars($demoNote) ?><?php endif; ?>
    </div>

    <?php if (!empty($registerUrl)): ?>
      <p style="margin:1rem 0 0;text-align:center;font-size:.9rem;color:var(--muted)">
        No account? <a style="color:var(--accent);font-weight:700" href="<?= htmlspecialchars($registerUrl) ?>">Register</a>
      </p>
    <?php endif; ?>
  </div>
</div>
<script>
function mcFillDemo(email, pass) {
  const e = document.getElementById('email');
  const p = document.getElementById('password');
  if (e) e.value = email;
  if (p) p.value = pass;
}
(function () {
  const p = document.getElementById('password');
  if (!p) return;
  const wrap = document.createElement('div');
  wrap.className = 'mc-pass';
  p.parentNode.insertBefore(wrap, p);
  const b = document.createElement('button');
  b.type = 'button';
  b.textContent = 'Show';
  b.setAttribute('aria-label', 'Show password');
  wrap.append(p, b);
  b.addEventListener('click', function (e) {
    e.preventDefault();
    const show = p.type === 'password';
    p.type = show ? 'text' : 'password';
    b.textContent = show ? 'Hide' : 'Show';
    b.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
  });
})();
</script>
</body>
</html>
