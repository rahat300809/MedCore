  </div>
</div>
<script src="<?= APP_URL ?>/assets/js/audio-to-text.js?v=6"></script>
<script src="<?= APP_URL ?>/assets/js/competition.js?v=62" defer></script>
<script src="<?= APP_URL ?>/assets/js/medcore.js" defer></script>
<?php
$mcCurrentScript = basename($_SERVER['SCRIPT_NAME'] ?? '');
if (($_SESSION['role'] ?? '') === 'PATIENT' && $mcCurrentScript !== 'sidekick.php'):
?>
<link rel="stylesheet" href="<?= APP_URL ?>/assets/css/chatbot.css?v=75">
<script src="<?= APP_URL ?>/assets/js/chatbot.js?v=75" defer></script>
<?php endif; ?>
</body>
</html>
