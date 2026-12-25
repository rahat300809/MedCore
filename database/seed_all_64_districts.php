<?php
/**
 * Ensures EVERY ONE of the 64 districts of Bangladesh has at least one verified
 * hospital, departments, and specialist doctors so no district filter is ever empty.
 * Safe to run multiple times (idempotent by district).
 */

require_once __DIR__ . '/../app/helpers/format.php';

if (PHP_SAPI !== 'cli') exit;

// By default this fills the bundled demo database. With --live it fills the database set in .env.
$live = in_array('--live', $argv, true);
$sqlitePath = __DIR__ . '/medcore.sqlite';
if ($live) {
    require_once __DIR__ . '/../app/config/env.php';
    require_once __DIR__ . '/../app/config/app.php';
    require_once __DIR__ . '/../app/config/database.php';
    $db = getDB();
    echo 'Database: ' . $db->getAttribute(PDO::ATTR_DRIVER_NAME) . "\n";
} else {
    if (!file_exists($sqlitePath)) {
        fwrite(STDERR, "SQLite database not found at: {$sqlitePath}\n");
        exit(1);
    }
    $db = new PDO('sqlite:' . $sqlitePath);
}
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

$demoPassHash = password_hash('Demo123!', PASSWORD_BCRYPT);
$now = date('Y-m-d H:i:s');

