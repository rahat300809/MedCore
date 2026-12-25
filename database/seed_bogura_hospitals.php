<?php
/**
 * Seeds additional Bogura hospitals and multi-specialty doctors (idempotent).
 * Usage:
 *   php database/seed_bogura_hospitals.php        (updates database/medcore.sqlite)
 *   php database/seed_bogura_hospitals.php --live (updates DB configured in .env)
 */
if (PHP_SAPI !== 'cli') exit;

require_once __DIR__ . '/../app/services/LabCatalogService.php';

$live = in_array('--live', $argv, true);
if ($live) {
    require_once __DIR__ . '/../app/config/env.php';
    require_once __DIR__ . '/../app/config/app.php';
    require_once __DIR__ . '/../app/config/database.php';
    $db = getDB();
} else {
    $db = new PDO('sqlite:' . __DIR__ . '/medcore.sqlite');
}
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

LabCatalogService::ensureSchema($db);

$now = date('Y-m-d H:i:s');
$demoPassHash = '$2y$10$bKegWKXdQS.uiOtw00yKguIFli0QawgzZOwfN1DKE5qDjzUq2LiXO'; // Demo123!

$boguraData = [
    [
        'name'    => 'Shaheed Ziaur Rahman Medical College Hospital, Bogura',
        'email'   => 'admin.szmch.bogura@medcore.local',
        'phone'   => '01711-880101',
        'reg'     => 'DGHS-BOG-2024-101',
        'type'    => 'TEACHING',
        'address' => 'Silimpur, Bogura Sadar',
        'doctors' => [
            ['name' => 'Dr. Mahmudul Hasan', 'email' => 'dr.mahmudul.bogura@medcore.local', 'phone' => '01712-880101', 'bmdc' => 'BMDC-BOG-101', 'spec' => 'Internal Medicine', 'qual' => 'MBBS, FCPS (Medicine)', 'desig' => 'Associate Professor, Medicine', 'exp' => 14, 'fee' => 700, 'rating' => 4.9, 'days' => 'Sat, Sun, Tue, Thu', 'time' => '04:00 PM - 08:30 PM'],
            ['name' => 'Dr. Nusrat Jahan', 'email' => 'dr.nusrat.bogura@medcore.local', 'phone' => '01712-880102', 'bmdc' => 'BMDC-BOG-102', 'spec' => 'Pediatrics', 'qual' => 'MBBS, DCH, FCPS (Pediatrics)', 'desig' => 'Consultant Pediatrician', 'exp' => 10, 'fee' => 650, 'rating' => 4.8, 'days' => 'Sat, Mon, Wed, Thu', 'time' => '05:00 PM - 09:00 PM'],
        ],
    ],
    [
        'name'    => 'Ibne Sina Diagnostic & Hospital, Bogura',
        'email'   => 'admin.ibnesina.bogura@medcore.local',
        'phone'   => '01711-880201',
        'reg'     => 'DGHS-BOG-2024-202',
        'type'    => 'SPECIALIZED',
        'address' => 'Sherpur Road, Sutrapur, Bogura',
        'doctors' => [
            ['name' => 'Dr. Tariqul Islam', 'email' => 'dr.tariqul.bogura@medcore.local', 'phone' => '01712-880201', 'bmdc' => 'BMDC-BOG-201', 'spec' => 'Gastroenterology', 'qual' => 'MBBS, MD (Gastroenterology)', 'desig' => 'Senior Consultant', 'exp' => 12, 'fee' => 900, 'rating' => 4.8, 'days' => 'Sun, Tue, Thu', 'time' => '05:00 PM - 09:00 PM'],
            ['name' => 'Dr. Sabina Yasmin', 'email' => 'dr.sabina.bogura@medcore.local', 'phone' => '01712-880202', 'bmdc' => 'BMDC-BOG-202', 'spec' => 'Gynecology & Obstetrics', 'qual' => 'MBBS, FCPS (Obs & Gynae)', 'desig' => 'Consultant Gynaecologist', 'exp' => 11, 'fee' => 850, 'rating' => 4.9, 'days' => 'Sat, Mon, Wed', 'time' => '03:30 PM - 07:30 PM'],
        ],
    ],
    [
        'name'    => 'TMSS Medical College & Rafatullah Hospital, Bogura',
        'email'   => 'admin.tmss.bogura@medcore.local',
        'phone'   => '01711-880301',
        'reg'     => 'DGHS-BOG-2024-303',
        'type'    => 'GENERAL',
        'address' => 'Thengamara, Rangpur Road, Bogura',
        'doctors' => [
            ['name' => 'Dr. Ashraful Alam', 'email' => 'dr.ashraful.bogura@medcore.local', 'phone' => '01712-880301', 'bmdc' => 'BMDC-BOG-301', 'spec' => 'Orthopedics', 'qual' => 'MBBS, MS (Orthopedics)', 'desig' => 'Orthopedic & Trauma Surgeon', 'exp' => 13, 'fee' => 800, 'rating' => 4.7, 'days' => 'Sat, Sun, Tue, Thu', 'time' => '04:30 PM - 08:30 PM'],
            ['name' => 'Dr. Kamrun Nahar', 'email' => 'dr.kamrun.bogura@medcore.local', 'phone' => '01712-880302', 'bmdc' => 'BMDC-BOG-302', 'spec' => 'Neurology', 'qual' => 'MBBS, MD (Neurology)', 'desig' => 'Consultant Neurologist', 'exp' => 9, 'fee' => 1000, 'rating' => 4.8, 'days' => 'Sun, Mon, Wed', 'time' => '05:00 PM - 08:30 PM'],
        ],
    ],
];

