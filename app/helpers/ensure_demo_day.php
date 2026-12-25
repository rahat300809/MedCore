<?php
/**
 * Ensure today's OPD queue / lab tokens exist for judge demos.
 * Idempotent. Keeps classic demo identities (PT-000001, DR-000001, ABC Hospital).
 */
function medcore_ensure_demo_day(PDO $pdo): void {
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    // Sample patients belong to demo mode only, never to a real clinic's queue
    if (!defined('OTP_DEV_MODE') || !OTP_DEV_MODE) {
        return;
    }

    try {
        $today = date('Y-m-d');
        // Skip if today's appointments already seeded
        $chk = $pdo->prepare("SELECT COUNT(*) FROM appointments WHERE appointment_date = ?");
        $chk->execute([$today]);
        if ((int)$chk->fetchColumn() > 0) {
            return;
        }

        // Verify core demo entities exist
        $p = $pdo->query("SELECT id FROM patients WHERE patient_uid = 'PT-000001' LIMIT 1")->fetchColumn();
        $d = $pdo->query("SELECT id FROM doctors WHERE doctor_uid = 'DR-000001' LIMIT 1")->fetchColumn();
        $h = $pdo->query("SELECT id FROM hospitals WHERE hospital_uid = 'HOSP-000001' LIMIT 1")->fetchColumn();
        if (!$p || !$d || !$h) {
            return;
        }
        $p = (int)$p;
        $d = (int)$d;
        $h = (int)$h;
        $dept = (int)($pdo->query("SELECT id FROM departments WHERE hospital_id = {$h} ORDER BY id ASC LIMIT 1")->fetchColumn() ?: 1);

        $others = $pdo->query("SELECT id FROM patients WHERE patient_uid IN ('PT-000002', 'PT-000003') ORDER BY id ASC")->fetchAll(PDO::FETCH_COLUMN);
        $p2 = (int)($others[0] ?? $p);
        $p3 = (int)($others[1] ?? $p);

        // One demo patient whose history matters: a diabetes medicine that is wrong for a failing heart
        $hist = $pdo->prepare("SELECT COUNT(*) FROM medical_histories WHERE patient_id = ? AND condition_name = ?");
        $addHist = $pdo->prepare("INSERT INTO medical_histories (patient_id, condition_name, diagnosed_date, status, notes) VALUES (?, ?, ?, 'CHRONIC', ?)");
        foreach ($p2 !== $p ? [['Type 2 Diabetes Mellitus', '2023-02-10', 'Diet control'], ['Heart Failure', '2025-08-04', 'Seen at another hospital']] : [] as [$name, $since, $note]) {
            $hist->execute([$p2, $name]);
            if (!(int)$hist->fetchColumn()) $addHist->execute([$p2, $name, $since, $note]);
        }

        // IDs carry the date: they are unique, so fixed ones only ever worked on the first day
        $day = date('ymd');
        $apts = [
            ["APT-DEMO-{$day}-1", 1, 'WAITING', 'ROUTINE', 'Fever follow-up and sugar check'],
            ["APT-DEMO-{$day}-2", 2, 'WAITING', 'URGENT', 'Chest discomfort walk-in'],
            ["APT-DEMO-{$day}-3", 3, 'CONFIRMED', 'ROUTINE', 'Acidity / GERD review'],
            ["APT-DEMO-{$day}-4", 4, 'WAITING', 'ROUTINE', 'Blood pressure review'],
        ];
        $ins = $pdo->prepare("
            INSERT INTO appointments
              (appointment_uid, serial_number, patient_id, doctor_id, hospital_id, department_id,
               appointment_date, time_slot, priority, problem_description, consultation_fee, payment_status, status)
            VALUES (?, ?, ?, ?, ?, ?, ?, '05:00 PM - 09:00 PM', ?, ?, 800.00, 'PAID', ?)
        ");
        foreach ($apts as $i => $a) {
            $who = [$p2, $p3, $p2, $p][$i]; // the demo patient is last, so the live serial can be watched moving
            try {
                $ins->execute([$a[0], $a[1], $who, $d, $h, $dept, $today, $a[3], $a[4], $a[2]]);
            } catch (\Throwable $e) {
                // unique / schema variance — ignore
            }
        }

        // Pending lab token for Apex Diagnostics demo flow
        try {
            $labExists = $pdo->query("SELECT COUNT(*) FROM prescription_lab_orders WHERE lab_token = 'LT-DEMO1'")->fetchColumn();
            if (!(int)$labExists) {
                $pdo->prepare("
                    INSERT INTO prescription_lab_orders
                      (lab_token, prescription_id, patient_id, doctor_id, hospital_id, laboratory_id, test_notes, status, expires_at)
                    VALUES ('LT-DEMO1', 3, ?, ?, ?, 1, 'FBS + Lipid Profile (demo judge token)', 'PENDING', DATE_ADD(NOW(), INTERVAL 30 DAY))
                ")->execute([$p, $d, $h]);
            }
        } catch (\Throwable $e) {
            try {
                // SQLite-friendly expiry
                $pdo->prepare("
                    INSERT INTO prescription_lab_orders
                      (lab_token, prescription_id, patient_id, doctor_id, hospital_id, laboratory_id, test_notes, status, expires_at)
                    VALUES ('LT-DEMO1', 3, ?, ?, ?, 1, 'FBS + Lipid Profile (demo judge token)', 'PENDING', datetime('now', 'localtime', '+30 day'))
                ")->execute([$p, $d, $h]);
            } catch (\Throwable $e2) {
            }
        }

        // Keep the demo token usable however old the bundled database is
        $pdo->prepare("UPDATE prescription_lab_orders SET expires_at = ?, status = CASE WHEN status = 'EXPIRED' THEN 'PENDING' ELSE status END WHERE lab_token = 'LT-DEMO1' AND (expires_at < ? OR status = 'EXPIRED')")
            ->execute([date('Y-m-d H:i:s', time() + 30 * 86400), date('Y-m-d H:i:s')]);

        // An order without tests cannot be opened by the lab, so give the demo token its two tests
        $orderId = (int)$pdo->query("SELECT id FROM prescription_lab_orders WHERE lab_token = 'LT-DEMO1' LIMIT 1")->fetchColumn();
        if ($orderId > 0 && (int)$pdo->query("SELECT COUNT(*) FROM lab_order_tests WHERE lab_order_id = {$orderId}")->fetchColumn() === 0) {
            $t = $pdo->prepare("INSERT INTO lab_order_tests (lab_order_id, test_name, test_category, urgency, instructions) VALUES (?, ?, 'Biochemistry', 'ROUTINE', ?)");
            $t->execute([$orderId, 'Fasting Blood Sugar (FBS)', '8 hours fasting']);
            $t->execute([$orderId, 'Lipid Profile', '12 hours fasting']);
        }
    } catch (\Throwable $e) {
        // Never break app boot for demo helpers
    }
}
