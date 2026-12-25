<?php
/**
 * MedCore Prescription AI Service (RAG-Grounded)
 * Combines Hybrid RAG retrieval (Patient EHR allergies/meds/labs + Pharmacology DDI KB)
 * with Groq AI for drug safety analysis and unified frontend response structure.
 */
require_once __DIR__ . '/../config/chatbot.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/RagService.php';

class PrescriptionAIService {

    public static function analyzePrescription(array $rxData): array {
        $db = getDB();
        $patientId = (int)($rxData['patient_id'] ?? 0);

        $allergies = [];
        if ($patientId > 0) {
            $stmt = $db->prepare("
                SELECT pa.severity, a.name AS allergy_name, a.type AS allergy_type
                FROM patient_allergies pa
                JOIN allergies a ON a.id = pa.allergy_id
                WHERE pa.patient_id = ?
            ");
            $stmt->execute([$patientId]);
            $allergies = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }

        $conditions = [];
        if ($patientId > 0) {
            $stmt = $db->prepare("
                SELECT condition_name, status, notes
                FROM medical_histories
                WHERE patient_id = ? AND status IN ('ACTIVE', 'CHRONIC')
            ");
            $stmt->execute([$patientId]);
            $conditions = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }

        // Format draft medicines
        $medsText = '';
        $medKeywords = [];
        $medicines = $rxData['medicines'] ?? [];
        if (is_array($medicines)) {
            foreach ($medicines as $i => $m) {
                $name = trim((string)($m['name'] ?? $m['med_name'] ?? ''));
                if ($name === '') continue;
                $medKeywords[] = $name;
                $form = $m['form'] ?? $m['med_form'] ?? 'Tablet';
                $strength = $m['strength'] ?? $m['med_strength'] ?? '';
                $freq = $m['frequency'] ?? $m['med_frequency'] ?? '1+0+1';
                $dur = $m['duration'] ?? $m['med_duration'] ?? '7 days';
                $inst = $m['instructions'] ?? $m['med_instructions'] ?? '';
                $medsText .= "- " . ($i + 1) . ". {$name} ({$form} {$strength}) | Frequency: {$freq} | Duration: {$dur} | Notes: {$inst}\n";
            }
        }
        if ($medsText === '') {
            $medsText = "No specific medicines listed yet.";
        }

        $bp = $rxData['bp'] ?? 'Not recorded';
        $pulse = $rxData['pulse'] ?? 'Not recorded';
        $temp = $rxData['temp'] ?? 'Not recorded';
        $weight = $rxData['weight'] ?? 'Not recorded';
        $complaint = $rxData['chief_complaint'] ?? '';
        $diagnosis = $rxData['diagnosis'] ?? '';
        $investigation = $rxData['investigation'] ?? '';
        $advice = $rxData['advice'] ?? '';

        $allergiesText = empty($allergies) ? "None documented." : implode(', ', array_map(fn($a) => $a['allergy_name'] . ' (' . $a['severity'] . ')', $allergies));
        $conditionsText = empty($conditions) ? "None documented." : implode(', ', array_column($conditions, 'condition_name'));

        // RAG retrieval across Patient EHR (prior active meds, recent creatinine/labs, allergies) + Clinical Pharmacology DDI KB
        $ragQuery = trim("prescription drug safety allergy interaction {$diagnosis} {$complaint} " . implode(' ', $medKeywords) . " {$allergiesText} {$conditionsText}");
        $rag = RagService::retrieve($ragQuery, [
            'patient_id' => $patientId,
            'include_clinical_kb' => true,
            'include_doctors' => false,
            'limit' => 7,
            'organized' => true,
        ]);
        $ragContext = ($rag['organized_context'] ?? '') ?: ($rag['context_text'] ?? '') ?: 'No external RAG chunks retrieved.';

        $prompt = <<<PROMPT
You are "MedCore Clinical Pharmacologist AI" — an elite clinical safety assistant for registered doctors in Bangladesh.
Review this draft prescription strictly grounded in the retrieved RAG clinical pharmacology guidelines and the patient's longitudinal EHR.

### RETRIEVED RAG EVIDENCE (PATIENT EHR + CLINICAL DDI KNOWLEDGE BASE):
{$ragContext}

### DRAFT PRESCRIPTION TO AUDIT:
- Vitals: BP: {$bp}, Pulse: {$pulse}, Temp: {$temp}, Weight: {$weight} kg
- Chief Complaints: {$complaint}
- Primary Diagnosis: {$diagnosis}
- Known Patient Allergies: {$allergiesText}
- Existing Chronic Conditions: {$conditionsText}
- Proposed Prescribed Medicines (Rx):
{$medsText}
- Ordered Investigations: {$investigation}
- Doctor's Advice: {$advice}

### TASKS:
1. Cross-check each prescribed drug against patient allergies (including beta-lactam / NSAID cross-reactivity).
2. Check drug-drug interactions (DDI) BOTH among the draft medicines AND against any active medications found in the RAG Patient EHR.
3. Check renal/hepatic/dosage cautions (e.g., recent Creatinine / labs in EHR).
4. Provide actionable clinical recommendations (e.g., gastroprotection PPI, timing separation, dose adjustment).
5. Provide a 2-3 sentence empathetic patient-friendly explanation in Bengali (সহজ ভাষায় রোগীকে বুঝিয়ে বলার বার্তা).

Return a strictly valid JSON object matching this exact schema:
{
  "safety_score": "SAFE" | "WARNING" | "CRITICAL",
  "overall_safety": "LOW_RISK" | "MODERATE_RISK" | "HIGH_RISK",
  "score_label": "Short status headline",
  "summary": "1-2 sentence clinical pharmacology executive summary citing RAG findings",
  "allergy_alerts": [
    { "drug": "Drug name", "severity": "HIGH|MEDIUM", "message": "Alert detail", "reason": "Same alert detail" }
  ],
  "interaction_alerts": [
    { "drug_pair": "Drug A + Drug B", "pair": "Drug A + Drug B", "severity": "SEVERE|MODERATE", "effect": "Clinical effect and precaution" }
  ],
  "dosage_notes": [
    "Dosage or renal/timing optimization note"
  ],
  "recommendations": [
    "Clinical protocol recommendation"
  ],
  "patient_explanation_bn": "রোগীর জন্য সহজ বাংলায় পরামর্শ ও সতর্কবার্তা।"
}

Return raw JSON only.
PROMPT;

        $model = defined('GROQ_MODEL') ? GROQ_MODEL : 'qwen/qwen3.8-27b';
        $postData = [
            'model' => $model,
            'mc_json' => true,
            'messages' => [
                ['role' => 'user', 'content' => $prompt]
            ],
            'temperature' => 0.1,
            'max_tokens' => 1100
        ];

        [$httpCode, $response] = mc_ai_post($postData, 14);

        if ($httpCode === 200 && $response) {
            $data = json_decode($response, true);
            $rawContent = (string)($data['choices'][0]['message']['content'] ?? '');
            $rawContent = preg_replace('/<think>[\s\S]*?<\/think>/i', '', $rawContent);
            $clean = preg_replace('/^```(?:json)?\s*/i', '', trim($rawContent));
            $clean = preg_replace('/\s*```$/', '', $clean);
            $parsed = json_decode($clean, true);
            if (is_array($parsed) && (isset($parsed['safety_score']) || isset($parsed['overall_safety']))) {
                return self::normalizeResponse(self::mergeRuleAlerts($parsed, self::ruleAlerts($rxData, $allergies)), $rag['sources'] ?? []);
            }
        }

        return self::fallbackPrescriptionAnalysis($rxData, $allergies, $rag['sources'] ?? []);
    }

    private static function normalizeResponse(array $parsed, array $ragSources): array {
        $safetyScore = strtoupper((string)($parsed['safety_score'] ?? 'SAFE'));
        $overall = $parsed['overall_safety'] ?? ($safetyScore === 'CRITICAL' ? 'HIGH_RISK' : ($safetyScore === 'WARNING' ? 'MODERATE_RISK' : 'LOW_RISK'));

        $allergyAlerts = array_map(function ($a) {
            $msg = is_array($a) ? ($a['message'] ?? $a['reason'] ?? '') : (string)$a;
            return [
                'drug' => is_array($a) ? ($a['drug'] ?? 'Medication') : 'Medication',
                'severity' => is_array($a) ? ($a['severity'] ?? 'HIGH') : 'HIGH',
                'message' => $msg,
                'reason' => $msg,
            ];
        }, is_array($parsed['allergy_alerts'] ?? null) ? $parsed['allergy_alerts'] : []);

        $interactionAlerts = array_map(function ($d) {
            $pair = is_array($d) ? ($d['drug_pair'] ?? $d['pair'] ?? 'Drug Pair') : 'Drug Pair';
            $eff = is_array($d) ? ($d['effect'] ?? '') : (string)$d;
            return [
                'drug_pair' => $pair,
                'pair' => $pair,
                'severity' => is_array($d) ? ($d['severity'] ?? 'MODERATE') : 'MODERATE',
                'effect' => $eff,
            ];
        }, is_array($parsed['interaction_alerts'] ?? null) ? $parsed['interaction_alerts'] : []);

        $normalized = [
            'safety_score' => $safetyScore,
            'overall_safety' => $overall,
            'score_label' => $parsed['score_label'] ?? $overall,
            'summary' => $parsed['summary'] ?? ($parsed['score_label'] ?? 'Clinical safety check completed using RAG EHR & Pharmacology KB.'),
            'allergy_alerts' => $allergyAlerts,
            'contraindications' => $allergyAlerts,
            'interaction_alerts' => $interactionAlerts,
            'drug_interactions' => $interactionAlerts,
            'dosage_notes' => $parsed['dosage_notes'] ?? [],
            'recommendations' => $parsed['recommendations'] ?? [],
            'patient_explanation_bn' => $parsed['patient_explanation_bn'] ?? '',
            'rag_sources' => $ragSources,
        ];

        return array_merge(['success' => true, 'analysis' => $normalized], $normalized);
    }

    /** Brand and generic names grouped by class. Used by the fixed checks that run on every prescription. */
    private const DRUG_CLASSES = [
        'penicillin'    => ['penicillin', 'amoxicillin', 'amoxycillin', 'amoxiclav', 'moxaclav', 'moxacil', 'ampicillin', 'flucloxacillin', 'co-amoxiclav', 'piperacillin'],
        'cephalosporin' => ['cefixime', 'cefuroxime', 'ceftriaxone', 'cephradine', 'cefradine', 'cephalexin', 'cefpodoxime', 'cef-3'],
        'aspirin'       => ['aspirin', 'ecosprin', 'acetylsalicylic'],
        'nsaid'         => ['ibuprofen', 'diclofenac', 'naproxen', 'ketorolac', 'indomethacin', 'aceclofenac', 'etoricoxib', 'celecoxib', 'voltalin', 'clofenac', 'rolac', 'napro'],
        'anticoagulant' => ['warfarin', 'rivaroxaban', 'apixaban', 'dabigatran', 'enoxaparin', 'heparin'],
        'antiplatelet'  => ['clopidogrel', 'ticagrelor', 'prasugrel'],
        'sulfa'         => ['sulfamethoxazole', 'cotrimoxazole', 'co-trimoxazole', 'cotrim'],
        'macrolide'     => ['clarithromycin', 'erythromycin'],
        'statin'        => ['simvastatin', 'atorvastatin', 'lovastatin'],
        'azole'         => ['fluconazole', 'ketoconazole', 'itraconazole', 'metronidazole'],
        'raas'          => ['losartan', 'valsartan', 'telmisartan', 'olmesartan', 'ramipril', 'enalapril', 'lisinopril', 'captopril'],
        'k_sparing'     => ['spironolactone', 'eplerenone', 'amiloride', 'potassium chloride'],
        'nitrate'       => ['nitroglycerin', 'glyceryl trinitrate', 'isosorbide'],
        'pde5'          => ['sildenafil', 'tadalafil', 'vardenafil'],
        'ssri'          => ['sertraline', 'fluoxetine', 'escitalopram', 'citalopram', 'paroxetine'],
        'tramadol'      => ['tramadol'],
        'benzo'         => ['diazepam', 'clonazepam', 'alprazolam', 'bromazepam', 'midazolam', 'lorazepam'],
        'opioid'        => ['morphine', 'pethidine', 'codeine', 'fentanyl', 'tramadol', 'oxycodone'],
        'methotrexate'  => ['methotrexate'],
        'digoxin'       => ['digoxin'],
        'amiodarone'    => ['amiodarone'],
        'glitazone'     => ['pioglitazone', 'rosiglitazone'],
        'hf_gliptin'    => ['saxagliptin', 'alogliptin'],
        'metformin'     => ['metformin', 'glucophage', 'comet'],
        'rate_ccb'      => ['verapamil', 'diltiazem'],
        'beta_blocker'  => ['propranolol', 'atenolol', 'metoprolol', 'bisoprolol', 'carvedilol', 'nadolol'],
    ];

    /** Well-established interactions: class A, class B, severity, effect. */
    private const INTERACTIONS = [
        ['anticoagulant', 'aspirin', 'SEVERE', 'High bleeding risk when an anticoagulant is combined with aspirin.'],
        ['anticoagulant', 'nsaid', 'SEVERE', 'High risk of gastrointestinal and other bleeding.'],
        ['anticoagulant', 'antiplatelet', 'SEVERE', 'Additive bleeding risk.'],
        ['anticoagulant', 'azole', 'SEVERE', 'The azole can raise anticoagulant levels and cause bleeding. Monitor INR closely or avoid.'],
        ['anticoagulant', 'macrolide', 'SEVERE', 'The macrolide can raise anticoagulant levels and cause bleeding.'],
        ['anticoagulant', 'sulfa', 'SEVERE', 'Co-trimoxazole can raise INR sharply with warfarin.'],
        ['aspirin', 'nsaid', 'MODERATE', 'More gastrointestinal bleeding, and the NSAID can blunt the heart protection of aspirin.'],
        ['statin', 'macrolide', 'SEVERE', 'Raised statin levels with a risk of muscle damage (rhabdomyolysis).'],
        ['raas', 'k_sparing', 'SEVERE', 'Risk of dangerous high potassium. Monitor potassium and creatinine.'],
        ['raas', 'nsaid', 'MODERATE', 'Can reduce kidney function and weaken blood pressure control.'],
        ['nitrate', 'pde5', 'SEVERE', 'Can cause a severe drop in blood pressure. Do not combine.'],
        ['ssri', 'tramadol', 'SEVERE', 'Risk of serotonin syndrome and seizures.'],
        ['ssri', 'nsaid', 'MODERATE', 'Higher risk of gastrointestinal bleeding.'],
        ['benzo', 'opioid', 'SEVERE', 'Risk of deep sedation and slowed breathing.'],
        ['methotrexate', 'nsaid', 'SEVERE', 'Can raise methotrexate to toxic levels.'],
        ['methotrexate', 'sulfa', 'SEVERE', 'Risk of bone marrow suppression.'],
        ['digoxin', 'amiodarone', 'SEVERE', 'Raises digoxin levels. Reduce the digoxin dose and monitor.'],
        ['digoxin', 'macrolide', 'SEVERE', 'Raises digoxin levels with a risk of toxicity.'],
    ];

    /** Recorded illnesses, matched in the patient's history. */
    private const CONDITIONS = [
        'heart_failure' => '/heart failure|cardiac failure|cardiomyopathy|\bCHF\b|\bHFrEF\b/i',
        'heart_disease' => '/isch(a)?emic heart|coronary|myocardial infarction|heart attack|heart disease|angina/i',
        'kidney'        => '/kidney disease|renal (failure|impairment|insufficiency)|nephropathy|\bCKD\b/i',
        'asthma'        => '/asthma/i',
        'ulcer'         => '/peptic|ulcer|gastrointestinal bleed/i',
        'pregnancy'     => '/pregnan/i',
    ];

    /** Medicines that can make a recorded illness worse: condition, drug class, severity, effect. */
    private const CONDITION_RISKS = [
        ['heart_failure', 'glitazone', 'SEVERE', 'This diabetes medicine can cause or worsen heart failure. Choose another one.'],
        ['heart_failure', 'hf_gliptin', 'SEVERE', 'This diabetes medicine may raise the risk of hospital admission for heart failure. Consider another one.'],
        ['heart_failure', 'nsaid', 'SEVERE', 'NSAIDs hold fluid in the body and can worsen heart failure.'],
        ['heart_failure', 'rate_ccb', 'SEVERE', 'Can weaken the heartbeat and worsen heart failure with reduced ejection fraction.'],
        ['heart_disease', 'glitazone', 'MODERATE', 'Can cause heart failure. Check heart function first.'],
        ['heart_disease', 'nsaid', 'MODERATE', 'Raises the risk of heart attack. Use the lowest dose for the shortest time, or avoid.'],
        ['kidney', 'nsaid', 'SEVERE', 'Can reduce kidney function further.'],
        ['kidney', 'metformin', 'MODERATE', 'Dose depends on eGFR. Do not use when eGFR is below 30.'],
        ['asthma', 'beta_blocker', 'SEVERE', 'Beta blockers can trigger a severe asthma attack.'],
        ['ulcer', 'nsaid', 'MODERATE', 'Higher risk of stomach bleeding.'],
        ['ulcer', 'aspirin', 'MODERATE', 'Higher risk of stomach bleeding.'],
        ['pregnancy', 'raas', 'SEVERE', 'Can harm the unborn baby.'],
    ];

    private static function drugClasses(string $name): array {
        $name = strtolower($name);
        $found = [];
        foreach (self::DRUG_CLASSES as $class => $terms) {
            foreach ($terms as $term) {
                if (str_contains($name, $term)) {
                    $found[] = $class;
                    break;
                }
            }
        }
        return $found;
    }

    /**
     * Fixed allergy and interaction checks. They need no AI, so they run on every prescription,
     * and cover the draft medicines together with the patient's current ones.
     */
    private static function ruleAlerts(array $rxData, array $allergies): array {
        $draft = [];
        foreach ((array)($rxData['medicines'] ?? []) as $m) {
            $name = trim((string)(is_array($m) ? ($m['name'] ?? $m['med_name'] ?? '') : $m));
            if ($name !== '') $draft[] = $name;
        }

        $current = [];
        if (!empty($rxData['patient_id'])) {
            $stmt = getDB()->prepare("
                SELECT m.generic_name, m.brand_name
                FROM patient_medications pm JOIN medications m ON m.id = pm.medication_id
                WHERE pm.patient_id = ? AND pm.status = 'ACTIVE'
            ");
            $stmt->execute([(int)$rxData['patient_id']]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $current[] = trim($row['generic_name'] . ' ' . $row['brand_name']);
            }
        }

        $allergyAlerts = [];
        foreach ($allergies as $alg) {
            $algName = strtolower(trim((string)$alg['allergy_name']));
            if ($algName === '') continue;
            $algClasses = self::drugClasses($algName);
            if (str_contains($algName, 'nsaid')) array_push($algClasses, 'nsaid', 'aspirin');
            if (str_contains($algName, 'sulfa') || str_contains($algName, 'sulpha')) $algClasses[] = 'sulfa';
            foreach ($draft as $drug) {
                $low = strtolower($drug);
                $classes = self::drugClasses($low);
                $same = str_contains($low, $algName) || (strlen($low) > 3 && str_contains($algName, $low)) || array_intersect($algClasses, $classes);
                $cross = in_array('penicillin', $algClasses, true) && in_array('cephalosporin', $classes, true);
                if (!$same && !$cross) continue;
                $msg = $same
                    ? "The patient has a recorded allergy to {$alg['allergy_name']}. {$drug} should not be given."
                    : "The patient is allergic to {$alg['allergy_name']}. {$drug} can cross-react, so confirm it is safe first.";
                $allergyAlerts[] = ['drug' => $drug, 'severity' => $same ? 'HIGH' : 'MEDIUM', 'message' => $msg, 'reason' => $msg];
            }
        }

        $interactions = [];
        $others = array_merge($draft, $current);
        foreach ($draft as $i => $a) {
            $classA = self::drugClasses($a);
            foreach ($others as $j => $b) {
                if ($j <= $i) continue;
                $classB = self::drugClasses($b);
                foreach (self::INTERACTIONS as [$x, $y, $severity, $effect]) {
                    if ((in_array($x, $classA, true) && in_array($y, $classB, true)) || (in_array($y, $classA, true) && in_array($x, $classB, true))) {
                        $pair = $a . ' + ' . $b . ($j >= count($draft) ? ' (already taking)' : '');
                        $interactions[] = ['drug_pair' => $pair, 'pair' => $pair, 'severity' => $severity, 'effect' => $effect];
                    }
                }
            }
        }

        if (!empty($rxData['patient_id'])) {
            $stmt = getDB()->prepare("SELECT condition_name FROM medical_histories WHERE patient_id = ? AND status <> 'RESOLVED'");
            $stmt->execute([(int)$rxData['patient_id']]);
            foreach (array_unique($stmt->fetchAll(PDO::FETCH_COLUMN)) as $condition) {
                foreach ($draft as $drug) {
                    foreach (self::CONDITION_RISKS as [$key, $class, $severity, $effect]) {
                        if (!preg_match(self::CONDITIONS[$key], (string)$condition) || !in_array($class, self::drugClasses($drug), true)) continue;
                        $pair = "{$drug} + {$condition} (in history)";
                        $interactions[] = ['drug_pair' => $pair, 'pair' => $pair, 'severity' => $severity, 'effect' => $effect];
                    }
                }
            }
        }

        return ['allergy_alerts' => $allergyAlerts, 'interaction_alerts' => $interactions];
    }

    /** Score implied by the fixed checks: 0 clear, 1 warning, 2 critical. */
    private static function ruleLevel(array $rules): int {
        $level = 0;
        foreach ($rules['allergy_alerts'] as $a) $level = max($level, $a['severity'] === 'HIGH' ? 2 : 1);
        foreach ($rules['interaction_alerts'] as $d) $level = max($level, $d['severity'] === 'SEVERE' ? 2 : 1);
        return $level;
    }

    /** Add rule findings the AI missed, and never let the AI score a prescription lower than the rules do. */
    private static function mergeRuleAlerts(array $parsed, array $rules): array {
        $text = strtolower((string)json_encode([$parsed['allergy_alerts'] ?? [], $parsed['interaction_alerts'] ?? []], JSON_UNESCAPED_UNICODE));
        foreach ($rules as $key => $alerts) {
            $parsed[$key] = is_array($parsed[$key] ?? null) ? $parsed[$key] : [];
            foreach ($alerts as $alert) {
                $names = explode(' + ', str_replace([' (already taking)', ' (in history)'], '', strtolower($alert['drug_pair'] ?? $alert['drug'])));
                $known = array_filter($names, fn($n) => str_contains($text, explode(' ', $n)[0]));
                if (count($known) < count($names)) $parsed[$key][] = $alert;
            }
        }
        $scores = ['SAFE', 'WARNING', 'CRITICAL'];
        $ai = array_search(strtoupper((string)($parsed['safety_score'] ?? 'SAFE')), $scores, true);
        $level = self::ruleLevel($rules);
        if ($level > (int)$ai) {
            $parsed['safety_score'] = $scores[$level];
            $parsed['overall_safety'] = ['LOW_RISK', 'MODERATE_RISK', 'HIGH_RISK'][$level];
            $parsed['score_label'] = $level === 2 ? 'Serious safety concern' : 'Check before signing';
        }
        return $parsed;
    }

    /** Used when no AI model answers. It never reports a prescription as safe, because only the fixed rules ran. */
    private static function fallbackPrescriptionAnalysis(array $rxData, array $allergies, array $ragSources = []): array {
        $rules = self::ruleAlerts($rxData, $allergies);
        $level = self::ruleLevel($rules);

        $base = $rules + [
            'safety_score' => $level === 2 ? 'CRITICAL' : 'WARNING',
            'overall_safety' => $level === 2 ? 'HIGH_RISK' : 'MODERATE_RISK',
            'score_label' => $level === 2 ? 'Serious safety concern' : ($level === 1 ? 'Check before signing' : 'Full check not completed'),
            'summary' => ($level > 0
                    ? 'The basic allergy, interaction and history rules found a problem. '
                    : 'The basic allergy, interaction and history rules found nothing, but they cover common medicines only. ')
                . 'The AI review is unavailable right now, so please review this prescription yourself.',
            'dosage_notes' => ['Dosing was not checked. Verify renal and hepatic dosing against the latest lab values.'],
            'recommendations' => ['Run the safety check again in a few minutes for a full review.'],
            'patient_explanation_bn' => 'ওষুধগুলো ডাক্তারের পরামর্শ অনুযায়ী সঠিক সময়ে গ্রহণ করুন। কোনো পার্শ্বপ্রতিক্রিয়া বা অ্যালার্জি দেখা দিলে অবিলম্বে ডাক্তারকে জানান।',
        ];
        return self::normalizeResponse($base, $ragSources);
    }
}