$nextH = (int)$db->query("SELECT COALESCE(MAX(id), 0) + 1 FROM hospitals")->fetchColumn() + 100;
$nextD = (int)$db->query("SELECT COALESCE(MAX(id), 0) + 1 FROM doctors")->fetchColumn() + 100;

$addedH = 0;
$addedD = 0;

foreach ($boguraData as $idx => $h) {
    $stH = $db->prepare("SELECT id FROM hospitals WHERE name = ? LIMIT 1");
    $stH->execute([$h['name']]);
    $hospId = (int)$stH->fetchColumn();

    if ($hospId <= 0) {
        $stU = $db->prepare("SELECT id FROM users WHERE email = ? LIMIT 1");
        $stU->execute([$h['email']]);
        $uId = (int)$stU->fetchColumn();
        if ($uId <= 0) {
            $db->prepare("INSERT INTO users (role, email, phone, password_hash, status, email_verified, phone_verified, created_at, updated_at) VALUES ('HOSPITAL_ADMIN', ?, ?, ?, 'ACTIVE', 1, 1, ?, ?)")
                ->execute([$h['email'], $h['phone'], $demoPassHash, $now, $now]);
            $uId = (int)$db->lastInsertId();
        }
        $hUid = 'HOSP-BOG-' . str_pad((string)($nextH++), 4, '0', STR_PAD_LEFT);
        $db->prepare("INSERT INTO hospitals (user_id, hospital_uid, name, registration_number, type, address, city, district, phone, email, verification_status, verified_by, verified_at, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, 'Bogura', 'Bogura', ?, ?, 'VERIFIED', 1, ?, ?, ?)")
            ->execute([$uId, $hUid, $h['name'], $h['reg'], $h['type'], $h['address'], $h['phone'], $h['email'], $now, $now, $now]);
        $hospId = (int)$db->lastInsertId();
        $addedH++;
    }

    // Seed Bogura lab pricing for this hospital
    $factor = [0.82, 0.95, 0.88][$idx % 3];
    foreach ([
        ['Complete Blood Count (CBC)', 'Hematology', 350, 4, '4 hours'],
        ['Fasting Blood Sugar (FBS)', 'Biochemistry', 180, 3, '3 hours'],
        ['Lipid Profile', 'Biochemistry', 1100, 6, 'Same day (6 hrs)'],
        ['Dengue NS1 Antigen', 'Microbiology', 600, 2, '2 hours'],
        ['Chest X-Ray (PA View)', 'Radiology', 550, 3, '3 hours'],
        ['12-Lead Electrocardiogram (ECG)', 'Cardiology', 350, 1, '1 hour'],
        ['Whole Abdomen Ultrasound (USG)', 'Radiology', 1500, 4, '4 hours'],
    ] as $lt) {
        LabCatalogService::upsertHospitalTest($db, $hospId, $lt[0], $lt[1], round(($lt[2] * $factor) / 10) * 10, $lt[3], $lt[4], 1);
    }

    foreach ($h['doctors'] as $doc) {
        $stDept = $db->prepare("SELECT id FROM departments WHERE hospital_id = ? AND name = ? LIMIT 1");
        $stDept->execute([$hospId, $doc['spec']]);
        $deptId = (int)$stDept->fetchColumn();
        if ($deptId <= 0) {
            $db->prepare("INSERT INTO departments (hospital_id, name, description, status, created_at) VALUES (?, ?, ?, 'ACTIVE', ?)")
                ->execute([$hospId, $doc['spec'], $doc['spec'] . ' Department', $now]);
            $deptId = (int)$db->lastInsertId();
        }

        $stDoc = $db->prepare("SELECT id FROM doctors WHERE medical_registration_id = ? LIMIT 1");
        $stDoc->execute([$doc['bmdc']]);
        $docId = (int)$stDoc->fetchColumn();
        if ($docId <= 0) {
            $stDU = $db->prepare("SELECT id FROM users WHERE email = ? LIMIT 1");
            $stDU->execute([$doc['email']]);
            $dUserId = (int)$stDU->fetchColumn();
            if ($dUserId <= 0) {
                $db->prepare("INSERT INTO users (role, email, phone, password_hash, status, email_verified, phone_verified, created_at, updated_at) VALUES ('DOCTOR', ?, ?, ?, 'ACTIVE', 1, 1, ?, ?)")
                    ->execute([$doc['email'], $doc['phone'], $demoPassHash, $now, $now]);
                $dUserId = (int)$db->lastInsertId();
            }
            $dUid = 'DR-BOG-' . str_pad((string)($nextD++), 4, '0', STR_PAD_LEFT);
            $db->prepare("INSERT INTO doctors (user_id, doctor_uid, medical_registration_id, full_name, specialization, qualification, designation, experience_years, rating_score, rating_count, consultation_fee, available_days, available_time, is_top_rated, verification_status, verified_by, verified_at, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 65, ?, ?, ?, 1, 'VERIFIED', 1, ?, ?, ?)")
                ->execute([$dUserId, $dUid, $doc['bmdc'], $doc['name'], $doc['spec'], $doc['qual'], $doc['desig'], $doc['exp'], $doc['rating'], $doc['fee'], $doc['days'], $doc['time'], $now, $now, $now]);
            $docId = (int)$db->lastInsertId();
            $addedD++;
        }

        $stAff = $db->prepare("SELECT id FROM doctor_hospitals WHERE doctor_id = ? AND hospital_id = ? LIMIT 1");
        $stAff->execute([$docId, $hospId]);
        if (!$stAff->fetchColumn()) {
            $db->prepare("INSERT INTO doctor_hospitals (doctor_id, hospital_id, department_id, designation, employment_type, status, approved_by, approved_at, created_at, updated_at) VALUES (?, ?, ?, ?, 'FULL_TIME', 'APPROVED', 1, ?, ?, ?)")
                ->execute([$docId, $hospId, $deptId, $doc['desig'], $now, $now, $now]);
        }
    }
}

echo "Bogura added hospitals: {$addedH}, doctors: {$addedD}\n";
