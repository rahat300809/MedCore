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

        $apts = [
            ['APT-DEMO-001', 1, 'WAITING', 'ROUTINE', 'Fever follow-up and sugar check'],
            ['APT-DEMO-002', 2, 'IN_CONSULTATION', 'URGENT', 'Chest discomfort walk-in'],
            ['APT-DEMO-003', 3, 'CONFIRMED', 'ROUTINE', 'Acidity / GERD review'],
            ['APT-DEMO-004', 4, 'WAITING', 'ROUTINE', 'Blood pressure review'],
        ];
        $ins = $pdo->prepare("
            INSERT INTO appointments
              (appointment_uid, serial_number, patient_id, doctor_id, hospital_id, department_id,
               appointment_date, time_slot, priority, problem_description, consultation_fee, payment_status, status)
            VALUES (?, ?, ?, ?, ?, ?, ?, '05:00 PM - 09:00 PM', ?, ?, 800.00, 'PAID', ?)
        ");
        foreach ($apts as $a) {
            try {
                $ins->execute([$a[0], $a[1], $p, $d, $h, $dept, $today, $a[3], $a[4], $a[2]]);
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
                    VALUES ('LT-DEMO1', 3, ?, ?, ?, 1, 'FBS + Lipid Profile (demo judge token)', 'PENDING', datetime('now', '+30 day'))
                ")->execute([$p, $d, $h]);
            } catch (\Throwable $e2) {
            }
        }
    } catch (\Throwable $e) {
        // Never break app boot for demo helpers
    }
}
