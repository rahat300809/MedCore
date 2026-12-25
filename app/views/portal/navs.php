<?php
require_once dirname(__DIR__) . '/media.php';

/** Numbers shown beside the patient menu: waiting access requests and unread notifications. */
function mc_patient_nav_counts(): array {
    $out = ['requests' => 0, 'unread' => 0];
    if (empty($_SESSION['patient_id']) || empty($_SESSION['user_id']) || !function_exists('getDB')) return $out;
    try {
        $st = getDB()->prepare("SELECT COUNT(*) FROM access_requests WHERE patient_id = ? AND status = 'PENDING' AND (expires_at IS NULL OR expires_at > NOW())");
        $st->execute([(int)$_SESSION['patient_id']]);
        $out['requests'] = (int)$st->fetchColumn();
        $st = getDB()->prepare('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0');
        $st->execute([(int)$_SESSION['user_id']]);
        $out['unread'] = (int)$st->fetchColumn();
    } catch (\Throwable $e) {
        error_log('Menu counts unavailable: ' . $e->getMessage());
    }
    return $out;
}

function mc_patient_nav(string $active = ''): array {
    $counts = mc_patient_nav_counts();
    $uid = $_SESSION['patient_uid'] ?? 'PT-000001';
    $items = [
        ['key' => 'dashboard', 'href' => APP_URL . '/patient/dashboard.php', 'label' => 'Home', 'bn' => 'হোম', 'icon' => 'bi-house-door', 'group' => '', 'tab' => 'Home'],
        ['key' => 'prescriptions', 'href' => APP_URL . '/patient/prescriptions.php', 'label' => 'Prescriptions', 'bn' => 'প্রেসক্রিপশন', 'icon' => 'bi-file-earmark-medical', 'group' => 'My health'],
        ['key' => 'medications', 'href' => APP_URL . '/patient/medications.php', 'label' => 'Medicines', 'bn' => 'ওষুধ', 'icon' => 'bi-capsule', 'group' => 'My health', 'tab' => 'Medicines'],
        ['key' => 'labs', 'href' => APP_URL . '/patient/lab-reports.php', 'label' => 'Lab reports', 'bn' => 'রিপোর্ট', 'icon' => 'bi-clipboard2-pulse', 'group' => 'My health', 'tab' => 'Reports'],
        ['key' => 'timeline', 'href' => APP_URL . '/patient/timeline.php', 'label' => 'Health history', 'bn' => 'ইতিহাস', 'icon' => 'bi-clock-history', 'group' => 'My health'],
        ['key' => 'appointments', 'href' => APP_URL . '/patient/appointments.php', 'label' => 'Appointments', 'bn' => 'সিরিয়াল', 'icon' => 'bi-calendar2-check', 'group' => 'Care and access', 'tab' => 'Visits'],
        ['key' => 'consent', 'href' => APP_URL . '/patient/consent-requests.php', 'label' => 'Doctor access', 'bn' => 'সম্মতি', 'icon' => 'bi-shield-lock', 'group' => 'Care and access', 'badge' => $counts['requests'] ?: null],
        ['key' => 'ice', 'href' => APP_URL . '/emergency.php?uid=' . urlencode($uid), 'label' => 'Emergency card', 'bn' => 'জরুরি', 'icon' => 'bi-heart-pulse', 'group' => 'Care and access'],
        ['key' => 'sidekick', 'href' => APP_URL . '/patient/sidekick.php', 'label' => 'Visit helper', 'bn' => 'সাইডকিক', 'icon' => 'bi-chat-heart', 'group' => 'AI helpers'],
        ['key' => 'rx_audit', 'href' => APP_URL . '/patient/prescription-audit.php', 'label' => 'Medicine check', 'bn' => 'যাচাই', 'icon' => 'bi-shield-check', 'group' => 'AI helpers'],
        ['key' => 'notifications', 'href' => APP_URL . '/patient/notifications.php', 'label' => 'Notifications', 'bn' => 'বার্তা', 'icon' => 'bi-bell', 'group' => 'Account', 'badge' => $counts['unread'] ?: null],
        ['key' => 'profile', 'href' => APP_URL . '/patient/profile.php', 'label' => 'Profile', 'bn' => 'প্রোফাইল', 'icon' => 'bi-person', 'group' => 'Account'],
    ];
    foreach ($items as &$item) {
        $item['active'] = ($item['key'] === $active);
    }
    return $items;
}

