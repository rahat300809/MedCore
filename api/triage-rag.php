<?php
/**
 * MedCore RAG Symptom Triage & Smart Specialist Matcher API
 * Uses Hybrid RAG (Clinical Triage KB + Verified Doctor Directory + Patient EHR if logged in)
 * + Groq AI to classify urgency (ROUTINE / URGENT / EMERGENCY), recommend specialty,
 * and return best-matching verified doctors with 1-click booking payloads.
 */
if (file_exists(__DIR__ . '/../app/middleware/AuthMiddleware.php')) {
    require_once __DIR__ . '/../app/middleware/AuthMiddleware.php';
    require_once __DIR__ . '/../app/config/chatbot.php';
    require_once __DIR__ . '/../app/services/RagService.php';
} else {
    require_once __DIR__ . '/../../app/middleware/AuthMiddleware.php';
    require_once __DIR__ . '/../../app/config/chatbot.php';
    require_once __DIR__ . '/../../app/services/RagService.php';
}

initSession();
header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'message' => 'POST request required.']);
    exit;
}

$raw = file_get_contents('php://input');
$body = json_decode($raw, true) ?: $_POST;
$symptoms = trim((string)($body['symptoms'] ?? $body['query'] ?? ''));
$district = trim((string)($body['district'] ?? ''));

if ($symptoms === '') {
    echo json_encode(['success' => false, 'message' => 'অনুগ্রহ করে রোগের লক্ষণ লিখুন।']);
    exit;
}

$patientId = (isset($_SESSION['role']) && $_SESSION['role'] === 'PATIENT') ? (int)($_SESSION['patient_id'] ?? 0) : 0;

$rag = RagService::retrieve($symptoms . ($district !== '' ? ' ' . $district : ''), [
    'patient_id' => $patientId,
    'include_clinical_kb' => true,
    'include_doctors' => true,
    'limit' => 8,
]);

