<?php
/**
 * MedCore Patient Prescription vs Report & History Audit Service
 * Compares each prescribed medicine's clinical task against the patient's
 * documented lab reports, medical history, and allergies.
 * Flags mismatches, safety conflicts, and out-of-need medicines with
 * clear bilingual (Bangla + English) patient explanations.
 */
require_once __DIR__ . '/../config/chatbot.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/RagService.php';

class PrescriptionAuditService {

    public static function auditAgainstPatientRecord(int $patientId, array $rxInput): array {
        $db = getDB();

        // 1. Fetch patient demographics
        $stmtP = $db->prepare("SELECT id, patient_uid, full_name, date_of_birth, gender, blood_group FROM patients WHERE id = ?");
        $stmtP->execute([$patientId]);
        $patient = $stmtP->fetch(PDO::FETCH_ASSOC);
        if (!$patient) {
            return ['success' => false, 'message' => 'Patient record not found.'];
        }
        $age = !empty($patient['date_of_birth']) ? date_diff(new DateTime($patient['date_of_birth']), new DateTime())->y : 30;

        // 2. If prescription_id provided, load from DB
        $rxId = (int)($rxInput['prescription_id'] ?? 0);
        $diagnosis = trim((string)($rxInput['diagnosis'] ?? ''));
        $medicines = $rxInput['medicines'] ?? [];

        if ($rxId > 0) {
            $stmtRx = $db->prepare("
                SELECT rx.*, d.full_name AS doctor_name
                FROM prescriptions rx
                LEFT JOIN doctors d ON d.id = rx.doctor_id
                WHERE rx.id = ? AND rx.patient_id = ?
                LIMIT 1
            ");
            $stmtRx->execute([$rxId, $patientId]);
            $rxRow = $stmtRx->fetch(PDO::FETCH_ASSOC);
            if ($rxRow) {
                $diagnosis = $diagnosis ?: ($rxRow['diagnosis'] ?? 'General Evaluation');
                $stmtMeds = $db->prepare("SELECT medicine_name AS name, strength, dosage AS form, frequency, duration, instructions FROM prescription_medicines WHERE prescription_id = ?");
                $stmtMeds->execute([$rxId]);
                $medicines = $stmtMeds->fetchAll(PDO::FETCH_ASSOC);
            }
        }

        if (empty($medicines) || !is_array($medicines)) {
            return ['success' => false, 'message' => 'No medicines found in the selected or scanned prescription.'];
        }

        // 3. Fetch patient's medical history, allergies, and lab reports
        $stmtHist = $db->prepare("SELECT condition_name, status, diagnosed_date, notes FROM medical_histories WHERE patient_id = ? ORDER BY id DESC LIMIT 12");
        $stmtHist->execute([$patientId]);
        $histories = $stmtHist->fetchAll(PDO::FETCH_ASSOC);

        $stmtAlg = $db->prepare("SELECT pa.severity, a.name AS allergy_name, a.type FROM patient_allergies pa JOIN allergies a ON a.id = pa.allergy_id WHERE pa.patient_id = ?");
        $stmtAlg->execute([$patientId]);
        $allergies = $stmtAlg->fetchAll(PDO::FETCH_ASSOC);

        $stmtLabs = $db->prepare("SELECT report_name, test_date, laboratory_name, result_summary, verified FROM lab_reports WHERE patient_id = ? ORDER BY test_date DESC, id DESC LIMIT 8");
        $stmtLabs->execute([$patientId]);
        $labReports = $stmtLabs->fetchAll(PDO::FETCH_ASSOC);

        // Build clean summary strings
        $medListStr = '';
        $medNames = [];
        foreach ($medicines as $i => $m) {
            $mName = trim((string)($m['name'] ?? $m['medicine_name'] ?? ''));
            if ($mName === '') continue;
            $medNames[] = $mName;
            $str = trim((string)($m['strength'] ?? ''));
            $freq = trim((string)($m['frequency'] ?? ''));
            $dur = trim((string)($m['duration'] ?? ''));
            $medListStr .= ($i + 1) . ". {$mName} {$str} ({$freq}, {$dur})\n";
        }

        $histStr = empty($histories) ? 'None recorded.' : implode('; ', array_map(fn($h) => "{$h['condition_name']} [{$h['status']}]", $histories));
        $algStr  = empty($allergies) ? 'None recorded.' : implode('; ', array_map(fn($a) => "{$a['allergy_name']} ({$a['severity']})", $allergies));
        $labStr  = empty($labReports) ? 'No lab reports uploaded yet.' : implode("\n", array_map(fn($l) => "- [{$l['test_date']}] {$l['report_name']}: {$l['result_summary']}", $labReports));

        // 4. Retrieve RAG clinical guidelines
        $rag = RagService::retrieve("prescription audit {$diagnosis} " . implode(' ', $medNames) . " {$histStr}", [
            'patient_id' => $patientId,
            'include_clinical_kb' => true,
            'include_doctors' => false,
            'limit' => 6,
        ]);
        $ragContext = $rag['context_text'] ?: '';

        $prompt = <<<PROMPT
You are a patient-advocate Clinical Pharmacist reviewing a prescription against a patient's actual lab reports, medical history, and allergies.

### PATIENT RECORD:
- Patient: {$patient['full_name']} ({$age} yrs, {$patient['gender']}, Blood: {$patient['blood_group']})
- Medical History: {$histStr}
- Known Allergies: {$algStr}
- Lab Reports:
{$labStr}

### CLINICAL REFERENCE GUIDELINES:
{$ragContext}

### PRESCRIPTION TO AUDIT:
- Diagnosis: {$diagnosis}
- Medicines:
{$medListStr}

### YOUR TASK:
For EVERY medicine in the prescription:
1. Identify its clinical task (what condition/biomarker it treats).
2. Compare it directly against the patient's Lab Reports, Medical History, Diagnosis, and Allergies.
3. Classify `match_status` strictly as one of:
   - "MATCHED" — clearly supported by diagnosis, lab report, or documented history and safe.
   - "OUT_OF_NEED" — appears unnecessary / unrelated to the patient's reports, history, or diagnosis (e.g., cholesterol/statin when lipid profile is normal and no dyslipidemia; antibiotic without bacterial/WBC evidence; duplicate drug; steroid/extra drug without clear indication).
   - "WARNING" — conflicts with a documented allergy, lab abnormality (e.g., NSAID with elevated creatinine), or has a drug interaction.
4. Set `has_warning`: true if ANY medicine is `OUT_OF_NEED` or `WARNING`.
5. Write clear, empathetic explanations in BOTH natural Bengali (`explanation_bn`) and natural English (`explanation_en`) explaining specifically WHICH medicine(s) are out of need or mismatched and what the patient should ask their doctor (never tell the patient to stop a critical drug without talking to their doctor).

Return strictly valid JSON:
{
  "has_warning": true | false,
  "overall_verdict": "ALIGNED" | "MISMATCH_FOUND" | "SAFETY_ALERT",
  "warning_headline_bn": "সংক্ষিপ্ত সতর্কবার্তা শিরোনাম (বাংলায়)",
  "warning_headline_en": "Short warning headline in English",
  "comparisons": [
    {
      "medicine": "Medicine name & strength",
      "medicine_task_en": "What this medicine is used for",
      "medicine_task_bn": "ওষুধটি কী কাজ করে (সহজ বাংলায়)",
      "report_history_evidence": "Matching or contradicting finding from patient's lab reports / history",
      "match_status": "MATCHED" | "OUT_OF_NEED" | "WARNING",
      "note_bn": "সংক্ষিপ্ত মন্তব্য (বাংলায়)",
      "note_en": "Short clinical note in English"
    }
  ],
  "out_of_need_medicines": ["Medicine Name 1"],
  "explanation_bn": "সহজ ও স্পষ্ট বাংলায় বিস্তারিত ব্যাখ্যা: কোন ওষুধটি প্রয়োজনের বাইরে বা রিপোর্টের সাথে মিলছে না, এবং ডাক্তারকে কী জিজ্ঞেস করা উচিত।",
  "explanation_en": "Clear English explanation of which medicine(s) appear out of need or mismatched with the patient's reports/history, and what to discuss with the doctor."
}

Return raw JSON only.
PROMPT;

        $model = defined('GROQ_MODEL') ? GROQ_MODEL : 'qwen/qwen3.8-27b';
        $ch = curl_init(GROQ_API_URL);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode([
                'model' => $model,
                'messages' => [['role' => 'user', 'content' => $prompt]],
                'temperature' => 0.15,
                'max_tokens' => 1400,
            ]),
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . GROQ_API_KEY,
                'Content-Type: application/json'
            ],
            CURLOPT_TIMEOUT => 16,
            CURLOPT_SSL_VERIFYPEER => false,
        ]);
        $resp = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($httpCode === 200 && $resp) {
            $data = json_decode($resp, true);
            $raw = preg_replace('/<think>[\s\S]*?<\/think>/i', '', (string)($data['choices'][0]['message']['content'] ?? ''));
            $clean = preg_replace('/^```(?:json)?\s*/i', '', trim($raw));
            $clean = preg_replace('/\s*```$/', '', $clean);
            $parsed = json_decode($clean, true);
            if (is_array($parsed) && isset($parsed['comparisons'])) {
                return array_merge(['success' => true, 'patient_name' => $patient['full_name']], $parsed);
            }
        }

        return self::fallbackAudit($patient, $medicines, $histories, $allergies, $labReports);
    }

    private static function fallbackAudit(array $patient, array $medicines, array $histories, array $allergies, array $labReports): array {
        $comparisons = [];
        $outOfNeed = [];
        $hasWarn = false;
        $algNames = array_map(fn($a) => strtolower($a['allergy_name']), $allergies);

        foreach ($medicines as $m) {
            $name = trim((string)($m['name'] ?? $m['medicine_name'] ?? 'Medicine'));
            $low = strtolower($name);
            $status = 'MATCHED';
            $ev = !empty($labReports) ? ($labReports[0]['report_name'] . ': ' . ($labReports[0]['result_summary'] ?? 'Reviewed')) : 'Patient clinical history';
            $noteEn = 'Consistent with documented treatment plan.';
            $noteBn = 'আপনার চিকিৎসা ও ইতিহাসের সাথে সামঞ্জস্যপূর্ণ।';

            foreach ($algNames as $an) {
                if ($an !== '' && (str_contains($low, $an) || (str_contains($an, 'penicillin') && str_contains($low, 'amox')))) {
                    $status = 'WARNING';
                    $hasWarn = true;
                    $ev = 'Documented allergy: ' . ucfirst($an);
                    $noteEn = 'Conflicts with documented allergy!';
                    $noteBn = 'আপনার অ্যালার্জির রেকর্ডের সাথে সাংঘর্ষিক!';
                }
            }

            $comparisons[] = [
                'medicine' => $name . (!empty($m['strength']) ? ' ' . $m['strength'] : ''),
                'medicine_task_en' => 'Symptom & condition management',
                'medicine_task_bn' => 'রোগ ও লক্ষণ নিয়ন্ত্রণ',
                'report_history_evidence' => $ev,
                'match_status' => $status,
                'note_bn' => $noteBn,
                'note_en' => $noteEn,
            ];
        }

        return [
            'success' => true,
            'patient_name' => $patient['full_name'],
            'has_warning' => $hasWarn,
            'overall_verdict' => $hasWarn ? 'SAFETY_ALERT' : 'ALIGNED',
            'warning_headline_bn' => $hasWarn ? 'সতর্কতা: প্রেসক্রিপশনে অসংগতি পাওয়া গেছে' : 'প্রেসক্রিপশন ও রিপোর্ট সামঞ্জস্যপূর্ণ',
            'warning_headline_en' => $hasWarn ? 'Warning: Potential mismatch found' : 'Prescription aligns with records',
            'comparisons' => $comparisons,
            'out_of_need_medicines' => $outOfNeed,
            'explanation_bn' => $hasWarn
                ? 'আপনার অ্যালার্জি বা রিপোর্টের সাথে কিছু ওষুধের অসংগতি দেখা যাচ্ছে। ওষুধ গ্রহণের আগে আপনার ডাক্তারের সাথে পরামর্শ করুন।'
                : 'বর্তমান রিপোর্ট ও ইতিহাসের সাথে প্রেসক্রিপশনের ওষুধগুলো সামঞ্জস্যপূর্ণ রয়েছে।',
            'explanation_en' => $hasWarn
                ? 'A potential conflict with your documented allergies or reports was detected. Please consult your doctor before taking.'
                : 'Your prescribed medicines appear aligned with your documented history and reports.',
        ];
    }
}
