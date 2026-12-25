<?php
require_once __DIR__ . '/../app/config/app.php';
require_once __DIR__ . '/../app/config/database.php';
require_once __DIR__ . '/../app/middleware/AuthMiddleware.php';
require_once __DIR__ . '/../app/services/AuditService.php';

initSession();

$db = getDB();

// Handle AJAX or POST Booking Submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'book_appointment') {
    header('Content-Type: application/json; charset=utf-8');

    // 1. Patient Authentication check
    $isLoggedIn = isset($_SESSION['user_id']) && isset($_SESSION['role']) && $_SESSION['role'] === 'PATIENT';
    $patientId = (int)($_SESSION['patient_id'] ?? 0);

    if (!$isLoggedIn) {
        $loginId = trim($_POST['login_identifier'] ?? '');
        $password = $_POST['login_password'] ?? '';

        if (empty($loginId) || empty($password)) {
            echo json_encode([
                'success' => false,
                'message' => 'Please provide your Patient Email or MedCore ID and password to confirm booking.'
            ]);
            exit;
        }

        // Authenticate patient
        $stmtUser = $db->prepare("
            SELECT u.*, p.id AS p_id, p.full_name, p.patient_uid, u.phone AS p_phone
            FROM users u
            JOIN patients p ON p.user_id = u.id
            WHERE u.role = 'PATIENT' AND (u.email = ? OR p.patient_uid = ? OR u.phone = ?)
            LIMIT 1
        ");
        $stmtUser->execute([$loginId, $loginId, $loginId]);
        $patientUser = $stmtUser->fetch();

        if (!$patientUser || !password_verify($password, $patientUser['password_hash'])) {
            echo json_encode([
                'success' => false,
                'message' => 'Invalid patient credentials. Please check your Email/ID and password.'
            ]);
            exit;
        }

        if (in_array($patientUser['status'], ['SUSPENDED', 'BLOCKED'], true)) {
            echo json_encode(['success' => false, 'message' => 'This account is suspended. Please contact support.']);
            exit;
        }

        // Log the patient in
        session_regenerate_id(true);
        $_SESSION['user_id']     = (int)$patientUser['id'];
        $_SESSION['role']        = 'PATIENT';
        $_SESSION['patient_id']  = (int)$patientUser['p_id'];
        $_SESSION['name']        = $patientUser['full_name'];
        $_SESSION['patient_uid'] = $patientUser['patient_uid'];
        $_SESSION['email']       = $patientUser['email'];
        mc_persist_auth_cookie();

        $patientId = (int)$patientUser['p_id'];
    }

    // 2. Validate booking inputs
    $doctorId       = (int)($_POST['doctor_id'] ?? 0);
    $hospitalId     = (int)($_POST['hospital_id'] ?? 0);
    $departmentId   = !empty($_POST['department_id']) ? (int)$_POST['department_id'] : null;
    $dateInput      = trim($_POST['appointment_date'] ?? date('Y-m-d'));
    $timeSlot       = trim($_POST['time_slot'] ?? 'Evening (05:00 PM - 08:30 PM)');
    $priority       = in_array($_POST['priority'] ?? '', ['ROUTINE','URGENT','EMERGENCY']) ? $_POST['priority'] : 'ROUTINE';
    $problemDesc    = trim($_POST['problem_description'] ?? '');

    $parsedDate = DateTime::createFromFormat('!Y-m-d', $dateInput);
    if (!$parsedDate || $parsedDate->format('Y-m-d') !== $dateInput || $dateInput < date('Y-m-d')) {
        echo json_encode(['success' => false, 'message' => 'Please choose today or a future date for your appointment.']);
        exit;
    }

    if ($doctorId <= 0 || $hospitalId <= 0) {
        echo json_encode(['success' => false, 'message' => 'Invalid doctor or hospital selection.']);
        exit;
    }

    // Verify doctor and hospital
    $stmtDoc = $db->prepare("
        SELECT d.*, h.name AS hospital_name, dh.department_id AS dh_dept
        FROM doctors d
        JOIN doctor_hospitals dh ON dh.doctor_id = d.id AND dh.hospital_id = ?
        JOIN hospitals h ON h.id = dh.hospital_id
        WHERE d.id = ? AND dh.status = 'APPROVED'
        LIMIT 1
    ");
    $stmtDoc->execute([$hospitalId, $doctorId]);
    $doc = $stmtDoc->fetch();

    if (!$doc) {
        echo json_encode(['success' => false, 'message' => 'Doctor is not currently affiliated with this hospital.']);
        exit;
    }

    if (!$departmentId && !empty($doc['dh_dept'])) {
        $departmentId = (int)$doc['dh_dept'];
    }

    $fee = (float)($doc['consultation_fee'] ?? 800.0);

    // Compute next serial number for this doctor and date
    $stmtSerial = $db->prepare("
        SELECT COALESCE(MAX(serial_number), 0) + 1
        FROM appointments
        WHERE doctor_id = ? AND hospital_id = ? AND appointment_date = ?
    ");
    $stmtSerial->execute([$doctorId, $hospitalId, $dateInput]);
    $serialNumber = (int)$stmtSerial->fetchColumn();

    // Generate appointment UID
    $aptUid = 'APT-' . date('Ymd', strtotime($dateInput)) . '-' . strtoupper(substr(uniqid(), -4));

    try {
        $db->beginTransaction();

        $stmtIns = $db->prepare("
            INSERT INTO appointments
                (appointment_uid, serial_number, patient_id, doctor_id, hospital_id, department_id,
                 appointment_date, time_slot, priority, problem_description, consultation_fee, payment_status, status)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'UNPAID', 'CONFIRMED')
        ");
        $stmtIns->execute([
            $aptUid, $serialNumber, $patientId, $doctorId, $hospitalId, $departmentId,
            $dateInput, $timeSlot, $priority, $problemDesc, $fee
        ]);
        $aptId = $db->lastInsertId();

        // Create notification for patient
        $db->prepare("
            INSERT INTO notifications (user_id, type, title, message, reference_type, reference_id, action_url)
            SELECT u.id, 'APPOINTMENT_CONFIRMED', 'Doctor Serial Confirmed',
                   CONCAT('Serial #', ?, ' confirmed with ', ?, ' at ', ?, ' on ', ?),
                   'appointment', ?, ?
            FROM patients p JOIN users u ON u.id = p.user_id
            WHERE p.id = ?
        ")->execute([
            $serialNumber, mc_dr($doc['full_name']), $doc['hospital_name'], date('d M Y', strtotime($dateInput)),
            $aptId, APP_URL . '/patient/appointments.php',
            $patientId
        ]);

        // Audit Log
        AuditService::log('BOOK_APPOINTMENT', [
            'user_id'     => $_SESSION['user_id'],
            'patient_id'  => $patientId,
            'doctor_id'   => $doctorId,
            'hospital_id' => $hospitalId,
            'metadata'    => ['uid' => $aptUid, 'serial' => $serialNumber, 'date' => $dateInput, 'priority' => $priority]
        ]);

        $db->commit();

        echo json_encode([
            'success' => true,
            'message' => 'Appointment booked successfully!',
            'appointment' => [
                'uid'           => $aptUid,
                'serial_number' => $serialNumber,
                'doctor_name'   => $doc['full_name'],
                'specialization'=> $doc['specialization'],
                'hospital_name' => $doc['hospital_name'],
                'date'          => date('l, d M Y', strtotime($dateInput)),
                'time_slot'     => $timeSlot,
                'priority'      => $priority,
                'fee'           => $fee,
                'patient_name'  => $_SESSION['name'] ?? 'Patient'
            ]
        ]);
        exit;

    } catch (Exception $e) {
        $db->rollBack();
        echo json_encode(['success' => false, 'message' => 'Error booking appointment: ' . $e->getMessage()]);
        exit;
    }
}

// -------------------------------------------------------------
// Read & Filter Available Doctors
// -------------------------------------------------------------
$search       = trim($_GET['q'] ?? '');
$category     = trim($_GET['category'] ?? ($_GET['department'] ?? 'all'));
$hospitalFilter = (int)($_GET['hospital'] ?? 0);
if (isset($_GET['district'])) {
    $districtFilter = trim($_GET['district']);
    $_SESSION['patient_district'] = $districtFilter;
} else {
    $districtFilter = trim($_SESSION['patient_district'] ?? '');
}
$sortBy       = trim($_GET['sort'] ?? 'rating');

// Fetch all 64 Bangladesh districts + any custom districts from verified hospitals
$dbDistricts = $db->query("
    SELECT DISTINCT COALESCE(NULLIF(district, ''), city) AS dist
    FROM hospitals
    WHERE verification_status = 'VERIFIED' AND COALESCE(NULLIF(district, ''), city) IS NOT NULL AND COALESCE(NULLIF(district, ''), city) != ''
    ORDER BY dist ASC
")->fetchAll(PDO::FETCH_COLUMN);
$allDistricts = mc_bd_districts($dbDistricts);

// Fetch all available specialties for category pills
$stmtCats = $db->query("
    SELECT DISTINCT specialization 
    FROM doctors 
    WHERE verification_status = 'VERIFIED' AND specialization IS NOT NULL AND specialization != ''
    ORDER BY specialization ASC
");
$allCategories = $stmtCats->fetchAll(PDO::FETCH_COLUMN);

// Fetch hospitals (filtered by district if chosen)
if ($districtFilter !== '') {
    $stmtHosps = $db->prepare("SELECT id, name, city, district FROM hospitals WHERE verification_status = 'VERIFIED' AND (district = ? OR city = ?) ORDER BY name ASC");
    $stmtHosps->execute([$districtFilter, $districtFilter]);
} else {
    $stmtHosps = $db->query("SELECT id, name, city, district FROM hospitals WHERE verification_status = 'VERIFIED' ORDER BY name ASC");
}
$allHospitals = $stmtHosps->fetchAll();

// Build query for verified doctors and their hospital affiliations
$whereClauses = ["d.verification_status = 'VERIFIED'", "dh.status = 'APPROVED'"];
$params = [];

if ($districtFilter !== '') {
    $whereClauses[] = "(h.district = ? OR h.city = ?)";
    $params[] = $districtFilter;
    $params[] = $districtFilter;
}

if ($search !== '') {
    $whereClauses[] = "(d.full_name LIKE ? OR d.specialization LIKE ? OR d.qualification LIKE ? OR h.name LIKE ?)";
    $term = "%{$search}%";
    $params[] = $term; $params[] = $term; $params[] = $term; $params[] = $term;
}

if ($category !== '' && $category !== 'all') {
    $whereClauses[] = "(d.specialization = ? OR d.specialization LIKE ?)";
    $params[] = $category;
    $params[] = "%{$category}%";
}

if ($hospitalFilter > 0) {
    $whereClauses[] = "dh.hospital_id = ?";
    $params[] = $hospitalFilter;
}

$whereSql = implode(' AND ', $whereClauses);

$orderSql = "d.rating_score DESC, d.rating_count DESC, d.experience_years DESC";
if ($sortBy === 'experience') {
    $orderSql = "d.experience_years DESC, d.rating_score DESC";
} elseif ($sortBy === 'fee_low') {
    $orderSql = "d.consultation_fee ASC, d.rating_score DESC";
} elseif ($sortBy === 'name') {
    $orderSql = "d.full_name ASC";
}

$stmtDocs = $db->prepare("
    SELECT d.*,
           dh.hospital_id, dh.department_id, dh.designation AS hospital_designation,
           dh.employment_type,
           h.name AS hospital_name, h.city AS hospital_city, h.district AS hospital_district, h.address AS hospital_address,
           dept.name AS department_name
    FROM doctors d
    JOIN doctor_hospitals dh ON dh.doctor_id = d.id
    JOIN hospitals h ON dh.hospital_id = h.id
    LEFT JOIN departments dept ON dh.department_id = dept.id
    WHERE {$whereSql}
    ORDER BY {$orderSql}
");
$stmtDocs->execute($params);
$doctors = $stmtDocs->fetchAll();

$isPatientLoggedIn = isset($_SESSION['role']) && $_SESSION['role'] === 'PATIENT';
$portalParam = strtolower(trim((string)($_GET['portal'] ?? '')));
$isolatedPortal = ($portalParam === 'patient' || $isPatientLoggedIn) ? 'patient' : null;
?>
<?php
$pageTitle = 'Online Doctor Booking — MedCore';
$bodyClass = 'booking-page bg-mist';
require __DIR__ . '/../app/views/layout/head.php';
require __DIR__ . '/../app/views/layout/public_header.php';
require_once __DIR__ . '/../app/views/media.php';
?>
  <style>
    :root {
      --mc-teal: #0f766e;
      --mc-teal-dark: #115e59;
    }
    body.booking-page {
      background: #f8fafc !important;
      color: #0f172a !important;
      font-family: 'Plus Jakarta Sans', 'Hind Siliguri', 'Inter', system-ui, sans-serif !important;
    }
    /* Professional Light 3D Booking Hero */
    .booking-hero {
      background: linear-gradient(135deg, #ffffff 0%, #f0fdfa 42%, #e0f2fe 100%);
      border-bottom: 1.5px solid #e2e8f0;
      color: #0f172a;
      padding: 60px 0 54px;
      position: relative;
      overflow: hidden;
      box-shadow: inset 0 -1px 0 rgba(15, 23, 42, 0.04);
    }
    .booking-hero::before {
      content: '';
      position: absolute;
      width: 700px; height: 700px;
      background: radial-gradient(circle, rgba(15, 118, 110, 0.09) 0%, rgba(2, 132, 199, 0.05) 50%, transparent 70%);
      top: -180px; right: -80px;
      pointer-events: none;
    }
    .hero-badge-pill {
      display: inline-flex;
      align-items: center;
      gap: 8px;
      background: #ecfdf8;
      border: 1.5px solid #a7f3d0;
      box-shadow: 0 4px 14px rgba(15, 118, 110, 0.1), inset 0 1px 0 #ffffff;
      padding: 7px 16px;
      border-radius: 999px;
      font-size: 12px;
      font-weight: 800;
      color: #0f766e;
      margin-bottom: 16px;
      text-transform: uppercase;
      letter-spacing: 0.8px;
    }
    .booking-hero h1 {
      font-family: 'Plus Jakarta Sans', sans-serif;
      font-size: clamp(2rem, 3.8vw, 3rem);
      font-weight: 900;
      line-height: 1.15;
      letter-spacing: -0.025em;
      color: #0f172a;
      margin-bottom: 12px;
    }
    .booking-hero h1 span.gradient-teal {
      background: linear-gradient(135deg, #0f766e 0%, #0284c7 100%);
      -webkit-background-clip: text;
      -webkit-text-fill-color: transparent;
    }
    .booking-hero p {
      font-size: 1.08rem;
      color: #475569;
      max-width: 680px;
      margin-bottom: 0;
      line-height: 1.6;
    }

    /* 3D Elevated Filter Bar */
    .filter-card-bar {
      background: #ffffff;
      border: 1.5px solid #e2e8f0;
      border-radius: 24px;
      padding: 24px 28px;
      margin-top: -34px;
      position: relative;
      z-index: 10;
      box-shadow: 0 20px 45px -10px rgba(15, 23, 42, 0.12), 0 4px 12px rgba(0, 0, 0, 0.03), inset 0 1px 0 #ffffff;
    }
    @media (max-width: 768px) {
      .filter-card-bar {
        margin-top: 18px;
        padding: 18px 16px;
      }
    }
    .filter-form-grid {
      display: grid;
      grid-template-columns: 1.8fr 1.1fr 1.3fr 1.1fr;
      gap: 14px;
      align-items: flex-end;
      width: 100%;
      box-sizing: border-box;
    }
    @media (max-width: 900px) {
      .filter-form-grid {
        grid-template-columns: 1fr;
        gap: 14px;
      }
    }
    .filter-field-col {
      display: flex;
      flex-direction: column;
      gap: 6px;
      width: 100%;
      min-width: 0;
      box-sizing: border-box;
    }
    .filter-field-col label {
      font-size: 11.5px;
      font-weight: 800;
      color: #475569;
      text-transform: uppercase;
      letter-spacing: 0.5px;
      margin: 0;
      display: block;
      line-height: 1.3;
    }
    .filter-input-wrap {
      position: relative;
      width: 100%;
    }
    .filter-input-wrap i {
      position: absolute;
      left: 14px;
      top: 50%;
      transform: translateY(-50%);
      color: #0f766e;
      font-size: 1.1rem;
      pointer-events: none;
    }
    .filter-input {
      width: 100%;
      height: 48px;
      padding: 10px 14px 10px 44px;
      border-radius: 12px;
      border: 1.5px solid #cbd5e1;
      background: #f8fafc;
      color: #0f172a;
      font-size: 0.95rem;
      font-weight: 500;
      box-shadow: 0 1px 2px rgba(15, 23, 42, 0.04), inset 0 1px 2px rgba(0, 0, 0, 0.02);
      transition: all 0.2s cubic-bezier(0.16, 1, 0.3, 1);
      box-sizing: border-box;
    }
    .filter-input:focus {
      outline: none;
      background: #ffffff;
      border-color: #0f766e;
      box-shadow: 0 0 0 4px rgba(15, 118, 110, 0.14), 0 2px 6px rgba(15, 118, 110, 0.08);
    }
    .filter-select {
      width: 100%;
      height: 48px;
      padding: 10px 14px;
      border-radius: 12px;
      border: 1.5px solid #cbd5e1;
      background: #f8fafc;
      color: #0f172a;
      font-size: 0.92rem;
      font-weight: 600;
      cursor: pointer;
      box-shadow: 0 1px 2px rgba(15, 23, 42, 0.04), inset 0 1px 2px rgba(0, 0, 0, 0.02);
      transition: all 0.2s cubic-bezier(0.16, 1, 0.3, 1);
      box-sizing: border-box;
    }
    .filter-select:focus {
      outline: none;
      background: #ffffff;
      border-color: #0f766e;
      box-shadow: 0 0 0 4px rgba(15, 118, 110, 0.14);
    }

    /* 3D Tactile Specialty Pills */
    .cat-pill {
      display: inline-flex;
      align-items: center;
      gap: 6px;
      padding: 8px 16px;
      border-radius: 999px;
      font-size: 13px;
      font-weight: 700;
      background: #ffffff;
      color: #475569;
      text-decoration: none;
      border: 1.5px solid #e2e8f0;
      box-shadow: 0 2px 5px rgba(15, 23, 42, 0.04);
      transition: all 0.2s cubic-bezier(0.16, 1, 0.3, 1);
      white-space: nowrap;
    }
    .cat-pill:hover {
      background: #f8fafc;
      color: #0f766e;
      border-color: #cbd5e1;
      transform: translateY(-2px);
      box-shadow: 0 4px 10px rgba(15, 23, 42, 0.08);
    }
    .cat-pill.active {
      background: linear-gradient(135deg, #0f766e 0%, #0d9488 100%);
      color: #ffffff;
      border-color: #0f766e;
      font-weight: 800;
      box-shadow: 0 4px 14px rgba(15, 118, 110, 0.3), inset 0 1px 0 rgba(255, 255, 255, 0.3);
      transform: translateY(-1px);
    }

    /* Doctor Cards Responsive Grid */
    .doctor-cards-grid {
      display: grid;
      grid-template-columns: repeat(auto-fill, minmax(360px, 1fr));
      gap: 24px;
    }
    @media (max-width: 640px) {
      .doctor-cards-grid {
        grid-template-columns: 1fr;
      }
    }

    /* 3D Doctor Card */
    .doc-card {
      background: #ffffff;
      border: 1.5px solid #e2e8f0;
      border-radius: 22px;
      padding: 24px;
      box-shadow: 0 10px 25px -5px rgba(15, 23, 42, 0.06), 0 2px 6px rgba(0, 0, 0, 0.02), inset 0 1px 0 #ffffff;
      transition: all 0.28s cubic-bezier(0.16, 1, 0.3, 1);
      display: flex;
      flex-direction: column;
      height: 100%;
      position: relative;
      overflow: hidden;
      box-sizing: border-box;
    }
    .doc-card:hover {
      transform: translateY(-8px);
      border-color: #0f766e;
      box-shadow: 0 25px 50px -12px rgba(15, 23, 42, 0.16), 0 8px 16px -4px rgba(15, 118, 110, 0.1);
    }
    .doc-avatar {
      width: 64px;
      height: 64px;
      border-radius: 18px;
      background: linear-gradient(135deg, #0f766e, #0284c7);
      color: #ffffff;
      display: flex;
      align-items: center;
      justify-content: center;
      font-size: 1.6rem;
      font-weight: 800;
      flex-shrink: 0;
      position: relative;
      box-shadow: 0 6px 14px rgba(15, 118, 110, 0.2), inset 0 1px 0 rgba(255, 255, 255, 0.3);
    }
    .online-indicator {
      position: absolute;
      bottom: -2px;
      right: -2px;
      width: 14px;
      height: 14px;
      background: #10B981;
      border: 2px solid #ffffff;
      border-radius: 50%;
    }
    .rating-badge {
      display: inline-flex;
      align-items: center;
      gap: 4px;
      background: #fef3c7;
      border: 1px solid #fde68a;
      color: #92400e;
      padding: 3px 8px;
      border-radius: 8px;
      font-size: 11px;
      font-weight: 800;
    }
    .top-badge {
      background: #ecfdf5;
      color: #065f46;
      border: 1px solid #a7f3d0;
      font-size: 10.5px;
      font-weight: 800;
      padding: 3px 9px;
      border-radius: 999px;
      text-transform: uppercase;
      letter-spacing: 0.5px;
    }
    .info-strip {
      background: #f8fafc;
      border: 1px solid #e2e8f0;
      border-radius: 12px;
      padding: 10px 14px;
      font-size: 12px;
      margin: 14px 0;
    }
    .btn-book-doc {
      background: linear-gradient(180deg, #0f766e 0%, #0d9488 100%);
      color: #ffffff;
      font-weight: 800;
      padding: 12px 20px;
      border-radius: 12px;
      text-decoration: none;
      display: inline-flex;
      align-items: center;
      justify-content: center;
      gap: 8px;
      border: none;
      cursor: pointer;
      transition: all 0.2s cubic-bezier(0.16, 1, 0.3, 1);
      width: 100%;
      font-size: 14.5px;
      box-shadow: 0 4px 0 #0a544e, 0 10px 20px -3px rgba(15, 118, 110, 0.35), inset 0 1px 0 rgba(255, 255, 255, 0.3);
    }
    .btn-book-doc:hover {
      background: linear-gradient(180deg, #11877e 0%, #0f766e 100%);
      box-shadow: 0 6px 0 #0a544e, 0 14px 24px -3px rgba(15, 118, 110, 0.4), inset 0 1px 0 rgba(255, 255, 255, 0.35);
      transform: translateY(-2px);
      color: #ffffff;
    }
    .btn-book-doc:active {
      box-shadow: 0 1px 0 #0a544e, 0 4px 10px rgba(15, 118, 110, 0.3);
      transform: translateY(2px);
    }

    /* Modal 3D Styling */
    .booking-modal-overlay {
      position: fixed;
      inset: 0;
      background: rgba(15, 23, 42, 0.65);
      backdrop-filter: blur(8px);
      z-index: 1000;
      display: none;
      align-items: center;
      justify-content: center;
      padding: 16px;
    }
    .booking-modal-box {
      background: #ffffff;
      border-radius: 24px;
      max-width: 620px;
      width: 100%;
      max-height: 90vh;
      overflow-y: auto;
      box-shadow: 0 30px 60px -15px rgba(15, 23, 42, 0.3), inset 0 1px 0 #ffffff;
      position: relative;
      border: 1.5px solid #e2e8f0;
    }
    .modal-grid-2 {
      display: grid;
      grid-template-columns: 1fr 1fr;
      gap: 14px;
    }
    @media (max-width: 580px) {
      .modal-grid-2 {
        grid-template-columns: 1fr;
      }
    }
    .modal-form-label {
      display: block;
      font-size: 12px;
      font-weight: 700;
      color: #334155;
      margin-bottom: 5px;
    }
    .modal-input, .modal-select {
      display: block;
      width: 100%;
      height: 44px;
      padding: 8px 12px;
      border: 1.5px solid #cbd5e1;
      border-radius: 10px;
      font: inherit;
      background: #ffffff;
      color: #0f172a;
      box-sizing: border-box;
      transition: all 0.15s ease;
    }
    .modal-input:focus, .modal-select:focus {
      outline: none;
      border-color: #0f766e;
      box-shadow: 0 0 0 3px rgba(15, 118, 110, 0.15);
    }
    .modal-input-sm {
      height: 40px;
      font-size: 13px;
    }
    .modal-textarea {
      display: block;
      width: 100%;
      padding: 10px 12px;
      border: 1.5px solid #cbd5e1;
      border-radius: 10px;
      font: inherit;
      background: #ffffff;
      color: #0f172a;
      box-sizing: border-box;
      transition: all 0.15s ease;
    }
    .modal-textarea:focus {
      outline: none;
      border-color: #0f766e;
      box-shadow: 0 0 0 3px rgba(15, 118, 110, 0.15);
    }
  </style>

<!-- HERO HEADER -->
<section class="booking-hero">
  <div class="container" style="max-width:1200px; margin:0 auto; padding:0 20px;">
    <div class="hero-badge-pill">
      <i class="bi bi-stars"></i> Instant Digital Queue &amp; Token System
    </div>
    <h1>
      Find Top Specialist Doctors &amp;<br>
      <span class="gradient-teal">Book Your Consultation Serial Instantly</span>
    </h1>
    <p>
      Choose from verified specialists across accredited hospitals in Bangladesh. Browse real patient ratings, transparent fees, and get guaranteed same-day queue tokens.
    </p>
  </div>
</section>

<!-- MAIN CONTENT & FILTERS -->
<main class="container" style="max-width:1200px; margin:0 auto; padding:0 20px 60px;">

  <!-- Symptom & Specialist Finder -->
  <div style="background:#ffffff; border:1.5px solid #cbd5e1; border-radius:16px; padding:18px 22px; margin-top:-26px; margin-bottom:24px; position:relative; z-index:11; box-shadow:0 14px 30px -10px rgba(15,23,42,0.1);">
    <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px; margin-bottom:10px;">
      <div style="display:flex; align-items:center; gap:10px;">
        <span style="width:34px; height:34px; border-radius:10px; background:#0f766e; color:#fff; display:inline-flex; align-items:center; justify-content:center; font-size:1rem;"><i class="bi bi-heart-pulse"></i></span>
        <div>
          <strong style="font-size:0.95rem; color:#0f172a; display:block;">কোন ডাক্তার দেখাবেন বুঝতে পারছেন না? লক্ষণ লিখুন</strong>
          <span style="font-size:12px; color:#64748B;">আপনার সমস্যা অনুযায়ী সঠিক বিভাগ ও বিশেষজ্ঞ ডাক্তার খুঁজে নিন</span>
        </div>
      </div>
      <div style="display:flex; gap:6px; flex-wrap:wrap;">
        <button type="button" class="cat-pill" style="padding:4px 10px; font-size:11px;" onclick="quickTriage('বুকে ব্যথা এবং হালকা শ্বাসকষ্ট হচ্ছে')">বুকে ব্যথা</button>
        <button type="button" class="cat-pill" style="padding:4px 10px; font-size:11px;" onclick="quickTriage('বাচ্চার ৩ দিন ধরে জ্বর ও কাশি')">বাচ্চার জ্বর</button>
        <button type="button" class="cat-pill" style="padding:4px 10px; font-size:11px;" onclick="quickTriage('পেটে জ্বালাপোড়া ও গ্যাস্ট্রিক সমস্যা')">গ্যাস্ট্রিক</button>
      </div>
    </div>
    <div style="display:flex; gap:8px; flex-wrap:wrap; align-items:center;">
      <input type="text" id="triage-symptom-input" class="filter-input" style="flex:2; min-width:220px; padding-left:14px;" placeholder="১. কী অসুখ বা লক্ষণ? (যেমন: জ্বর, বুকে ব্যথা, গ্যাস্ট্রিক...)">
      <select id="triage-district-select" class="filter-select" style="flex:1; min-width:170px; height:48px;" onchange="const ds=document.getElementById('district-select'); if(ds){ds.value=this.value;}">
        <option value="">২. সব জেলা (All Districts)</option>
        <?php foreach ($allDistricts as $dist): ?>
          <option value="<?= htmlspecialchars($dist) ?>" <?= strcasecmp($districtFilter, $dist) === 0 ? 'selected' : '' ?>>
            📍 <?= htmlspecialchars($dist) ?>
          </option>
        <?php endforeach; ?>
      </select>
      <button type="button" id="triage-mic-btn" onclick="voiceTriageInput()" class="cat-pill" style="height:48px; border-radius:12px; padding:0 14px;" title="মুখে বলুন">
        <i class="bi bi-mic-fill" style="color:#0f766e"></i> বলুন
      </button>
      <button type="button" onclick="runSmartTriage()" class="btn-book-doc" style="width:auto; height:48px; padding:0 22px; font-size:13.5px;">
        <i class="bi bi-search"></i> ডাক্তার খুঁজুন
      </button>
    </div>
    <div id="triage-result-box" style="display:none; margin-top:14px; padding-top:12px; border-top:1px dashed #cbd5e1;"></div>
  </div>

  <!-- Filter Card -->
  <div class="filter-card-bar" style="margin-top:0;">
    <form method="GET" class="filter-form-grid" id="doctor-search-form">
      <!-- Search Input -->
      <div class="filter-field-col">
        <label for="search-input">Doctor / Specialty <span style="font-weight:500;color:#94a3b8">(Optional)</span></label>
        <div class="filter-input-wrap">
          <i class="bi bi-search"></i>
          <input type="text" id="search-input" name="q" class="filter-input" placeholder="e.g. Dr. Farhana, Medicine, Cardiology, ABC..."
                 value="<?= htmlspecialchars($search) ?>">
        </div>
      </div>

      <!-- District Filter (Ask patient where they are located) -->
      <div class="filter-field-col">
        <label for="district-select">Your District (আপনার জেলা)</label>
        <select id="district-select" name="district" class="filter-select" onchange="document.getElementById('hospital-select').value='0'; this.form.submit()">
          <option value="">📍 All Districts (সব জেলা)</option>
          <?php foreach ($allDistricts as $dist): ?>
            <option value="<?= htmlspecialchars($dist) ?>" <?= strcasecmp($districtFilter, $dist) === 0 ? 'selected' : '' ?>>
              <?= htmlspecialchars($dist) ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>

      <!-- Hospital Filter -->
      <div class="filter-field-col">
        <label for="hospital-select">Hospital / Chamber <span style="font-weight:500;color:#94a3b8">(Optional)</span></label>
        <select id="hospital-select" name="hospital" class="filter-select" onchange="this.form.submit()">
          <option value="0">🏥 All Accredited Hospitals</option>
          <?php foreach ($allHospitals as $hosp): ?>
            <option value="<?= $hosp['id'] ?>" <?= $hospitalFilter == $hosp['id'] ? 'selected' : '' ?>>
              <?= htmlspecialchars($hosp['name']) ?> (<?= htmlspecialchars($hosp['district'] ?: $hosp['city']) ?>)
            </option>
          <?php endforeach; ?>
        </select>
      </div>

      <!-- Sort By -->
      <div class="filter-field-col">
        <label for="sort-select">Sort / Rating <span style="font-weight:500;color:#94a3b8">(Optional)</span></label>
        <select id="sort-select" name="sort" class="filter-select" onchange="this.form.submit()">
          <option value="rating" <?= $sortBy === 'rating' ? 'selected' : '' ?>>⭐ Top Rated (সর্বোচ্চ রেটিং)</option>
          <option value="experience" <?= $sortBy === 'experience' ? 'selected' : '' ?>>🎓 Experience (বেশি অভিজ্ঞ)</option>
          <option value="fee_low" <?= $sortBy === 'fee_low' ? 'selected' : '' ?>>৳ Fee (কম থেকে বেশি)</option>
          <option value="name" <?= $sortBy === 'name' ? 'selected' : '' ?>>🔤 Alphabetical (A-Z)</option>
        </select>
      </div>

      <input type="hidden" name="category" value="<?= htmlspecialchars($category) ?>">
    </form>

    <!-- Category Pills -->
    <div style="margin-top:20px; padding-top:16px; border-top:1px solid #F1F5F9; display:flex; align-items:center; gap:8px; overflow-x:auto; padding-bottom:6px;">
      <span style="font-size:12px; font-weight:700; color:#64748B; margin-right:4px; text-transform:uppercase; letter-spacing:0.5px;">Specialty:</span>
      <a href="?category=all&district=<?= urlencode($districtFilter) ?>&hospital=<?= $hospitalFilter ?>&sort=<?= $sortBy ?>&q=<?= urlencode($search) ?>"
         class="cat-pill <?= $category === 'all' ? 'active' : '' ?>">
        All Specialists
      </a>
      <?php foreach ($allCategories as $cat): ?>
        <a href="?category=<?= urlencode($cat) ?>&district=<?= urlencode($districtFilter) ?>&hospital=<?= $hospitalFilter ?>&sort=<?= $sortBy ?>&q=<?= urlencode($search) ?>"
           class="cat-pill <?= $category === $cat ? 'active' : '' ?>">
          <?= htmlspecialchars($cat) ?>
        </a>
      <?php endforeach; ?>
    </div>
  </div>

  <!-- Header strip with count -->
  <div style="display:flex; justify-content:space-between; align-items:center; margin:32px 0 20px; flex-wrap:wrap; gap:10px;">
    <div>
      <h2 style="font-size:1.35rem; font-weight:800; color:#0F172A; margin:0;">
        Available Specialist Doctors <span style="font-size:0.9rem; color:#64748B; font-weight:600;">(<?= count($doctors) ?> doctors found<?= $districtFilter ? ' in ' . htmlspecialchars($districtFilter) : '' ?>)</span>
      </h2>
      <div style="font-size:13px; color:#64748B; margin-top:2px;">Showing confirmed schedules and instant queue tokens</div>
    </div>
    <?php if ($category !== 'all' || $hospitalFilter > 0 || $search !== '' || $districtFilter !== ''): ?>
      <a href="<?= APP_URL ?>/book-doctor.php?district=" class="btn btn-sm btn-outline-secondary" style="border-radius:8px;">
        <i class="bi bi-x-circle"></i> Clear Filters
      </a>
    <?php endif; ?>
  </div>

  <!-- DOCTORS GRID -->
  <?php if (empty($doctors)): ?>
    <div style="background:#ffffff; border:1px solid #E2E8F0; border-radius:16px; padding:60px 20px; text-align:center; color:#64748B;">
      <i class="bi bi-person-x" style="font-size:3.5rem; color:#CBD5E1;"></i>
      <h3 style="font-size:1.25rem; font-weight:800; color:#1E293B; margin-top:12px;">No matching doctors found</h3>
      <p style="max-width:400px; margin:6px auto 18px; font-size:14px;">Try selecting another specialty or clear your search term to see all available specialists.</p>
      <a href="<?= APP_URL ?>/book-doctor.php" class="btn btn-sm btn-primary" style="background:#0F766E; border-color:#0F766E;">View All Doctors</a>
    </div>
  <?php else: ?>
    <div class="doctor-cards-grid" data-show-first="12" data-show-word="doctors">
      <?php foreach ($doctors as $doc): ?>
        <div class="doc-card">
          <!-- Top strip: Avatar + Name + Rating -->
          <div style="display:flex; gap:16px; align-items:flex-start;">
            <div class="doc-avatar">
              <?= strtoupper(substr($doc['full_name'], 4, 1) ?: substr($doc['full_name'], 0, 1)) ?>
              <span class="online-indicator" title="Available for booking"></span>
            </div>
            <div style="flex:1; min-width:0;">
              <div style="display:flex; align-items:center; gap:6px; flex-wrap:wrap;">
                <h3 style="font-size:1.15rem; font-weight:800; color:#0F172A; margin:0; letter-spacing:-0.01em;">
                  <?= htmlspecialchars($doc['full_name']) ?>
                </h3>
                <?php if (!empty($doc['is_top_rated'])): ?>
                  <span class="top-badge"><i class="bi bi-patch-check-fill"></i> Top Rated</span>
                <?php endif; ?>
              </div>

              <div style="font-size:12.5px; font-weight:800; color:#0F766E; margin-top:3px;">
                <?= htmlspecialchars($doc['specialization'] ?: 'General Physician') ?>
              </div>
              <div style="font-size:11.5px; color:#64748B; font-weight:600;">
                <?= htmlspecialchars($doc['qualification'] ?: 'MBBS') ?>
              </div>

              <div style="display:flex; align-items:center; gap:8px; margin-top:6px;">
                <span class="rating-badge">
                  <i class="bi bi-star-fill text-warning"></i> <?= number_format($doc['rating_score'] ?? 4.8, 1) ?>
                </span>
                <span style="font-size:11px; color:#64748B;">(<?= $doc['rating_count'] ?? 50 ?> reviews)</span>
                <span style="font-size:11px; color:#94A3B8;">&bull;</span>
                <span style="font-size:11px; font-weight:700; color:#334155;"><?= $doc['experience_years'] ?? 5 ?>+ yrs exp</span>
              </div>
            </div>
          </div>

          <!-- Hospital Affiliation -->
          <div class="info-strip">
            <div style="display:flex; align-items:center; gap:6px; color:#1E293B; font-weight:700; font-size:12.5px;">
              <i class="bi bi-building" style="color:#0284c7"></i> <?= htmlspecialchars($doc['hospital_name']) ?>
            </div>
            <div style="font-size:11.5px; color:#64748B; margin-top:2px;">
              <?= htmlspecialchars($doc['hospital_designation'] ?: ($doc['designation'] ?: 'Consultant')) ?>
              <?php if ($doc['department_name']): ?>
                &bull; <?= htmlspecialchars($doc['department_name']) ?>
              <?php endif; ?>
            </div>
          </div>

          <!-- Timing & Fee -->
          <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:16px; font-size:12px; padding:0 4px;">
            <div>
              <span style="color:#64748B; display:block; font-size:10.5px; text-transform:uppercase; font-weight:800; letter-spacing:0.5px;">Visiting Hours</span>
              <strong style="color:#0F172A; font-size:12.5px;"><?= htmlspecialchars($doc['available_time'] ?? '05:00 PM - 09:00 PM') ?></strong>
              <div style="font-size:11px; color:#10B981; font-weight:700;"><i class="bi bi-calendar2-check"></i> <?= htmlspecialchars($doc['available_days'] ?? 'Sat - Thu') ?></div>
            </div>
            <div style="text-align:right;">
              <span style="color:#64748B; display:block; font-size:10.5px; text-transform:uppercase; font-weight:800; letter-spacing:0.5px;">Consultation Fee</span>
              <span style="font-size:1.35rem; font-weight:900; color:#0F766E;">৳<?= number_format($doc['consultation_fee'] ?? 800) ?></span>
            </div>
          </div>

          <!-- Features -->
          <div style="display:flex; gap:6px; flex-wrap:wrap; margin-bottom:18px; font-size:11px;">
            <span class="badge" style="background:#EFF6FF; color:#1E40AF; padding:4px 8px; border-radius:6px; font-weight:700;">⚡ Digital Serial</span>
            <span class="badge" style="background:#F0FDF4; color:#166534; padding:4px 8px; border-radius:6px; font-weight:700;">🛡️ BMDC Verified</span>
            <span class="badge" style="background:#FAF5FF; color:#6B21A8; padding:4px 8px; border-radius:6px; font-weight:700;">📋 Auto EMR Sync</span>
          </div>

          <!-- CTA Button -->
          <div style="margin-top:auto;">
            <button type="button" class="btn-book-doc"
                    onclick="openBookingModal(<?= htmlspecialchars(json_encode([
                        'id' => $doc['id'],
                        'name' => $doc['full_name'],
                        'specialization' => $doc['specialization'],
                        'qualification' => $doc['qualification'],
                        'hospital_id' => $doc['hospital_id'],
                        'hospital_name' => $doc['hospital_name'],
                        'department_id' => $doc['department_id'],
                        'fee' => $doc['consultation_fee'] ?? 800,
                        'time' => $doc['available_time'] ?? '05:00 PM - 09:00 PM'
                    ])) ?>)">
              <i class="bi bi-calendar-plus-fill"></i> Book Appointment (সিরিয়াল নিন)
            </button>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>

</main>

<!-- =========================================================================
     BOOKING MODAL
     ========================================================================= -->
<div class="booking-modal-overlay" id="booking-modal-overlay" onclick="handleOverlayClick(event)">
  <div class="booking-modal-box" id="booking-modal-box">
    
    <!-- Modal Header -->
    <div style="background:linear-gradient(135deg, #0F766E, #0D9488); color:#fff; padding:20px 24px; border-radius:24px 24px 0 0; display:flex; justify-content:space-between; align-items:center; box-shadow:0 4px 12px rgba(15,118,110,0.2);">
      <div style="display:flex; align-items:center; gap:12px;">
        <span style="font-size:24px;">🩺</span>
        <div>
          <h3 style="font-size:1.15rem; font-weight:800; margin:0;" id="m-doctor-name">Doctor Appointment</h3>
          <div style="font-size:12px; color:#CCFBF1; font-weight:600;" id="m-doctor-spec">Consultation Booking</div>
        </div>
      </div>
      <button type="button" onclick="closeBookingModal()" style="background:rgba(255,255,255,0.2); border:none; color:#fff; width:34px; height:34px; border-radius:50%; display:flex; align-items:center; justify-content:center; cursor:pointer; font-size:1rem;">
        <i class="bi bi-x-lg"></i>
      </button>
    </div>

    <!-- Booking Form Container -->
    <div id="booking-form-wrap" style="padding:24px;">
      
      <!-- Doctor Snapshot -->
      <div style="background:#F8FAFC; border:1px solid #E2E8F0; border-radius:14px; padding:12px 16px; margin-bottom:20px; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px;">
        <div>
          <div style="font-size:11px; text-transform:uppercase; color:#64748B; font-weight:800; letter-spacing:0.5px;">Chamber / Hospital</div>
          <strong style="color:#0F172A; font-size:13.5px;" id="m-hospital-name">ABC General Hospital</strong>
        </div>
        <div style="text-align:right;">
          <div style="font-size:11px; text-transform:uppercase; color:#64748B; font-weight:800; letter-spacing:0.5px;">Fee Payable</div>
          <strong style="color:#0F766E; font-size:1.15rem;" id="m-fee">৳800</strong>
        </div>
      </div>

      <form id="booking-form" onsubmit="submitBooking(event)">
        <input type="hidden" name="action" value="book_appointment">
        <input type="hidden" name="doctor_id" id="f-doctor-id">
        <input type="hidden" name="hospital_id" id="f-hospital-id">
        <input type="hidden" name="department_id" id="f-department-id">

        <!-- Appointment Date & Slot -->
        <div class="modal-grid-2" style="margin-bottom:16px;">
          <div>
            <label class="modal-form-label">Select Date (তারিখ) <span style="color:#ef4444">*</span></label>
            <input type="date" name="appointment_date" class="modal-input" id="f-appointment-date"
                   value="<?= date('Y-m-d') ?>" min="<?= date('Y-m-d') ?>" required>
          </div>
          <div>
            <label class="modal-form-label">Time Slot (শিফট)</label>
            <select name="time_slot" class="modal-select">
              <option value="Evening (05:00 PM - 08:30 PM)">Evening (05:00 PM - 08:30 PM)</option>
              <option value="Morning (10:00 AM - 01:00 PM)">Morning (10:00 AM - 01:00 PM)</option>
              <option value="Afternoon (02:00 PM - 04:30 PM)">Afternoon (02:00 PM - 04:30 PM)</option>
            </select>
          </div>
        </div>

        <!-- Priority / Emergency Option -->
        <div style="margin-bottom:16px;">
          <label class="modal-form-label">Consultation Priority (রোগীর ধরন)</label>
          <div style="display:flex; gap:12px;">
            <label style="flex:1; border:1.5px solid #CBD5E1; border-radius:12px; padding:10px 14px; cursor:pointer; display:flex; align-items:center; gap:8px;" id="priority-routine-lbl">
              <input type="radio" name="priority" value="ROUTINE" checked onchange="updatePriorityUI()">
              <div>
                <strong style="font-size:13px; color:#0F172A; display:block;">Normal Serial</strong>
                <span style="font-size:11px; color:#64748B;">Regular Consultation</span>
              </div>
            </label>
            <label style="flex:1; border:1.5px solid #FCA5A5; border-radius:12px; padding:10px 14px; cursor:pointer; display:flex; align-items:center; gap:8px; background:#FEF2F2;" id="priority-emergency-lbl">
              <input type="radio" name="priority" value="EMERGENCY" onchange="updatePriorityUI()">
              <div>
                <strong style="font-size:13px; color:#DC2626; display:block;">🚨 Emergency / STAT</strong>
                <span style="font-size:11px; color:#991B1B;">Fast Track Immediate</span>
              </div>
            </label>
          </div>
        </div>

        <!-- Problem / Symptoms -->
        <div style="margin-bottom:16px;">
          <label class="modal-form-label">Chief Problem / Symptoms (সমস্যা বা লক্ষণ)</label>
          <textarea name="problem_description" rows="2" class="modal-textarea" placeholder="e.g. Severe headache and high fever for 2 days, or regular diabetic follow-up"></textarea>
        </div>

        <!-- PATIENT AUTHENTICATION SECTION -->
        <?php if ($isPatientLoggedIn): ?>
          <div style="background:#F0FDF4; border:1.5px solid #BBF7D0; border-radius:14px; padding:12px 16px; margin-bottom:20px;">
            <div style="display:flex; align-items:center; gap:10px;">
              <i class="bi bi-check-circle-fill text-success" style="font-size:18px;"></i>
              <div>
                <div style="font-size:12px; color:#166534; font-weight:800;">Logged in as: <?= htmlspecialchars($_SESSION['name'] ?? 'Patient') ?></div>
                <div style="font-size:11px; color:#15803D;">MedCore Patient ID: <strong><?= htmlspecialchars($_SESSION['patient_uid'] ?? '') ?></strong> &bull; Token will automatically link to your records.</div>
              </div>
            </div>
          </div>
        <?php else: ?>
          <div style="background:#EFF6FF; border:1.5px solid #BFDBFE; border-radius:14px; padding:16px; margin-bottom:20px;">
            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:10px;">
              <span style="font-size:12px; font-weight:800; color:#1E40AF; text-transform:uppercase; letter-spacing:0.5px;">
                <i class="bi bi-person-lock"></i> Patient Login Required
              </span>
              <button type="button" class="btn btn-sm btn-outline-primary" style="font-size:11px; padding:2px 8px;" onclick="fillDemoPatient()">
                ⚡ Demo Patient (Rahat)
              </button>
            </div>
            <p style="font-size:11.5px; color:#3B82F6; margin-bottom:12px;">
              To attach this serial ticket to your verified MedCore Health Record, enter your Patient credentials:
            </p>

            <div class="modal-grid-2" style="margin-bottom:10px;">
              <div>
                <input type="text" name="login_identifier" id="f-login-id" class="modal-input modal-input-sm"
                       placeholder="Email or Patient UID (e.g. rahat@example.com)" required>
              </div>
              <div>
                <input type="password" name="login_password" id="f-login-pass" class="modal-input modal-input-sm"
                       placeholder="Password (e.g. Demo123!)" required>
              </div>
            </div>
            <div style="font-size:11px; color:#64748B; margin-top:8px;">
              Don't have an account? <a href="<?= APP_URL ?>/patient/register.php" target="_blank" style="color:#0284C7; font-weight:700;">Create free account</a>
            </div>
          </div>
        <?php endif; ?>

        <div id="booking-error-box" style="display:none; margin-bottom:15px; padding:10px 14px; border-radius:10px; background:#fef2f2; border:1px solid #fecaca; color:#dc2626; font-size:13px; font-weight:600;" role="alert"></div>

        <!-- Submit Button -->
        <button type="submit" class="btn-book-doc" id="btn-confirm-booking" style="font-size:15px; padding:14px 20px;">
          <i class="bi bi-ticket-perforated-fill"></i> Confirm Serial &amp; Generate Token (বুকিং নিশ্চিত করুন)
        </button>
      </form>
    </div>

    <!-- Confirmation Ticket View (Shown after booking) -->
    <div id="booking-success-wrap" style="display:none; padding:32px 24px; text-align:center;">
      <div style="width:64px; height:64px; background:#DCFCE7; color:#15803D; border-radius:50%; display:flex; align-items:center; justify-content:center; font-size:2rem; margin:0 auto 16px;">
        <i class="bi bi-check-lg"></i>
      </div>
      <h3 style="font-size:1.35rem; font-weight:800; color:#0F172A; margin:0;">Serial Booked Successfully!</h3>
      <p style="font-size:13px; color:#64748B; margin-top:4px;">আপনার ডাক্তারের সিরিয়াল নিশ্চিত হয়েছে এবং হাসপাতালের পোর্টালে যুক্ত হয়েছে।</p>

      <!-- Printable Ticket Card -->
      <div style="background:#F8FAFC; border:2px dashed #0F766E; border-radius:16px; padding:20px; margin:20px auto; max-width:440px; text-align:left;" id="printable-ticket">
        <div style="display:flex; justify-content:space-between; align-items:center; border-bottom:1px solid #E2E8F0; padding-bottom:12px; margin-bottom:14px;">
          <div>
            <div style="font-size:10px; font-weight:700; color:#0F766E; text-transform:uppercase; letter-spacing:1px;">Doctor Consultation Token</div>
            <div style="font-family:monospace; font-size:15px; font-weight:800; color:#0F172A;" id="t-apt-uid">APT-0000</div>
          </div>
          <div style="text-align:right;">
            <div style="font-size:10px; color:#64748B; text-transform:uppercase;">Queue Serial (সিরিয়াল নং)</div>
            <div style="font-size:1.85rem; font-weight:900; color:#0F766E; line-height:1;" id="t-serial-no">#01</div>
          </div>
        </div>

        <div style="font-size:13px; line-height:1.7; color:#334155;">
          <div>Doctor: <strong style="color:#0F172A;" id="t-doc-name">Dr. Name</strong> (<span id="t-doc-spec">Specialty</span>)</div>
          <div>Hospital: <strong style="color:#0F172A;" id="t-hosp-name">Hospital Name</strong></div>
          <div>Date: <strong style="color:#0F172A;" id="t-date">Today</strong> &bull; <span id="t-slot">Evening</span></div>
          <div>Patient: <strong style="color:#0F172A;" id="t-patient-name">Patient</strong></div>
          <div>Consultation Fee: <strong style="color:#0F766E;" id="t-fee">৳800</strong> (Pay at Hospital Counter)</div>
        </div>

        <div style="margin-top:14px; padding-top:10px; border-top:1px solid #E2E8F0; font-size:11.5px; color:#0F766E;">
          <i class="bi bi-info-circle-fill"></i> Please arrive 15 minutes before your slot and show this Serial Number at the reception.
        </div>
      </div>

      <div style="display:flex; gap:10px; justify-content:center; flex-wrap:wrap; margin-top:20px;">
        <button type="button" class="btn btn-outline-secondary btn-sm" onclick="window.print()">
          <i class="bi bi-printer"></i> Print Slip
        </button>
        <a href="<?= APP_URL ?>/patient/dashboard.php" class="btn btn-primary btn-sm" style="background:#0F766E; border-color:#0F766E;">
          <i class="bi bi-person-fill"></i> Go to Patient Portal
        </a>
        <button type="button" class="btn btn-light btn-sm" onclick="closeBookingModal()">Close</button>
      </div>
    </div>

  </div>
</div>

<script>
let currentDoc = null;

function openBookingModal(doc) {
  currentDoc = doc;
  document.getElementById('m-doctor-name').textContent = doc.name;
  document.getElementById('m-doctor-spec').textContent = doc.specialization + ' · ' + doc.qualification;
  document.getElementById('m-hospital-name').textContent = doc.hospital_name;
  document.getElementById('m-fee').textContent = '৳' + doc.fee;

  document.getElementById('f-doctor-id').value = doc.id;
  document.getElementById('f-hospital-id').value = doc.hospital_id;
  document.getElementById('f-department-id').value = doc.department_id || '';

  document.getElementById('booking-form-wrap').style.display = 'block';
  document.getElementById('booking-success-wrap').style.display = 'none';
  document.getElementById('booking-error-box').style.display = 'none';

  document.getElementById('booking-modal-overlay').style.display = 'flex';
}

function closeBookingModal() {
  document.getElementById('booking-modal-overlay').style.display = 'none';
}

function handleOverlayClick(e) {
  if (e.target.id === 'booking-modal-overlay') {
    closeBookingModal();
  }
}

function fillDemoPatient() {
  const idInput = document.getElementById('f-login-id');
  const passInput = document.getElementById('f-login-pass');
  if (idInput) idInput.value = 'rahat@example.com';
  if (passInput) passInput.value = 'Demo123!';
}

function updatePriorityUI() {
  const isEmergency = document.querySelector('input[name="priority"]:checked').value === 'EMERGENCY';
  const submitBtn = document.getElementById('btn-confirm-booking');
  if (isEmergency) {
    submitBtn.style.background = 'linear-gradient(135deg, #DC2626, #B91C1C)';
    submitBtn.innerHTML = '<i class="bi bi-exclamation-triangle-fill"></i> Confirm STAT Emergency Booking (জরুরি সিরিয়াল)';
  } else {
    submitBtn.style.background = 'linear-gradient(135deg, #0F766E, #0D9488)';
    submitBtn.innerHTML = '<i class="bi bi-ticket-perforated-fill"></i> Confirm Serial &amp; Generate Token (বুকিং নিশ্চিত করুন)';
  }
}

async function submitBooking(e) {
  e.preventDefault();
  const form = document.getElementById('booking-form');
  const btn = document.getElementById('btn-confirm-booking');
  const errBox = document.getElementById('booking-error-box');

  errBox.style.display = 'none';
  btn.disabled = true;
  btn.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Processing Booking...';

  const formData = new FormData(form);

  try {
    const res = await fetch('<?= APP_URL ?>/book-doctor.php', {
      method: 'POST',
      body: formData
    });
    const data = await res.json();

    if (data.success) {
      document.getElementById('booking-form-wrap').style.display = 'none';
      document.getElementById('booking-success-wrap').style.display = 'block';

      document.getElementById('t-apt-uid').textContent = data.appointment.uid;
      document.getElementById('t-serial-no').textContent = '#' + String(data.appointment.serial_number).padStart(2, '0');
      document.getElementById('t-doc-name').textContent = data.appointment.doctor_name;
      document.getElementById('t-doc-spec').textContent = data.appointment.specialization;
      document.getElementById('t-hosp-name').textContent = data.appointment.hospital_name;
      document.getElementById('t-date').textContent = data.appointment.date;
      document.getElementById('t-slot').textContent = data.appointment.time_slot;
      document.getElementById('t-patient-name').textContent = data.appointment.patient_name;
      document.getElementById('t-fee').textContent = '৳' + data.appointment.fee;
    } else {
      errBox.textContent = data.message || 'Failed to complete booking.';
      errBox.style.display = 'block';
    }
  } catch (err) {
    errBox.textContent = 'Network or server error. Please try again.';
    errBox.style.display = 'block';
  } finally {
    btn.disabled = false;
    updatePriorityUI();
  }
}

const DOCTORS_DATA = <?= json_encode(array_map(fn($d) => [
    'id' => (int)$d['id'],
    'name' => $d['full_name'],
    'specialization' => $d['specialization'],
    'qualification' => $d['qualification'],
    'hospital_id' => (int)$d['hospital_id'],
    'hospital_name' => $d['hospital_name'],
    'department_id' => $d['department_id'],
    'fee' => $d['consultation_fee'] ?? 800,
    'time' => $d['available_time'] ?? '05:00 PM - 09:00 PM'
], $doctors), JSON_UNESCAPED_UNICODE) ?>;

function quickTriage(text) {
  const inp = document.getElementById('triage-symptom-input');
  if (inp) {
    inp.value = text;
    runSmartTriage();
  }
}

function voiceTriageInput() {
  const SR = window.SpeechRecognition || window.webkitSpeechRecognition;
  const btn = document.getElementById('triage-mic-btn');
  const inp = document.getElementById('triage-symptom-input');
  if (!SR) {
    alert('ভয়েস ইনপুটের জন্য Chrome বা Edge ব্রাউজার ব্যবহার করুন।');
    return;
  }
  const rec = new SR();
  rec.lang = 'bn-BD,en-US';
  rec.onstart = () => { btn.style.background = '#fef2f2'; btn.innerHTML = '<i class="bi bi-stop-circle-fill" style="color:#dc2626"></i> শুনছি...'; };
  rec.onresult = (ev) => { inp.value = ev.results[0][0].transcript; };
  rec.onend = rec.onerror = () => {
    btn.style.background = '#ffffff';
    btn.innerHTML = '<i class="bi bi-mic-fill" style="color:#0f766e"></i> বলুন';
    if (inp.value.trim()) runSmartTriage();
  };
  rec.start();
}

async function runSmartTriage() {
  const inp = document.getElementById('triage-symptom-input');
  const distSel = document.getElementById('triage-district-select');
  const out = document.getElementById('triage-result-box');
  const symptoms = (inp.value || '').trim();
  const district = distSel ? (distSel.value || '').trim() : '';
  if (!symptoms) {
    alert('অনুগ্রহ করে রোগের লক্ষণ লিখুন।');
    return;
  }

  out.style.display = 'block';
  out.innerHTML = '<div style="font-size:13px;font-weight:700;color:#0f766e;"><span class="spinner-border spinner-border-sm"></span> লক্ষণ অনুযায়ী উপযুক্ত ডাক্তার খোঁজা হচ্ছে...</div>';

  try {
    const res = await fetch('<?= APP_URL ?>/api/triage-rag.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ symptoms, district })
    });
    const d = await res.json();
    if (!d.success) {
      out.innerHTML = `<div style="color:#dc2626;font-size:13px;">${d.message || 'Triage failed'}</div>`;
      return;
    }

    const urgColor = d.urgency === 'EMERGENCY' ? '#dc2626' : (d.urgency === 'URGENT' ? '#d97706' : '#059669');
    let html = `
      <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:8px;">
        <div>
          <span style="background:${urgColor};color:#fff;padding:3px 9px;border-radius:999px;font-size:11px;font-weight:800;">${d.urgency}</span>
          <strong style="margin-left:6px;color:#0f172a;font-size:14px;">প্রস্তাবিত বিভাগ: ${d.recommended_specialty}</strong>
        </div>
        <a href="?category=${encodeURIComponent(d.recommended_specialty)}${district ? '&district=' + encodeURIComponent(district) : ''}" class="cat-pill active" style="padding:4px 12px;font-size:11.5px;">এই বিভাগের সব ডাক্তার দেখুন →</a>
      </div>
      <p style="margin:0 0 8px;font-size:13px;color:#334155;">${d.reasoning_bn || ''}</p>
    `;

    if (d.emergency_warning_bn) {
      html += `<div style="background:#fef2f2;border:1px solid #fecaca;color:#b91c1c;padding:8px 12px;border-radius:10px;font-size:12.5px;font-weight:700;margin-bottom:10px;"><i class="bi bi-exclamation-triangle-fill"></i> ${d.emergency_warning_bn}</div>`;
    }

    if (Array.isArray(d.matched_doctors) && d.matched_doctors.length > 0) {
      html += `<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:10px;margin-top:8px;">`;
      d.matched_doctors.forEach(doc => {
        const payload = encodeURIComponent(JSON.stringify({
          id: doc.id, name: doc.full_name, specialization: doc.specialization,
          qualification: doc.qualification || 'MBBS', hospital_id: doc.hospital_id,
          hospital_name: doc.hospital_name, department_id: doc.department_id,
          fee: doc.consultation_fee || 800, time: doc.available_time || '05:00 PM - 09:00 PM'
        }));
        html += `
          <div style="background:#fff;border:1.5px solid #cbd5e1;border-radius:12px;padding:10px 12px;display:flex;justify-content:space-between;align-items:center;gap:8px;">
            <div>
              <strong style="font-size:13px;color:#0f172a;display:block;">${doc.full_name}</strong>
              <span style="font-size:11.5px;color:#0f766e;font-weight:700;">${doc.specialization} · ৳${doc.consultation_fee || 800}</span>
              <div style="font-size:11px;color:#64748B;">${doc.hospital_name}</div>
            </div>
            <button type="button" class="cat-pill active" style="border:none;cursor:pointer;padding:6px 12px;font-size:11.5px;" onclick="openModalWithSymptom('${payload}')">Book</button>
          </div>
        `;
      });
      html += `</div>`;
    }

    if (Array.isArray(d.rag_sources) && d.rag_sources.length > 0) {
      html += `<div style="margin-top:8px;font-size:11px;color:#64748B;display:flex;gap:4px;flex-wrap:wrap;align-items:center;"><strong style="color:#0f766e;">Clinical references:</strong> ${d.rag_sources.slice(0, 3).map(s => `<span style="background:#ecfdf5;border:1px solid #a7f3d0;color:#065f46;padding:1px 7px;border-radius:999px;">${s.title}</span>`).join('')}</div>`;
    }

    out.innerHTML = html;
  } catch (err) {
    out.innerHTML = `<div style="color:#dc2626;font-size:13px;">Triage সংযোগে সমস্যা হয়েছে। অনুগ্রহ করে আবার চেষ্টা করুন।</div>`;
  }
}

function openModalWithSymptom(encodedDoc) {
  const doc = JSON.parse(decodeURIComponent(encodedDoc));
  openBookingModal(doc);
  const symp = document.getElementById('triage-symptom-input')?.value?.trim();
  const probBox = document.querySelector('#booking-form textarea[name="problem_description"]');
  if (symp && probBox && !probBox.value.trim()) {
    probBox.value = symp;
  }
}

// Auto-open booking modal if ?doctor_id= is provided in URL (e.g., from Chatbot or link)
document.addEventListener('DOMContentLoaded', () => {
  const params = new URLSearchParams(window.location.search);
  const targetDocId = parseInt(params.get('doctor_id') || '0', 10);
  if (targetDocId > 0) {
    const match = DOCTORS_DATA.find(d => d.id === targetDocId);
    if (match) openBookingModal(match);
  }
});
</script>

<script src="<?= APP_URL ?>/assets/js/competition.js?v=66" defer></script>
<!-- MedCore AI Chatbot Agent -->
<link rel="stylesheet" href="<?= APP_URL ?>/assets/css/chatbot.css?v=75">
<script src="<?= APP_URL ?>/assets/js/chatbot.js?v=75" defer></script>

</body>
</html>

