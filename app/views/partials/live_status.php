<?php
/** Live serial and lab progress. Used by the first page load and by api/patient/live.php. */
if (!function_exists('mc_live_queue_html')) {
    function mc_live_queue_html(array $serials): string {
        ob_start();
        foreach ($serials as $s):
            $mine = $s['status'] === 'IN_CONSULTATION';
            $urgent = $mine || $s['missed'] || $s['come_now'];
            if ($mine) $msg = 'এখন আপনার পালা। ডাক্তারের রুমে যান।';
            elseif ($s['missed']) $msg = 'আপনার সিরিয়াল পার হয়ে গেছে। রিসেপশনে কথা বলুন।';
            elseif ($s['come_now']) $msg = $s['status'] === 'WAITING' ? 'আপনার পালা কাছে। হাসপাতালেই থাকুন।' : 'আপনার পালা কাছে। এখনই হাসপাতালে আসুন।';
            else $msg = $s['arrive_by'] . '-এর মধ্যে হাসপাতালে আসুন। তার আগে বসে থাকার দরকার নেই।';
        ?>
<section class="mc-panel mc-live<?= $urgent ? ' is-near' : '' ?>">
  <div class="mc-panel-h">
    <h2><span class="mc-live-dot"></span> Live serial</h2>
    <span class="mc-hint" style="margin:0"><?= htmlspecialchars(mc_dr($s['doctor_name'])) ?> · <?= htmlspecialchars($s['hospital_name']) ?></span>
  </div>
  <div class="mc-live-grid">
    <div><span>Now with the doctor</span><strong><?= $s['now_serial'] ? '#' . $s['now_serial'] : ($s['started'] ? 'Next soon' : 'Not started') ?></strong></div>
    <div><span>Your serial</span><strong>#<?= (int)$s['serial_number'] ?></strong></div>
    <?php if (!$mine && !$s['missed']): ?>
    <div><span>Ahead of you</span><strong><?= (int)$s['ahead'] ?></strong></div>
    <div><span>Your turn, about</span><strong><?= $s['turn_at'] ?></strong></div>
    <?php endif; ?>
  </div>
  <p class="mc-live-msg"><i class="bi <?= $urgent ? 'bi-geo-alt-fill' : 'bi-house-door-fill' ?>"></i> <?= htmlspecialchars($msg) ?></p>
  <p class="mc-hint" style="margin:.5rem 0 0"><?= $s['pace_measured'] ? "Based on this doctor's average of {$s['pace']} minutes per patient." : "Estimated at {$s['pace']} minutes per patient until enough visits are measured." ?> Emergency patients may go first.</p>
</section>
        <?php endforeach;
        return (string)ob_get_clean();
    }

    function mc_lab_steps_html(array $o): string {
        $step = (int)$o['step'];
        $names = [1 => 'Ordered', 2 => 'At the lab', 3 => 'Testing', 4 => 'Report ready'];
        if ($step === 4) $msg = 'রিপোর্ট রেডি। ঘরে বসেই এখানে দেখুন।';
        elseif ((int)$o['done_tests'] > 0) $msg = (int)$o['done_tests'] . ' of ' . (int)$o['total_tests'] . ' ready. বাকিগুলোর জন্য হাসপাতালে যেতে হবে না।';
        elseif ($step >= 2) $msg = ($o['ready_by'] ? 'Expected by ' . $o['ready_by'] . '. ' : '') . 'রেডি হলে এখানেই জানাব, খোঁজ নিতে যেতে হবে না।';
        else $msg = 'ল্যাবে এই টোকেন দেখান।';
        $h = '<ol class="mc-steps">';
        foreach ($names as $n => $name) {
            $h .= '<li class="' . ($n < $step || $step === 4 ? 'done' : ($n === $step ? 'now' : '')) . '"' . ($n === $step ? ' aria-current="step"' : '') . '>' . $name . '</li>';
        }
        return $h . '</ol><p class="mc-steps-msg">' . htmlspecialchars($msg) . '</p>';
    }
}
