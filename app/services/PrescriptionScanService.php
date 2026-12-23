<?php
/**
 * MedCore Prescription Scanner & Structuring Service
 * Supports:
 *  1. Direct Handwriting & Printed Vision Recognition (OpenRouter Vision)
 *  2. Raw OCR / Pasted Text Structuring (Groq LLM + deterministic fallback)
 */
require_once __DIR__ . '/../config/chatbot.php';

class PrescriptionScanService {

    /**
     * Scan a prescription image directly using Vision AI (handles doctor handwriting)
     */
    public static function scanImage(string $imageDataUrl): array {
        $apiKey = trim((string)(getenv('OPENROUTER_API_KEY') ?: ($_ENV['OPENROUTER_API_KEY'] ?? $_SERVER['OPENROUTER_API_KEY'] ?? '')));
        if (($apiKey === '' && !mc_gemini_keys()) || !str_starts_with($imageDataUrl, 'data:image/')) {
            return ['success' => false, 'fallback_to_ocr' => true, 'message' => 'Vision key unavailable'];
        }

        $instruction = <<<PROMPT
You are a clinical pharmacist and medical records specialist.
Carefully read this handwritten or printed doctor's prescription image.
Extract EVERY detail accurately — including clinic/hospital name, doctor name, visit date, patient name, age/gender, vitals, diagnosis, every prescribed medicine (with form, strength, schedule like 1-0-1 / 1+0+1, duration, and before/after meal instructions), any lab tests, and advice.

Return a strictly valid JSON object matching this exact schema:
{
  "doctor_name": "Doctor name if legible, else 'Registered Physician'",
  "clinic_name": "Hospital or clinic name if legible, else 'Medical Consultation Chamber'",
  "visit_date": "Date as written or YYYY-MM-DD",
  "patient_name": "Patient name if legible, else 'Patient'",
  "patient_age_gender": "e.g. 28/M or 34 yrs / Male",
  "vitals": "BP / Pulse / Temp if written, else 'Not recorded'",
  "chief_complaints": "Symptoms if written, else ''",
  "diagnosis": "Diagnosis if written, else 'Clinical Evaluation'",
  "medicines": [
    {
      "name": "Medicine name (e.g. Augmentin, Enzoflam, Pan-D, Hexigel)",
      "form": "Tablet|Capsule|Syrup|Gel|Drops|Injection|Inhaler|Ointment",
      "strength": "e.g. 625 mg (or '' if not written)",
      "frequency": "e.g. 1-0-1 or 1+0+1",
      "duration": "e.g. 5 days",
      "instructions": "e.g. After meals / Before meals / Gum paint massage"
    }
  ],
  "lab_tests": ["List of lab tests if ordered"],
  "advice": "Special advice written under Adv: or Notes",
  "follow_up": "Follow-up duration if written, else 'As advised'",
  "extracted_text": "Clean plain-text transcription of all lines read from the prescription"
}

Return raw JSON only. Do not wrap in markdown fences if avoidable.
PROMPT;

        // Gemini reads handwriting best, so it goes first
        [$status, $body] = mc_gemini_post([
            'mc_json'     => true,
            'temperature' => 0.1,
            'max_tokens'  => 2500,
            'messages'    => [['role' => 'user', 'content' => [
                ['type' => 'text', 'text' => $instruction],
                ['type' => 'image_url', 'image_url' => ['url' => $imageDataUrl]],
            ]]],
        ], 28);
        if ($status === 200) {
            $answer = json_decode((string)$body, true);
            $parsed = json_decode((string)$answer['choices'][0]['message']['content'], true);
            if (is_array($parsed) && !empty($parsed['medicines'])) {
                return [
                    'success' => true,
                    'engine' => 'vision',
                    'model' => $answer['model'] ?? 'gemini',
                    'prescription' => $parsed,
                    'extracted_text' => $parsed['extracted_text'] ?? ''
                ];
            }
        }
        if ($apiKey === '') {
            return ['success' => false, 'fallback_to_ocr' => true, 'message' => 'Vision service busy; using OCR fallback.'];
        }

        $models = [
            'google/gemma-4-26b-a4b-it',
            'openrouter/free',
            'particle-ai/particle-1:free',
            'google/gemma-4-26b-a4b-it:free',
            'google/gemma-4-31b-it:free',
        ];
        $lastError = 'No response';
        foreach ($models as $model) {
            $ch = curl_init('https://openrouter.ai/api/v1/chat/completions');
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => json_encode([
                    'model' => $model,
                    'messages' => [[
                        'role' => 'user',
                        'content' => [
                            ['type' => 'text', 'text' => $instruction],
                            ['type' => 'image_url', 'image_url' => ['url' => $imageDataUrl]]
                        ]
                    ]],
                    'temperature' => 0.1,
                    'max_tokens' => 1400,
                ]),
                CURLOPT_HTTPHEADER => [
                    'Authorization: Bearer ' . $apiKey,
                    'Content-Type: application/json',
                    'HTTP-Referer: https://medcore-main-2026.vercel.app',
                    'X-Title: MedCore Prescription Scanner',
                ],
                CURLOPT_TIMEOUT => 16,
            ]);
            $resp = curl_exec($ch);
            $curlErr = curl_error($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if ($httpCode === 200 && $resp) {
                $data = json_decode($resp, true);
                $raw = preg_replace('/<think>[\s\S]*?<\/think>/i', '', (string)($data['choices'][0]['message']['content'] ?? ''));
                $clean = preg_replace('/^```(?:json)?\s*/i', '', trim($raw));
                $clean = preg_replace('/\s*```$/', '', $clean);
                $parsed = json_decode($clean, true);
                if (!is_array($parsed) && preg_match('/\{[\s\S]*\}/', $clean, $m)) {
                    $parsed = json_decode($m[0], true);
                }
                if (is_array($parsed) && !empty($parsed['medicines'])) {
                    return [
                        'success' => true,
                        'engine' => 'vision',
                        'model' => $model,
                        'prescription' => $parsed,
                        'extracted_text' => $parsed['extracted_text'] ?? ''
                    ];
                }
                $lastError = "$model: empty/invalid JSON";
            } else {
                $errJson = $resp ? json_decode($resp, true) : null;
                $errMsg = $errJson['error']['message'] ?? $curlErr ?: 'HTTP ' . $httpCode;
                $lastError = "$model: HTTP $httpCode ($errMsg)";
            }
        }