// Already-seeded districts
$existingDistricts = $db->query("
    SELECT DISTINCT LOWER(TRIM(district))
    FROM hospitals
    WHERE verification_status = 'VERIFIED' AND district IS NOT NULL AND district != ''
")->fetchAll(PDO::FETCH_COLUMN);
$existingMap = array_flip($existingDistricts);

// Starting sequence numbers for UIDs
$nextHospSeq = (int)$db->query("SELECT COALESCE(MAX(CAST(SUBSTR(hospital_uid, 6) AS UNSIGNED)), 0) FROM hospitals WHERE hospital_uid LIKE 'HOSP-%'")->fetchColumn() + 1;
$nextDocSeq  = (int)$db->query("SELECT COALESCE(MAX(CAST(SUBSTR(doctor_uid, 4) AS UNSIGNED)), 0) FROM doctors WHERE doctor_uid LIKE 'DR-%'")->fetchColumn() + 1;

$hospitalTemplates = [
    '%s Central General Hospital',
    '%s Modern Medical Center',
    '%s Prime Care Hospital',
    '%s City Specialized Hospital',
    '%s Diagnostic & General Hospital',
    '%s Medicare Specialized Hospital',
];

$specialties = [
    ['spec' => 'Internal Medicine',       'qual' => 'MBBS, FCPS (Medicine)',        'desig' => 'Senior Consultant',       'fee' => 800],
    ['spec' => 'Cardiology',              'qual' => 'MBBS, MD (Cardiology)',        'desig' => 'Consultant Cardiologist', 'fee' => 950],
    ['spec' => 'Gynecology & Obstetrics', 'qual' => 'MBBS, FCPS (Obs & Gynae)',     'desig' => 'Consultant',              'fee' => 800],
    ['spec' => 'Pediatrics',              'qual' => 'MBBS, DCH, FCPS (Pediatrics)', 'desig' => 'Child Specialist',        'fee' => 700],
    ['spec' => 'Orthopedics',             'qual' => 'MBBS, MS (Orthopedics)',       'desig' => 'Ortho Consultant',        'fee' => 850],
    ['spec' => 'Gastroenterology',        'qual' => 'MBBS, MD (Gastroenterology)',  'desig' => 'Consultant',              'fee' => 850],
    ['spec' => 'Neurology',               'qual' => 'MBBS, MD (Neurology)',         'desig' => 'Consultant Neurologist',  'fee' => 900],
    ['spec' => 'Dermatology',             'qual' => 'MBBS, DDV, FCPS (Dermatology)','desig' => 'Skin Specialist',         'fee' => 750],
    ['spec' => 'ENT',                     'qual' => 'MBBS, DLO, FCPS (ENT)',        'desig' => 'ENT Specialist',          'fee' => 700],
    ['spec' => 'Ophthalmology',           'qual' => 'MBBS, DO, FCPS (Eye)',         'desig' => 'Eye Specialist',          'fee' => 750],
];

$maleFirstNames = [
    'Ariful', 'Mahfuzur', 'Sajjadul', 'Naimul', 'Tariqul', 'Rakibul', 'Sabbir', 'Imran',
    'Kamrul', 'Foysal', 'Ashikur', 'Zahidul', 'Mehedi', 'Shafiqur', 'Badrul', 'Lutfur',
    'Nazmul', 'Rubel', 'Tawhidul', 'Mostafizur', 'Golam', 'Sirajul', 'Harunur', 'Enamul',
];
$maleLastNames = [
    'Islam', 'Rahman', 'Hossain', 'Ahmed', 'Karim', 'Chowdhury', 'Uddin', 'Hasan',
    'Alam', 'Sarker', 'Miah', 'Bhuiyan', 'Talukder', 'Khan', 'Siddiqui', 'Rashid',
];
$femaleFirstNames = [
    'Tasnim', 'Sadia', 'Nusrat', 'Farhana', 'Sabina', 'Tahmina', 'Shaila', 'Maliha',
    'Rumana', 'Israt', 'Samira', 'Humayra', 'Sanjida', 'Nabila', 'Fariha', 'Laboni',
    'Meherun', 'Raisa', 'Anika', 'Sumaiya', 'Kaniz', 'Dilruba', 'Shamima', 'Parvin',
];
$femaleLastNames = [
    'Akter', 'Sultana', 'Begum', 'Jahan', 'Khatun', 'Yasmin', 'Parvin', 'Rahman',
    'Chowdhury', 'Islam', 'Ferdous', 'Tabassum', 'Haque', 'Khanam', 'Afrin', 'Nahar',
];

$schedules = [
    ['Sat, Sun, Tue, Thu', '05:00 PM - 08:30 PM'],
    ['Sat, Mon, Wed, Thu', '04:00 PM - 08:00 PM'],
    ['Sun, Tue, Thu',      '05:00 PM - 09:00 PM'],
    ['Sat, Mon, Wed',      '03:30 PM - 07:30 PM'],
];

$all64 = mc_bd_districts();
$addedHospitals = 0;
$addedDoctors = 0;

$db->beginTransaction();
try {
    foreach ($all64 as $idx => $district) {
        if (isset($existingMap[strtolower($district)])) {
            continue;
        }

        $slug = strtolower(preg_replace('/[^a-z0-9]+/i', '', $district));
        $hUid = 'HOSP-' . str_pad((string)$nextHospSeq, 6, '0', STR_PAD_LEFT);
        $hEmail = "admin.{$slug}@medcore.local";
        $hPhone = '01711-' . str_pad((string)(200000 + $nextHospSeq), 6, '0', STR_PAD_LEFT);
        $hName = sprintf($hospitalTemplates[$idx % count($hospitalTemplates)], $district);
        $hType = ($idx % 3 === 0) ? 'SPECIALIZED' : 'GENERAL';
        $hReg = 'DGHS-' . strtoupper(substr($slug, 0, 3)) . '-2024-' . str_pad((string)$nextHospSeq, 3, '0', STR_PAD_LEFT);
        $hAddress = "Hospital Road, Sadar, {$district}";

        // Create hospital admin user
        $stmtU = $db->prepare('SELECT id FROM users WHERE email = ? LIMIT 1');
        $stmtU->execute([$hEmail]);
        $hUserId = (int)$stmtU->fetchColumn();
        if ($hUserId === 0) {
            $db->prepare('INSERT INTO users (role, email, phone, password_hash, status, email_verified, phone_verified, created_at, updated_at) VALUES (?, ?, ?, ?, ?, 1, 1, ?, ?)')
                ->execute(['HOSPITAL_ADMIN', $hEmail, $hPhone, $demoPassHash, 'ACTIVE', $now, $now]);
            $hUserId = (int)$db->lastInsertId();
        }

        $db->prepare('
            INSERT INTO hospitals
                (user_id, hospital_uid, name, registration_number, type, address, city, district, phone, email, website, verification_status, verified_by, verified_at, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?, ?)
        ')->execute([
            $hUserId, $hUid, $hName, $hReg, $hType,
            $hAddress, $district, $district, $hPhone, $hEmail, "https://{$slug}.medcore.local",
            'VERIFIED', $now, $now, $now
        ]);
        $hospitalId = (int)$db->lastInsertId();
        $addedHospitals++;
        $nextHospSeq++;

        // Add 2 doctors with different specialties for this district's hospital
        for ($dNum = 0; $dNum < 2; $dNum++) {
            $specInfo = $specialties[($idx * 2 + $dNum) % count($specialties)];
            $isFemale = ($specInfo['spec'] === 'Gynecology & Obstetrics') || ($dNum === 1);

            if ($isFemale) {
                $docName = 'Dr. ' . $femaleFirstNames[($idx + $dNum * 5) % count($femaleFirstNames)] . ' ' . $femaleLastNames[($idx * 3 + $dNum) % count($femaleLastNames)];
            } else {
                $docName = 'Dr. ' . $maleFirstNames[($idx + $dNum * 7) % count($maleFirstNames)] . ' ' . $maleLastNames[($idx * 3 + $dNum) % count($maleLastNames)];
            }

            // Ensure department exists
            $stmtDept = $db->prepare('SELECT id FROM departments WHERE hospital_id = ? AND name = ? LIMIT 1');
            $stmtDept->execute([$hospitalId, $specInfo['spec']]);
            $deptId = (int)$stmtDept->fetchColumn();
            if ($deptId === 0) {
                $db->prepare('INSERT INTO departments (hospital_id, name, description, status, created_at) VALUES (?, ?, ?, ?, ?)')
                    ->execute([$hospitalId, $specInfo['spec'], $specInfo['spec'] . ' Department', 'ACTIVE', $now]);
                $deptId = (int)$db->lastInsertId();
            }

            $dUid = 'DR-' . str_pad((string)$nextDocSeq, 6, '0', STR_PAD_LEFT);
            $bmdc = 'BMDC-A-' . (20100 + $nextDocSeq);
            $dEmail = "dr.{$slug}." . ($dNum + 1) . "@medcore.local";
            $dPhone = '01712-' . str_pad((string)(300000 + $nextDocSeq), 6, '0', STR_PAD_LEFT);
            $exp = 6 + (($idx + $dNum * 3) % 10);
            $rating = round(4.6 + ((($idx + $dNum) % 4) * 0.1), 1);
            $rcount = 45 + (($idx * 11 + $dNum * 17) % 110);
            $sched = $schedules[($idx + $dNum) % count($schedules)];

            $stmtDU = $db->prepare('SELECT id FROM users WHERE email = ? LIMIT 1');
            $stmtDU->execute([$dEmail]);
            $dUserId = (int)$stmtDU->fetchColumn();
            if ($dUserId === 0) {
                $db->prepare('INSERT INTO users (role, email, phone, password_hash, status, email_verified, phone_verified, created_at, updated_at) VALUES (?, ?, ?, ?, ?, 1, 1, ?, ?)')
                    ->execute(['DOCTOR', $dEmail, $dPhone, $demoPassHash, 'ACTIVE', $now, $now]);
                $dUserId = (int)$db->lastInsertId();
            }

            $db->prepare('
                INSERT INTO doctors
                    (user_id, doctor_uid, medical_registration_id, full_name, specialization, qualification, designation, experience_years, verification_status, verified_by, verified_at, created_at, updated_at, rating_score, rating_count, consultation_fee, available_days, available_time, is_top_rated)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ')->execute([
                $dUserId, $dUid, $bmdc, $docName, $specInfo['spec'], $specInfo['qual'], $specInfo['desig'],
                $exp, 'VERIFIED', $now, $now, $now,
                $rating, $rcount, $specInfo['fee'], $sched[0], $sched[1], ($rating >= 4.8 ? 1 : 0)
            ]);
            $doctorId = (int)$db->lastInsertId();

            $db->prepare('
                INSERT INTO doctor_hospitals
                    (doctor_id, hospital_id, department_id, designation, employment_type, status, joined_at, approved_by, approved_at, created_at, updated_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, 1, ?, ?, ?)
            ')->execute([
                $doctorId, $hospitalId, $deptId, $specInfo['desig'], 'FULL_TIME', 'APPROVED',
                date('Y-m-d'), $now, $now, $now
            ]);

            $addedDoctors++;
            $nextDocSeq++;
        }
    }

    $db->commit();
} catch (Throwable $e) {
    $db->rollBack();
    fwrite(STDERR, 'Seed failed: ' . $e->getMessage() . "\n");
    exit(1);
}

require_once __DIR__ . '/../app/helpers/format.php';
require_once __DIR__ . '/../app/services/LabCatalogService.php';
echo 'Added labs: ' . LabCatalogService::seedDemoLabs($db) . "\n";

// Sync runtime SQLite copy in temp dir so localhost immediately sees all 64 districts
$tmpDb = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'medcore.sqlite';
if (!$live && @copy($sqlitePath, $tmpDb)) {
    echo "Synced runtime SQLite: {$tmpDb}\n";
}

$totalH = (int)$db->query("SELECT COUNT(*) FROM hospitals WHERE verification_status = 'VERIFIED'")->fetchColumn();
$totalD = (int)$db->query("SELECT COUNT(*) FROM doctors WHERE verification_status = 'VERIFIED'")->fetchColumn();
$totalDist = (int)$db->query("SELECT COUNT(DISTINCT district) FROM hospitals WHERE verification_status = 'VERIFIED'")->fetchColumn();

echo "Added hospitals: {$addedHospitals} (Total verified: {$totalH})\n";
echo "Added doctors: {$addedDoctors} (Total verified: {$totalD})\n";
echo "Districts with verified hospitals: {$totalDist} / 64\n";
