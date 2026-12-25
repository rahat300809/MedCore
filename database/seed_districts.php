<?php
/**
 * Seed realistic verified hospitals, departments, and specialist doctors
 * across 15 districts covering all 8 divisions of Bangladesh.
 * Safe to run multiple times (idempotent by hospital_uid / doctor_uid).
 */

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

$plan = [
    [
        'hospital' => [
            'uid' => 'HOSP-000004', 'name' => 'Chattogram Metro Medical Centre', 'type' => 'SPECIALIZED',
            'reg' => 'DGHS-CTG-2024-004', 'address' => '142 Panchlaish R/A, Chattogram',
            'city' => 'Chattogram', 'district' => 'Chattogram', 'phone' => '01711-200104',
            'email' => 'admin@ctgmetro.medcore.local', 'website' => 'https://ctgmetro.medcore.local',
        ],
        'doctors' => [
            ['uid' => 'DR-000006', 'bmdc' => 'BMDC-A-20106', 'name' => 'Dr. Ashraful Alam', 'spec' => 'Cardiology', 'qual' => 'MBBS, MD (Cardiology)', 'desig' => 'Senior Consultant', 'exp' => 14, 'fee' => 1200, 'rating' => 4.9, 'rcount' => 142, 'days' => 'Sat, Sun, Tue, Thu', 'time' => '05:00 PM - 09:00 PM', 'email' => 'dr.ashraful@medcore.local', 'phone' => '01712-300106'],
            ['uid' => 'DR-000007', 'bmdc' => 'BMDC-A-20107', 'name' => 'Dr. Nusrat Jahan Chowdhury', 'spec' => 'Gynecology & Obstetrics', 'qual' => 'MBBS, FCPS (Obs & Gynae)', 'desig' => 'Consultant', 'exp' => 11, 'fee' => 1000, 'rating' => 4.8, 'rcount' => 118, 'days' => 'Sat, Mon, Wed', 'time' => '04:00 PM - 08:30 PM', 'email' => 'dr.nusrat@medcore.local', 'phone' => '01712-300107'],
        ],
    ],
    [
        'hospital' => [
            'uid' => 'HOSP-000005', 'name' => 'Parkview Diagnostic & Hospital', 'type' => 'GENERAL',
            'reg' => 'DGHS-CTG-2024-005', 'address' => '88 Nasirabad Housing Society, Chattogram',
            'city' => 'Chattogram', 'district' => 'Chattogram', 'phone' => '01711-200105',
            'email' => 'admin@parkviewctg.medcore.local', 'website' => 'https://parkviewctg.medcore.local',
        ],
        'doctors' => [
            ['uid' => 'DR-000008', 'bmdc' => 'BMDC-A-20108', 'name' => 'Dr. Mahmudul Haque', 'spec' => 'Orthopedics', 'qual' => 'MBBS, MS (Orthopedics)', 'desig' => 'Associate Consultant', 'exp' => 9, 'fee' => 900, 'rating' => 4.7, 'rcount' => 84, 'days' => 'Sun, Tue, Thu', 'time' => '05:30 PM - 09:00 PM', 'email' => 'dr.mahmudul@medcore.local', 'phone' => '01712-300108'],
        ],
    ],
    [
        'hospital' => [
            'uid' => 'HOSP-000006', 'name' => 'Sylhet Heart & General Hospital', 'type' => 'SPECIALIZED',
            'reg' => 'DGHS-SYL-2024-006', 'address' => '45 Zindabazar Main Road, Sylhet',
            'city' => 'Sylhet', 'district' => 'Sylhet', 'phone' => '01711-200106',
            'email' => 'admin@sylhetheart.medcore.local', 'website' => 'https://sylhetheart.medcore.local',
        ],
        'doctors' => [
            ['uid' => 'DR-000009', 'bmdc' => 'BMDC-A-20109', 'name' => 'Prof. Dr. Shamsul Arefin', 'spec' => 'Internal Medicine', 'qual' => 'MBBS, FCPS (Medicine), FACP', 'desig' => 'Professor & Senior Consultant', 'exp' => 17, 'fee' => 1300, 'rating' => 4.9, 'rcount' => 210, 'days' => 'Sat, Sun, Tue, Wed', 'time' => '05:00 PM - 09:00 PM', 'email' => 'dr.shamsul@medcore.local', 'phone' => '01712-300109'],
            ['uid' => 'DR-000010', 'bmdc' => 'BMDC-A-20110', 'name' => 'Dr. Tahmina Begum', 'spec' => 'Pediatrics', 'qual' => 'MBBS, MD (Pediatrics)', 'desig' => 'Child Specialist', 'exp' => 8, 'fee' => 800, 'rating' => 4.8, 'rcount' => 95, 'days' => 'Sat, Mon, Wed, Thu', 'time' => '04:00 PM - 08:00 PM', 'email' => 'dr.tahmina@medcore.local', 'phone' => '01712-300110'],
        ],
    ],
    [
        'hospital' => [
            'uid' => 'HOSP-000007', 'name' => 'Surma Specialized Care Hospital', 'type' => 'GENERAL',
            'reg' => 'DGHS-SYL-2024-007', 'address' => '21 Amberkhana Point, Sylhet',
            'city' => 'Sylhet', 'district' => 'Sylhet', 'phone' => '01711-200107',
            'email' => 'admin@surmacare.medcore.local', 'website' => 'https://surmacare.medcore.local',
        ],
        'doctors' => [
            ['uid' => 'DR-000011', 'bmdc' => 'BMDC-A-20111', 'name' => 'Dr. Rafiqul Islam', 'spec' => 'Dermatology', 'qual' => 'MBBS, DDV, FCPS (Dermatology)', 'desig' => 'Consultant Dermatologist', 'exp' => 10, 'fee' => 900, 'rating' => 4.7, 'rcount' => 76, 'days' => 'Sun, Tue, Thu', 'time' => '05:00 PM - 08:30 PM', 'email' => 'dr.rafiqul@medcore.local', 'phone' => '01712-300111'],
        ],
    ],
    [
        'hospital' => [
            'uid' => 'HOSP-000008', 'name' => 'Padma Specialized Hospital', 'type' => 'GENERAL',
            'reg' => 'DGHS-RAJ-2024-008', 'address' => 'Medical College Road, Laxmipur, Rajshahi',
            'city' => 'Rajshahi', 'district' => 'Rajshahi', 'phone' => '01711-200108',
            'email' => 'admin@padmahosp.medcore.local', 'website' => 'https://padmahosp.medcore.local',
        ],
        'doctors' => [
            ['uid' => 'DR-000012', 'bmdc' => 'BMDC-A-20112', 'name' => 'Dr. Rezaul Karim', 'spec' => 'Neurology', 'qual' => 'MBBS, MD (Neurology)', 'desig' => 'Senior Consultant', 'exp' => 13, 'fee' => 1100, 'rating' => 4.9, 'rcount' => 134, 'days' => 'Sat, Sun, Tue, Thu', 'time' => '05:00 PM - 09:00 PM', 'email' => 'dr.rezaul@medcore.local', 'phone' => '01712-300112'],
            ['uid' => 'DR-000013', 'bmdc' => 'BMDC-A-20113', 'name' => 'Dr. Sharmin Akter', 'spec' => 'Gynecology & Obstetrics', 'qual' => 'MBBS, FCPS (Obs & Gynae)', 'desig' => 'Consultant', 'exp' => 7, 'fee' => 800, 'rating' => 4.7, 'rcount' => 68, 'days' => 'Sat, Mon, Wed', 'time' => '04:00 PM - 08:00 PM', 'email' => 'dr.sharmin@medcore.local', 'phone' => '01712-300113'],
        ],
    ],
    [
        'hospital' => [
            'uid' => 'HOSP-000009', 'name' => 'Khulna City Medical Hospital', 'type' => 'GENERAL',
            'reg' => 'DGHS-KHL-2024-009', 'address' => '25 KDA Avenue, Moylapota, Khulna',
            'city' => 'Khulna', 'district' => 'Khulna', 'phone' => '01711-200109',
            'email' => 'admin@khulnacity.medcore.local', 'website' => 'https://khulnacity.medcore.local',
        ],
        'doctors' => [
            ['uid' => 'DR-000014', 'bmdc' => 'BMDC-A-20114', 'name' => 'Dr. Tanvir Ahmed', 'spec' => 'Cardiology', 'qual' => 'MBBS, D-Card, MD (Cardiology)', 'desig' => 'Consultant Cardiologist', 'exp' => 11, 'fee' => 1000, 'rating' => 4.8, 'rcount' => 112, 'days' => 'Sat, Mon, Wed, Thu', 'time' => '05:00 PM - 09:00 PM', 'email' => 'dr.tanvir@medcore.local', 'phone' => '01712-300114'],
            ['uid' => 'DR-000015', 'bmdc' => 'BMDC-A-20115', 'name' => 'Dr. Nasrin Sultana', 'spec' => 'Internal Medicine', 'qual' => 'MBBS, FCPS (Medicine)', 'desig' => 'Medicine Specialist', 'exp' => 9, 'fee' => 800, 'rating' => 4.8, 'rcount' => 89, 'days' => 'Sun, Tue, Thu', 'time' => '04:30 PM - 08:30 PM', 'email' => 'dr.nasrin@medcore.local', 'phone' => '01712-300115'],
        ],
    ],
    [
        'hospital' => [
            'uid' => 'HOSP-000010', 'name' => 'Barishal Modern General Hospital', 'type' => 'GENERAL',
            'reg' => 'DGHS-BAR-2024-010', 'address' => '64 Band Road, Sadar, Barishal',
            'city' => 'Barishal', 'district' => 'Barishal', 'phone' => '01711-200110',
            'email' => 'admin@barishalmodern.medcore.local', 'website' => 'https://barishalmodern.medcore.local',
        ],
        'doctors' => [
            ['uid' => 'DR-000016', 'bmdc' => 'BMDC-A-20116', 'name' => 'Dr. Moniruzzaman', 'spec' => 'Gastroenterology', 'qual' => 'MBBS, MD (Gastroenterology)', 'desig' => 'Consultant', 'exp' => 10, 'fee' => 850, 'rating' => 4.7, 'rcount' => 74, 'days' => 'Sat, Sun, Tue, Thu', 'time' => '05:00 PM - 08:30 PM', 'email' => 'dr.monir@medcore.local', 'phone' => '01712-300116'],
            ['uid' => 'DR-000017', 'bmdc' => 'BMDC-A-20117', 'name' => 'Dr. Farzana Yasmin', 'spec' => 'Pediatrics', 'qual' => 'MBBS, DCH, FCPS (Pediatrics)', 'desig' => 'Child Specialist', 'exp' => 8, 'fee' => 700, 'rating' => 4.8, 'rcount' => 91, 'days' => 'Sat, Mon, Wed', 'time' => '04:00 PM - 08:00 PM', 'email' => 'dr.farzana@medcore.local', 'phone' => '01712-300117'],
        ],
    ],
    [
        'hospital' => [
            'uid' => 'HOSP-000011', 'name' => 'Rangpur Prime Medical Hospital', 'type' => 'SPECIALIZED',
            'reg' => 'DGHS-RNG-2024-011', 'address' => 'Dhap Jail Road, Rangpur',
            'city' => 'Rangpur', 'district' => 'Rangpur', 'phone' => '01711-200111',
            'email' => 'admin@rangpurprime.medcore.local', 'website' => 'https://rangpurprime.medcore.local',
        ],
        'doctors' => [
            ['uid' => 'DR-000018', 'bmdc' => 'BMDC-A-20118', 'name' => 'Dr. Mizanur Rahman', 'spec' => 'Orthopedics', 'qual' => 'MBBS, MS (Orthopedics)', 'desig' => 'Senior Consultant', 'exp' => 12, 'fee' => 900, 'rating' => 4.8, 'rcount' => 103, 'days' => 'Sat, Sun, Tue, Thu', 'time' => '05:00 PM - 09:00 PM', 'email' => 'dr.mizanur@medcore.local', 'phone' => '01712-300118'],
            ['uid' => 'DR-000019', 'bmdc' => 'BMDC-A-20119', 'name' => 'Dr. Sabina Yeasmin', 'spec' => 'Ophthalmology', 'qual' => 'MBBS, DO, FCPS (Eye)', 'desig' => 'Eye Specialist & Surgeon', 'exp' => 9, 'fee' => 750, 'rating' => 4.7, 'rcount' => 67, 'days' => 'Sat, Mon, Wed', 'time' => '03:30 PM - 07:30 PM', 'email' => 'dr.sabina@medcore.local', 'phone' => '01712-300119'],
        ],
    ],
    [
        'hospital' => [
            'uid' => 'HOSP-000012', 'name' => 'Brahmaputra General Hospital', 'type' => 'GENERAL',
            'reg' => 'DGHS-MYM-2024-012', 'address' => '18 Charpara Medical Gate, Mymensingh',
            'city' => 'Mymensingh', 'district' => 'Mymensingh', 'phone' => '01711-200112',
            'email' => 'admin@brahmaputra.medcore.local', 'website' => 'https://brahmaputra.medcore.local',
        ],
        'doctors' => [
            ['uid' => 'DR-000020', 'bmdc' => 'BMDC-A-20120', 'name' => 'Dr. Zakir Hossain', 'spec' => 'Internal Medicine', 'qual' => 'MBBS, FCPS (Medicine)', 'desig' => 'Senior Consultant', 'exp' => 14, 'fee' => 900, 'rating' => 4.9, 'rcount' => 155, 'days' => 'Sat, Sun, Tue, Wed', 'time' => '05:00 PM - 09:00 PM', 'email' => 'dr.zakir@medcore.local', 'phone' => '01712-300120'],
            ['uid' => 'DR-000021', 'bmdc' => 'BMDC-A-20121', 'name' => 'Dr. Roksana Parvin', 'spec' => 'ENT', 'qual' => 'MBBS, DLO, FCPS (ENT)', 'desig' => 'ENT Specialist', 'exp' => 7, 'fee' => 700, 'rating' => 4.6, 'rcount' => 52, 'days' => 'Sun, Tue, Thu', 'time' => '04:00 PM - 08:00 PM', 'email' => 'dr.roksana@medcore.local', 'phone' => '01712-300121'],
        ],
    ],
    [
        'hospital' => [
            'uid' => 'HOSP-000013', 'name' => 'Cumilla Central Medical Center', 'type' => 'GENERAL',
            'reg' => 'DGHS-CML-2024-013', 'address' => 'Kandirpar Station Road, Cumilla',
            'city' => 'Cumilla', 'district' => 'Cumilla', 'phone' => '01711-200113',
            'email' => 'admin@cumillacentral.medcore.local', 'website' => 'https://cumillacentral.medcore.local',
        ],
        'doctors' => [
            ['uid' => 'DR-000022', 'bmdc' => 'BMDC-A-20122', 'name' => 'Dr. Shafiqul Alam', 'spec' => 'Cardiology', 'qual' => 'MBBS, MD (Cardiology)', 'desig' => 'Consultant Cardiologist', 'exp' => 10, 'fee' => 950, 'rating' => 4.8, 'rcount' => 98, 'days' => 'Sat, Mon, Wed, Thu', 'time' => '05:00 PM - 08:30 PM', 'email' => 'dr.shafiqul@medcore.local', 'phone' => '01712-300122'],
            ['uid' => 'DR-000023', 'bmdc' => 'BMDC-A-20123', 'name' => 'Dr. Afroza Khatun', 'spec' => 'Gynecology & Obstetrics', 'qual' => 'MBBS, FCPS (Obs & Gynae)', 'desig' => 'Consultant', 'exp' => 8, 'fee' => 800, 'rating' => 4.7, 'rcount' => 79, 'days' => 'Sat, Sun, Tue', 'time' => '04:00 PM - 08:00 PM', 'email' => 'dr.afroza@medcore.local', 'phone' => '01712-300123'],
        ],
    ],
    [
        'hospital' => [
            'uid' => 'HOSP-000014', 'name' => 'Sea View General Hospital', 'type' => 'GENERAL',
            'reg' => 'DGHS-CXB-2024-014', 'address' => 'Kolatoli Main Road, Cox\'s Bazar',
            'city' => 'Cox\'s Bazar', 'district' => 'Cox\'s Bazar', 'phone' => '01711-200114',
            'email' => 'admin@seaviewcxb.medcore.local', 'website' => 'https://seaviewcxb.medcore.local',
        ],
        'doctors' => [
            ['uid' => 'DR-000024', 'bmdc' => 'BMDC-A-20124', 'name' => 'Dr. Saifuddin Ahmed', 'spec' => 'Internal Medicine', 'qual' => 'MBBS, FCPS (Medicine)', 'desig' => 'Senior Consultant', 'exp' => 9, 'fee' => 800, 'rating' => 4.8, 'rcount' => 82, 'days' => 'Sat, Sun, Tue, Thu', 'time' => '05:00 PM - 08:30 PM', 'email' => 'dr.saifuddin@medcore.local', 'phone' => '01712-300124'],
        ],
    ],
    [
        'hospital' => [
            'uid' => 'HOSP-000015', 'name' => 'Bogura Square Diagnostic & Hospital', 'type' => 'SPECIALIZED',
            'reg' => 'DGHS-BGR-2024-015', 'address' => 'Sherpur Road, Satmatha, Bogura',
            'city' => 'Bogura', 'district' => 'Bogura', 'phone' => '01711-200115',
            'email' => 'admin@bogurasquare.medcore.local', 'website' => 'https://bogurasquare.medcore.local',
        ],
        'doctors' => [
            ['uid' => 'DR-000025', 'bmdc' => 'BMDC-A-20125', 'name' => 'Dr. Habibur Rahman', 'spec' => 'Gastroenterology', 'qual' => 'MBBS, MD (Gastroenterology)', 'desig' => 'Consultant', 'exp' => 11, 'fee' => 850, 'rating' => 4.8, 'rcount' => 94, 'days' => 'Sat, Mon, Wed, Thu', 'time' => '05:00 PM - 08:30 PM', 'email' => 'dr.habibur@medcore.local', 'phone' => '01712-300125'],
            ['uid' => 'DR-000026', 'bmdc' => 'BMDC-A-20126', 'name' => 'Dr. Jannatul Ferdous', 'spec' => 'Pediatrics', 'qual' => 'MBBS, MD (Pediatrics)', 'desig' => 'Child Specialist', 'exp' => 6, 'fee' => 700, 'rating' => 4.7, 'rcount' => 61, 'days' => 'Sun, Tue, Thu', 'time' => '04:00 PM - 08:00 PM', 'email' => 'dr.jannatul@medcore.local', 'phone' => '01712-300126'],
        ],
    ],
    [
        'hospital' => [
            'uid' => 'HOSP-000016', 'name' => 'Gazipur Metro Care Hospital', 'type' => 'GENERAL',
            'reg' => 'DGHS-GZP-2024-016', 'address' => 'Chandana Chowrasta, Joydebpur, Gazipur',
            'city' => 'Gazipur', 'district' => 'Gazipur', 'phone' => '01711-200116',
            'email' => 'admin@gazipurmetro.medcore.local', 'website' => 'https://gazipurmetro.medcore.local',
        ],
        'doctors' => [
            ['uid' => 'DR-000027', 'bmdc' => 'BMDC-A-20127', 'name' => 'Dr. Kamruzzaman', 'spec' => 'Orthopedics', 'qual' => 'MBBS, MS (Orthopedics)', 'desig' => 'Consultant Ortho Surgeon', 'exp' => 10, 'fee' => 900, 'rating' => 4.8, 'rcount' => 88, 'days' => 'Sat, Sun, Tue, Thu', 'time' => '05:00 PM - 09:00 PM', 'email' => 'dr.kamruzzaman@medcore.local', 'phone' => '01712-300127'],
        ],
    ],
    [
        'hospital' => [
            'uid' => 'HOSP-000017', 'name' => 'Shitalakshya Specialized Hospital', 'type' => 'SPECIALIZED',
            'reg' => 'DGHS-NRG-2024-017', 'address' => 'Bangabandhu Road, Chashara, Narayanganj',
            'city' => 'Narayanganj', 'district' => 'Narayanganj', 'phone' => '01711-200117',
            'email' => 'admin@shitalakshya.medcore.local', 'website' => 'https://shitalakshya.medcore.local',
        ],
        'doctors' => [
            ['uid' => 'DR-000028', 'bmdc' => 'BMDC-A-20128', 'name' => 'Dr. Anisur Rahman', 'spec' => 'Cardiology', 'qual' => 'MBBS, MD (Cardiology)', 'desig' => 'Senior Consultant', 'exp' => 12, 'fee' => 1000, 'rating' => 4.9, 'rcount' => 127, 'days' => 'Sat, Mon, Wed, Thu', 'time' => '05:00 PM - 09:00 PM', 'email' => 'dr.anisur@medcore.local', 'phone' => '01712-300128'],
        ],
    ],
    [
        'hospital' => [
            'uid' => 'HOSP-000018', 'name' => 'Jashore Queens Hospital', 'type' => 'GENERAL',
            'reg' => 'DGHS-JSR-2024-018', 'address' => '42 Jail Road, Ghope, Jashore',
            'city' => 'Jashore', 'district' => 'Jashore', 'phone' => '01711-200118',
            'email' => 'admin@jashorequeens.medcore.local', 'website' => 'https://jashorequeens.medcore.local',
        ],
        'doctors' => [
            ['uid' => 'DR-000029', 'bmdc' => 'BMDC-A-20129', 'name' => 'Dr. Delwar Hossain', 'spec' => 'Neurology', 'qual' => 'MBBS, MD (Neurology)', 'desig' => 'Consultant Neurologist', 'exp' => 9, 'fee' => 850, 'rating' => 4.7, 'rcount' => 73, 'days' => 'Sat, Sun, Tue, Thu', 'time' => '05:00 PM - 08:30 PM', 'email' => 'dr.delwar@medcore.local', 'phone' => '01712-300129'],
        ],
    ],
    [
        'hospital' => [
            'uid' => 'HOSP-000019', 'name' => 'Dinajpur Medicare Hospital', 'type' => 'GENERAL',
            'reg' => 'DGHS-DNJ-2024-019', 'address' => 'Munshipara Hospital Road, Dinajpur',
            'city' => 'Dinajpur', 'district' => 'Dinajpur', 'phone' => '01711-200119',
            'email' => 'admin@dinajpurmedicare.medcore.local', 'website' => 'https://dinajpurmedicare.medcore.local',
        ],
        'doctors' => [
            ['uid' => 'DR-000030', 'bmdc' => 'BMDC-A-20130', 'name' => 'Dr. Abdul Matin', 'spec' => 'Internal Medicine', 'qual' => 'MBBS, FCPS (Medicine)', 'desig' => 'Senior Consultant', 'exp' => 13, 'fee' => 800, 'rating' => 4.8, 'rcount' => 116, 'days' => 'Sat, Mon, Wed, Thu', 'time' => '04:30 PM - 08:30 PM', 'email' => 'dr.matin@medcore.local', 'phone' => '01712-300130'],
        ],
    ],
    [
        'hospital' => [
            'uid' => 'HOSP-000020', 'name' => 'Noakhali Prime Care Hospital', 'type' => 'GENERAL',
            'reg' => 'DGHS-NKH-2024-020', 'address' => 'Maijdee Court Main Road, Noakhali',
            'city' => 'Noakhali', 'district' => 'Noakhali', 'phone' => '01711-200120',
            'email' => 'admin@noakhaliprime.medcore.local', 'website' => 'https://noakhaliprime.medcore.local',
        ],
        'doctors' => [
            ['uid' => 'DR-000031', 'bmdc' => 'BMDC-A-20131', 'name' => 'Dr. Ferdousi Begum', 'spec' => 'Gynecology & Obstetrics', 'qual' => 'MBBS, FCPS (Obs & Gynae)', 'desig' => 'Consultant', 'exp' => 9, 'fee' => 750, 'rating' => 4.8, 'rcount' => 85, 'days' => 'Sat, Sun, Tue, Thu', 'time' => '04:00 PM - 08:00 PM', 'email' => 'dr.ferdousi@medcore.local', 'phone' => '01712-300131'],
        ],
    ],
];