function mc_doctor_nav(string $active = '', int $waitingCount = 0): array {
    $items = [
        ['key' => 'dashboard', 'href' => APP_URL . '/doctor/dashboard.php', 'label' => 'Home', 'bn' => 'হোম', 'icon' => 'bi-house-door', 'group' => '', 'tab' => 'Home'],
        ['key' => 'queue', 'href' => APP_URL . '/doctor/queue.php', 'label' => 'Live queue', 'bn' => 'লাইভ কিউ', 'icon' => 'bi-people', 'group' => 'Today', 'tab' => 'Queue', 'badge' => $waitingCount > 0 ? $waitingCount : null],
        ['key' => 'search', 'href' => APP_URL . '/doctor/patient-search.php', 'label' => 'Find patient', 'bn' => 'রোগী খুঁজুন', 'icon' => 'bi-search', 'group' => 'Today', 'tab' => 'Patients'],
        ['key' => 'code_blue', 'href' => APP_URL . '/doctor/code-blue.php', 'label' => 'Code Blue', 'bn' => 'জরুরি', 'icon' => 'bi-lightning-charge', 'group' => 'Today'],
        ['key' => 'prescriptions', 'href' => APP_URL . '/doctor/prescriptions.php', 'label' => 'Prescriptions', 'bn' => 'প্রেসক্রিপশন', 'icon' => 'bi-file-earmark-medical', 'group' => 'Records', 'tab' => 'Rx'],
        ['key' => 'consultations', 'href' => APP_URL . '/doctor/consultations.php', 'label' => 'Consultations', 'bn' => 'কনসালটেশন', 'icon' => 'bi-clipboard2-pulse', 'group' => 'Records'],
        ['key' => 'reports', 'href' => APP_URL . '/doctor/reports.php', 'label' => 'Practice reports', 'bn' => 'রিপোর্ট', 'icon' => 'bi-graph-up', 'group' => 'Practice'],
        ['key' => 'affiliation', 'href' => APP_URL . '/doctor/request-affiliation.php', 'label' => 'My hospitals', 'bn' => 'হাসপাতাল', 'icon' => 'bi-building', 'group' => 'Practice'],
    ];
    foreach ($items as &$item) {
        $item['active'] = ($item['key'] === $active);
    }
    return $items;
}

