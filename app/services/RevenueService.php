<?php
/**
 * MedCore Platform Revenue & Settlement Service
 *
 * Collects a configurable small percentage share from every ecosystem revenue stream
 * (Doctor Appointments, Lab Token Orders, Hospital Imaging/Diagnostics, Hospital Subscriptions,
 * and Facility Accreditation Fees) with full hospital-level traceability and printable documents.
 */
class RevenueService {
    public const DEFAULT_RATES = [
        'APPOINTMENT'  => 5.0,  // 5% platform share from doctor consultation bookings
        'LAB_ORDER'    => 8.0,  // 8% platform share from diagnostic lab token orders
        'DIAGNOSTIC'   => 6.0,  // 6% platform share from hospital radiology / imaging
        'SUBSCRIPTION' => 3.0,  // 3% platform share from hospital digital OPD/EHR billing
        'VERIFICATION' => 4.0,  // 4% platform share from emergency & priority desk billing
    ];

    public const SOURCE_META = [
        'APPOINTMENT'  => ['label' => 'Doctor Appointment',       'bn' => 'ডাক্তার অ্যাপয়েন্টমেন্ট', 'badge' => 'info',    'icon' => 'bi-calendar2-check'],
        'LAB_ORDER'    => ['label' => 'Lab Token & Tests',        'bn' => 'ল্যাব টেস্ট ও টোকেন',   'badge' => 'ok',      'icon' => 'bi-droplet'],
        'DIAGNOSTIC'   => ['label' => 'Imaging & Diagnostics',    'bn' => 'ইমেজিং ও ডায়াগনস্টিকস', 'badge' => 'warn',    'icon' => 'bi-file-earmark-medical'],
        'SUBSCRIPTION' => ['label' => 'Hospital OPD Billing',     'bn' => 'হাসপাতাল ওপিডি বিলিং',  'badge' => 'purple',  'icon' => 'bi-building-check'],
        'VERIFICATION' => ['label' => 'Emergency & Priority Desk','bn' => 'ইমার্জেন্সি ও প্রায়োরিটি','badge' => 'neutral', 'icon' => 'bi-lightning-charge'],
    ];

