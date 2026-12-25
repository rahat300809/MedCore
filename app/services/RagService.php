<?php
/**
 * MedCore Clinical & EHR Retrieval-Augmented Generation (RAG) Engine
 *
 * Performs bilingual (Bangla / Banglish / English) query expansion,
 * indexes live database EHR chunks (allergies, meds, conditions, labs, appointments),
 * live verified doctor/hospital directory chunks, and curated clinical/ACLS/DDI guidelines,
 * then retrieves & scores top-K relevant context chunks for grounded Groq AI inference.
 */
require_once __DIR__ . '/../config/database.php';

class RagService {

    /**
     * Curated clinical pharmacology, lab pathology, AHA ACLS, and MedCore platform RAG corpus
     */
    private static function getClinicalCorpus(): array {
        return [
            [
                'id' => 'KB-DDI-01',
                'source_type' => 'clinical_kb',
                'title' => 'Penicillin & Beta-Lactam Allergy Cross-Reactivity',
                'tags' => 'allergy penicillin amoxicillin ampicillin augmentin moxaclav cephalosporin rash anaphylaxis beta lactam antibiotic',
                'content' => 'Patients with documented Penicillin allergy must NEVER receive Amoxicillin, Ampicillin, Co-amoxiclav (Moxaclav), or Piperacillin. Risk of cross-reactivity with first-generation cephalosporins exists; consider macrolides (Azithromycin) or alternative non-beta-lactam classes based on culture.'
            ],
            [
                'id' => 'KB-DDI-02',
                'source_type' => 'clinical_kb',
                'title' => 'NSAID Gastroprotection, Renal & Anticoagulant Interaction',
                'tags' => 'nsaid ketorolac naproxen diclofenac ibuprofen aceclofenac aspirin warfarin clopidogrel creatinine kidney ulcer gastritis ppi omeprazole esomeprazole bleeding pain',
                'content' => 'NSAIDs (Naproxen, Ketorolac, Diclofenac, Aceclofenac, Ibuprofen) carry high GI ulcer/bleeding risk — pair with a PPI (Omeprazole/Esomeprazole/Pantoprazole) when indicated. Avoid NSAIDs in CKD / elevated Serum Creatinine (>1.3 mg/dL), active peptic ulcer, or dengue thrombocytopenia. Concurrent Warfarin/Clopidogrel + NSAID sharply increases major bleeding risk.'
            ],
            [
                'id' => 'KB-DDI-03',
                'source_type' => 'clinical_kb',
                'title' => 'Renal Dosing & Metformin Lactic Acidosis Guardrail',
                'tags' => 'metformin diabetes kidney renal creatinine egfr lactic acidosis contrast ckd sugar hba1c',
                'content' => 'Metformin is contraindicated if eGFR < 30 mL/min (or high Serum Creatinine >= 1.5 mg/dL) due to fatal lactic acidosis risk; reduce dose and monitor renal function when eGFR 30-45. Hold Metformin 48h around iodinated contrast studies.'
            ],
            [
                'id' => 'KB-DDI-04',
                'source_type' => 'clinical_kb',
                'title' => 'Cardiovascular Drugs: ACEi/ARB, Beta-Blockers & Potassium',
                'tags' => 'amlodipine losartan telmisartan ramipril enalapril bisoprolol atenolol spironolactone potassium hyperkalemia blood pressure hypertension cardiology',
                'content' => 'Combining ACE inhibitors (Ramipril/Enalapril) or ARBs (Losartan/Telmisartan) with Spironolactone or potassium supplements increases hyperkalemia risk — monitor serum K+ and Creatinine. Avoid combining non-dihydropyridine CCB (Verapamil/Diltiazem) with Beta-Blockers (Bisoprolol/Atenolol) due to bradycardia/AV block risk.'
            ],
            [
                'id' => 'KB-DDI-05',
                'source_type' => 'clinical_kb',
                'title' => 'Antibiotic Interactions: Fluoroquinolones, Macrolides & QT Risk',
                'tags' => 'azithromycin ciprofloxacin levofloxacin clarithromycin antacid calcium iron qt arrhythmia antibiotic fever infection',
                'content' => 'Azithromycin + Fluoroquinolones (Levofloxacin/Ciprofloxacin) or Ondansetron prolong QT interval and risk Torsades de Pointes arrhythmia. Ciprofloxacin/Levofloxacin chelate with Calcium, Iron, Zinc, or Antacids — separate administration by at least 2 hours.'
            ],
            [
                'id' => 'KB-DDI-06',
                'source_type' => 'clinical_kb',
                'title' => 'Statins Timing, Hepatotoxicity & Dengue/Paracetamol Safety',
                'tags' => 'atorvastatin rosuvastatin statin cholesterol lipid paracetamol napa fever dengue liver sgpt alt ast platelet',
                'content' => 'Short-acting statins (Simvastatin) work best at night; Atorvastatin/Rosuvastatin may be taken consistently once daily. Monitor ALT/SGPT and myalgia. In Bangladesh febrile illness, screen CBC platelets for Dengue before NSAID use — Paracetamol (max 4g/day adult, lower in liver disease) is the safe analgesic/antipyretic.'
            ],
            [
                'id' => 'KB-LAB-01',
                'source_type' => 'clinical_kb',
                'title' => 'Hematology Reference Intervals (CBC) & Bangladesh Dengue Protocol',
                'tags' => 'cbc hemoglobin hb wbc platelet hematocrit mcv anaemia infection dengue fever leukocytosis thrombocytopenia',
                'content' => 'Adult CBC reference ranges: Hemoglobin Male 13.0-17.0 g/dL, Female 12.0-15.0 g/dL (<10 moderate/severe anemia); WBC 4,000-11,000 /uL (>11k leukocytosis/infection, <4k leukopenia/viral-dengue); Platelets 150,000-450,000 /uL (<100,000 thrombocytopenia warning sign in Dengue fever, <50,000 critical bleeding watch, check rising Hematocrit >20%).'
            ],
            [
                'id' => 'KB-LAB-02',
                'source_type' => 'clinical_kb',
                'title' => 'Glycemic & Cardiometabolic Lab Thresholds (Diabetes & Lipids)',
                'tags' => 'fbs rbs hba1c glucose sugar diabetes lipid cholesterol ldl hdl triglyceride cardiac',
                'content' => 'Glycemic ranges: Fasting Blood Sugar (FBS) 70-99 mg/dL normal (3.9-5.5 mmol/L), >=126 mg/dL (7.0 mmol/L) diabetes; HbA1c <5.7% normal, 5.7-6.4% prediabetes, >=6.5% diabetes (target <7.0%). Lipid Profile targets: Total Cholesterol <200 mg/dL, LDL <100 mg/dL (<70 in ASCVD/high risk), Triglycerides <150 mg/dL, HDL >40 M / >50 F.'
            ],
            [
                'id' => 'KB-LAB-03',
                'source_type' => 'clinical_kb',
                'title' => 'Renal, Hepatic & Thyroid Biomarker Reference Intervals',
                'tags' => 'creatinine bun urea egfr kidney liver alt sgpt ast sgot bilirubin tsh thyroid',
                'content' => 'Renal: Serum Creatinine 0.7-1.2 mg/dL M / 0.6-1.1 F; >1.5 indicates significant renal impairment. Liver: ALT (SGPT) 7-56 U/L (BD clinical upper ~40), AST (SGOT) 10-40 U/L, Total Bilirubin 0.2-1.2 mg/dL. Thyroid: TSH 0.4-4.0 mIU/L (>4.5 hypothyroidism, <0.4 hyperthyroidism).'
            ],
            [
                'id' => 'KB-LAB-04',
                'source_type' => 'clinical_kb',
                'title' => 'Cardiac Biomarkers & Acute Coronary Syndrome (ACS) Triage',
                'tags' => 'troponin ecg st chest pain heart cardiac mi ischemia infarct infarction cardiology',
                'content' => 'Elevated Troponin-I above 99th percentile URL (typically >0.04 ng/mL or hs-TnI assay cutoff) with chest pain, dyspnea, diaphoresis, or ECG ST-T changes indicates acute myocardial injury/ACS. Requires urgent Cardiology emergency evaluation and serial troponin + ECG.'
            ],
            [
                'id' => 'KB-ACLS-01',
                'source_type' => 'clinical_kb',
                'title' => 'AHA ACLS Cardiac Arrest Algorithm (VF/pVT vs PEA/Asystole)',
                'tags' => 'code blue cpr shock defibrillation vfib vtach pea asystole epinephrine amiodarone rosc airway intubation acls arrest pulse',
                'content' => 'AHA ACLS Algorithm: Start high-quality CPR (100-120/min, depth 5-6 cm, minimize interruptions <10s, 2-min rhythm/pulse checks). Shockable VF/pVT: Immediate biphasic shock 200J -> 2 min CPR -> Shock -> Epinephrine 1mg IV/IO every 3-5 min -> after 3rd shock Amiodarone 300mg IV/IO (2nd dose 150mg). Non-shockable PEA/Asystole: Immediate Epinephrine 1mg IV/IO q3-5min + treat 5 H & 5 T reversible causes (Hypovolemia, Hypoxia, H+ Acidosis, Hypo/Hyperkalemia, Hypothermia; Tension pneumothorax, Tamponade, Toxins, PE, Coronary Thrombosis).'
            ],
            [
                'id' => 'KB-TRIAGE-01',
                'source_type' => 'clinical_kb',
                'title' => 'Symptom-to-Specialty Triage Guide & Red Flag Emergencies',
                'tags' => 'chest pain heart stroke weakness breath medicine cardiology neurology gastro pediatrics child baby fever headache ortho bone skin',
                'content' => 'Specialty routing: Chest pain, palpitations, hypertension, ankle swelling -> Cardiology. Fever, body ache, fatigue, cough, general infection, diabetes -> Internal Medicine. Acidity, epigastric burning, bloating, vomiting, diarrhea, jaundice -> Gastroenterology. Child/infant fever, cough, immunization, growth -> Pediatrics. Severe headache, migraine, seizures, numbness, stroke -> Neurology. Joint/fracture/back pain -> Orthopedics. RED FLAGS (Call 999 / ER STAT): Crushing chest pain radiating to arm/jaw, sudden unilateral weakness/slurred speech, severe dyspnea/cyanosis, anaphylaxis, unconsciousness.'
            ],
            [
                'id' => 'KB-PLATFORM-01',
                'source_type' => 'platform_kb',
                'title' => 'MedCore Consent Security, Short Lab Tokens & ICE Emergency Card',
                'tags' => 'medcore otp consent 30 minute session lab token lt ice emergency card qr privacy prescription',
                'content' => 'MedCore Core Security: Doctors cannot open patient records without patient consent approval (30-minute time-limited access session, revocable anytime). Prescriptions auto-generate short Lab Tokens (LT-XXXXX) valid for 30 days at any affiliated diagnostic lab; lab results sync directly to the patient EHR. Every citizen gets a public ICE Emergency QR card showing blood group and severe allergies without login.'
            ],
        ];
    }

