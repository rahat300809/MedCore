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

if ($symptoms === '') {
    echo json_encode(['success' => false, 'message' => 'অনুগ্রহ করে রোগের লক্ষণ লিখুন।']);
    exit;
}

$patientId = (isset($_SESSION['role']) && $_SESSION['role'] === 'PATIENT') ? (int)($_SESSION['patient_id'] ?? 0) : 0;

$rag = RagService::retrieve($symptoms, [
    'patient_id' => $patientId,
    'include_clinical_kb' => true,
    'include_doctors' => true,
    'limit' => 8,
]);

// Extract available doctor directory rows from DB for deterministic ID matching
$doctorCatalog = [];
try {
    $db = getDB();
    $stmt = $db->query("
        SELECT d.id, d.full_name, d.specialization, d.qualification, d.consultation_fee,
               d.rating_score, d.available_time,
               dh.hospital_id, dh.department_id,
               h.name AS hospital_name
        FROM doctors d
        JOIN doctor_hospitals dh ON dh.doctor_id = d.id AND dh.status = 'APPROVED'
        JOIN hospitals h ON h.id = dh.hospital_id
        WHERE d.verification_status = 'VERIFIED'
        ORDER BY d.rating_score DESC, d.rating_count DESC
        LIMIT 25
    ");
    $doctorCatalog = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (\Throwable $e) {
    $doctorCatalog = [];
}

$ragContext = $rag['context_text'] ?: 'Standard clinical specialties available.';

$prompt = <<<PROMPT
You are MedCore Emergency & Specialist Triage RAG Assistant in Bangladesh.
Evaluate the patient's described symptoms strictly using the RETRIEVED RAG EVIDENCE below.

### RETRIEVED RAG EVIDENCE:
{$ragContext}

### PATIENT SYMPTOMS:
"{$symptoms}"

### TASKS:
1. Classify clinical urgency: "ROUTINE", "URGENT", or "EMERGENCY" (e.g. crushing chest pain, stroke signs, severe breathing distress, heavy bleeding = EMERGENCY).
2. Recommend the primary medical specialty from the MedCore catalog (e.g. Cardiology, Internal Medicine, Gastroenterology, Pediatrics, Neurology, Orthopedics).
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
$ch = curl_init(GROQ_API_URL);
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => json_encode([
        'model' => $model,
        'messages' => [['role' => 'user', 'content' => $prompt]],
        'temperature' => 0.1,
        'max_tokens' => 650,
    ]),
    CURLOPT_HTTPHEADER => [
        'Authorization: Bearer ' . GROQ_API_KEY,
        'Content-Type: application/json'
    ],
    CURLOPT_TIMEOUT => 12,
    CURLOPT_SSL_VERIFYPEER => false,
]);
$resp = curl_exec($ch);
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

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
        $urg = 'URGENT';
        $warn = 'তীব্র বুকে ব্যথা, ঘাম বা শ্বাসকষ্ট হলে অবিলম্বে নিকটস্থ হাসপাতালের জরুরি বিভাগে যান অথবা ৯৯৯-এ কল করুন।';
    } elseif (str_contains($exp, 'gastroenterology')) {
        $spec = 'Gastroenterology';
    } elseif (str_contains($exp, 'pediatrics')) {
        $spec = 'Pediatrics';
    } elseif (str_contains($exp, 'neurology')) {
        $spec = 'Neurology';
    }
    $parsed = [
        'urgency' => $urg,
        'recommended_specialty' => $spec,
        'reasoning_bn' => "আপনার লক্ষণের ভিত্তিতে {$spec} বিশেষজ্ঞ ডাক্তারের পরামর্শ নেওয়া সবচেয়ে উপযুক্ত।",
        'emergency_warning_bn' => $warn,
        'recommended_doctor_ids' => [],
    ];
}

// Match real doctors from catalog
$recSpec = strtolower((string)($parsed['recommended_specialty'] ?? ''));
$recIds = array_map('intval', $parsed['recommended_doctor_ids'] ?? []);
$matchedDocs = [];

foreach ($doctorCatalog as $doc) {
    if (in_array((int)$doc['id'], $recIds, true)) {
        $matchedDocs[] = $doc;
    }
}
if (empty($matchedDocs)) {
    foreach ($doctorCatalog as $doc) {
        if ($recSpec !== '' && str_contains(strtolower($doc['specialization'] ?? ''), $recSpec)) {
            $matchedDocs[] = $doc;
        }
    }
}
if (empty($matchedDocs) && !empty($doctorCatalog)) {
    $matchedDocs = array_slice($doctorCatalog, 0, 2);
}

echo json_encode([
    'success' => true,
    'urgency' => strtoupper((string)($parsed['urgency'] ?? 'ROUTINE')),
    'recommended_specialty' => $parsed['recommended_specialty'] ?? 'Internal Medicine',
    'reasoning_bn' => $parsed['reasoning_bn'] ?? '',
    'emergency_warning_bn' => $parsed['emergency_warning_bn'] ?? '',
    'matched_doctors' => array_slice($matchedDocs, 0, 2),
    'rag_sources' => $rag['sources'] ?? [],
], JSON_UNESCAPED_UNICODE);
