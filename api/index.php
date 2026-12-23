<?php
/**
 * MedCore — Vercel Serverless Master Router & Entry Point
 */

// Enable output buffering so headers, cookies, and redirects work cleanly
if (!ob_get_level()) {
    ob_start();
}

// Suppress deprecations so PHP 8.5 notices do not corrupt HTTP response headers
ini_set('display_errors', '0');
error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED & ~E_NOTICE);

// Ensure serverless environment (/tmp) is used for sessions
$tempDir = sys_get_temp_dir();
if ($tempDir && is_dir($tempDir) && is_writable($tempDir)) {
    @ini_set('session.save_path', $tempDir);
}

$rootDir = dirname(__DIR__);
$rawUri = $_SERVER['REQUEST_URI'] ?? '/';
$uri = parse_url($rawUri, PHP_URL_PATH) ?: '/';

// Health check: status only — paths, file listings and raw errors stay in the server log
if ($uri === '/health' || $uri === '/api/health' || $uri === '/api/health.php') {
    require $rootDir . '/api/health.php';
    exit;
}

// Normalize subfolder prefix if any
$uri = preg_replace('#^/medcore#', '', $uri);
if ($uri === '' || $uri === '/') {
    $uri = '/index.php';
}

// 1. Static Asset Handler (fall-through for css/js/images/fonts)
if (preg_match('#^/assets/(.+)$#', $uri, $matches)) {
    $assetPath = $rootDir . '/public/assets/' . $matches[1];
    if (is_file($assetPath)) {
        $ext = strtolower(pathinfo($assetPath, PATHINFO_EXTENSION));
        $mimes = [
            'css'   => 'text/css; charset=utf-8',
            'js'    => 'application/javascript; charset=utf-8',
            'png'   => 'image/png',
            'jpg'   => 'image/jpeg',
            'jpeg'  => 'image/jpeg',
            'gif'   => 'image/gif',
            'svg'   => 'image/svg+xml',
            'ico'   => 'image/x-icon',
            'webp'  => 'image/webp',
            'woff'  => 'font/woff',
            'woff2' => 'font/woff2',
            'ttf'   => 'font/ttf',
            'json'  => 'application/json',
        ];
        if (isset($mimes[$ext])) {
            header('Content-Type: ' . $mimes[$ext]);
        }
        header('Cache-Control: public, max-age=' . (in_array($ext, ['css', 'js'], true) ? '300' : '86400'));
        readfile($assetPath);
        exit;
    }
}

// 1.1 Medical files are only served by download.php (login + ownership check). App internals and
// database scripts are never web pages; sign-out is the one helper that is linked directly.
if ($uri !== '/app/helpers/logout.php' && preg_match('#^/(?:app|database|storage|uploads|scratch|errors)(?:/|$)#i', $uri)) {
    http_response_code(404);
    require $rootDir . '/errors/404.php';
    exit;
}

// 2. Direct script execution
$targetScript = null;

// Case A: Root index
if ($uri === '/index.php') {
    $targetScript = $rootDir . '/public/index.php';
}

// Case B: Direct match on filesystem (supports /patient → patient/index.php)
if (!$targetScript) {
    $candidate = $rootDir . rtrim($uri, '/');
    if (is_file($candidate) && pathinfo($candidate, PATHINFO_EXTENSION) === 'php') {
        $targetScript = $candidate;
    } elseif (is_file($candidate . '.php')) {
        $targetScript = $candidate . '.php';
    } elseif (is_dir($candidate) && is_file($candidate . '/index.php')) {
        $targetScript = $candidate . '/index.php';
    }
}

// Case C: Look inside public/
if (!$targetScript) {
    $candidate = $rootDir . '/public' . rtrim($uri, '/');
    if (is_file($candidate) && pathinfo($candidate, PATHINFO_EXTENSION) === 'php') {
        $targetScript = $candidate;
    } elseif (is_file($candidate . '.php')) {
        $targetScript = $candidate . '.php';
    } elseif (is_dir($candidate) && is_file($candidate . '/index.php')) {
        $targetScript = $candidate . '/index.php';
    }
}

// Execute script if found
if ($targetScript && is_file($targetScript)) {
    chdir(dirname($targetScript));
    try {
        require $targetScript;
    } catch (\Throwable $e) {
        http_response_code(500);
        error_log("MedCore Exception: " . $e->getMessage() . " in " . $e->getFile() . ":" . $e->getLine());
        echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>MedCore Error</title>';
        echo '<style>body{font-family:system-ui,-apple-system,sans-serif;padding:30px;background:#f8fafc;color:#1e293b}.card{background:#fff;padding:24px 30px;border-radius:12px;border:1px solid #e2e8f0;max-width:760px;margin:40px auto;box-shadow:0 4px 6px -1px rgba(0,0,0,0.1)}h1{color:#ef4444;font-size:20px;margin-top:0}pre{background:#f1f5f9;padding:12px;border-radius:8px;overflow:auto;font-size:13px;line-height:1.5}</style></head><body>';
        echo '<div class="card">';
        echo '<h1>MedCore Application Error</h1>';
        echo '<p style="color:#475569">Something went wrong on our side. Please go back and try again.</p>';
        echo '<p style="margin-top:20px;"><a href="/" style="display:inline-block;padding:8px 16px;background:#2563eb;color:#fff;border-radius:6px;text-decoration:none;font-weight:600;">&larr; Return to MedCore Home</a></p>';
        echo '</div></body></html>';
    }
    exit;
}

// 3. Fallback: 404 page
http_response_code(404);
if (is_file($rootDir . '/errors/404.php')) {
    chdir($rootDir . '/errors');
    require $rootDir . '/errors/404.php';
} else {
    echo '<!DOCTYPE html><html><head><title>404 Not Found</title></head><body><h1>404 — Page Not Found</h1></body></html>';
}
exit;
