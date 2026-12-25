<?php
/**
 * MedCore Hospital-Scoped Lab Catalog, Pricing, Cross-Hospital Comparison & Queue Service
 */

class LabCatalogService {

    private static bool $schemaEnsured = false;

    public static function ensureSchema(PDO $db): void {
        if (self::$schemaEnsured) {
            return;
        }
        self::$schemaEnsured = true;

        $driver = (string)$db->getAttribute(PDO::ATTR_DRIVER_NAME);
        $isSqlite = ($driver === 'sqlite');

        if ($isSqlite) {
            $db->exec("
                CREATE TABLE IF NOT EXISTS lab_test_catalog (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    test_code VARCHAR(30) NOT NULL UNIQUE,
                    test_name VARCHAR(255) NOT NULL UNIQUE,
                    category VARCHAR(100) NOT NULL DEFAULT 'Biochemistry',
                    sample_type VARCHAR(100) DEFAULT 'Blood',
                    default_instructions VARCHAR(255) DEFAULT NULL,
                    is_active INTEGER NOT NULL DEFAULT 1,
                    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
                );
                CREATE TABLE IF NOT EXISTS hospital_lab_tests (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    hospital_id INTEGER NOT NULL,
                    catalog_test_id INTEGER DEFAULT NULL,
                    test_name VARCHAR(255) NOT NULL,
                    category VARCHAR(100) NOT NULL DEFAULT 'Biochemistry',
                    price_bdt REAL NOT NULL DEFAULT 500.00,
                    turnaround_hours INTEGER NOT NULL DEFAULT 24,
                    turnaround_label VARCHAR(80) NOT NULL DEFAULT '1 day',
                    is_available INTEGER NOT NULL DEFAULT 1,
                    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    UNIQUE(hospital_id, test_name)
                );
            ");
        } else {
            $db->exec("
                CREATE TABLE IF NOT EXISTS `lab_test_catalog` (
                    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `test_code` VARCHAR(30) NOT NULL,
                    `test_name` VARCHAR(255) NOT NULL,
                    `category` VARCHAR(100) NOT NULL DEFAULT 'Biochemistry',
                    `sample_type` VARCHAR(100) DEFAULT 'Blood',
                    `default_instructions` VARCHAR(255) DEFAULT NULL,
                    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
                    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `uq_ltc_code` (`test_code`),
                    UNIQUE KEY `uq_ltc_name` (`test_name`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");
            $db->exec("
                CREATE TABLE IF NOT EXISTS `hospital_lab_tests` (
                    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `hospital_id` INT UNSIGNED NOT NULL,
                    `catalog_test_id` INT UNSIGNED DEFAULT NULL,
                    `test_name` VARCHAR(255) NOT NULL,
                    `category` VARCHAR(100) NOT NULL DEFAULT 'Biochemistry',
                    `price_bdt` DECIMAL(10,2) NOT NULL DEFAULT 500.00,
                    `turnaround_hours` INT NOT NULL DEFAULT 24,
                    `turnaround_label` VARCHAR(80) NOT NULL DEFAULT '1 day',
                    `is_available` TINYINT(1) NOT NULL DEFAULT 1,
                    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `uq_hlt_hosp_test` (`hospital_id`, `test_name`),
                    INDEX `idx_hlt_test` (`test_name`),
                    INDEX `idx_hlt_hosp` (`hospital_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");
        }

        self::ensureColumn($db, 'prescription_lab_orders', 'fulfilling_hospital_id', $isSqlite ? 'INTEGER DEFAULT NULL' : 'INT UNSIGNED DEFAULT NULL');
        self::ensureColumn($db, 'prescription_lab_orders', 'queue_number', $isSqlite ? 'INTEGER DEFAULT NULL' : 'INT DEFAULT NULL');
        self::ensureColumn($db, 'prescription_lab_orders', 'queue_status', $isSqlite ? "VARCHAR(30) NOT NULL DEFAULT 'NOT_CHECKED_IN'" : "VARCHAR(30) NOT NULL DEFAULT 'NOT_CHECKED_IN'");
        self::ensureColumn($db, 'prescription_lab_orders', 'total_amount', $isSqlite ? 'REAL NOT NULL DEFAULT 0' : 'DECIMAL(10,2) NOT NULL DEFAULT 0.00');
        self::ensureColumn($db, 'prescription_lab_orders', 'paid_amount', $isSqlite ? 'REAL NOT NULL DEFAULT 0' : 'DECIMAL(10,2) NOT NULL DEFAULT 0.00');
        self::ensureColumn($db, 'prescription_lab_orders', 'payment_status', $isSqlite ? "VARCHAR(20) NOT NULL DEFAULT 'UNPAID'" : "VARCHAR(20) NOT NULL DEFAULT 'UNPAID'");
        self::ensureColumn($db, 'prescription_lab_orders', 'payment_method', $isSqlite ? 'VARCHAR(50) DEFAULT NULL' : 'VARCHAR(50) DEFAULT NULL');
        self::ensureColumn($db, 'prescription_lab_orders', 'paid_at', $isSqlite ? 'DATETIME DEFAULT NULL' : 'DATETIME DEFAULT NULL');
        self::ensureColumn($db, 'lab_order_tests', 'unit_price', $isSqlite ? 'REAL NOT NULL DEFAULT 0' : 'DECIMAL(10,2) NOT NULL DEFAULT 0.00');
        self::ensureColumn($db, 'lab_result_files', 'file_base64', $isSqlite ? 'TEXT DEFAULT NULL' : 'LONGTEXT DEFAULT NULL');

        self::seedDefaultsIfEmpty($db);
    }

    private static function ensureColumn(PDO $db, string $table, string $column, string $definition): void {
        $driver = (string)$db->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'sqlite') {
            $cols = $db->query("PRAGMA table_info({$table})")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($cols as $c) {
                if (($c['name'] ?? '') === $column) return;
            }
            $db->exec("ALTER TABLE {$table} ADD COLUMN {$column} {$definition}");
        } else {
            $stmt = $db->prepare("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?");
            $stmt->execute([$table, $column]);
            if ((int)$stmt->fetchColumn() === 0) {
                $db->exec("ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$definition}");
            }
        }
    }

    private static function seedDefaultsIfEmpty(PDO $db): void {
        $catCount = (int)$db->query("SELECT COUNT(*) FROM lab_test_catalog")->fetchColumn();
        $defaults = [
            ['CBC-01', 'Complete Blood Count (CBC)', 'Hematology', 'Blood (EDTA)', 'No fasting required', 350, 4, '4 hours'],
            ['FBS-02', 'Fasting Blood Sugar (FBS)', 'Biochemistry', 'Blood (Fluoride)', '8-10 hours fasting', 180, 3, '3 hours'],
            ['HBA-03', 'HbA1c (Glycated Hemoglobin)', 'Biochemistry', 'Blood (EDTA)', 'No fasting required', 950, 6, 'Same day (6 hrs)'],
            ['LIP-04', 'Lipid Profile', 'Biochemistry', 'Serum', '10-12 hours fasting', 1100, 6, 'Same day (6 hrs)'],
            ['LFT-05', 'Liver Function Test (LFT / SGPT)', 'Biochemistry', 'Serum', 'Avoid heavy fatty meal prior', 900, 6, 'Same day (6 hrs)'],
            ['KFT-06', 'Kidney Function Test (Creatinine & Urea)', 'Biochemistry', 'Serum', 'Normal hydration', 750, 6, 'Same day (6 hrs)'],
            ['TSH-07', 'Thyroid Profile (TSH, FT3, FT4)', 'Endocrinology', 'Serum', 'Morning sample preferred', 1400, 24, '1 day'],
            ['DNG-08', 'Dengue NS1 Antigen', 'Microbiology', 'Serum', 'Best within Day 1-5 of fever', 600, 2, '2 hours'],
            ['URN-09', 'Urine Routine Examination (R/E)', 'Pathology', 'Urine (Midstream)', 'Clean catch container', 200, 2, '2 hours'],
            ['CXR-10', 'Chest X-Ray (PA View)', 'Radiology', 'Imaging', 'Remove metallic items', 550, 3, '3 hours'],
            ['ECG-11', '12-Lead Electrocardiogram (ECG)', 'Cardiology', 'Tracing', 'Rest 5 mins before test', 350, 1, '1 hour'],
            ['USG-12', 'Whole Abdomen Ultrasound (USG)', 'Radiology', 'Imaging', '6 hrs fasting + full bladder', 1500, 4, '4 hours'],
            ['ELC-13', 'Serum Electrolytes (Na, K, Cl)', 'Biochemistry', 'Serum', 'No fasting required', 850, 4, '4 hours'],
            ['CRP-14', 'C-Reactive Protein (CRP)', 'Immunology', 'Serum', 'No special prep', 650, 4, '4 hours'],
            ['VIT-15', 'Vitamin D (25-OH)', 'Biochemistry', 'Serum', 'Morning sample preferred', 2200, 48, '2 days'],
            ['ECO-16', '2D Echocardiogram (Color Doppler)', 'Cardiology', 'Imaging', 'Bring prior ECG if available', 2600, 24, '1 day'],
        ];

        if ($catCount === 0) {
            $ins = $db->prepare("INSERT INTO lab_test_catalog (test_code, test_name, category, sample_type, default_instructions) VALUES (?, ?, ?, ?, ?)");
            foreach ($defaults as $d) {
                $ins->execute([$d[0], $d[1], $d[2], $d[3], $d[4]]);
            }
        }

        $hltCount = (int)$db->query("SELECT COUNT(*) FROM hospital_lab_tests")->fetchColumn();
        if ($hltCount === 0) {
            $hospitals = $db->query("SELECT id FROM hospitals ORDER BY id ASC")->fetchAll(PDO::FETCH_COLUMN);
            $catRows = $db->query("SELECT id, test_name, category FROM lab_test_catalog ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
            $baseMap = [];
            foreach ($defaults as $d) {
                $baseMap[$d[1]] = [$d[5], $d[6], $d[7]];
            }

            $insHlt = $db->prepare("INSERT INTO hospital_lab_tests (hospital_id, catalog_test_id, test_name, category, price_bdt, turnaround_hours, turnaround_label, is_available) VALUES (?, ?, ?, ?, ?, ?, ?, 1)");
            foreach ($hospitals as $idx => $hid) {
                // Vary prices & turnaround slightly per hospital so comparison is realistic
                $factor = [1.00, 0.85, 1.12, 0.92][$idx % 4];
                $hourOffset = [0, 6, -1, 12][$idx % 4];
                foreach ($catRows as $tIdx => $cat) {
                    // Make a few specialized tests unavailable at some hospitals for realistic "Available in"
                    if ($idx > 0 && ($tIdx % 7 === ($idx + 2) % 7)) {
                        continue;
                    }
                    $base = $baseMap[$cat['test_name']] ?? [500, 24, '1 day'];
                    $price = round(($base[0] * $factor) / 10) * 10;
                    $hours = max(1, (int)$base[1] + $hourOffset);
                    $label = $hours < 24 ? ($hours === 1 ? '1 hour' : "{$hours} hours") : (round($hours / 24) === 1 ? '1 day' : round($hours / 24) . ' days');
                    $insHlt->execute([(int)$hid, (int)$cat['id'], $cat['test_name'], $cat['category'], $price, $hours, $label]);
                }
            }
        }
    }

    /**
     * Demo data only, run by database/seed_*districts.php: gives each demo hospital a lab account
     * and a price list. Never call this from a page. The accounts share the public demo password,
     * so a real hospital must add its own lab instead.
     */
    public static function seedDemoLabs(PDO $db): int {
        self::ensureSchema($db);
        $added = 0;
        $hosps = $db->query("
            SELECT h.id, h.name, h.city, h.address
            FROM hospitals h JOIN users u ON u.id = h.user_id
            WHERE h.verification_status = 'VERIFIED' AND (u.email LIKE '%medcore.local' OR u.email IN ('admin@xyz-medical.com', 'admin@dhaka-care.com'))
              AND NOT EXISTS (SELECT 1 FROM hospital_laboratories hl WHERE hl.hospital_id = h.id)
            ORDER BY h.id
        ")->fetchAll(PDO::FETCH_ASSOC);
        $hash = password_hash('Demo123!', PASSWORD_BCRYPT);
        $now  = date('Y-m-d H:i:s');
        foreach ($hosps as $h) {
            $hid   = (int)$h['id'];
            $email = "lab.h{$hid}@medcore.local";
            $db->prepare("INSERT INTO users (role, email, phone, password_hash, status) VALUES ('LABORATORY', ?, ?, ?, 'ACTIVE')")
                ->execute([$email, '01799' . sprintf('%06d', 100000 + $hid), $hash]);
            $uid = (int)$db->lastInsertId();
            $db->prepare("INSERT INTO laboratories (user_id, lab_uid, name, registration_number, contact_email, address, city, services, verification_status, verified_by, verified_at) VALUES (?, ?, ?, ?, ?, ?, ?, 'Hematology, Biochemistry, Radiology, Microbiology', 'VERIFIED', 1, ?)")
                ->execute([$uid, mc_next_uid($db, 'laboratories', 'lab_uid', 'LAB-'), $h['name'] . ' Lab', sprintf('DGHS-LAB-H%04d', $hid), $email, $h['address'] ?: 'Main Campus', $h['city'] ?: 'Dhaka', $now]);
            $db->prepare("INSERT INTO hospital_laboratories (laboratory_id, hospital_id, status, approved_by, approved_at) VALUES (?, ?, 'APPROVED', 1, ?)")
                ->execute([(int)$db->lastInsertId(), $hid, $now]);
            $added++;
        }

        // Price lists: the first hospital's prices, varied a little so that comparison has something to show
        $base = $db->query("SELECT catalog_test_id, test_name, category, price_bdt, turnaround_hours, turnaround_label FROM hospital_lab_tests WHERE hospital_id = (SELECT MIN(hospital_id) FROM hospital_lab_tests)")->fetchAll(PDO::FETCH_ASSOC);
        $empty = $db->query("
            SELECT h.id FROM hospitals h JOIN users u ON u.id = h.user_id
            WHERE h.verification_status = 'VERIFIED' AND (u.email LIKE '%medcore.local' OR u.email IN ('admin@xyz-medical.com', 'admin@dhaka-care.com'))
              AND NOT EXISTS (SELECT 1 FROM hospital_lab_tests t WHERE t.hospital_id = h.id)
            ORDER BY h.id
        ")->fetchAll(PDO::FETCH_COLUMN);
        $ins = $db->prepare("INSERT INTO hospital_lab_tests (hospital_id, catalog_test_id, test_name, category, price_bdt, turnaround_hours, turnaround_label, is_available) VALUES (?, ?, ?, ?, ?, ?, ?, 1)");
        foreach ($empty as $n => $hid) {
            $factor = [0.90, 1.05, 0.85, 1.12, 0.95][$n % 5];
            foreach ($base as $t => $b) {
                if ($t % 7 === $n % 7) continue; // not every hospital offers every test
                $ins->execute([(int)$hid, $b['catalog_test_id'], $b['test_name'], $b['category'], round($b['price_bdt'] * $factor / 10) * 10, $b['turnaround_hours'], $b['turnaround_label']]);
            }
        }
        return $added;
    }

    public static function getMasterCatalog(PDO $db): array {
        self::ensureSchema($db);
        $sql = "
            SELECT c.id, c.test_code, c.test_name, c.category, c.sample_type, c.default_instructions,
                   MIN(h.price_bdt) AS min_price,
                   MAX(h.price_bdt) AS max_price,
                   MIN(h.turnaround_hours) AS min_hours,
                   COUNT(DISTINCT h.hospital_id) AS hospital_count
            FROM lab_test_catalog c
            LEFT JOIN hospital_lab_tests h ON h.catalog_test_id = c.id AND h.is_available = 1
            WHERE c.is_active = 1
            GROUP BY c.id, c.test_code, c.test_name, c.category, c.sample_type, c.default_instructions
            ORDER BY c.category ASC, c.test_name ASC
        ";
        return $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function getAvailabilityForTests(PDO $db, array $testNames): array {
        self::ensureSchema($db);
        if (empty($testNames)) return [];

        $rows = $db->query("
            SELECT hlt.hospital_id, hlt.test_name, hlt.category, hlt.price_bdt,
                   hlt.turnaround_hours, hlt.turnaround_label,
                   hosp.name AS hospital_name, hosp.city, COALESCE(NULLIF(hosp.district,''), hosp.city) AS district, hosp.address
            FROM hospital_lab_tests hlt
            JOIN hospitals hosp ON hosp.id = hlt.hospital_id
            WHERE hlt.is_available = 1
            ORDER BY hlt.price_bdt ASC, hlt.turnaround_hours ASC
        ")->fetchAll(PDO::FETCH_ASSOC);

        $byKey = [];
        foreach ($rows as $r) {
            $k = mb_strtolower(trim((string)$r['test_name']));
            $byKey[$k][] = $r;
        }

        $result = [];
        foreach ($testNames as $name) {
            $needle = mb_strtolower(trim((string)$name));
            if ($needle === '') continue;
            if (isset($byKey[$needle])) {
                $result[$needle] = $byKey[$needle];
                continue;
            }
            // Fuzzy fallback if doctor typed a slightly shorter name (e.g. "CBC" or "Lipid Profile")
            $matched = [];
            foreach ($byKey as $k => $list) {
                if (str_contains($k, $needle) || str_contains($needle, $k)) {
                    $matched = array_merge($matched, $list);
                }
            }
            if (!empty($matched)) {
                usort($matched, fn($a, $b) => $a['price_bdt'] <=> $b['price_bdt']);
                $result[$needle] = $matched;
            } else {
                $result[$needle] = [];
            }
        }
        return $result;
    }

    public static function getHospitalPriceMap(PDO $db, int $hospitalId): array {
        self::ensureSchema($db);
        $stmt = $db->prepare("SELECT test_name, category, price_bdt, turnaround_hours, turnaround_label, is_available FROM hospital_lab_tests WHERE hospital_id = ?");
        $stmt->execute([$hospitalId]);
        $map = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $map[mb_strtolower(trim($r['test_name']))] = $r;
        }
        return $map;
    }

    public static function getHospitalCatalog(PDO $db, int $hospitalId): array {
        self::ensureSchema($db);
        $stmt = $db->prepare("
            SELECT c.id AS catalog_id, c.test_code, c.test_name, c.category, c.sample_type, c.default_instructions,
                   hlt.id AS hlt_id, hlt.price_bdt, hlt.turnaround_hours, hlt.turnaround_label, hlt.is_available
            FROM lab_test_catalog c
            LEFT JOIN hospital_lab_tests hlt ON hlt.hospital_id = ? AND hlt.test_name = c.test_name
            WHERE c.is_active = 1
            ORDER BY c.category ASC, c.test_name ASC
        ");
        $stmt->execute([$hospitalId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Also include hospital-specific custom tests not in master catalog
        $stmtCustom = $db->prepare("
            SELECT NULL AS catalog_id, 'CUSTOM' AS test_code, hlt.test_name, hlt.category, 'Lab Sample' AS sample_type, '' AS default_instructions,
                   hlt.id AS hlt_id, hlt.price_bdt, hlt.turnaround_hours, hlt.turnaround_label, hlt.is_available
            FROM hospital_lab_tests hlt
            LEFT JOIN lab_test_catalog c ON c.test_name = hlt.test_name
            WHERE hlt.hospital_id = ? AND c.id IS NULL
            ORDER BY hlt.test_name ASC
        ");
        $stmtCustom->execute([$hospitalId]);
        return array_merge($rows, $stmtCustom->fetchAll(PDO::FETCH_ASSOC));
    }

    public static function upsertHospitalTest(PDO $db, int $hospitalId, string $testName, string $category, float $priceBdt, int $turnaroundHours, string $turnaroundLabel, int $isAvailable = 1): void {
        self::ensureSchema($db);
        $testName = trim($testName);
        $category = trim($category) ?: 'Biochemistry';
        $turnaroundLabel = trim($turnaroundLabel) ?: ($turnaroundHours < 24 ? "{$turnaroundHours} hours" : round($turnaroundHours / 24) . ' day(s)');

        $stmtCat = $db->prepare("SELECT id FROM lab_test_catalog WHERE test_name = ? LIMIT 1");
        $stmtCat->execute([$testName]);
        $catId = $stmtCat->fetchColumn() ?: null;
        if (!$catId) {
            $code = 'TST-' . strtoupper(substr(md5($testName), 0, 5));
            $db->prepare("INSERT INTO lab_test_catalog (test_code, test_name, category) VALUES (?, ?, ?)")->execute([$code, $testName, $category]);
            $catId = (int)$db->lastInsertId();
        }

        $stmtCheck = $db->prepare("SELECT id FROM hospital_lab_tests WHERE hospital_id = ? AND test_name = ? LIMIT 1");
        $stmtCheck->execute([$hospitalId, $testName]);
        $existingId = $stmtCheck->fetchColumn();

        if ($existingId) {
            $db->prepare("UPDATE hospital_lab_tests SET catalog_test_id = ?, category = ?, price_bdt = ?, turnaround_hours = ?, turnaround_label = ?, is_available = ?, updated_at = NOW() WHERE id = ?")
                ->execute([$catId, $category, $priceBdt, $turnaroundHours, $turnaroundLabel, $isAvailable, $existingId]);
        } else {
            $db->prepare("INSERT INTO hospital_lab_tests (hospital_id, catalog_test_id, test_name, category, price_bdt, turnaround_hours, turnaround_label, is_available) VALUES (?, ?, ?, ?, ?, ?, ?, ?)")
                ->execute([$hospitalId, $catId, $testName, $category, $priceBdt, $turnaroundHours, $turnaroundLabel, $isAvailable]);
        }
    }

    public static function getComparisonMatrix(PDO $db, string $category = '', string $search = '', string $district = ''): array {
        self::ensureSchema($db);
        $where = ["hlt.is_available = 1", "hosp.verification_status = 'VERIFIED'"];
        $params = [];
        if ($district !== '') {
            $where[] = "(hosp.district = ? OR hosp.city = ?)";
            array_push($params, $district, $district);
        }
        if ($category !== '') {
            $where[] = "hlt.category = ?";
            $params[] = $category;
        }
        if ($search !== '') {
            $where[] = "(hlt.test_name LIKE ? OR hosp.name LIKE ? OR hlt.category LIKE ?)";
            $like = "%{$search}%";
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }

        $sql = "
            SELECT hlt.test_name, hlt.category, hlt.price_bdt, hlt.turnaround_hours, hlt.turnaround_label,
                   hosp.id AS hospital_id, hosp.name AS hospital_name, hosp.city, COALESCE(NULLIF(hosp.district, ''), hosp.city) AS district,
                   c.sample_type, c.default_instructions
            FROM hospital_lab_tests hlt
            JOIN hospitals hosp ON hosp.id = hlt.hospital_id
            LEFT JOIN lab_test_catalog c ON c.test_name = hlt.test_name
            WHERE " . implode(' AND ', $where) . "
            ORDER BY hlt.test_name ASC, hlt.price_bdt ASC, hlt.turnaround_hours ASC
        ";
        $stmt = $db->prepare($sql);
        $stmt->execute($params);

        $grouped = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $t = $r['test_name'];
            if (!isset($grouped[$t])) {
                $grouped[$t] = [
                    'test_name' => $t,
                    'category' => $r['category'],
                    'sample_type' => $r['sample_type'] ?: 'Lab Sample',
                    'default_instructions' => $r['default_instructions'] ?: '',
                    'min_price' => (float)$r['price_bdt'],
                    'min_hours' => (int)$r['turnaround_hours'],
                    'hospitals' => [],
                ];
            }
            $grouped[$t]['min_price'] = min($grouped[$t]['min_price'], (float)$r['price_bdt']);
            $grouped[$t]['min_hours'] = min($grouped[$t]['min_hours'], (int)$r['turnaround_hours']);
            $grouped[$t]['hospitals'][] = $r;
        }
        return array_values($grouped);
    }

    public static function checkInOrderToHospital(PDO $db, int $orderId, int $hospitalId, int $labId): array {
        self::ensureSchema($db);
        require_once __DIR__ . '/QueueService.php';
        QueueService::ensureSchema($db);

        $priceMap = self::getHospitalPriceMap($db, $hospitalId);
        $stmtTests = $db->prepare("SELECT id, test_name FROM lab_order_tests WHERE lab_order_id = ? ORDER BY id ASC");
        $stmtTests->execute([$orderId]);
        $tests = $stmtTests->fetchAll(PDO::FETCH_ASSOC);

        $total = 0.0;
        $updTest = $db->prepare("UPDATE lab_order_tests SET unit_price = ? WHERE id = ?");
        foreach ($tests as $t) {
            $needle = mb_strtolower(trim($t['test_name']));
            $price = 500.0; // reasonable default if custom test
            if (isset($priceMap[$needle])) {
                $price = (float)$priceMap[$needle]['price_bdt'];
            } else {
                foreach ($priceMap as $k => $info) {
                    if (str_contains($k, $needle) || str_contains($needle, $k)) {
                        $price = (float)$info['price_bdt'];
                        break;
                    }
                }
            }
            $total += $price;
            $updTest->execute([$price, $t['id']]);
        }

        // Assign next daily queue number for this hospital
        $stmtQ = $db->prepare("SELECT COALESCE(MAX(queue_number), 0) + 1 FROM prescription_lab_orders WHERE fulfilling_hospital_id = ? AND DATE(updated_at) = CURDATE()");
        $stmtQ->execute([$hospitalId]);
        $queueNum = max(1, (int)$stmtQ->fetchColumn());

        $db->prepare("
            UPDATE prescription_lab_orders
            SET fulfilling_hospital_id = ?, laboratory_id = ?, queue_number = ?, queue_status = 'QUEUED', lab_checked_in_at = COALESCE(lab_checked_in_at, NOW()),
                total_amount = ?, status = CASE WHEN status = 'PENDING' THEN 'IN_PROGRESS' ELSE status END,
                updated_at = NOW()
            WHERE id = ?
        ")->execute([$hospitalId, $labId, $queueNum, $total, $orderId]);

        return ['queue_number' => $queueNum, 'total_amount' => $total];
    }

    public static function updateQueueStatus(PDO $db, int $orderId, string $queueStatus): void {
        self::ensureSchema($db);
        $allowed = ['NOT_CHECKED_IN', 'QUEUED', 'SAMPLE_COLLECTED', 'PROCESSING', 'COMPLETED'];
        if (!in_array($queueStatus, $allowed, true)) return;
        $db->prepare("UPDATE prescription_lab_orders SET queue_status = ?, updated_at = NOW() WHERE id = ?")->execute([$queueStatus, $orderId]);
    }

    public static function recordPayment(PDO $db, int $orderId, float $paidAmount, string $method = 'CASH'): void {
        self::ensureSchema($db);
        $stmt = $db->prepare("SELECT total_amount FROM prescription_lab_orders WHERE id = ?");
        $stmt->execute([$orderId]);
        $total = (float)$stmt->fetchColumn();
        $status = ($paidAmount >= $total && $total > 0) ? 'PAID' : ($paidAmount > 0 ? 'PARTIAL' : 'UNPAID');
        $db->prepare("UPDATE prescription_lab_orders SET paid_amount = ?, payment_status = ?, payment_method = ?, paid_at = NOW(), updated_at = NOW() WHERE id = ?")
            ->execute([$paidAmount, $status, $method, $orderId]);
    }
}
