<?php
/**
 * One place for every Groq chat call.
 *
 * Each Groq model has its own request and token quota, so when one is refused or
 * unavailable the next model is tried before a feature falls back to its built-in rules.
 */

/**
 * @param array $payload Chat-completions payload. Its 'model' is tried first.
 * @param int   $timeout Seconds allowed for all attempts together.
 * @return array{0:int,1:?string} HTTP status and response body of the last attempt.
 */
function mc_groq_post(array $payload, int $timeout = 14): array {
    if (!function_exists('curl_init') || !GROQ_API_KEY) {
        return [0, null];
    }

    $models   = array_unique(array_filter([$payload['model'] ?? GROQ_MODEL, GROQ_FALLBACK_MODEL, 'openai/gpt-oss-120b']));
    $deadline = microtime(true) + $timeout;
    $status   = 0;
    $body     = null;

    foreach ($models as $model) {
        $left = (int)ceil($deadline - microtime(true));
        if ($left < 2) break;

        $try = ['model' => $model] + $payload;
        if (str_starts_with($model, 'openai/gpt-oss')) {
            // These models spend part of the token budget on reasoning
            $try['reasoning_effort'] = 'low';
            $try['max_tokens'] = (int)($payload['max_tokens'] ?? 900) + 500;
        }

        $ch = curl_init(GROQ_API_URL);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode($try, JSON_INVALID_UTF8_SUBSTITUTE),
            CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . GROQ_API_KEY, 'Content-Type: application/json'],
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => $left,
        ]);
        $response = curl_exec($ch);
        $status   = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error    = curl_error($ch);
        curl_close($ch);

        if ($status === 200 && $response) {
            $content = json_decode($response, true)['choices'][0]['message']['content'] ?? '';
            if (trim((string)$content) !== '') {
                return [200, $response];
            }
            $status = 204; // answered with no text
        }
        $body = $response ?: null;
        $why  = json_decode((string)$response, true)['error']['code'] ?? $error;
        error_log("MedCore AI: {$model} returned HTTP {$status} {$why}");

        if ($status === 401 || $status === 403) break; // the key itself is refused
    }

    return [$status, $body];
}