function mc_hospital_nav(string $active = '', int $pendingAffils = 0): array {
    if (!empty($_SESSION['hospital_id']) && function_exists('getDB')) {
        try {
            $st = getDB()->prepare("SELECT COUNT(*) FROM doctor_hospitals WHERE hospital_id = ? AND status = 'PENDING'");
            $st->execute([(int)$_SESSION['hospital_id']]);
            $pendingAffils = (int)$st->fetchColumn();
        } catch (\Throwable $e) {
            error_log('Menu count unavailable: ' . $e->getMessage());
        }
    }
    $items = [
        ['key' => 'dashboard', 'href' => APP_URL . '/hospital/dashboard.php', 'label' => 'Home', 'bn' => 'হোম', 'icon' => 'bi-house-door', 'group' => '', 'tab' => 'Home'],
        ['key' => 'appointments', 'href' => APP_URL . '/hospital/appointments.php', 'label' => 'Reception', 'bn' => 'রিসেপশন', 'icon' => 'bi-calendar2-check', 'group' => 'Daily work', 'tab' => 'Reception'],
        ['key' => 'diagnostics', 'href' => APP_URL . '/hospital/diagnostics.php', 'label' => 'Imaging', 'bn' => 'ডায়াগনস্টিকস', 'icon' => 'bi-file-earmark-medical', 'group' => 'Daily work', 'tab' => 'Imaging'],
        ['key' => 'consultations', 'href' => APP_URL . '/hospital/consultations.php', 'label' => 'Consultations', 'bn' => 'কনসালটেশন', 'icon' => 'bi-clipboard2-pulse', 'group' => 'Daily work'],
        ['key' => 'code_blue', 'href' => APP_URL . '/hospital/code-blue.php', 'label' => 'Code Blue', 'bn' => 'জরুরি', 'icon' => 'bi-lightning-charge', 'group' => 'Daily work'],
        ['key' => 'doctors', 'href' => APP_URL . '/hospital/doctors.php', 'label' => 'Doctors', 'bn' => 'ডাক্তার', 'icon' => 'bi-person-badge', 'group' => 'People and partners', 'tab' => 'Doctors'],
        ['key' => 'affiliations', 'href' => APP_URL . '/hospital/affiliations.php', 'label' => 'Doctor requests', 'bn' => 'অনুরোধ', 'icon' => 'bi-person-plus', 'group' => 'People and partners', 'badge' => $pendingAffils > 0 ? $pendingAffils : null],
        ['key' => 'labs', 'href' => APP_URL . '/hospital/laboratories.php', 'label' => 'Laboratories', 'bn' => 'ল্যাব', 'icon' => 'bi-droplet', 'group' => 'People and partners'],
        ['key' => 'lab_pricing', 'href' => APP_URL . '/hospital/lab-pricing.php', 'label' => 'Lab test pricing', 'bn' => 'টেস্ট ফি', 'icon' => 'bi-tags', 'group' => 'Setup'],
        ['key' => 'departments', 'href' => APP_URL . '/hospital/departments.php', 'label' => 'Departments', 'bn' => 'বিভাগ', 'icon' => 'bi-diagram-3', 'group' => 'Setup'],
        ['key' => 'settings', 'href' => APP_URL . '/hospital/settings.php', 'label' => 'Settings', 'bn' => 'সেটিংস', 'icon' => 'bi-gear', 'group' => 'Setup'],
    ];
    foreach ($items as &$item) {
        $item['active'] = ($item['key'] === $active);
    }
    return $items;
}

function mc_lab_nav(string $active = ''): array {
    if ($active === 'upload') $active = 'search'; // results are uploaded from an order
    $items = [
        ['key' => 'dashboard', 'href' => APP_URL . '/lab/dashboard.php', 'label' => 'Home', 'bn' => 'হোম', 'icon' => 'bi-house-door', 'group' => '', 'tab' => 'Home'],
        ['key' => 'search', 'href' => APP_URL . '/lab/search-token.php', 'label' => 'Find order', 'bn' => 'টোকেন', 'icon' => 'bi-search', 'group' => '', 'tab' => 'Find order'],
        ['key' => 'reports', 'href' => APP_URL . '/lab/reports.php', 'label' => 'All orders', 'bn' => 'অর্ডার', 'icon' => 'bi-list-ul', 'group' => '', 'tab' => 'Orders'],
    ];
    foreach ($items as &$item) {
        $item['active'] = ($item['key'] === $active);
    }
    return $items;
}

