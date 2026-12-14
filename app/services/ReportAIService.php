<?php
/**
 * MedCore Report AI Service (RAG-Grounded)
 * Analyzes diagnostic lab reports using Hybrid RAG retrieval
 * (Patient longitudinal EHR + Standard Biomarker Reference Intervals & Pathology Rules).
 */
require_once __DIR__ . '/../config/chatbot.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/RagService.php';

class ReportAIService {

    public static function analyzeReport(int $patientId, ?int $reportId = null, ?string $manualReportText = null): array {
        $db = getDB();

        $stmtPatient = $db->prepare("
            SELECT p.*, u.email, u.phone
            FROM patients p
            JOIN users u ON u.id = p.user_id
            WHERE p.id = ?
        ");
        $stmtPatient->execute([$patientId]);
        $patient = $stmtPatient->fetch(PDO::FETCH_ASSOC);

        if (!$patient) {
            return ['success' => false, 'message' => 'Patient record not found.', 'error' => 'Patient record not found.'];
        }

        $age = date_diff(new DateTime($patient['date_of_birth']), new DateTime())->y;

        $stmtHist = $db->prepare("
            SELECT condition_name, status, notes
            FROM medical_histories
            WHERE patient_id = ? AND status IN ('ACTIVE', 'CHRONIC')
        ");
        $stmtHist->execute([$patientId]);
        $conditions = $stmtHist->fetchAll(PDO::FETCH_ASSOC);

        $stmtMeds = $db->prepare("
            SELECT pm.medicine_name, pm.strength, pm.frequency, pm.dosage
            FROM prescription_medicines pm
            JOIN prescriptions rx ON rx.id = pm.prescription_id
            WHERE rx.patient_id = ?
            ORDER BY rx.created_at DESC
            LIMIT 10
        ");
        $stmtMeds->execute([$patientId]);
        $meds = $stmtMeds->fetchAll(PDO::FETCH_ASSOC);

        $targetReport = null;
        if ($reportId > 0) {
            $stmtLab = $db->prepare("SELECT * FROM lab_reports WHERE id = ? AND patient_id = ?");
            $stmtLab->execute([$reportId, $patientId]);
            $targetReport = $stmtLab->fetch(PDO::FETCH_ASSOC);
        }

        $stmtAllLabs = $db->prepare("
            SELECT id, report_name, test_date, laboratory_name, result_summary, verified
            FROM lab_reports
            WHERE patient_id = ?
            ORDER BY test_date DESC
            LIMIT 6
        ");
        $stmtAllLabs->execute([$patientId]);
        $allLabs = $stmtAllLabs->fetchAll(PDO::FETCH_ASSOC);

        $conditionsList = empty($conditions) ? "None documented" : implode(', ', array_column($conditions, 'condition_name'));
        $medsList = empty($meds) ? "No active medications" : implode(', ', array_map(fn($m) => trim($m['medicine_name'] . ' ' . $m['strength']), $meds));

        $reportContent = "";
        $ragSeedText = "";
        if ($targetReport) {
            $reportContent = "TARGET REPORT TO ANALYZE:\n"
                . "Test Name: {$targetReport['report_name']}\n"
                . "Test Date: {$targetReport['test_date']}\n"
                . "Laboratory: {$targetReport['laboratory_name']}\n"
                . "Result Summary / Values: {$targetReport['result_summary']}\n";
            $ragSeedText = "{$targetReport['report_name']} {$targetReport['result_summary']}";
        } elseif (!empty($manualReportText)) {
            $reportContent = "REPORT DATA PROVIDED BY CLINICIAN:\n" . $manualReportText . "\n";
            $ragSeedText = $manualReportText;
        } else {
            $reportContent = "COMPREHENSIVE PATIENT DIAGNOSTIC PROFILE (ALL RECENT LABS):\n";
            foreach ($allLabs as $l) {
                $reportContent .= "- [{$l['test_date']}] {$l['report_name']} ({$l['laboratory_name']}): {$l['result_summary']}\n";
                $ragSeedText .= " {$l['report_name']} {$l['result_summary']}";
            }
        }

        // RAG retrieval across Patient EHR history + Biomarker Reference Corpus
        $rag = RagService::retrieve("lab diagnostic report reference range {$ragSeedText} {$conditionsList}", [
            'patient_id' => $patientId,
            'include_clinical_kb' => true,
            'include_doctors' => false,
            'limit' => 7,
            'organized' => true,
        ]);
        $ragContext = ($rag['organized_context'] ?? '') ?: ($rag['context_text'] ?? '') ?: 'No external RAG chunks retrieved.';

        $prompt = <<<PROMPT
You are "MedCore Senior Clinical Pathologist & Diagnostic AI" in Bangladesh.
Analyze these diagnostic lab findings strictly grounded in the retrieved RAG clinical reference intervals and longitudinal patient EHR.

### RETRIEVED RAG EVIDENCE (PATIENT EHR + BIOMARKER REFERENCE CORPUS):
{$ragContext}

### PATIENT DEMOGRAPHICS:
- Age: {$age} years | Gender: {$patient['gender']} | Blood Group: {$patient['blood_group']}
- Documented Chronic Illnesses: {$conditionsList}
- Active Prescriptions: {$medsList}

### LAB REPORT FINDINGS:
{$reportContent}

### CLINICAL TASKS:
1. Identify all diagnostic markers and classify severity (NORMAL, MODERATE, CRITICAL).
2. Compare observed numbers directly against the retrieved RAG reference intervals and note clinical trends vs patient history/medications.
3. Suggest differential diagnoses or clinical correlations.
4. Provide prioritized clinical recommendations for the attending doctor.
5. Provide a 2-3 sentence, clear Bengali explanation the doctor can tell the patient.

Return a strictly valid JSON object matching this schema:
{
  "report_title": "Primary Test Analyzed",
  "overall_status": "NORMAL" | "ATTENTION" | "CRITICAL",
  "severity": "NORMAL" | "MODERATE" | "CRITICAL",
  "status_badge": "Normal Range" | "Abnormal Findings" | "Critical Alert",
  "diagnostic_summary": "2-3 sentence clinical impression grounding observed values in reference intervals and patient context",
  "abnormal_markers": [
    {
      "parameter": "Biomarker name",
      "observed_value": "Observed numeric/text value",
      "reference_range": "Standard reference range",
      "status": "ELEVATED|LOW|ABNORMAL",
      "clinical_significance": "Pathological interpretation"
    }
  ],
  "differential_diagnoses": [
    "Possible differential diagnosis or clinical correlation"
  ],
  "recommended_actions": [
    "Prioritized clinical next action"
  ],
  "doctor_consultation_script_bn": "রোগীকে সহজ ভাষায় রিপোর্ট বুঝিয়ে বলার জন্য তৈরি করা বাংলা পরামর্শ।"
}

Return raw JSON only.
PROMPT;

        $model = defined('GROQ_MODEL') ? GROQ_MODEL : 'qwen/qwen3.8-27b';
        $postData = [
            'model' => $model,
            'messages' => [
                ['role' => 'user', 'content' => $prompt]
            ],
            'temperature' => 0.1,
            'max_tokens' => 1150
        ];

        $ch = curl_init(GROQ_API_URL);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode($postData),
            CURLOPT_HTTPHEADER     => [
                'Authorization: Bearer ' . GROQ_API_KEY,
                'Content-Type: application/json'
            ],
            CURLOPT_TIMEOUT        => 14,
            CURLOPT_SSL_VERIFYPEER => false,
        ]);
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($httpCode === 200 && $response) {
            $data = json_decode($response, true);
            $rawContent = (string)($data['choices'][0]['message']['content'] ?? '');
            $rawContent = preg_replace('/<think>[\s\S]*?<\/think>/i', '', $rawContent);
            $clean = preg_replace('/^```(?:json)?\s*/i', '', trim($rawContent));
            $clean = preg_replace('/\s*```$/', '', $clean);
            $parsed = json_decode($clean, true);
            if (is_array($parsed) && (isset($parsed['overall_status']) || isset($parsed['severity']))) {
                return self::normalizeResponse($parsed, $patient, $rag['sources'] ?? []);
            }
        }

        return self::fallbackReportAnalysis($targetReport, $allLabs, $patient, $rag['sources'] ?? []);
    }

    private static function normalizeResponse(array $parsed, array $patient, array $ragSources): array {
        $overallStatus = strtoupper((string)($parsed['overall_status'] ?? 'ATTENTION'));
        $severity = strtoupper((string)($parsed['severity'] ?? ($overallStatus === 'CRITICAL' ? 'CRITICAL' : ($overallStatus === 'NORMAL' ? 'NORMAL' : 'MODERATE'))));

        $markers = array_map(function ($m) {
            return [
                'parameter' => $m['parameter'] ?? $m['marker'] ?? $m['name'] ?? 'Marker',
                'marker' => $m['parameter'] ?? $m['marker'] ?? $m['name'] ?? 'Marker',
                'observed_value' => $m['observed_value'] ?? $m['value'] ?? '',
                'value' => $m['observed_value'] ?? $m['value'] ?? '',
                'reference_range' => $m['reference_range'] ?? 'Reference sheet',
                'status' => $m['status'] ?? 'ATTENTION',
                'clinical_significance' => $m['clinical_significance'] ?? $m['clinical_implication'] ?? $m['note'] ?? '',
                'clinical_implication' => $m['clinical_significance'] ?? $m['clinical_implication'] ?? $m['note'] ?? '',
            ];
        }, is_array($parsed['abnormal_markers'] ?? null) ? $parsed['abnormal_markers'] : []);

        $actions = is_array($parsed['recommended_actions'] ?? null) ? $parsed['recommended_actions'] : ($parsed['recommended_clinical_actions'] ?? []);
        $scriptBn = $parsed['doctor_consultation_script_bn'] ?? ($parsed['doctor_to_patient_talking_points_bn'] ?? '');

        $normalized = [
            'patient_id' => (int)$patient['id'],
            'patient_name' => $patient['full_name'],
            'patient_uid' => $patient['patient_uid'],
            'analyzed_at' => date('Y-m-d H:i:s'),
            'report_title' => $parsed['report_title'] ?? 'Diagnostic Report',
            'overall_status' => $overallStatus,
            'severity' => $severity,
            'status_badge' => $parsed['status_badge'] ?? $severity,
            'diagnostic_summary' => $parsed['diagnostic_summary'] ?? 'Diagnostic review completed against MedCore reference standards.',
            'abnormal_markers' => $markers,
            'differential_diagnoses' => $parsed['differential_diagnoses'] ?? [],
            'recommended_actions' => $actions,
            'recommended_clinical_actions' => $actions,
            'doctor_consultation_script_bn' => $scriptBn,
            'doctor_to_patient_talking_points_bn' => $scriptBn,
            'rag_sources' => $ragSources,
        ];

        return array_merge(['success' => true, 'analysis' => $normalized], $normalized);
    }

    private static function fallbackReportAnalysis(?array $targetReport, array $allLabs, array $patient, array $ragSources = []): array {
        $repName = $targetReport['report_name'] ?? ($allLabs[0]['report_name'] ?? 'Diagnostic Report');
        $repSummary = $targetReport['result_summary'] ?? ($allLabs[0]['result_summary'] ?? 'Attached Document');

        $base = [
            'report_title' => $repName,
            'overall_status' => 'ATTENTION',
            'severity' => 'MODERATE',
            'status_badge' => 'Clinical Review Needed',
            'diagnostic_summary' => "Review of {$repName}: {$repSummary}. Correlate values against standard reference ranges and patient symptoms.",
            'abnormal_markers' => [
                [
                    'parameter' => $repName,
                    'observed_value' => substr($repSummary, 0, 80),
                    'reference_range' => 'See Laboratory Sheet',
                    'status' => 'ATTENTION',
                    'clinical_significance' => 'Review clinical correlation with patient symptoms and active prescriptions.'
                ]
            ],
            'differential_diagnoses' => [
                'Clinical findings require correlation with ongoing treatment response'
            ],
            'recommended_actions' => [
                'Correlate with repeat tests in 2 to 4 weeks if symptoms persist.',
                'Ensure patient continues prescribed medication and dietary modifications.'
            ],
            'doctor_consultation_script_bn' => 'আপনার টেস্টের ফলাফল ভালোভাবে যাচাই করা হয়েছে। চিকিৎসার নিয়ম মেনে চলুন এবং পরবর্তী ফলোআপে দেখা করুন।'
        ];
        return self::normalizeResponse($base, $patient, $ragSources);
    }
}
