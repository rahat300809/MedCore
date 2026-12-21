<?php
/**
 * MedCore Groq + RAG Chatbot API Endpoint
 * Supports:
 * - GET: Real-time auth status check (session + cross-Lambda HMAC cookie)
 * - POST (chat): RAG-grounded triage, EHR Q&A, doctor search & enriched booking cards
 * - POST (quick_login): Instant patient login inside chat widget without losing context
 * - POST (confirm_booking): 1-click appointment serial booking right inside chat
 */

if (file_exists(__DIR__ . '/../app/middleware/AuthMiddleware.php')) {
    require_once __DIR__ . '/../app/middleware/AuthMiddleware.php';
    require_once __DIR__ . '/../app/services/ChatbotService.php';
    require_once __DIR__ . '/../app/services/AuditService.php';
} else {
    require_once __DIR__ . '/../../app/middleware/AuthMiddleware.php';
    require_once __DIR__ . '/../../app/services/ChatbotService.php';
    require_once __DIR__ . '/../../app/services/AuditService.php';
}

initSession();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

$role        = $_SESSION['role'] ?? null;
$isLoggedIn  = isset($_SESSION['user_id']) && $role === 'PATIENT';
$patientName = $_SESSION['name'] ?? null;
$patientUid  = $_SESSION['patient_uid'] ?? null;
$patientId   = isset($_SESSION['patient_id']) ? (int)$_SESSION['patient_id'] : null;

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    echo json_encode([
        'success'      => true,
        'is_logged_in' => $isLoggedIn,
        'role'         => $role,
        'patient_name' => $isLoggedIn ? $patientName : ($role ? $patientName : null),
        'patient_uid'  => $isLoggedIn ? $patientUid : null,
        'patient_id'   => $isLoggedIn ? $patientId : null
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'message' => 'Only GET or POST requests are supported.']);
    exit;
}

$rawBody   = file_get_contents('php://input');
$inputData = json_decode($rawBody, true) ?: $_POST;
$action    = $inputData['action'] ?? 'chat';

