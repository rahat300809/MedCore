<?php
/**
 * One place for every AI text and image call.
 *
 * Order: Gemini key 1, Gemini key 2 when the first reaches its limit, a second Gemini
 * model when Google is overloaded, then the Groq models (GPT-OSS). A feature uses its
 * built-in rules only when all of them fail.
 *
 * Callers send a chat-completions payload and get a chat-completions body back. Add
 * 'mc_json' => true when the prompt asks for JSON, so that Gemini must return valid JSON.
 */

require_once __DIR__ . '/../config/env.php';

const MC_GEMINI_URL = 'https://generativelanguage.googleapis.com/v1beta/openai/chat/completions';

/** @return string[] GEMINI_API_KEYS (comma separated), or GEMINI_API_KEY and GEMINI_API_KEY_2 */
function mc_gemini_keys(): array {
    $readEnv = static function (string $name): string {
        $v = getenv($name);
        if ($v !== false && $v !== '') return (string)$v;
        return (string)($_ENV[$name] ?? $_SERVER[$name] ?? '');
    };
    $keys = explode(',', $readEnv('GEMINI_API_KEYS'));
    $keys[] = $readEnv('GEMINI_API_KEY');
    $keys[] = $readEnv('GEMINI_API_KEY_2');
    return array_values(array_unique(array_filter(array_map('trim', $keys))));
}

/** @return array{0:int,1:?string,2:string} HTTP status, body and a short reason when it failed. */
function mc_ai_request(string $url, string $key, array $payload, int $timeout): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE),
        CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . $key, 'Content-Type: application/json'],
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_SSL_VERIFYPEER => DIRECTORY_SEPARATOR !== '\\',
    ]);
    $body   = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $reason = curl_error($ch);
    curl_close($ch);

    $data = json_decode((string)$body, true);
    if ($status === 200) {
        if (trim((string)($data['choices'][0]['message']['content'] ?? '')) !== '') return [200, $body, ''];
        return [204, null, 'answered with no text'];
    }
    $error = $data['error'] ?? $data[0]['error'] ?? [];
    return [$status, $body ?: null, (string)($error['status'] ?? $error['code'] ?? $reason)];
}

/** Try Gemini only. Also used for images, which the Groq models cannot read. */
function mc_gemini_post(array $payload, int $timeout = 14): array {
    $keys = function_exists('curl_init') ? mc_gemini_keys() : [];
    if (!$keys) return [0, null];

    $wantsJson = !empty($payload['mc_json']);
    unset($payload['mc_json'], $payload['model']);
    if ($wantsJson) $payload['response_format'] = ['type' => 'json_object'];
    // Part of the token budget goes to the model's own reasoning
    $payload['reasoning_effort'] = 'low';
    $payload['max_tokens'] = (int)($payload['max_tokens'] ?? 900) + 1000;

    $deadline = microtime(true) + $timeout;
    $models   = array_unique([getenv('GEMINI_MODEL') ?: 'gemini-3.5-flash-lite', getenv('GEMINI_FALLBACK_MODEL') ?: 'gemini-3-flash-preview']);
    $status   = 0;
    $body     = null;

    foreach ($models as $n => $model) {
        // An overloaded model is left alone for a short while
        $busy = sys_get_temp_dir() . '/medcore_ai_' . substr(hash('sha256', $model), 0, 16);
        if (is_file($busy) && filemtime($busy) > time() - 45) continue;

        foreach ($keys as $i => $key) {
            // A key that reached its limit is skipped for a minute
            $limited = sys_get_temp_dir() . '/medcore_ai_' . substr(hash('sha256', $key . $model), 0, 16);
            if (is_file($limited) && filemtime($limited) > time() - 60) continue;

            $left = (int)floor($deadline - microtime(true));
            if ($left < 2) return [$status, $body];

            // A model that hangs must leave time for the next one
            if ($n < count($models) - 1) $left = max(3, (int)ceil($left * 0.55));

            [$status, $body, $reason] = mc_ai_request(MC_GEMINI_URL, $key, ['model' => $model] + $payload, $left);
            if ($status === 200) return [200, $body];
            error_log('MedCore AI: Gemini key ' . ($i + 1) . " {$model} returned HTTP {$status} {$reason}");

            if ($status === 429) { @touch($limited); continue; }
            if (in_array($status, [400, 401, 403], true)) continue; // this key is refused
            @touch($busy);
            break; // overloaded or timed out: the other key would meet the same problem
        }
    }
    return [$status, $body];
}

/**
 * @param array $payload Chat-completions payload. 'model' names the Groq model to try first.
 * @param int   $timeout Seconds allowed for all attempts together.
 * @return array{0:int,1:?string} HTTP status and response body of the last attempt.
 */
function mc_ai_post(array $payload, int $timeout = 14): array {
    if (!function_exists('curl_init')) return [0, null];
    $deadline = microtime(true) + $timeout;

    // Keep a few seconds back so the Groq models still get a turn
    [$status, $body] = mc_gemini_post($payload, max(6, $timeout - 5));
    if ($status === 200 || !GROQ_API_KEY) return [$status, $body];

    unset($payload['mc_json']);
    $models = array_unique(array_filter([$payload['model'] ?? GROQ_MODEL, GROQ_FALLBACK_MODEL, 'openai/gpt-oss-120b']));
    foreach ($models as $model) {
        $left = (int)ceil($deadline - microtime(true));
        if ($left < 2) break;

        $try = ['model' => $model] + $payload;
        if (str_starts_with($model, 'openai/gpt-oss')) {
            // These models spend part of the token budget on reasoning
            $try['reasoning_effort'] = 'low';
            $try['max_tokens'] = (int)($payload['max_tokens'] ?? 900) + 500;
        }
        [$status, $body, $reason] = mc_ai_request(GROQ_API_URL, GROQ_API_KEY, $try, $left);
        if ($status === 200) return [200, $body];
        error_log("MedCore AI: {$model} returned HTTP {$status} {$reason}");
        if ($status === 401 || $status === 403) break; // the key itself is refused
    }
    return [$status, $body];
}