    /**
     * Expand Bangla, Banglish, and English queries with medical synonyms for high-recall retrieval
     */
    public static function expandQuery(string $query): string {
        $q = mb_strtolower(trim($query), 'UTF-8');
        $synonymMap = [
            'বুক' => 'chest cardiac cardiology heart ecg troponin',
            'হার্ট' => 'heart cardiac cardiology ecg troponin',
            'শ্বাস' => 'breath dyspnea asthma lung cardiac',
            'পেট' => 'abdomen stomach gastroenterology acidity ulcer gastritis',
            'গ্যাস' => 'acidity gastritis ppi gastroenterology ulcer omeprazole',
            'অ্যাসিড' => 'acidity gastritis ppi gastroenterology',
            'জ্বর' => 'fever dengue cbc platelet paracetamol medicine',
            'ডেঙ্গু' => 'dengue platelet cbc fever nsaid',
            'কাশি' => 'cough respiratory medicine fever',
            'বাচ্চা' => 'pediatrics child pediatric infant fever',
            'শিশু' => 'pediatrics child pediatric infant',
            'মাথা' => 'headache migraine neurology stroke vertigo',
            'স্নায়ু' => 'neurology nerve numbness',
            'প্রেসার' => 'hypertension blood pressure amlodipine losartan cardiology',
            'রক্তচাপ' => 'hypertension blood pressure amlodipine losartan',
            'ডায়াবেটিস' => 'diabetes fbs hba1c sugar metformin insulin',
            'ডায়াবেটিস' => 'diabetes fbs hba1c sugar metformin insulin',
            'সুগার' => 'diabetes fbs hba1c sugar metformin',
            'কিডনি' => 'renal kidney creatinine egfr metformin nsaid',
            'লিভার' => 'liver hepatic sgpt alt ast bilirubin',
            'রিপোর্ট' => 'lab report diagnostic cbc creatinine hba1c lipid',
            'টেস্ট' => 'lab test diagnostic token cbc',
            'ওষুধ' => 'medication medicine drug prescription ddi allergy',
            'প্রেসক্রিপশন' => 'prescription medication medicine dose',
            'অ্যালার্জি' => 'allergy anaphylaxis penicillin beta lactam',
            'এলার্জি' => 'allergy anaphylaxis penicillin beta lactam',
            'বুকিং' => 'appointment serial doctor hospital fee',
            'সিরিয়াল' => 'appointment serial doctor hospital fee',
            'সিরিয়াল' => 'appointment serial doctor hospital fee',
            'ডাক্তার' => 'doctor specialist hospital appointment',
            'হ্যালো' => 'medcore platform guide doctor booking',
            'ব্যাখ্যা' => 'explanation medical term sidekick summary',
            'chest' => 'cardiology ecg troponin ischemia pain',
            'heart' => 'cardiology blood pressure ecg troponin',
            'stomach' => 'gastroenterology ulcer gastritis ppi',
            'fever' => 'dengue cbc platelet paracetamol medicine',
            'sugar' => 'diabetes fbs hba1c metformin',
            'kidney' => 'renal creatinine egfr metformin',
            'pain' => 'nsaid paracetamol ppi allergy',
        ];

        $extras = [];
        foreach ($synonymMap as $needle => $expansion) {
            if (mb_strpos($q, $needle, 0, 'UTF-8') !== false) {
                $extras[] = $expansion;
            }
        }

        // Bangla written in English letters. Whole words only, so "pet" does not match "petition".
        $banglish = [
            'buk|buke|buker|heart|hart' => 'chest cardiac cardiology heart ecg troponin',
            'shash|shas|sash|nishash|shaskosto' => 'breath dyspnea asthma lung',
            'pet|pete|peter|gas|gastric|acidity' => 'abdomen stomach gastroenterology acidity ulcer gastritis',
            'jor|jhor|jwor|joor' => 'fever dengue cbc platelet paracetamol medicine',
            'kashi|kasi|thanda' => 'cough respiratory medicine fever',
            'baccha|bacchar|bachchar|bacha|bachar|babu|babur|shishu|shishur' => 'pediatrics child infant',
            'matha|mathar|mathay|matharbetha' => 'headache migraine neurology vertigo',
            'pressure|presar|presher' => 'hypertension blood pressure cardiology',
            'diabetis|diabetics|sugar|suger' => 'diabetes fbs hba1c metformin insulin',
            'chamra|chamrar|chulkani|culkani' => 'skin itching rash dermatology',
            'chokh|chokhe|chokher|cokh' => 'eye vision ophthalmology',
            'kan|kane|kaner|gola|golay|nak' => 'ear nose throat ent',
            'har|harer|hatu|hatur|komor|komore|komorer' => 'bone joint back knee orthopedics',
            'gorbhoboti|gorvoboti|mashik|masik' => 'pregnancy period gynecology obstetrics',
            'betha|batha|bytha' => 'pain',
            'oshud|osud|ousod|oshudh' => 'medication medicine drug prescription',
            'daktar|doctar' => 'doctor specialist hospital appointment',
        ];
        foreach ($banglish as $words => $expansion) {
            if (preg_match('/\b(?:' . $words . ')\b/u', $q)) $extras[] = $expansion;
        }
        return trim($q . ' ' . implode(' ', $extras));
    }

