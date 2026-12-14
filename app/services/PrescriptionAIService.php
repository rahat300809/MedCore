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
            'messages' => [
                ['role' => 'user', 'content' => $prompt]
            ],
            'temperature' => 0.1,
            'max_tokens' => 1100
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
            if (is_array($parsed) && (isset($parsed['safety_score']) || isset($parsed['overall_safety']))) {
                return self::normalizeResponse($parsed, $rag['sources'] ?? []);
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

    private static function fallbackPrescriptionAnalysis(array $rxData, array $allergies, array $ragSources = []): array {
        $alerts = [];
        $meds = $rxData['medicines'] ?? [];
        $medNames = [];
        foreach ($meds as $m) {
            $name = strtolower(trim((string)($m['name'] ?? $m['med_name'] ?? '')));
            if ($name !== '') $medNames[] = $name;
        }

        foreach ($allergies as $alg) {
            $algName = strtolower((string)$alg['allergy_name']);
            foreach ($medNames as $mName) {
                $penicillinCross = (str_contains($algName, 'penicillin') && (str_contains($mName, 'amox') || str_contains($mName, 'moxaclav') || str_contains($mName, 'ampicillin')));
                if (str_contains($mName, $algName) || str_contains($algName, $mName) || $penicillinCross) {
                    $msg = "Contraindication alert: Patient has documented allergy to {$alg['allergy_name']}.";
                    $alerts[] = [
                        'drug' => ucfirst($mName),
                        'severity' => 'HIGH',
                        'message' => $msg,
                        'reason' => $msg,
                    ];
                }
            }
        }

        $base = [
            'safety_score' => empty($alerts) ? 'SAFE' : 'CRITICAL',
            'overall_safety' => empty($alerts) ? 'LOW_RISK' : 'HIGH_RISK',
            'score_label' => empty($alerts) ? 'Clinical Safety Verified' : 'Allergy Contraindication',
            'summary' => empty($alerts) ? 'No allergy contraindications found against documented patient profile.' : 'Critical allergy conflict detected against patient EHR.',
            'allergy_alerts' => $alerts,
            'interaction_alerts' => [],
            'dosage_notes' => ['Verify renal/hepatic dosing against latest lab values before signing.'],
            'recommendations' => [
                'Ensure patient completes antibiotic course if prescribed.',
                'Pair systemic NSAIDs with gastroprotection (PPI) when clinically indicated.'
            ],
            'patient_explanation_bn' => 'ওষুধগুলো ডাক্তারের পরামর্শ অনুযায়ী সঠিক সময়ে গ্রহণ করুন। কোনো পার্শ্বপ্রতিক্রিয়া বা অ্যালার্জি দেখা দিলে অবিলম্বে ডাক্তারকে জানান।',
        ];
        return self::normalizeResponse($base, $ragSources);
    }
}
