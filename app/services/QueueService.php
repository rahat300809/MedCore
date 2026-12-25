<?php
/**
 * Live doctor queue: which serial is being seen, how many people are ahead of a patient,
 * when to come, and how long visits and lab reports take. Every status change goes through
 * setStatus() so the times are measured from real events, not typed in.
 */
class QueueService {
    /** Used only until a doctor has enough measured visits. Shown to patients as an estimate. */
    public const DEFAULT_MINUTES = 10;
    /** Patients are asked to arrive this long before their expected turn. */
    public const ARRIVE_EARLY = 15;
    private const NEAR = 3;

    private static bool $ready = false;

    /** Adds the time columns to databases made before this feature. Call outside a transaction. */
    public static function ensureSchema(PDO $db): void {
        if (self::$ready) return;
        self::$ready = true;
        $want = [
            'appointments' => ['checked_in_at', 'called_at', 'completed_at'],
            'prescription_lab_orders' => ['lab_checked_in_at', 'completed_at'],
        ];
        $sqlite = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        foreach ($want as $table => $columns) {
            $have = $sqlite
                ? array_column($db->query("PRAGMA table_info({$table})")->fetchAll(PDO::FETCH_ASSOC), 'name')
                : $db->query("SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '{$table}'")->fetchAll(PDO::FETCH_COLUMN);
            foreach (array_diff($columns, $have) as $column) {
                try {
                    $db->exec("ALTER TABLE {$table} ADD COLUMN {$column} DATETIME DEFAULT NULL");
                } catch (PDOException $e) {
                    // Another request may have added it a moment earlier
                    if (stripos($e->getMessage(), 'duplicate') === false) throw $e;
                }
            }
        }
    }

    public static function setStatus(PDO $db, int $appointmentId, string $status): void {
        self::ensureSchema($db);
        $stmt = $db->prepare("SELECT * FROM appointments WHERE id = ?");
        $stmt->execute([$appointmentId]);
        $apt = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$apt) return;

        $now = date('Y-m-d H:i:s');
        if ($status === 'IN_CONSULTATION') {
            // A doctor sees one patient at a time: calling the next one finishes the last one
            $db->prepare("UPDATE appointments SET status = 'COMPLETED', completed_at = ?, updated_at = ? WHERE doctor_id = ? AND hospital_id = ? AND appointment_date = ? AND status = 'IN_CONSULTATION' AND id <> ?")
               ->execute([$now, $now, $apt['doctor_id'], $apt['hospital_id'], $apt['appointment_date'], $appointmentId]);
        }
        $column = ['WAITING' => 'checked_in_at', 'IN_CONSULTATION' => 'called_at', 'COMPLETED' => 'completed_at'][$status] ?? null;
        $extra = $column ? ", {$column} = COALESCE({$column}, ?)" : '';
        $db->prepare("UPDATE appointments SET status = ?, updated_at = ?{$extra} WHERE id = ?")
           ->execute($column ? [$status, $now, $now, $appointmentId] : [$status, $now, $appointmentId]);