    /**
     * Build live EHR chunks from DB for a specific patient
     */
    private static function getPatientEhrChunks(int $patientId): array {
        if ($patientId <= 0) return [];
        $chunks = [];

        try {
            $db = getDB();

            // 1. Patient demographics
            $stmtP = $db->prepare("SELECT id, patient_uid, full_name, date_of_birth, gender, blood_group FROM patients WHERE id = ?");
            $stmtP->execute([$patientId]);
            $p = $stmtP->fetch(PDO::FETCH_ASSOC);
            if ($p) {
                $age = !empty($p['date_of_birth']) ? date_diff(new DateTime($p['date_of_birth']), new DateTime())->y : 'Unknown';
                $chunks[] = [
                    'id' => 'EHR-PROFILE',
                    'source_type' => 'patient_ehr',
                    'title' => "Patient Profile ({$p['patient_uid']})",
                    'tags' => 'patient profile age gender blood group name record history ' . strtolower($p['full_name'] . ' ' . ($p['blood_group'] ?? '')),
                    'priority_boost' => 3.5,
                    'content' => "Patient: {$p['full_name']} ({$p['patient_uid']}), Age: {$age} yrs, Gender: {$p['gender']}, Blood Group: " . ($p['blood_group'] ?: 'Unknown') . "."
                ];
            }

            // 2. Allergies (CRITICAL SAFETY — always boosted)
            $stmtA = $db->prepare("
                SELECT pa.severity, pa.reaction_notes, a.name AS allergy_name, a.type AS allergy_type
                FROM patient_allergies pa
                JOIN allergies a ON a.id = pa.allergy_id
                WHERE pa.patient_id = ?
            ");
            $stmtA->execute([$patientId]);
            $allergies = $stmtA->fetchAll(PDO::FETCH_ASSOC);
            if (!empty($allergies)) {
                $lines = array_map(fn($a) => "{$a['allergy_name']} ({$a['allergy_type']}, Severity: {$a['severity']})", $allergies);
                $chunks[] = [
                    'id' => 'EHR-ALLERGIES',
                    'source_type' => 'patient_ehr',
                    'title' => 'Documented Patient Allergies',
                    'tags' => 'allergy allergies drug medicine safety contraindication ' . strtolower(implode(' ', array_column($allergies, 'allergy_name'))),
                    'priority_boost' => 8.0,
                    'content' => 'KNOWN ALLERGIES: ' . implode('; ', $lines) . '.'
                ];
            }

            // 3. Chronic Conditions
            $stmtC = $db->prepare("
                SELECT condition_name, status, icd_code, diagnosed_date, notes
                FROM medical_histories
                WHERE patient_id = ?
                ORDER BY id DESC LIMIT 10
            ");
            $stmtC->execute([$patientId]);
            $conds = $stmtC->fetchAll(PDO::FETCH_ASSOC);
            if (!empty($conds)) {
                $lines = array_map(fn($c) => "{$c['condition_name']} [{$c['status']}]" . ($c['notes'] ? " ({$c['notes']})" : ''), $conds);
                $chunks[] = [
                    'id' => 'EHR-CONDITIONS',
                    'source_type' => 'patient_ehr',
                    'title' => 'Patient Chronic & Past Conditions',
                    'tags' => 'condition chronic illness history diagnosis medical ' . strtolower(implode(' ', array_column($conds, 'condition_name'))),
                    'priority_boost' => 5.5,
                    'content' => 'DOCUMENTED CONDITIONS: ' . implode('; ', $lines) . '.'
                ];
            }

            // 4. Active Medications + Recent Prescription Medicines
            $stmtM = $db->prepare("
                SELECT m.generic_name, m.brand_name, m.strength, pm.dosage, pm.frequency, pm.status
                FROM patient_medications pm
                JOIN medications m ON m.id = pm.medication_id
                WHERE pm.patient_id = ?
                ORDER BY FIELD(pm.status, 'ACTIVE', 'COMPLETED', 'DISCONTINUED'), pm.started_at DESC
                LIMIT 12
            ");
            $stmtM->execute([$patientId]);
            $meds = $stmtM->fetchAll(PDO::FETCH_ASSOC);
            if (!empty($meds)) {
                $lines = array_map(fn($m) => trim(($m['brand_name'] ?: $m['generic_name']) . " ({$m['generic_name']} {$m['strength']}, {$m['frequency']}, {$m['status']})"), $meds);
                $chunks[] = [
                    'id' => 'EHR-MEDICATIONS',
                    'source_type' => 'patient_ehr',
                    'title' => 'Patient Medication Ledger',
                    'tags' => 'medication medicine drug prescription dose interaction ' . strtolower(implode(' ', array_map(fn($m) => ($m['brand_name'] ?? '') . ' ' . ($m['generic_name'] ?? ''), $meds))),
                    'priority_boost' => 6.0,
                    'content' => 'CURRENT & RECENT MEDICATIONS: ' . implode('; ', $lines) . '.'
                ];
            }

            // 5. Recent Lab Reports (one chunk per recent report for precise matching)
            $stmtL = $db->prepare("
                SELECT id, report_name, test_date, laboratory_name, result_summary, verified
                FROM lab_reports
                WHERE patient_id = ?
                ORDER BY test_date DESC, id DESC LIMIT 6
            ");
            $stmtL->execute([$patientId]);
            $labs = $stmtL->fetchAll(PDO::FETCH_ASSOC);
            foreach ($labs as $l) {
                $chunks[] = [
                    'id' => 'EHR-LAB-' . (int)$l['id'],
                    'source_type' => 'patient_ehr',
                    'title' => "Lab Report: {$l['report_name']} ({$l['test_date']})",
                    'tags' => 'lab report diagnostic test result ' . strtolower($l['report_name'] . ' ' . ($l['result_summary'] ?? '')),
                    'priority_boost' => 4.5,
                    'content' => "Lab Report [{$l['test_date']}] {$l['report_name']} at {$l['laboratory_name']}: {$l['result_summary']} (Verified: " . ($l['verified'] ? 'Yes' : 'Pending') . ")."
                ];
            }

            // 6. Recent Prescriptions & Diagnoses
            $stmtRx = $db->prepare("
                SELECT rx.prescription_uid, rx.diagnosis, rx.advice, rx.created_at, d.full_name AS doctor_name
                FROM prescriptions rx
                LEFT JOIN doctors d ON d.id = rx.doctor_id
                WHERE rx.patient_id = ?
                ORDER BY rx.created_at DESC LIMIT 4
            ");
            $stmtRx->execute([$patientId]);
            $rxs = $stmtRx->fetchAll(PDO::FETCH_ASSOC);
            if (!empty($rxs)) {
                $lines = array_map(fn($r) => "{$r['prescription_uid']} (" . substr((string)$r['created_at'], 0, 10) . ", Dr. {$r['doctor_name']}): Diagnosis={$r['diagnosis']}; Advice={$r['advice']}", $rxs);
                $chunks[] = [
                    'id' => 'EHR-RX-HISTORY',
                    'source_type' => 'patient_ehr',
                    'title' => 'Recent Prescriptions History',
                    'tags' => 'prescription diagnosis advice doctor consultation history ' . strtolower(implode(' ', array_column($rxs, 'diagnosis'))),
                    'priority_boost' => 3.5,
                    'content' => 'RECENT PRESCRIPTIONS: ' . implode(' | ', $lines)
                ];
            }

            // 7. Upcoming Appointments
            $stmtApt = $db->prepare("
                SELECT a.appointment_uid, a.serial_number, a.appointment_date, a.time_slot, a.status, d.full_name AS doctor_name, h.name AS hospital_name
                FROM appointments a
                JOIN doctors d ON d.id = a.doctor_id
                JOIN hospitals h ON h.id = a.hospital_id
                WHERE a.patient_id = ? AND a.appointment_date >= CURDATE()
                ORDER BY a.appointment_date ASC LIMIT 4
            ");
            $stmtApt->execute([$patientId]);
            $apts = $stmtApt->fetchAll(PDO::FETCH_ASSOC);
            if (!empty($apts)) {
                $lines = array_map(fn($a) => "{$a['appointment_uid']} Serial #{$a['serial_number']} with {$a['doctor_name']} at {$a['hospital_name']} on {$a['appointment_date']} ({$a['time_slot']}, {$a['status']})", $apts);
                $chunks[] = [
                    'id' => 'EHR-APPOINTMENTS',
                    'source_type' => 'patient_ehr',
                    'title' => 'Upcoming Patient Appointments',
                    'tags' => 'appointment serial booking schedule doctor upcoming token',
                    'priority_boost' => 3.5,
                    'content' => 'UPCOMING APPOINTMENTS: ' . implode(' | ', $lines)
                ];
            }
        } catch (\Throwable $e) {
            // Silent resilience if optional table or connection issue
        }

        return $chunks;
    }

    /**
     * Build verified doctor & hospital directory chunks
     */
    private static function getDoctorChunks(): array {
        $chunks = [];
        try {
            $db = getDB();
            $stmt = $db->query("
                SELECT d.id, d.full_name, d.specialization, d.qualification, d.consultation_fee,
                       d.rating_score, d.rating_count, d.experience_years, d.available_time, d.available_days,
                       h.id AS hospital_id, h.name AS hospital_name, h.city AS hospital_city
                FROM doctors d
                JOIN doctor_hospitals dh ON dh.doctor_id = d.id AND dh.status = 'APPROVED'
                JOIN hospitals h ON h.id = dh.hospital_id
                WHERE d.verification_status = 'VERIFIED'
                ORDER BY d.rating_score DESC, d.rating_count DESC
                LIMIT 30
            ");
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $d) {
                $fee = (float)($d['consultation_fee'] ?? 800);
                $rating = number_format((float)($d['rating_score'] ?? 4.8), 1);
                $hours = $d['available_time'] ?? '05:00 PM - 09:00 PM';
                $days = $d['available_days'] ?? 'Sat - Thu';
                $chunks[] = [
                    'id' => 'DOC-' . (int)$d['id'] . '-H' . (int)$d['hospital_id'],
                    'source_type' => 'doctor_directory',
                    'title' => "{$d['full_name']} ({$d['specialization']})",
                    'tags' => 'doctor specialist book serial appointment fee rating hospital ' . strtolower($d['full_name'] . ' ' . $d['specialization'] . ' ' . $d['hospital_name'] . ' ' . ($d['hospital_city'] ?? '')),
                    'doctor_id' => (int)$d['id'],
                    'hospital_id' => (int)$d['hospital_id'],
                    'doctor_name' => $d['full_name'],
                    'specialization' => $d['specialization'],
                    'hospital_name' => $d['hospital_name'],
                    'fee' => $fee,
                    'rating' => $rating,
                    'priority_boost' => 1.5,
                    'content' => "Doctor ID {$d['id']} | Hospital ID {$d['hospital_id']}: {$d['full_name']} | Specialty: {$d['specialization']} | Qual: {$d['qualification']} | Hospital: {$d['hospital_name']} ({$d['hospital_city']}) | Rating: {$rating}★ ({$d['rating_count']} reviews) | Fee: {$fee} BDT | Schedule: {$days} {$hours}."
                ];
            }
        } catch (\Throwable $e) {
            // Fallback empty -> caller still handles defaults
        }
        return $chunks;
    }

    /**
     * Split long text into overlapping character chunks for grounded retrieval.
     * Keeps clinical sentences intact when possible.
     *
     * @return list<string>
     */
    public static function chunkText(string $text, int $size = 420, int $overlap = 80): array {
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
        if ($text === '') {
            return [];
        }
        $len = mb_strlen($text, 'UTF-8');
        if ($len <= $size) {
            return [$text];
        }
        $overlap = max(0, min($overlap, (int)floor($size / 3)));
        $parts = [];
        $start = 0;
        while ($start < $len) {
            $end = min($len, $start + $size);
            if ($end < $len) {
                $window = mb_substr($text, $start, $end - $start, 'UTF-8');
                $breakAt = max(
                    mb_strrpos($window, '. ', 0, 'UTF-8') ?: 0,
                    mb_strrpos($window, '; ', 0, 'UTF-8') ?: 0,
                    mb_strrpos($window, '| ', 0, 'UTF-8') ?: 0
                );
                if ($breakAt > (int)($size * 0.45)) {
                    $end = $start + $breakAt + 1;
                }
            }
            $slice = trim(mb_substr($text, $start, $end - $start, 'UTF-8'));
            if ($slice !== '') {
                $parts[] = $slice;
            }
            if ($end >= $len) {
                break;
            }
            $start = max($end - $overlap, $start + 1);
        }
        return $parts;
    }

    /**
     * Expand corpus entries into smaller overlapping RAG chunks.
     */
    private static function explodeIntoSizedChunks(array $entries, int $size = 420, int $overlap = 80): array {
        $out = [];
        foreach ($entries as $entry) {
            $content = (string)($entry['content'] ?? '');
            $pieces = self::chunkText($content, $size, $overlap);
            if (count($pieces) <= 1) {
                $out[] = $entry;
                continue;
            }
            foreach ($pieces as $i => $piece) {
                $clone = $entry;
                $clone['id'] = ($entry['id'] ?? 'CHUNK') . '#p' . ($i + 1);
                $clone['title'] = ($entry['title'] ?? 'Chunk') . ' · part ' . ($i + 1);
                $clone['content'] = $piece;
                $out[] = $clone;
            }
        }
        return $out;
    }

    /**
     * Build sectioned context for LLMs (organized, citation-friendly).
     */
    public static function formatOrganizedContext(array $retrieveResult): string {
        $chunks = $retrieveResult['chunks'] ?? [];
        if (!$chunks) {
            return '';
        }
        $groups = [
            'patient_ehr' => [],
            'clinical_kb' => [],
            'platform_kb' => [],
            'doctor_directory' => [],
            'other' => [],
        ];
        foreach ($chunks as $c) {
            $type = $c['source_type'] ?? 'other';
            if (!isset($groups[$type])) {
                $type = 'other';
            }
            $groups[$type][] = $c;
        }
        $labels = [
            'patient_ehr' => 'SECTION A — PATIENT EHR (consent-gated facts)',
            'clinical_kb' => 'SECTION B — CLINICAL GUIDELINES (ACLS / DDI / labs)',
            'platform_kb' => 'SECTION C — MEDCORE PLATFORM RULES',
            'doctor_directory' => 'SECTION D — VERIFIED DOCTOR DIRECTORY',
            'other' => 'SECTION E — OTHER CONTEXT',
        ];
        $blocks = [];
        foreach ($labels as $key => $label) {
            if (empty($groups[$key])) {
                continue;
            }
            $lines = [$label];
            foreach ($groups[$key] as $idx => $c) {
                $ref = $c['ref'] ?? ('RAG-' . ($idx + 1));
                $lines[] = "- {$ref} | {$c['id']} | {$c['title']}: {$c['content']}";
            }
            $blocks[] = implode("\n", $lines);
        }
        $blocks[] = "OUTPUT RULES: Prefer SECTION A for patient-specific facts. Cite refs like [RAG-1]. Never invent labs/meds/allergies not present. Structure answers in clear bilingual sections when asked.";
        return implode("\n\n", $blocks);
    }

    /**
     * Retrieve Top-K relevant RAG chunks scored by lexical + clinical synonym relevance + safety boosts
     *
     * @param string $query
     * @param array $options {
     *   patient_id?: int,
     *   include_clinical_kb?: bool,
     *   include_doctors?: bool,
     *   limit?: int,
     *   chunk_size?: int,
     *   chunk_overlap?: int,
     *   organized?: bool
     * }
     * @return array { chunks: array, context_text: string, sources: array, organized_context: string }
     */
    public static function retrieve(string $query, array $options = []): array {
        $patientId = (int)($options['patient_id'] ?? 0);
        $includeKb = $options['include_clinical_kb'] ?? true;
        $includeDoctors = $options['include_doctors'] ?? false;
        $limit = max(3, min(16, (int)($options['limit'] ?? 8)));
        $chunkSize = max(220, min(800, (int)($options['chunk_size'] ?? 420)));
        $chunkOverlap = max(40, min(200, (int)($options['chunk_overlap'] ?? 80)));
        $organized = (bool)($options['organized'] ?? true);

        $pool = [];
        if ($patientId > 0) {
            $pool = array_merge($pool, self::getPatientEhrChunks($patientId));
        }
        if ($includeKb) {
            $pool = array_merge($pool, self::getClinicalCorpus());
        }
        if ($includeDoctors) {
            $pool = array_merge($pool, self::getDoctorChunks());
        }

        // Proper chunking: long EHR/KB texts become overlapping retrieval units
        $pool = self::explodeIntoSizedChunks($pool, $chunkSize, $chunkOverlap);

        $expanded = self::expandQuery($query);
        $tokens = array_values(array_unique(array_filter(
            preg_split('/[\s,.;:!?\/|()\[\]\-]+/u', $expanded) ?: [],
            fn($t) => mb_strlen($t, 'UTF-8') >= 2
        )));

        $scored = [];
        foreach ($pool as $chunk) {
            $haystack = mb_strtolower(($chunk['title'] ?? '') . ' ' . ($chunk['tags'] ?? '') . ' ' . ($chunk['content'] ?? ''), 'UTF-8');
            $score = (float)($chunk['priority_boost'] ?? 0.0);

            foreach ($tokens as $tok) {
                $count = substr_count($haystack, $tok);
                if ($count > 0) {
                    $tf = ($count * 2.2) / ($count + 1.2);
                    $inTitle = str_contains(mb_strtolower($chunk['title'] ?? '', 'UTF-8'), $tok) ? 1.6 : 0.0;
                    $inTags = str_contains(mb_strtolower($chunk['tags'] ?? '', 'UTF-8'), $tok) ? 1.2 : 0.0;
                    $score += $tf + $inTitle + $inTags;
                }
            }

            $chunk['score'] = round($score, 2);
            $scored[] = $chunk;
        }

        usort($scored, fn($a, $b) => $b['score'] <=> $a['score']);

        // Always pin critical safety EHR chunks when patient context exists
        $selected = [];
        $seen = [];
        if ($patientId > 0) {
            foreach ($scored as $c) {
                $id = (string)($c['id'] ?? '');
                if (str_starts_with($id, 'EHR-ALLERGIES') || str_starts_with($id, 'EHR-MEDICATIONS')) {
                    $selected[] = $c;
                    $seen[$id] = true;
                }
            }
        }
        foreach ($scored as $c) {
            $id = (string)($c['id'] ?? '');
            if (isset($seen[$id])) {
                continue;
            }
            $selected[] = $c;
            $seen[$id] = true;
            if (count($selected) >= $limit) {
                break;
            }
        }
        $selected = array_slice($selected, 0, $limit);

        $contextLines = [];
        $sources = [];
        foreach ($selected as $idx => $c) {
            $refId = 'RAG-' . ($idx + 1);
            $selected[$idx]['ref'] = $refId;
            $contextLines[] = "[{$refId} | {$c['id']} | {$c['title']}] {$c['content']}";
            $sources[] = [
                'ref' => $refId,
                'id' => $c['id'],
                'type' => $c['source_type'],
                'title' => $c['title'],
                'score' => $c['score']
            ];
        }

        $result = [
            'chunks' => $selected,
            'context_text' => implode("\n", $contextLines),
            'sources' => $sources,
        ];
        $result['organized_context'] = $organized
            ? self::formatOrganizedContext($result)
            : $result['context_text'];

        return $result;
    }
}
