<?php
/**
 * Reads settings from a .env file in the project root (never committed).
 * Real environment variables, such as those set in Vercel, always win.
 */
(static function (): void {
    $file = dirname(__DIR__, 2) . '/.env';
    if (!is_readable($file)) return;
    foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        if (!preg_match('/^\s*([A-Z][A-Z0-9_]*)\s*=\s*(.*?)\s*$/', $line, $m)) continue;
        if (getenv($m[1]) === false) putenv($m[1] . '=' . trim($m[2], "\"'"));
    }
})();