        if ($apt['appointment_date'] === date('Y-m-d')) {
            try {
                self::notifyNear($db, $apt);
            } catch (Throwable $e) {
                error_log('Queue notice failed: ' . $e->getMessage());
            }
        }
    }

    /** The doctor closed the patient's record, so the visit is over. */
    public static function finishVisit(PDO $db, int $doctorId, int $hospitalId, int $patientId): void {
        $stmt = $db->prepare("SELECT id FROM appointments WHERE doctor_id = ? AND hospital_id = ? AND patient_id = ? AND appointment_date = ? AND status = 'IN_CONSULTATION'");
        $stmt->execute([$doctorId, $hospitalId, $patientId, date('Y-m-d')]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) self::setStatus($db, (int)$id, 'COMPLETED');
    }

    /** Average minutes per visit: today's visits first, then this doctor's last 30 days. */
    public static function pace(PDO $db, int $doctorId, int $hospitalId): array {
        $stmt = $db->prepare("SELECT appointment_date, called_at, completed_at FROM appointments WHERE doctor_id = ? AND hospital_id = ? AND appointment_date >= ? AND called_at IS NOT NULL AND completed_at IS NOT NULL");
        $stmt->execute([$doctorId, $hospitalId, date('Y-m-d', strtotime('-30 days'))]);
        $today = $month = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $m = self::minutes($r['called_at'], $r['completed_at']);
            if ($m < 1 || $m > 90) continue; // a mis-click or a visit left open
            $month[] = $m;
            if ($r['appointment_date'] === date('Y-m-d')) $today[] = $m;
        }
        foreach ([[$today, 2], [$month, 3]] as [$set, $need]) {
            if (count($set) >= $need) return ['minutes' => max(1, (int)round(array_sum($set) / count($set))), 'measured' => true];
        }
        return ['minutes' => self::DEFAULT_MINUTES, 'measured' => false];
    }

    /** Today's open serials of one patient with their live position. Holds no other patient's details. */
    public static function forPatient(PDO $db, int $patientId): array {
        self::ensureSchema($db);
        $stmt = $db->prepare("
            SELECT a.*, d.full_name AS doctor_name, h.name AS hospital_name
            FROM appointments a
            JOIN doctors d ON d.id = a.doctor_id
            JOIN hospitals h ON h.id = a.hospital_id
            WHERE a.patient_id = ? AND a.appointment_date = ? AND a.status IN ('CONFIRMED', 'WAITING', 'IN_CONSULTATION')
            ORDER BY a.serial_number
        ");
        $stmt->execute([$patientId, date('Y-m-d')]);
        return array_map(fn($a) => $a + self::position($db, $a), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    private static function position(PDO $db, array $apt): array {
        $q = self::dayQueue($db, (int)$apt['doctor_id'], (int)$apt['hospital_id'], $apt['appointment_date']);
        $pace = self::pace($db, (int)$apt['doctor_id'], (int)$apt['hospital_id']);
        $ahead = 0;
        foreach ($q['line'] as $row) {
            if ((int)$row['id'] === (int)$apt['id']) break;
            $ahead++;
        }
        $missed = $apt['status'] === 'CONFIRMED' && (int)$apt['serial_number'] < $q['last_called'] && $apt['priority'] === 'ROUTINE';

        $now = time();
        $wait = $ahead * $pace['minutes'];
        $start = $now;
        if ($q['current']) {
            $wait += max(1, $pace['minutes'] - self::minutes($q['current']['called_at'], date('Y-m-d H:i:s')));
        } elseif (!$q['started'] && preg_match('/\d{1,2}:\d{2}\s*[AP]M/i', (string)$apt['time_slot'], $m)) {
            $start = max($now, (int)strtotime($apt['appointment_date'] . ' ' . $m[0]));
        }
        $turn = (int)(ceil(($start + $wait * 60) / 300) * 300);
        $arrive = $turn - self::ARRIVE_EARLY * 60;

        return [
            'now_serial'  => $q['current'] ? (int)$q['current']['serial_number'] : null,
            'started'     => $q['started'],
            'ahead'       => $ahead + ($q['current'] ? 1 : 0),
            'missed'      => $missed,
            'turn_at'     => date('g:i A', $turn),
            'arrive_by'   => date('g:i A', $arrive),
            'come_now'    => $arrive <= $now,
            'pace'        => $pace['minutes'],
            'pace_measured' => $pace['measured'],
        ];
    }

    /** Same order as the doctor's screen: emergency, urgent, then serial. */
    private static function dayQueue(PDO $db, int $doctorId, int $hospitalId, string $date): array {
        $stmt = $db->prepare("SELECT id, patient_id, serial_number, priority, status, called_at FROM appointments WHERE doctor_id = ? AND hospital_id = ? AND appointment_date = ? AND status NOT IN ('CANCELLED', 'NO_SHOW')");
        $stmt->execute([$doctorId, $hospitalId, $date]);
        $current = null;
        $started = false;
        $lastCalled = 0;
        $line = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if ($r['status'] === 'WAITING' || $r['status'] === 'CONFIRMED') {
                $line[] = $r;
                continue;
            }
            $started = true;
            if ($r['status'] === 'IN_CONSULTATION') $current = $r;
            if ($r['priority'] === 'ROUTINE') $lastCalled = max($lastCalled, (int)$r['serial_number']);
        }
        // Someone who has not arrived and whose serial was passed no longer holds up the others
        $line = array_filter($line, fn($r) => !($r['status'] === 'CONFIRMED' && $r['priority'] === 'ROUTINE' && (int)$r['serial_number'] < $lastCalled));
        $rank = ['EMERGENCY' => 1, 'URGENT' => 2];
        usort($line, fn($a, $b) => [$rank[$a['priority']] ?? 3, (int)$a['serial_number']] <=> [$rank[$b['priority']] ?? 3, (int)$b['serial_number']]);
        return ['current' => $current, 'started' => $started, 'last_called' => $lastCalled, 'line' => $line];
    }

    /** One notice per serial when the turn is close, and one when the doctor calls. */
    private static function notifyNear(PDO $db, array $apt): void {
        $q = self::dayQueue($db, (int)$apt['doctor_id'], (int)$apt['hospital_id'], $apt['appointment_date']);
        if (!$q['started']) return;
        $url = APP_URL . '/patient/appointments.php';
        if ($q['current']) {
            self::notifyOnce($db, $q['current'], 'QUEUE_CALLED', 'It is your turn', 'The doctor is calling serial #' . $q['current']['serial_number'] . ' now.', $url);
        }
        foreach (array_slice($q['line'], 0, self::NEAR) as $i => $row) {
            $ahead = $i + ($q['current'] ? 1 : 0);
            if ($ahead > self::NEAR) break;
            self::notifyOnce($db, $row, 'QUEUE_NEAR', 'Your turn is close', "Serial #{$row['serial_number']}: {$ahead} ahead of you. Please come to the hospital.", $url);
        }
    }

    private static function notifyOnce(PDO $db, array $row, string $type, string $title, string $message, string $url): void {
        $seen = $db->prepare("SELECT 1 FROM notifications WHERE type = ? AND reference_type = 'appointment' AND reference_id = ? LIMIT 1");
        $seen->execute([$type, $row['id']]);
        if ($seen->fetchColumn()) return;
        $user = $db->prepare("SELECT user_id FROM patients WHERE id = ?");
        $user->execute([$row['patient_id']]);
        $db->prepare("INSERT INTO notifications (user_id, type, title, message, reference_type, reference_id, action_url) VALUES (?, ?, ?, ?, 'appointment', ?, ?)")
           ->execute([(int)$user->fetchColumn(), $type, $title, $message, $row['id'], $url]);
    }

    /** Lab orders a patient is still waiting for, plus those finished in the last 3 days. */
    public static function labForPatient(PDO $db, int $patientId, bool $all = false): array {
        self::ensureSchema($db);
        $sql = "
            SELECT plo.id, plo.lab_token, plo.status, plo.queue_status, plo.queue_number, plo.lab_checked_in_at, plo.completed_at, plo.updated_at,
                   plo.fulfilling_hospital_id, d.full_name AS doctor_name, COALESCE(fh.name, h.name) AS hospital_name,
                   (SELECT COUNT(*) FROM lab_order_tests t WHERE t.lab_order_id = plo.id) AS total_tests,
                   (SELECT COUNT(*) FROM lab_order_tests t WHERE t.lab_order_id = plo.id AND t.status = 'COMPLETED') AS done_tests,
                   (SELECT MAX(p.turnaround_hours) FROM lab_order_tests t JOIN hospital_lab_tests p ON p.test_name = t.test_name AND p.hospital_id = plo.fulfilling_hospital_id WHERE t.lab_order_id = plo.id) AS hours
            FROM prescription_lab_orders plo
            JOIN doctors d ON d.id = plo.doctor_id
            JOIN hospitals h ON h.id = plo.hospital_id
            LEFT JOIN hospitals fh ON fh.id = plo.fulfilling_hospital_id
            WHERE plo.patient_id = ?" . ($all ? '' : " AND ((plo.status IN ('PENDING', 'IN_PROGRESS', 'PARTIAL') AND plo.expires_at > ?) OR (plo.status = 'COMPLETED' AND plo.updated_at > ?))") . "
            ORDER BY plo.created_at DESC" . ($all ? '' : ' LIMIT 4');
        $stmt = $db->prepare($sql);
        $stmt->execute($all ? [$patientId] : [$patientId, date('Y-m-d H:i:s'), date('Y-m-d H:i:s', strtotime('-3 days'))]);
        $orders = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($orders as &$o) {
            $o['step'] = $o['status'] === 'COMPLETED' ? 4 : (['QUEUED' => 2, 'SAMPLE_COLLECTED' => 3, 'PROCESSING' => 3, 'COMPLETED' => 3][$o['queue_status']] ?? ((int)$o['done_tests'] > 0 ? 3 : 1));
            $due = ($o['lab_checked_in_at'] && $o['hours']) ? strtotime($o['lab_checked_in_at']) + (int)$o['hours'] * 3600 : null;
            $o['ready_by'] = ($due && $due > time()) ? date(date('Y-m-d', $due) === date('Y-m-d') ? 'g:i A' : 'd M, g:i A', $due) : null;
        }
        return $orders;
    }

    /** What a hospital can act on today: live serials and measured minutes for each doctor. */
    public static function hospitalToday(PDO $db, int $hospitalId): array {
        self::ensureSchema($db);
        $stmt = $db->prepare("
            SELECT a.doctor_id, a.serial_number, a.status, a.checked_in_at, a.called_at, a.completed_at, d.full_name
            FROM appointments a JOIN doctors d ON d.id = a.doctor_id
            WHERE a.hospital_id = ? AND a.appointment_date = ? AND a.status NOT IN ('CANCELLED', 'NO_SHOW')
            ORDER BY d.full_name
        ");
        $stmt->execute([$hospitalId, date('Y-m-d')]);
        $doctors = $waits = $visits = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $d = &$doctors[$r['doctor_id']];
            $d ??= ['name' => $r['full_name'], 'now' => null, 'waiting' => 0, 'seen' => 0, 'pace' => self::pace($db, (int)$r['doctor_id'], $hospitalId)];
            if ($r['status'] === 'IN_CONSULTATION') $d['now'] = (int)$r['serial_number'];
            elseif ($r['status'] === 'COMPLETED') $d['seen']++;
            else $d['waiting']++;
            unset($d);
            if ($r['checked_in_at'] && $r['called_at']) $waits[] = self::minutes($r['checked_in_at'], $r['called_at']);
            $m = self::minutes($r['called_at'], $r['completed_at']);
            if ($m >= 1 && $m <= 90) $visits[] = $m; // same limits as pace()
        }
        return [
            'doctors' => array_values($doctors),
            'waiting' => array_sum(array_column($doctors, 'waiting')),
            'seen'    => array_sum(array_column($doctors, 'seen')),
            'avg_wait'  => $waits ? (int)round(array_sum($waits) / count($waits)) : null,
            'avg_visit' => $visits ? (int)round(array_sum($visits) / count($visits)) : null,
            'avg_report' => self::reportMinutes($db, $hospitalId),
        ];
    }

    /** Average minutes from lab check-in to the finished report, last 30 days. Null when nothing is measured. */
    public static function reportMinutes(PDO $db, int $hospitalId): ?int {
        self::ensureSchema($db);
        $stmt = $db->prepare("SELECT lab_checked_in_at, completed_at FROM prescription_lab_orders WHERE fulfilling_hospital_id = ? AND lab_checked_in_at IS NOT NULL AND completed_at >= ?");
        $stmt->execute([$hospitalId, date('Y-m-d H:i:s', strtotime('-30 days'))]);
        $m = array_map(fn($r) => self::minutes($r['lab_checked_in_at'], $r['completed_at']), $stmt->fetchAll(PDO::FETCH_ASSOC));
        return $m ? (int)round(array_sum($m) / count($m)) : null;
    }

    public static function label(?int $minutes): string {
        if ($minutes === null) return '—';
        if ($minutes < 60) return max(1, $minutes) . ' min';
        return round($minutes / 60, 1) . ' hours';
    }

    private static function minutes(?string $from, ?string $to): int {
        return ($from && $to) ? max(0, (int)round((strtotime($to) - strtotime($from)) / 60)) : 0;
    }
}