// Extract available doctor directory rows from DB (prefer selected district)
$doctorCatalog = [];
$districtMatched = false;
try {
    $db = getDB();
    $baseSql = "
        SELECT d.id, d.full_name, d.specialization, d.qualification, d.consultation_fee,
               d.rating_score, d.available_time,
               dh.hospital_id, dh.department_id,
               h.name AS hospital_name, COALESCE(NULLIF(h.district,''), h.city) AS hospital_district
        FROM doctors d
        JOIN doctor_hospitals dh ON dh.doctor_id = d.id AND dh.status = 'APPROVED'
        JOIN hospitals h ON h.id = dh.hospital_id
        WHERE d.verification_status = 'VERIFIED'
    ";
    if ($district !== '') {
        $stmt = $db->prepare($baseSql . " AND (h.district = ? OR h.city = ?) ORDER BY d.rating_score DESC, d.rating_count DESC LIMIT 25");
        $stmt->execute([$district, $district]);
        $doctorCatalog = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $districtMatched = !empty($doctorCatalog);
    }
    if (empty($doctorCatalog)) {
        $stmt = $db->query($baseSql . " ORDER BY d.rating_score DESC, d.rating_count DESC LIMIT 25");
        $doctorCatalog = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
} catch (\Throwable $e) {
    $doctorCatalog = [];
}

$ragContext = $rag['context_text'] ?: 'Standard clinical specialties available.';

$prompt = <<<PROMPT
You are MedCore Emergency & Specialist Triage RAG Assistant in Bangladesh.
Evaluate the patient's described symptoms strictly using the RETRIEVED RAG EVIDENCE below.

### RETRIEVED RAG EVIDENCE:
{$ragContext}

### PATIENT SYMPTOMS (may be Bangla, English, or Banglish, which is Bangla in English letters with loose spelling; work out the meaning first):
"{$symptoms}"

### TASKS:
1. Classify clinical urgency: "ROUTINE", "URGENT", or "EMERGENCY" (e.g. crushing chest pain, stroke signs, severe breathing distress, heavy bleeding = EMERGENCY).
2. Recommend one specialty, copied exactly from this list: Cardiology, Dermatology, ENT, Gastroenterology, Gynecology & Obstetrics, Internal Medicine, Neurology, Ophthalmology, Orthopedics, Pediatrics. A baby or child always goes to Pediatrics. Chest pain goes to Cardiology.
3. Explain why in 1-2 simple, reassuring sentences in Bengali (and a short 1-line emergency warning in Bengali if URGENT/EMERGENCY).
4. Pick up to 2 matching Doctor IDs from the RAG doctor directory chunks above.

Return strictly valid JSON:
{
  "urgency": "ROUTINE" | "URGENT" | "EMERGENCY",
  "recommended_specialty": "Exact specialty name",
  "reasoning_bn": "সহজ বাংলায় সংক্ষিপ্ত ব্যাখ্যা ও পরামর্শ",
  "emergency_warning_bn": "জরুরি সতর্কবার্তা (যদি থাকে, নতুবা খালি স্ট্রিং)",
  "recommended_doctor_ids": [1, 2]
}
Return raw JSON only.
PROMPT;

$parsed = null;
$model = defined('GROQ_MODEL') ? GROQ_MODEL : 'qwen/qwen3.8-27b';
[$httpCode, $resp] = mc_ai_post([
    'model' => $model,
    'mc_json' => true,
    'messages' => [['role' => 'user', 'content' => $prompt]],
    'temperature' => 0.1,
    'max_tokens' => 650,
], 12);

if ($httpCode === 200 && $resp) {
    $d = json_decode($resp, true);
    $rawTxt = preg_replace('/<think>[\s\S]*?<\/think>/i', '', (string)($d['choices'][0]['message']['content'] ?? ''));
    $clean = preg_replace('/^```(?:json)?\s*/i', '', trim($rawTxt));
    $clean = preg_replace('/\s*```$/', '', $clean);
    $parsed = json_decode($clean, true);
}

if (!is_array($parsed) || empty($parsed['recommended_specialty'])) {
    // Deterministic triage fallback grounded on RAG expansion
    $exp = RagService::expandQuery($symptoms);
    $spec = 'Internal Medicine';
    $urg = 'ROUTINE';
    $warn = '';
    if (str_contains($exp, 'cardiology') || str_contains($exp, 'chest')) {
        $spec = 'Cardiology';
        $urg = str_contains($exp, 'chest') && str_contains($exp, 'dyspnea') ? 'EMERGENCY' : 'URGENT';
        $warn = 'তীব্র বুকে ব্যথা, ঘাম বা শ্বাসকষ্ট হলে অবিলম্বে নিকটস্থ হাসপাতালের জরুরি বিভাগে যান অথবা ৯৯৯-এ কল করুন।';
    } elseif (str_contains($exp, 'pediatrics')) {
        $spec = 'Pediatrics';
    } elseif (str_contains($exp, 'gastroenterology')) {
        $spec = 'Gastroenterology';
    } elseif (str_contains($exp, 'neurology')) {
        $spec = 'Neurology';
    } else {
        foreach (['dermatology' => 'Dermatology', 'ophthalmology' => 'Ophthalmology', 'ear nose throat' => 'ENT', 'orthopedics' => 'Orthopedics', 'gynecology' => 'Gynecology & Obstetrics'] as $word => $name) {
            if (str_contains($exp, $word)) { $spec = $name; break; }
        }
    }
    $parsed = [
        'urgency' => $urg,
        'recommended_specialty' => $spec,
        'reasoning_bn' => "আপনার লক্ষণের ভিত্তিতে {$spec} বিশেষজ্ঞ ডাক্তারের পরামর্শ নেওয়া সবচেয়ে উপযুক্ত।",
        'emergency_warning_bn' => $warn,
        'recommended_doctor_ids' => [],
    ];
}

// Match real doctors from catalog (preferring selected district & recommended specialty)
$recSpec = strtolower((string)($parsed['recommended_specialty'] ?? ''));
$recIds = array_map('intval', $parsed['recommended_doctor_ids'] ?? []);
$matchedDocs = [];
$seenDocIds = [];

// The short catalog above may hold nobody from this specialty, so look the specialty up directly
if ($recSpec !== '' && isset($baseSql)) {
    try {
        $specSql = $baseSql . ' AND LOWER(d.specialization) LIKE ?';
        $order = ' ORDER BY d.rating_score DESC, d.rating_count DESC LIMIT 5';
        $found = [];
        if ($district !== '') {
            $stmt = $db->prepare($specSql . ' AND (h.district = ? OR h.city = ?)' . $order);
            $stmt->execute(["%{$recSpec}%", $district, $district]);
            $found = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $districtMatched = !empty($found);
        }
        if (!$found) {
            $stmt = $db->prepare($specSql . $order);
            $stmt->execute(["%{$recSpec}%"]);
            $found = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }
        $doctorCatalog = array_merge($found, $doctorCatalog);
    } catch (\Throwable $e) {
        error_log('Triage specialty lookup: ' . $e->getMessage());
    }
}

foreach ($doctorCatalog as $doc) {
    $did = (int)$doc['id'];
    if ($recSpec !== '' && str_contains(strtolower($doc['specialization'] ?? ''), $recSpec) && !isset($seenDocIds[$did])) {
        $matchedDocs[] = $doc;
        $seenDocIds[$did] = true;
    }
}
if (empty($matchedDocs)) {
    foreach ($doctorCatalog as $doc) {
        $did = (int)$doc['id'];
        if (in_array($did, $recIds, true) && !isset($seenDocIds[$did])) {
            $matchedDocs[] = $doc;
            $seenDocIds[$did] = true;
        }
    }
}
if (empty($matchedDocs) && !empty($doctorCatalog)) {
    foreach ($doctorCatalog as $doc) {
        $did = (int)$doc['id'];
        if (!isset($seenDocIds[$did])) {
            $matchedDocs[] = $doc;
            $seenDocIds[$did] = true;
        }
    }
}

echo json_encode([
    'success' => true,
    'urgency' => strtoupper((string)($parsed['urgency'] ?? 'ROUTINE')),
    'recommended_specialty' => $parsed['recommended_specialty'] ?? 'Internal Medicine',
    'reasoning_bn' => $parsed['reasoning_bn'] ?? '',
    'emergency_warning_bn' => $parsed['emergency_warning_bn'] ?? '',
    'district' => $district,
    'district_matched' => $districtMatched,
    'matched_doctors' => array_slice($matchedDocs, 0, 3),
    'rag_sources' => $rag['sources'] ?? [],
], JSON_UNESCAPED_UNICODE);