$addedHospitals = 0;
$addedDoctors = 0;

$db->beginTransaction();
try {
    foreach ($plan as $entry) {
        $h = $entry['hospital'];

        // Check or insert hospital
        $stmtFindH = $db->prepare('SELECT id FROM hospitals WHERE hospital_uid = ? LIMIT 1');
        $stmtFindH->execute([$h['uid']]);
        $hospitalId = (int)$stmtFindH->fetchColumn();

        if ($hospitalId === 0) {
            // Create hospital admin user
            $stmtFindU = $db->prepare('SELECT id FROM users WHERE email = ? LIMIT 1');
            $stmtFindU->execute([$h['email']]);
            $hUserId = (int)$stmtFindU->fetchColumn();
            if ($hUserId === 0) {
                $db->prepare('INSERT INTO users (role, email, phone, password_hash, status, email_verified, phone_verified, created_at, updated_at) VALUES (?, ?, ?, ?, ?, 1, 1, ?, ?)')
                    ->execute(['HOSPITAL_ADMIN', $h['email'], $h['phone'], $demoPassHash, 'ACTIVE', $now, $now]);
                $hUserId = (int)$db->lastInsertId();
            }

            $db->prepare('
                INSERT INTO hospitals
                    (user_id, hospital_uid, name, registration_number, type, address, city, district, phone, email, website, verification_status, verified_by, verified_at, created_at, updated_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?, ?)
            ')->execute([
                $hUserId, $h['uid'], $h['name'], $h['reg'], $h['type'],
                $h['address'], $h['city'], $h['district'], $h['phone'], $h['email'], $h['website'],
                'VERIFIED', $now, $now, $now
            ]);
            $hospitalId = (int)$db->lastInsertId();
            $addedHospitals++;
        }

        foreach ($entry['doctors'] as $d) {
            // Ensure department exists for this hospital
            $stmtFindDept = $db->prepare('SELECT id FROM departments WHERE hospital_id = ? AND name = ? LIMIT 1');
            $stmtFindDept->execute([$hospitalId, $d['spec']]);
            $deptId = (int)$stmtFindDept->fetchColumn();
            if ($deptId === 0) {
                $db->prepare('INSERT INTO departments (hospital_id, name, description, status, created_at) VALUES (?, ?, ?, ?, ?)')
                    ->execute([$hospitalId, $d['spec'], $d['spec'] . ' Department', 'ACTIVE', $now]);
                $deptId = (int)$db->lastInsertId();
            }

            // Check or insert doctor
            $stmtFindD = $db->prepare('SELECT id FROM doctors WHERE doctor_uid = ? LIMIT 1');
            $stmtFindD->execute([$d['uid']]);
            $doctorId = (int)$stmtFindD->fetchColumn();

            if ($doctorId === 0) {
                $stmtFindDU = $db->prepare('SELECT id FROM users WHERE email = ? LIMIT 1');
                $stmtFindDU->execute([$d['email']]);
                $dUserId = (int)$stmtFindDU->fetchColumn();
                if ($dUserId === 0) {
                    $db->prepare('INSERT INTO users (role, email, phone, password_hash, status, email_verified, phone_verified, created_at, updated_at) VALUES (?, ?, ?, ?, ?, 1, 1, ?, ?)')
                        ->execute(['DOCTOR', $d['email'], $d['phone'], $demoPassHash, 'ACTIVE', $now, $now]);
                    $dUserId = (int)$db->lastInsertId();
                }

                $db->prepare('
                    INSERT INTO doctors
                        (user_id, doctor_uid, medical_registration_id, full_name, specialization, qualification, designation, experience_years, verification_status, verified_by, verified_at, created_at, updated_at, rating_score, rating_count, consultation_fee, available_days, available_time, is_top_rated)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ')->execute([
                    $dUserId, $d['uid'], $d['bmdc'], $d['name'], $d['spec'], $d['qual'], $d['desig'],
                    $d['exp'], 'VERIFIED', $now, $now, $now,
                    $d['rating'], $d['rcount'], $d['fee'], $d['days'], $d['time'], ($d['rating'] >= 4.8 ? 1 : 0)
                ]);
                $doctorId = (int)$db->lastInsertId();
                $addedDoctors++;
            }

            // Link doctor to hospital (approved)
            $stmtFindDH = $db->prepare('SELECT id FROM doctor_hospitals WHERE doctor_id = ? AND hospital_id = ? LIMIT 1');
            $stmtFindDH->execute([$doctorId, $hospitalId]);
            if (!(int)$stmtFindDH->fetchColumn()) {
                $db->prepare('
                    INSERT INTO doctor_hospitals
                        (doctor_id, hospital_id, department_id, designation, employment_type, status, joined_at, approved_by, approved_at, created_at, updated_at)
                    VALUES (?, ?, ?, ?, ?, ?, ?, 1, ?, ?, ?)
                ')->execute([
                    $doctorId, $hospitalId, $deptId, $d['desig'], 'FULL_TIME', 'APPROVED',
                    date('Y-m-d'), $now, $now, $now
                ]);
            }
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

// Sync runtime SQLite copy in temp dir so localhost immediately sees the new data
$tmpDb = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'medcore.sqlite';
if (!$live && @copy($sqlitePath, $tmpDb)) {
    echo "Synced runtime SQLite: {$tmpDb}\n";
}

$totalH = (int)$db->query("SELECT COUNT(*) FROM hospitals WHERE verification_status = 'VERIFIED'")->fetchColumn();
$totalD = (int)$db->query("SELECT COUNT(*) FROM doctors WHERE verification_status = 'VERIFIED'")->fetchColumn();
$totalDist = (int)$db->query("SELECT COUNT(DISTINCT district) FROM hospitals WHERE verification_status = 'VERIFIED'")->fetchColumn();

echo "Added hospitals: {$addedHospitals} (Total verified: {$totalH})\n";
echo "Added doctors: {$addedDoctors} (Total verified: {$totalD})\n";
echo "Districts with verified hospitals: {$totalDist}\n";