// 1. Instant In-Chat Patient Login
if ($action === 'quick_login') {
    $loginId  = trim((string)($inputData['login_identifier'] ?? $inputData['email'] ?? ''));
    $password = (string)($inputData['password'] ?? '');

    if ($loginId === '' || $password === '') {
        echo json_encode(['success' => false, 'message' => 'ইমেইল/Patient ID এবং পাসওয়ার্ড দিন।']);
        exit;
    }

    try {
        $db = getDB();
        $stmt = $db->prepare("
            SELECT u.*, p.id AS p_id, p.full_name, p.patient_uid
            FROM users u
            JOIN patients p ON p.user_id = u.id
            WHERE u.role = 'PATIENT' AND (u.email = ? OR p.patient_uid = ? OR u.phone = ?)
            LIMIT 1
        ");
        $stmt->execute([$loginId, strtoupper($loginId), $loginId]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$user || !password_verify($password, $user['password_hash'])) {
            echo json_encode(['success' => false, 'message' => 'ভুল ইমেইল/UID অথবা পাসওয়ার্ড। Demo হিসেবে rahat@example.com / Demo123! ব্যবহার করতে পারেন।']);
            exit;
        }
        if (in_array($user['status'], ['SUSPENDED', 'BLOCKED'], true)) {
            echo json_encode(['success' => false, 'message' => 'আপনার অ্যাকাউন্ট সাময়িকভাবে স্থগিত রয়েছে।']);
            exit;
        }

        $db->prepare("UPDATE users SET last_login_at = NOW() WHERE id = ?")->execute([$user['id']]);
        if (session_status() === PHP_SESSION_ACTIVE) {
            @session_regenerate_id(true);
        }
        $_SESSION['user_id']     = (int)$user['id'];
        $_SESSION['role']        = 'PATIENT';
        $_SESSION['patient_id']  = (int)$user['p_id'];
        $_SESSION['name']        = $user['full_name'];
        $_SESSION['patient_uid'] = $user['patient_uid'];
        $_SESSION['email']       = $user['email'];
        mc_persist_auth_cookie();

        AuditService::log(AuditService::LOGIN, [
            'user_id'    => (int)$user['id'],
            'patient_id' => (int)$user['p_id'],
            'metadata'   => ['method' => 'chatbot_quick_login']
        ]);

        echo json_encode([
            'success'      => true,
            'is_logged_in' => true,
            'role'         => 'PATIENT',
            'patient_name' => $user['full_name'],
            'patient_uid'  => $user['patient_uid'],
            'patient_id'   => (int)$user['p_id']
        ], JSON_UNESCAPED_UNICODE);
    } catch (\Throwable $e) {
        echo json_encode(['success' => false, 'message' => 'লগইন প্রক্রিয়ায় ত্রুটি হয়েছে। অনুগ্রহ করে মূল লগইন পেজ ব্যবহার করুন।']);
    }
    exit;
}

// 2. Direct 1-Click In-Chat Appointment Booking
if ($action === 'confirm_booking') {
    if (!$isLoggedIn || !$patientId) {
        echo json_encode([
            'success' => false,
            'requires_login' => true,
            'message' => 'সিরিয়াল বুক করতে নাগরিক অ্যাকাউন্টে লগইন প্রয়োজন।'
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $doctorId    = (int)($inputData['doctor_id'] ?? 0);
    $hospitalId  = (int)($inputData['hospital_id'] ?? 0);
    $dateInput   = trim((string)($inputData['appointment_date'] ?? date('Y-m-d')));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateInput) || $dateInput < date('Y-m-d')) {
        $dateInput = date('Y-m-d');
    }
    $timeSlot    = trim((string)($inputData['time_slot'] ?? 'Evening (05:00 PM - 08:30 PM)'));
    $priority    = in_array($inputData['priority'] ?? '', ['ROUTINE', 'URGENT', 'EMERGENCY'], true) ? $inputData['priority'] : 'ROUTINE';
    $problemDesc = trim((string)($inputData['problem_description'] ?? 'Booked via MedCore RAG AI Assistant'));

    if ($doctorId <= 0) {
        echo json_encode(['success' => false, 'message' => 'Invalid doctor selection.']);
        exit;
    }

    try {
        $db = getDB();
        $sqlDoc = "
            SELECT d.*, h.id AS real_hospital_id, h.name AS hospital_name, dh.department_id AS dh_dept
            FROM doctors d
            JOIN doctor_hospitals dh ON dh.doctor_id = d.id AND dh.status = 'APPROVED'
            JOIN hospitals h ON h.id = dh.hospital_id
            WHERE d.id = ? " . ($hospitalId > 0 ? "AND dh.hospital_id = ? " : "") . "
            LIMIT 1
        ";
        $stmtDoc = $db->prepare($sqlDoc);
        $stmtDoc->execute($hospitalId > 0 ? [$doctorId, $hospitalId] : [$doctorId]);
        $doc = $stmtDoc->fetch(PDO::FETCH_ASSOC);

        if (!$doc) {
            echo json_encode(['success' => false, 'message' => 'ডাক্তার বা হাসপাতাল তথ্য পাওয়া যায়নি।']);
            exit;
        }

        $realHospitalId = (int)$doc['real_hospital_id'];
        $departmentId   = !empty($doc['dh_dept']) ? (int)$doc['dh_dept'] : null;
        $fee            = (float)($doc['consultation_fee'] ?? 800.0);

        $stmtSerial = $db->prepare("
            SELECT COALESCE(MAX(serial_number), 0) + 1
            FROM appointments
            WHERE doctor_id = ? AND hospital_id = ? AND appointment_date = ?
        ");
        $stmtSerial->execute([$doctorId, $realHospitalId, $dateInput]);
        $serialNumber = (int)$stmtSerial->fetchColumn();
        $aptUid = 'APT-' . date('Ymd', strtotime($dateInput)) . '-' . strtoupper(substr(uniqid(), -4));

        $db->beginTransaction();
        $stmtIns = $db->prepare("
            INSERT INTO appointments
                (appointment_uid, serial_number, patient_id, doctor_id, hospital_id, department_id,
                 appointment_date, time_slot, priority, problem_description, consultation_fee, payment_status, status)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'UNPAID', 'CONFIRMED')
        ");
        $stmtIns->execute([
            $aptUid, $serialNumber, $patientId, $doctorId, $realHospitalId, $departmentId,
            $dateInput, $timeSlot, $priority, $problemDesc, $fee
        ]);
        $aptId = $db->lastInsertId();

        $db->prepare("
            INSERT INTO notifications (user_id, type, title, message, reference_type, reference_id, action_url)
            SELECT u.id, 'APPOINTMENT_CONFIRMED', 'Doctor Serial Confirmed (AI Assistant)',
                   CONCAT('Serial #', ?, ' confirmed with ', ?, ' at ', ?, ' on ', ?),
                   'appointment', ?, ?
            FROM patients p JOIN users u ON u.id = p.user_id
            WHERE p.id = ?
        ")->execute([
            $serialNumber, $doc['full_name'], $doc['hospital_name'], date('d M Y', strtotime($dateInput)),
            $aptId, APP_URL . '/patient/appointments.php',
            $patientId
        ]);

        AuditService::log('BOOK_APPOINTMENT', [
            'user_id'     => $_SESSION['user_id'],
            'patient_id'  => $patientId,
            'doctor_id'   => $doctorId,
            'hospital_id' => $realHospitalId,
            'metadata'    => ['uid' => $aptUid, 'serial' => $serialNumber, 'date' => $dateInput, 'via' => 'rag_chatbot']
        ]);

        $db->commit();

        echo json_encode([
            'success' => true,
            'message' => 'Appointment serial booked successfully!',
            'appointment' => [
                'uid'            => $aptUid,
                'serial_number'  => $serialNumber,
                'doctor_name'    => $doc['full_name'],
                'specialization' => $doc['specialization'],
                'hospital_name'  => $doc['hospital_name'],
                'date'           => date('l, d M Y', strtotime($dateInput)),
                'time_slot'      => $timeSlot,
                'priority'       => $priority,
                'fee'            => $fee,
                'patient_name'   => $patientName,
                'patient_uid'    => $patientUid,
                'appointments_url' => APP_URL . '/patient/appointments.php'
            ]
        ], JSON_UNESCAPED_UNICODE);
    } catch (\Throwable $e) {
        if (isset($db) && $db->inTransaction()) {
            $db->rollBack();
        }
        echo json_encode(['success' => false, 'message' => 'বুকিং সম্পন্ন করতে সমস্যা হয়েছে: ' . $e->getMessage()]);
    }
    exit;
}

// 3. Default RAG AI Chat Flow
$messages      = $inputData['messages'] ?? [];
$singleMessage = trim((string)($inputData['message'] ?? ''));

if (empty($messages) && $singleMessage !== '') {
    $messages = [['role' => 'user', 'content' => $singleMessage]];
}

if (empty($messages)) {
    echo json_encode(['success' => false, 'message' => 'No message content provided.']);
    exit;
}

$userContext = [
    'is_logged_in' => $isLoggedIn,
    'name'         => $patientName,
    'patient_uid'  => $patientUid,
    'patient_id'   => $patientId
];

$response = ChatbotService::chat($messages, $userContext);

if (!$response['success']) {
    echo json_encode([
        'success' => false,
        'message' => $response['message'] ?? 'Unable to connect to AI assistant. Please try again.'
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$replyText = $response['reply'];

// Parse [BOOK_DOCTOR: doc_id, hosp_id, doc_name] tags & enrich from DB
$actionCards = [];
if (preg_match_all('/\[BOOK_DOCTOR:\s*(\d+),\s*(\d+),\s*([^\]]+)\]/i', $replyText, $matches, PREG_SET_ORDER)) {
    foreach ($matches as $m) {
        $docId   = (int)$m[1];
        $hospId  = (int)$m[2];
        $docName = trim($m[3]);
        $details = ChatbotService::getDoctorCardDetails($docId, $hospId);

        $actionCards[] = [
            'type'           => 'doctor_booking',
            'doctor_id'      => $docId,
            'hospital_id'    => $details['hospital_id'] ?? $hospId,
            'doctor_name'    => $details['doctor_name'] ?? $docName,
            'specialization' => $details['specialization'] ?? 'Specialist Physician',
            'hospital_name'  => $details['hospital_name'] ?? 'Accredited Hospital',
            'fee'            => $details['fee'] ?? 800,
            'rating'         => $details['rating'] ?? '4.8',
            'is_logged_in'   => $isLoggedIn,
            'booking_url'    => APP_URL . "/book-doctor.php?doctor_id={$docId}&hospital=" . ($details['hospital_id'] ?? $hospId),
            'login_url'      => APP_URL . "/patient/login.php?redirect=" . urlencode("/book-doctor.php?doctor_id={$docId}&hospital=" . ($details['hospital_id'] ?? $hospId)),
            'register_url'   => APP_URL . "/patient/register.php"
        ];
    }
    $replyText = preg_replace('/\[BOOK_DOCTOR:\s*\d+,\s*\d+,\s*[^\]]+\]/i', '', $replyText);
}
// Strip any leaked internal RAG/KB/DOC citation markers from user-facing prose
$replyText = preg_replace('/\[(?:RAG|KB|DOC|EHR)-[A-Z0-9\-]+\]/i', '', $replyText);
$replyText = trim(preg_replace('/\s{2,}/', ' ', str_replace(" \n", "\n", $replyText)));

echo json_encode([
    'success'      => true,
    'reply'        => $replyText,
    'is_logged_in' => $isLoggedIn,
    'role'         => $role,
    'patient_name' => $patientName,
    'patient_uid'  => $patientUid,
    'action_cards' => $actionCards,
    'rag_sources'  => $response['rag_sources'] ?? []
], JSON_UNESCAPED_UNICODE);