        return ['success' => false, 'fallback_to_ocr' => true, 'message' => 'Vision service busy; using OCR fallback.', 'debug' => $lastError];
    }

    public static function structureText(string $rawText): array {
        $rawText = trim($rawText);
        if ($rawText === '') {
            return ['success' => false, 'message' => 'No prescription text provided to organize.'];
        }

        $prompt = <<<PROMPT
You are a clinical pharmacist and medical records specialist in Bangladesh.
The user scanned a doctor's handwritten or printed prescription using OCR. The raw OCR text may contain typos, broken lines, or abbreviations (e.g., Tab, Cap, Syp, Inj, 1+0+1, 1+1+1, OD, BD, TDS, HS, AC, PC, Rx, C/C, O/E, Dx, Adv).

Clean, correct obvious OCR drug-name typos and organize the prescription into strictly valid JSON:
{
  "doctor_name": "Doctor name if found, else 'Registered Physician'",
  "clinic_name": "Hospital or clinic name if found, else 'Medical Consultation Chamber'",
  "visit_date": "YYYY-MM-DD or date string if found, else today's date",
  "patient_name": "Patient name if found, else 'Patient'",
  "patient_age_gender": "e.g. 34 yrs / Male (or 'Not specified')",
  "vitals": "BP / Pulse / Temp / SpO2 if mentioned, else 'Not recorded'",
  "chief_complaints": "Main symptoms if found, else ''",
  "diagnosis": "Primary diagnosis or clinical impression if found, else 'General Evaluation'",
  "medicines": [
    {
      "name": "Clean medicine name",
      "form": "Tablet|Capsule|Syrup|Injection|Inhaler|Drops|Ointment",
      "strength": "e.g. 500 mg",
      "frequency": "e.g. 1+0+1 (Morning + Night)",
      "duration": "e.g. 7 days",
      "instructions": "e.g. After meal"
    }
  ],
  "lab_tests": ["List of ordered diagnostic tests if any"],
  "advice": "Dietary, lifestyle, or follow-up advice",
  "follow_up": "e.g. After 7 days (or 'As advised')"
}

Return raw JSON only. Do not invent medicines that are not in the text.
PROMPT;

        $model = defined('GROQ_MODEL') ? GROQ_MODEL : 'qwen/qwen3.8-27b';
        [$httpCode, $resp] = mc_ai_post([
                'model' => $model,
                'mc_json' => true,
                'messages' => [
                    ['role' => 'system', 'content' => $prompt],
                    ['role' => 'user', 'content' => "RAW OCR PRESCRIPTION TEXT:\n" . $rawText]
                ],
                'temperature' => 0.1,
                'max_tokens' => 1100,
            ], 14);

        if ($httpCode === 200 && $resp) {
            $data = json_decode($resp, true);
            $raw = preg_replace('/<think>[\s\S]*?<\/think>/i', '', (string)($data['choices'][0]['message']['content'] ?? ''));
            $clean = preg_replace('/^```(?:json)?\s*/i', '', trim($raw));
            $clean = preg_replace('/\s*```$/', '', $clean);
            $parsed = json_decode($clean, true);
            if (is_array($parsed) && isset($parsed['medicines'])) {
                return ['success' => true, 'engine' => 'text', 'prescription' => $parsed];
            }
        }

        return ['success' => true, 'engine' => 'fallback', 'prescription' => self::fallbackParse($rawText)];
    }

    private static function fallbackParse(string $rawText): array {
        $lines = array_values(array_filter(array_map('trim', preg_split('/\r?\n/', $rawText) ?: [])));
        $meds = [];
        foreach ($lines as $line) {
            if (preg_match('/^(tab|cap|syp|inj|drop|inh|rx)?\.?\s*([a-zA-Z0-9\-\s]{3,40}?)\s*(\d+\s*(?:mg|mcg|ml|g))?(?:\s+([01]\+[01]\+[01]|od|bd|tds|sos))?/i', $line, $m)) {
                if (stripos($line, 'patient') !== false || stripos($line, 'date') !== false || stripos($line, 'dr.') !== false) {
                    continue;
                }
                $meds[] = [
                    'name' => trim($m[2]),
                    'form' => !empty($m[1]) ? ucfirst(strtolower($m[1])) : 'Tablet',
                    'strength' => trim($m[3] ?? ''),
                    'frequency' => trim($m[4] ?? '1+0+1'),
                    'duration' => '7 days',
                    'instructions' => 'As directed',
                ];
            }
        }
        return [
            'doctor_name' => 'Registered Physician',
            'clinic_name' => 'Medical Consultation Chamber',
            'visit_date' => date('Y-m-d'),
            'patient_name' => 'Patient',
            'patient_age_gender' => 'Not specified',
            'vitals' => 'Not recorded',
            'chief_complaints' => '',
            'diagnosis' => 'Clinical Evaluation',
            'medicines' => $meds,
            'lab_tests' => [],
            'advice' => 'Take medicines on time and follow up as scheduled.',
            'follow_up' => 'After 7 days',
        ];
    }
}