    /** Create ledger + rate config tables if they do not exist (SQLite & MySQL safe). */
    public static function ensureSchema(PDO $db): void {
        $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'sqlite') {
            $db->exec("
                CREATE TABLE IF NOT EXISTS platform_revenue_rates (
                    source_type TEXT PRIMARY KEY,
                    rate_percent REAL NOT NULL,
                    description TEXT,
                    updated_at TEXT NOT NULL
                )
            ");
            $db->exec("
                CREATE TABLE IF NOT EXISTS platform_revenue_ledger (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    voucher_no TEXT NOT NULL UNIQUE,
                    hospital_id INTEGER,
                    hospital_name TEXT NOT NULL,
                    hospital_district TEXT,
                    source_type TEXT NOT NULL,
                    source_ref TEXT NOT NULL,
                    source_origin TEXT NOT NULL,
                    purpose TEXT NOT NULL,
                    gross_amount REAL NOT NULL DEFAULT 0,
                    commission_rate REAL NOT NULL DEFAULT 0,
                    revenue_amount REAL NOT NULL DEFAULT 0,
                    hospital_net_amount REAL NOT NULL DEFAULT 0,
                    payment_channel TEXT DEFAULT 'Platform Settlement',
                    settlement_status TEXT NOT NULL DEFAULT 'COLLECTED',
                    recorded_at TEXT NOT NULL,
                    created_at TEXT NOT NULL,
                    UNIQUE(source_type, source_ref)
                )
            ");
        } else {
            $db->exec("
                CREATE TABLE IF NOT EXISTS platform_revenue_rates (
                    source_type VARCHAR(40) PRIMARY KEY,
                    rate_percent DECIMAL(5,2) NOT NULL,
                    description VARCHAR(255) NULL,
                    updated_at DATETIME NOT NULL
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
            ");
            $db->exec("
                CREATE TABLE IF NOT EXISTS platform_revenue_ledger (
                    id BIGINT AUTO_INCREMENT PRIMARY KEY,
                    voucher_no VARCHAR(40) NOT NULL UNIQUE,
                    hospital_id INT NULL,
                    hospital_name VARCHAR(200) NOT NULL,
                    hospital_district VARCHAR(100) NULL,
                    source_type VARCHAR(40) NOT NULL,
                    source_ref VARCHAR(80) NOT NULL,
                    source_origin VARCHAR(160) NOT NULL,
                    purpose TEXT NOT NULL,
                    gross_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
                    commission_rate DECIMAL(5,2) NOT NULL DEFAULT 0,
                    revenue_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
                    hospital_net_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
                    payment_channel VARCHAR(80) DEFAULT 'Platform Settlement',
                    settlement_status VARCHAR(20) NOT NULL DEFAULT 'COLLECTED',
                    recorded_at DATETIME NOT NULL,
                    created_at DATETIME NOT NULL,
                    UNIQUE KEY uq_source_ref (source_type, source_ref)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
            ");
        }

        // Seed default commission rates if empty
        $now = date('Y-m-d H:i:s');
        $descriptions = [
            'APPOINTMENT'  => 'Platform share from online & reception doctor bookings',
            'LAB_ORDER'    => 'Platform share from prescription lab token diagnostic bills',
            'DIAGNOSTIC'   => 'Platform share from hospital radiology & imaging services',
            'SUBSCRIPTION' => 'Platform share from hospital monthly digital OPD/EHR billing',
            'VERIFICATION' => 'Platform share from hospital emergency & priority desk services',
        ];
        foreach (self::DEFAULT_RATES as $type => $rate) {
            $stmt = $db->prepare('SELECT COUNT(*) FROM platform_revenue_rates WHERE source_type = ?');
            $stmt->execute([$type]);
            if ((int)$stmt->fetchColumn() === 0) {
                $db->prepare('INSERT INTO platform_revenue_rates (source_type, rate_percent, description, updated_at) VALUES (?, ?, ?, ?)')
                    ->execute([$type, $rate, $descriptions[$type] ?? '', $now]);
            }
        }
    }

    /** Get current commission rates map. */
    public static function getRates(PDO $db): array {
        self::ensureSchema($db);
        $rates = self::DEFAULT_RATES;
        foreach ($db->query('SELECT source_type, rate_percent FROM platform_revenue_rates') as $r) {
            $rates[$r['source_type']] = (float)$r['rate_percent'];
        }
        return $rates;
    }

    /** Update commission rates from Admin portal. */
    public static function updateRate(PDO $db, string $sourceType, float $ratePercent): void {
        self::ensureSchema($db);
        if (!isset(self::DEFAULT_RATES[$sourceType])) {
            return;
        }
        $clamped = max(0.0, min(100.0, round($ratePercent, 2)));
        $db->prepare('UPDATE platform_revenue_rates SET rate_percent = ?, updated_at = ? WHERE source_type = ?')
            ->execute([$clamped, date('Y-m-d H:i:s'), $sourceType]);
    }

    /** Generate a unique readable voucher/document number. */
    public static function nextVoucherNo(PDO $db): string {
        $year = date('Y');
        $maxId = (int)$db->query('SELECT COALESCE(MAX(id), 0) FROM platform_revenue_ledger')->fetchColumn();
        return sprintf('REV-%s-%04d', $year, $maxId + 1);
    }

    /** Insert one revenue record if (source_type, source_ref) does not already exist. */
    public static function recordIfMissing(PDO $db, array $row): bool {
        $stmtCheck = $db->prepare('SELECT id FROM platform_revenue_ledger WHERE source_type = ? AND source_ref = ? LIMIT 1');
        $stmtCheck->execute([$row['source_type'], $row['source_ref']]);
        if ((int)$stmtCheck->fetchColumn() > 0) {
            return false;
        }

        $gross = round((float)$row['gross_amount'], 2);
        $rate  = round((float)$row['commission_rate'], 2);
        $rev   = isset($row['revenue_amount']) ? round((float)$row['revenue_amount'], 2) : round($gross * ($rate / 100.0), 2);
        $net   = max(0.0, round($gross - $rev, 2));
        $voucher = $row['voucher_no'] ?? self::nextVoucherNo($db);
        $now = date('Y-m-d H:i:s');

        $db->prepare('
            INSERT INTO platform_revenue_ledger
                (voucher_no, hospital_id, hospital_name, hospital_district, source_type, source_ref, source_origin, purpose,
                 gross_amount, commission_rate, revenue_amount, hospital_net_amount, payment_channel, settlement_status, recorded_at, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ')->execute([
            $voucher,
            $row['hospital_id'] ?? null,
            $row['hospital_name'],
            $row['hospital_district'] ?? 'Dhaka',
            $row['source_type'],
            $row['source_ref'],
            $row['source_origin'],
            $row['purpose'],
            $gross,
            $rate,
            $rev,
            $net,
            $row['payment_channel'] ?? 'Platform Settlement',
            $row['settlement_status'] ?? 'COLLECTED',
            $row['recorded_at'] ?? $now,
            $now,
        ]);

        return true;
    }

    /**
     * Automatically synchronize revenue entries from live operational tables:
     * 1. appointments (Doctor consultation bookings)
     * 2. prescription_lab_orders (Lab token diagnostic bills)
     * 3. patient_diagnostics (Hospital radiology & imaging orders)
     */
    public static function syncFromLiveTables(PDO $db): int {
        self::ensureSchema($db);
        $rates = self::getRates($db);
        $added = 0;

        // 1. Appointments
        $aptRows = $db->query("
            SELECT a.id, a.appointment_uid, a.consultation_fee, a.payment_status, a.status, a.created_at, a.appointment_date,
                   h.id AS hospital_id, h.name AS hospital_name, COALESCE(NULLIF(h.district,''), h.city, 'Dhaka') AS hospital_district,
                   d.full_name AS doctor_name, d.specialization,
                   p.full_name AS patient_name, p.patient_uid
            FROM appointments a
            JOIN hospitals h ON a.hospital_id = h.id
            JOIN doctors d ON a.doctor_id = d.id
            LEFT JOIN patients p ON a.patient_id = p.id
            WHERE COALESCE(a.consultation_fee, 0) > 0
            ORDER BY a.id ASC
        ")->fetchAll(PDO::FETCH_ASSOC);

        foreach ($aptRows as $a) {
            $status = (strtoupper((string)$a['payment_status']) === 'PAID' || strtoupper((string)$a['status']) === 'COMPLETED') ? 'COLLECTED' : 'PENDING';
            $inserted = self::recordIfMissing($db, [
                'hospital_id'       => (int)$a['hospital_id'],
                'hospital_name'     => $a['hospital_name'],
                'hospital_district' => $a['hospital_district'],
                'source_type'       => 'APPOINTMENT',
                'source_ref'        => $a['appointment_uid'] ?: ('APT-' . $a['id']),
                'source_origin'     => 'Online / Reception Booking (' . ($a['doctor_name'] ?: 'Doctor') . ')',
                'purpose'           => sprintf(
                    'Doctor consultation fee share — %s (%s) · Patient: %s (%s)',
                    $a['doctor_name'],
                    $a['specialization'] ?: 'General',
                    $a['patient_name'] ?: 'Patient',
                    $a['patient_uid'] ?: '-'
                ),
                'gross_amount'      => (float)$a['consultation_fee'],
                'commission_rate'   => $rates['APPOINTMENT'],
                'payment_channel'   => 'Booking Gateway / Counter',
                'settlement_status' => $status,
                'recorded_at'       => $a['created_at'] ?: ($a['appointment_date'] . ' 10:00:00'),
            ]);
            if ($inserted) $added++;
        }

        // 2. Prescription Lab Orders
        $labRows = $db->query("
            SELECT plo.id, plo.lab_token, plo.total_amount, plo.paid_amount, plo.payment_status, plo.payment_method, plo.created_at,
                   COALESCE(fh.id, h.id) AS hospital_id,
                   COALESCE(fh.name, h.name) AS hospital_name,
                   COALESCE(NULLIF(fh.district,''), NULLIF(h.district,''), h.city, 'Dhaka') AS hospital_district,
                   l.name AS lab_name,
                   p.full_name AS patient_name, p.patient_uid
            FROM prescription_lab_orders plo
            JOIN hospitals h ON plo.hospital_id = h.id
            LEFT JOIN hospitals fh ON plo.fulfilling_hospital_id = fh.id
            LEFT JOIN laboratories l ON plo.laboratory_id = l.id
            LEFT JOIN patients p ON plo.patient_id = p.id
            ORDER BY plo.id ASC
        ")->fetchAll(PDO::FETCH_ASSOC);

        foreach ($labRows as $lo) {
            $gross = (float)($lo['total_amount'] ?? 0);
            if ($gross <= 0) {
                // Estimate standard diagnostic bill from number of ordered tests if total_amount not yet billed
                $cntStmt = $db->prepare('SELECT COUNT(*) FROM lab_order_tests WHERE lab_order_id = ?');
                $cntStmt->execute([(int)$lo['id']]);
                $testCount = max(1, (int)$cntStmt->fetchColumn());
                $gross = $testCount * 750.0;
            }
            $status = strtoupper((string)($lo['payment_status'] ?? '')) === 'PAID' ? 'COLLECTED' : 'PENDING';
            $inserted = self::recordIfMissing($db, [
                'hospital_id'       => (int)$lo['hospital_id'],
                'hospital_name'     => $lo['hospital_name'],
                'hospital_district' => $lo['hospital_district'],
                'source_type'       => 'LAB_ORDER',
                'source_ref'        => $lo['lab_token'] ?: ('LAB-' . $lo['id']),
                'source_origin'     => 'Diagnostic Lab Token (' . ($lo['lab_name'] ?: 'Affiliated Lab') . ')',
                'purpose'           => sprintf(
                    'Diagnostic lab token billing share (%s) · Patient: %s (%s)',
                    $lo['lab_token'],
                    $lo['patient_name'] ?: 'Patient',
                    $lo['patient_uid'] ?: '-'
                ),
                'gross_amount'      => $gross,
                'commission_rate'   => $rates['LAB_ORDER'],
                'payment_channel'   => $lo['payment_method'] ?: 'Lab Counter Settlement',
                'settlement_status' => $status,
                'recorded_at'       => $lo['created_at'] ?: date('Y-m-d H:i:s'),
            ]);
            if ($inserted) $added++;
        }

        // 3. Hospital Imaging & Diagnostics
        $diagRows = $db->query("
            SELECT pd.id, pd.diagnostic_uid, pd.modality, pd.title, pd.status, pd.test_date, pd.created_at,
                   h.id AS hospital_id, h.name AS hospital_name, COALESCE(NULLIF(h.district,''), h.city, 'Dhaka') AS hospital_district,
                   p.full_name AS patient_name, p.patient_uid
            FROM patient_diagnostics pd
            JOIN hospitals h ON pd.hospital_id = h.id
            LEFT JOIN patients p ON pd.patient_id = p.id
            ORDER BY pd.id ASC
        ")->fetchAll(PDO::FETCH_ASSOC);

        $modalityTariff = [
            'MRI' => 6500.0, 'CT' => 4500.0, 'CT SCAN' => 4500.0,
            'ULTRASOUND' => 1800.0, 'USG' => 1800.0, 'ECG' => 600.0,
            'ECHO' => 2500.0, 'X-RAY' => 900.0, 'XRAY' => 900.0,
        ];
        foreach ($diagRows as $dg) {
            $mod = strtoupper(trim((string)($dg['modality'] ?? '')));
            $gross = $modalityTariff[$mod] ?? 1500.0;
            $inserted = self::recordIfMissing($db, [
                'hospital_id'       => (int)$dg['hospital_id'],
                'hospital_name'     => $dg['hospital_name'],
                'hospital_district' => $dg['hospital_district'],
                'source_type'       => 'DIAGNOSTIC',
                'source_ref'        => $dg['diagnostic_uid'] ?: ('DIAG-' . $dg['id']),
                'source_origin'     => 'Hospital Imaging Desk (' . ($dg['modality'] ?: 'Radiology') . ')',
                'purpose'           => sprintf(
                    'Hospital imaging service share — %s · Patient: %s (%s)',
                    $dg['title'] ?: ($dg['modality'] ?: 'Diagnostic Scan'),
                    $dg['patient_name'] ?: 'Patient',
                    $dg['patient_uid'] ?: '-'
                ),
                'gross_amount'      => $gross,
                'commission_rate'   => $rates['DIAGNOSTIC'],
                'payment_channel'   => 'Hospital Billing Desk',
                'settlement_status' => 'COLLECTED',
                'recorded_at'       => $dg['created_at'] ?: (($dg['test_date'] ?: date('Y-m-d')) . ' 12:00:00'),
            ]);
            if ($inserted) $added++;
        }

        // 4. Seed realistic multi-district hospital subscriptions & network settlements once (if none exist)
        $subCount = (int)$db->query("SELECT COUNT(*) FROM platform_revenue_ledger WHERE source_type IN ('SUBSCRIPTION','VERIFICATION')")->fetchColumn();
        if ($subCount === 0) {
            $seedHospitals = $db->query("
                SELECT id, hospital_uid, name, type, COALESCE(NULLIF(district,''), city, 'Dhaka') AS district
                FROM hospitals
                WHERE verification_status = 'VERIFIED'
                ORDER BY id ASC
                LIMIT 12
            ")->fetchAll(PDO::FETCH_ASSOC);

            $monthLabel = date('F Y');
            $ym = date('Y-m');
            foreach ($seedHospitals as $i => $h) {
                $isSpec = strtoupper((string)$h['type']) === 'SPECIALIZED';
                $opdGross = $isSpec ? 120000.0 : 75000.0;
                $opdRate  = $rates['SUBSCRIPTION'] ?? 3.0;
                $daysAgo = ($i % 10) + 1;
                $ts = date('Y-m-d H:i:s', strtotime("-{$daysAgo} days"));

                self::recordIfMissing($db, [
                    'hospital_id'       => (int)$h['id'],
                    'hospital_name'     => $h['name'],
                    'hospital_district' => $h['district'],
                    'source_type'       => 'SUBSCRIPTION',
                    'source_ref'        => 'OPD-' . $h['hospital_uid'] . '-' . $ym,
                    'source_origin'     => 'Hospital Digital OPD Counter (' . $h['district'] . ')',
                    'purpose'           => "Monthly Hospital Digital OPD & EHR Billing Share ({$monthLabel}) — {$h['type']} Hospital",
                    'gross_amount'      => $opdGross,
                    'commission_rate'   => $opdRate,
                    'payment_channel'   => ($i % 2 === 0) ? 'Bank EFT / Corporate' : 'bKash Merchant',
                    'settlement_status' => ($i < 9) ? 'COLLECTED' : 'PENDING',
                    'recorded_at'       => $ts,
                ]);
                $added++;

                if ($i < 5) {
                    $erGross = $isSpec ? 45000.0 : 30000.0;
                    $erRate  = $rates['VERIFICATION'] ?? 4.0;
                    self::recordIfMissing($db, [
                        'hospital_id'       => (int)$h['id'],
                        'hospital_name'     => $h['name'],
                        'hospital_district' => $h['district'],
                        'source_type'       => 'VERIFICATION',
                        'source_ref'        => 'ER-' . $h['hospital_uid'] . '-' . $ym,
                        'source_origin'     => 'Emergency & Code Blue Desk (' . $h['district'] . ')',
                        'purpose'           => "Emergency Triage & Priority Desk Service Share ({$monthLabel})",
                        'gross_amount'      => $erGross,
                        'commission_rate'   => $erRate,
                        'payment_channel'   => 'SSLCommerz / Bank',
                        'settlement_status' => 'COLLECTED',
                        'recorded_at'       => date('Y-m-d H:i:s', strtotime('-' . ($daysAgo + 12) . ' days')),
                    ]);
                    $added++;
                }
            }
        }

        return $added;
    }
}