function mc_admin_nav(string $active = '', int $pendingDoctors = 0, int $pendingHospitals = 0, int $pendingAffils = 0): array {
    // The menu shows the same waiting counts on every admin page
    $waiting = static function (string $sql): int {
        try { return (int)getDB()->query($sql)->fetchColumn(); } catch (\Throwable $e) { return 0; }
    };
    $pendingDoctors   = $waiting("SELECT COUNT(*) FROM doctors WHERE verification_status = 'PENDING'");
    $pendingHospitals = $waiting("SELECT COUNT(*) FROM hospitals WHERE verification_status = 'PENDING'");
    $pendingLabs      = $waiting("SELECT COUNT(*) FROM laboratories WHERE verification_status = 'PENDING'");
    $items = [
        ['key' => 'dashboard', 'href' => APP_URL . '/admin/dashboard.php', 'label' => 'Home', 'bn' => '', 'icon' => 'bi-house-door', 'group' => '', 'tab' => 'Home'],
        ['key' => 'doctors', 'href' => APP_URL . '/admin/doctors.php', 'label' => 'Doctors', 'bn' => '', 'icon' => 'bi-person-badge', 'group' => 'Verify and manage', 'tab' => 'Doctors', 'badge' => $pendingDoctors > 0 ? $pendingDoctors : null],
        ['key' => 'hospitals', 'href' => APP_URL . '/admin/hospitals.php', 'label' => 'Hospitals', 'bn' => '', 'icon' => 'bi-building', 'group' => 'Verify and manage', 'tab' => 'Hospitals', 'badge' => $pendingHospitals > 0 ? $pendingHospitals : null],
        ['key' => 'laboratories', 'href' => APP_URL . '/admin/laboratories.php', 'label' => 'Laboratories', 'bn' => '', 'icon' => 'bi-droplet', 'group' => 'Verify and manage', 'tab' => 'Labs', 'badge' => $pendingLabs > 0 ? $pendingLabs : null],
        ['key' => 'affiliations', 'href' => APP_URL . '/admin/affiliations.php', 'label' => 'Doctor and hospital links', 'bn' => '', 'icon' => 'bi-diagram-3', 'group' => 'Verify and manage', 'badge' => $pendingAffils > 0 ? $pendingAffils : null],
        ['key' => 'patients', 'href' => APP_URL . '/admin/patients.php', 'label' => 'Patients', 'bn' => '', 'icon' => 'bi-people', 'group' => 'Oversight'],
        ['key' => 'revenue', 'href' => APP_URL . '/admin/revenue.php', 'label' => 'Revenue & docs', 'bn' => 'রেভিনিউ', 'icon' => 'bi-cash-coin', 'group' => 'Oversight', 'tab' => 'Revenue'],
        ['key' => 'audit', 'href' => APP_URL . '/admin/audit-logs.php', 'label' => 'Audit log', 'bn' => '', 'icon' => 'bi-shield-check', 'group' => 'Oversight'],
        ['key' => 'chatbot', 'href' => APP_URL . '/admin/chatbot-settings.php', 'label' => 'Assistant settings', 'bn' => '', 'icon' => 'bi-chat-dots', 'group' => 'Oversight'],
    ];
    foreach ($items as &$item) {
        $item['active'] = ($item['key'] === $active);
    }
    return $items;
}

/**
 * Start a competition portal page (sets common vars + opens shell)
 */
function mc_portal_begin(array $cfg): void {
    $GLOBALS['portalRole'] = $cfg['role'];
    $GLOBALS['portalRoleBn'] = $cfg['roleBn'];
    $GLOBALS['portalAccent'] = $cfg['accent'];
    $GLOBALS['portalUser'] = $cfg['user'];
    $GLOBALS['portalMeta'] = $cfg['meta'];
    $GLOBALS['portalBanner'] = $cfg['banner'] ?? null;
    $GLOBALS['portalTitle'] = $cfg['title'];
    $GLOBALS['portalSubtitle'] = $cfg['subtitle'] ?? '';
    $GLOBALS['portalNav'] = $cfg['nav'];
    $GLOBALS['pageTitle'] = ($cfg['title'] ?? 'MedCore') . ' — MedCore';
    extract($GLOBALS, EXTR_SKIP);
    require dirname(__DIR__) . '/layout/portal_shell_start.php';
}

function mc_portal_end(): void {
    require dirname(__DIR__) . '/layout/portal_shell_end.php';
}
