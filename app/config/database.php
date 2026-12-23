<?php
/**
 * MedCore Database Configuration
 * Supports:
 * 1. Cloud / Remote MySQL via DB_HOST, DB_PORT, DB_NAME, DB_USER, DB_PASS
 * 2. Automatic Embedded SQLite fallback on Vercel / serverless when no MySQL is reachable
 * Set DB_CONNECTION=sqlite to use the embedded database without trying MySQL first.
 */

require_once __DIR__ . '/env.php';
define('DB_HOST', getenv('DB_HOST') ?: 'localhost');
define('DB_PORT', getenv('DB_PORT') ?: '3306');
define('DB_NAME', getenv('DB_NAME') ?: 'medcore');
define('DB_USER', getenv('DB_USER') ?: 'root');
define('DB_PASS', getenv('DB_PASS') !== false ? getenv('DB_PASS') : '');
define('DB_CHARSET', 'utf8mb4');

/** A MySQL server that just refused us is skipped for this long, so pages do not each wait on it. */
const MC_MYSQL_RETRY_SECONDS = 30;

function mc_mysql_down_marker(string $host): string {
    return sys_get_temp_dir() . '/medcore-mysql-down-' . md5($host . ':' . DB_PORT . ':' . DB_NAME);
}

/** The base64 copy of the database is large, so load it only when no .sqlite file is available. */
function mc_load_embedded_db(): bool {
    require_once __DIR__ . '/embedded_db.php';
    return function_exists('getEmbeddedDbBinary');
}

function getDB(): PDO {
    static $pdo = null;
    if ($pdo !== null) {
        return $pdo;
    }

    $lastError = '';

    // 1. Detect Vercel / Cloud serverless environment
    $dbHost = getenv('DB_HOST') ?: null;
    $isVercel = is_dir('/var/task')
        || getenv('LAMBDA_TASK_ROOT')
        || getenv('AWS_LAMBDA_FUNCTION_NAME')
        || strpos(__DIR__, '/var/task') !== false 
        || strpos(__DIR__, 'var' . DIRECTORY_SEPARATOR . 'task') !== false
        || getenv('VERCEL') == '1' 
        || isset($_SERVER['VERCEL']) 
        || getenv('VERCEL_REGION')
        || isset($_SERVER['VERCEL_URL'])
        || (isset($_SERVER['HTTP_HOST']) && strpos($_SERVER['HTTP_HOST'], 'vercel.app') !== false);

    // On Vercel, only attempt MySQL if a real remote host (e.g. Aiven, TiDB, Railway) is provided
    $shouldTryMySql = (!$isVercel) || (!empty($dbHost) && $dbHost !== 'localhost' && $dbHost !== '127.0.0.1');

    if (strtolower((string)getenv('DB_CONNECTION')) === 'sqlite') {
        $shouldTryMySql = false;
    }
    $host = $dbHost ?: DB_HOST;
    $downMarker = mc_mysql_down_marker($host);
    if ($shouldTryMySql && is_file($downMarker) && time() - (int)@filemtime($downMarker) < MC_MYSQL_RETRY_SECONDS) {
        $shouldTryMySql = false;
        $lastError = 'MySQL (' . $host . '): unreachable a moment ago';
    }

    if ($shouldTryMySql) {
        $dsn = 'mysql:host=' . $host . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=' . DB_CHARSET;
        $options = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
            PDO::ATTR_TIMEOUT            => 2,
        ];
        
        if (getenv('DB_SSL') === 'true' || getenv('MYSQL_ATTR_SSL_CA')) {
            $options[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = false;
        }

        try {
            $pdo = new PDO($dsn, DB_USER, DB_PASS, $options);
            $pdo->exec("SET time_zone = '+06:00'");
            if (is_file($downMarker)) {
                @unlink($downMarker);
            }
            require_once __DIR__ . '/../helpers/ensure_demo_day.php';
            medcore_ensure_demo_day($pdo);
            return $pdo;
        } catch (\Throwable $e) {
            $pdo = null;
            $lastError = 'MySQL (' . $host . '): ' . $e->getMessage();
            error_log('MedCore: ' . $lastError . ' — using the embedded SQLite database.');
            @touch($downMarker);
            // Silently fall through to embedded SQLite so the live site never breaks
        }
    }

    // 2. Embedded SQLite Fallback (Bundled DB for 1-click Vercel / demo deployments)
    $candidatePaths = [
        dirname(__DIR__, 2) . '/database/medcore.sqlite',
        dirname(__DIR__) . '/../database/medcore.sqlite',
        '/var/task/user/database/medcore.sqlite',
        '/var/task/database/medcore.sqlite',
        dirname(__DIR__, 2) . '/api/medcore.sqlite',
        dirname(__DIR__, 2) . '/app/config/medcore.sqlite',
        __DIR__ . '/medcore.sqlite',
        sys_get_temp_dir() . '/medcore.sqlite',
    ];

    $bundleDb = null;
    foreach ($candidatePaths as $p) {
        if ($p && file_exists($p) && filesize($p) > 1000) {
            $bundleDb = $p;
            break;
        }
    }

    // In serverless environments like Vercel Lambda, the deployment directory is read-only.
    // We ensure /tmp/medcore.sqlite exists and is populated with zero external dependencies.
    $tmpDb = sys_get_temp_dir() . '/medcore.sqlite';
    // Only (re)create the working copy when it is missing or truncated. It grows as people use
    // the app, so comparing it with the bundled file would wipe their data.
    $needRefresh = !file_exists($tmpDb) || filesize($tmpDb) < 50000;
    if ($needRefresh) {
        if ($bundleDb && file_exists($bundleDb) && filesize($bundleDb) >= 50000) {
            @copy($bundleDb, $tmpDb);
        }
        if ((!file_exists($tmpDb) || filesize($tmpDb) < 50000) && mc_load_embedded_db()) {
            $bin = getEmbeddedDbBinary();
            if ($bin && strlen($bin) >= 50000) {
                @file_put_contents($tmpDb, $bin);
            }
        }
    }
    $sqliteFile = (file_exists($tmpDb) && filesize($tmpDb) >= 50000) ? $tmpDb : $bundleDb;
    if ((!$sqliteFile || (file_exists($sqliteFile) && filesize($sqliteFile) < 50000)) && mc_load_embedded_db()) {
        $bin = getEmbeddedDbBinary();
        if ($bin && strlen($bin) >= 50000) {
            @file_put_contents($tmpDb, $bin);
            $sqliteFile = $tmpDb;
        }
    }

    if ($sqliteFile) {

        if (!class_exists('MedCoreSQLitePDO', false)) {
            class MedCoreSQLitePDO extends PDO {
                #[\ReturnTypeWillChange]
                public function prepare($statement, $options = []) {
                    return parent::prepare(self::translateQuery($statement), $options);
                }
                #[\ReturnTypeWillChange]
                public function query(string $statement, ?int $fetchMode = null, ...$fetch_mode_args) {
                    $rewritten = self::translateQuery($statement);
                    return $fetchMode !== null ? parent::query($rewritten, $fetchMode, ...$fetch_mode_args) : parent::query($rewritten);
                }
                #[\ReturnTypeWillChange]
                public function exec(string $statement): int|false {
                    return parent::exec(self::translateQuery($statement));
                }
                public static function translateQuery(string $sql): string {
                    // In SQLite, DISTINCT aggregates cannot have a second separator argument
                    $sql = preg_replace('/GROUP_CONCAT\(\s*DISTINCT\s+(.*?)\s+SEPARATOR\s+([\'"].*?[\'"])\s*\)/is', 'GROUP_CONCAT(DISTINCT $1)', $sql);
                    $sql = preg_replace('/GROUP_CONCAT\(\s*(.*?)\s+SEPARATOR\s+([\'"].*?[\'"])\s*\)/is', 'GROUP_CONCAT($1, $2)', $sql);
                    $sql = preg_replace('/DATE_ADD\(\s*NOW\(\)\s*,\s*INTERVAL\s+(\d+)\s+MINUTE\s*\)/i', "datetime('now', 'localtime', '+$1 minutes')", $sql);
                    $sql = preg_replace('/DATE_ADD\(\s*NOW\(\)\s*,\s*INTERVAL\s+(\d+)\s+DAY\s*\)/i', "datetime('now', 'localtime', '+$1 days')", $sql);
                    $sql = preg_replace('/DATE_ADD\(\s*NOW\(\)\s*,\s*INTERVAL\s+(\d+)\s+HOUR\s*\)/i', "datetime('now', 'localtime', '+$1 hours')", $sql);
                    $sql = preg_replace('/TIMESTAMPDIFF\(\s*SECOND\s*,\s*NOW\(\)\s*,\s*([a-zA-Z0-9_\.]+)\s*\)/i', "(strftime('%s', $1) - strftime('%s', 'now', 'localtime'))", $sql);
                    return $sql;
                }
            }
        }

        try {
            $pdo = new MedCoreSQLitePDO('sqlite:' . $sqliteFile, null, null, [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ]);

            $pdo->exec('PRAGMA busy_timeout = 5000');

            // Register MySQL-compatible SQL functions in SQLite safely without PHP 8.5 deprecation warnings
            $reg = function($name, $fn, $numArgs = -1) use ($pdo) {
                if (method_exists($pdo, 'createFunction')) {
                    $pdo->createFunction($name, $fn, $numArgs);
                } elseif (method_exists($pdo, 'sqliteCreateFunction')) {
                    $old = error_reporting(0);
                    @$pdo->sqliteCreateFunction($name, $fn, $numArgs);
                    error_reporting($old);
                }
            };

            $reg('CURDATE', fn() => date('Y-m-d'), 0);
            $reg('NOW', fn() => date('Y-m-d H:i:s'), 0);
            $reg('DATE', fn($d) => substr((string)$d, 0, 10), 1);
            $reg('CONCAT', fn(...$args) => implode('', $args), -1);
            $substr = fn($s, $start, $len = null) => mb_substr((string)$s, $start > 0 ? $start - 1 : (int)$start, $len === null ? null : (int)$len);
            $reg('SUBSTRING', $substr, -1);
            $reg('SHA2', fn($val, $bits = 256) => hash('sha256', (string)$val), -1);
            $reg('IF', fn($cond, $t, $f) => $cond ? $t : $f, 3);
            $reg('DATEDIFF', function($d1, $d2) {
                $t1 = strtotime((string)$d1);
                $t2 = strtotime((string)$d2);
                return (int)round(($t1 - $t2) / 86400);
            }, 2);
            $reg('YEAR', fn($d) => (int)date('Y', strtotime((string)$d)), 1);
            $reg('MONTH', fn($d) => (int)date('m', strtotime((string)$d)), 1);
            $reg('DAY', fn($d) => (int)date('d', strtotime((string)$d)), 1);
            $reg('FIELD', function($val, ...$list) {
                if ($val === null) return 0;
                $idx = array_search((string)$val, array_map('strval', $list), true);
                return ($idx !== false) ? ($idx + 1) : 0;
            }, -1);
            $reg('TIMESTAMPDIFF', function($unit, $t1, $t2) {
                $sec = strtotime((string)$t2) - strtotime((string)$t1);
                $u = strtoupper((string)$unit);
                if ($u === 'SECOND') return $sec;
                if ($u === 'MINUTE') return (int)floor($sec / 60);
                if ($u === 'HOUR')   return (int)floor($sec / 3600);
                if ($u === 'DAY')    return (int)floor($sec / 86400);
                return $sec;
            }, 3);
            $reg('DATE_ADD', function ($dt, $expr) {
                // Minimal support for INTERVAL N DAY used in demo seed helpers
                if (preg_match('/INTERVAL\s+(\d+)\s+DAY/i', (string)$expr, $m)) {
                    return date('Y-m-d H:i:s', strtotime((string)$dt . ' +' . (int)$m[1] . ' day'));
                }
                return (string)$dt;
            }, 2);

            require_once __DIR__ . '/../helpers/ensure_demo_day.php';
            medcore_ensure_demo_day($pdo);
            return $pdo;
        } catch (\Throwable $sqle) {
            $lastError .= ' | SQLite: ' . $sqle->getMessage();
        }
    }

    // 3. Fallback Setup Guide UI (only if BOTH MySQL and SQLite fail)
    renderDbError($lastError ?: 'Database connection could not be established.');
    return $pdo;
}

function renderDbError(string $errorMsg): void {
    if (php_sapi_name() !== 'cli' && !headers_sent()) {
        http_response_code(503);
        echo '<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Database Configuration Required — MedCore</title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css">
</head>
<body class="bg-light d-flex align-items-center min-vh-100">
    <div class="container py-5">
        <div class="row justify-content-center">
            <div class="col-lg-7">
                <div class="card border-0 shadow-sm rounded-4 p-4 p-md-5">
                    <div class="d-flex align-items-center gap-3 mb-4">
                        <div class="rounded-circle bg-danger bg-opacity-10 p-3 text-danger fs-3">
                            <i class="bi bi-database-exclamation"></i>
                        </div>
                        <div>
                            <h4 class="mb-1 text-slate-800 fw-bold">Database Connection Required</h4>
                            <p class="text-muted mb-0 small">MedCore could not connect to the specified MySQL instance.</p>
                        </div>
                    </div>
                    <div class="alert alert-warning border-0 small mb-4">
                        <strong>Error details:</strong> ' . htmlspecialchars($errorMsg) . '
                    </div>
                    <h6 class="fw-semibold mb-2">How to resolve for Cloud / Vercel:</h6>
                    <ol class="small text-muted mb-4 ps-3">
                        <li class="mb-1">Create a free cloud MySQL database (e.g. on <strong>TiDB Cloud</strong>, <strong>Aiven</strong>, or <strong>Railway</strong>).</li>
                        <li class="mb-1">Import <code>database/schema.sql</code> and <code>database/seed.sql</code> into your remote database.</li>
                        <li class="mb-1">In your Vercel Project Settings &rarr; <strong>Environment Variables</strong>, set:
                            <ul class="mt-1 font-monospace text-dark">
                                <li>DB_HOST = [your-cloud-db-host]</li>
                                <li>DB_PORT = [your-cloud-db-port]</li>
                                <li>DB_NAME = [your-db-name]</li>
                                <li>DB_USER = [your-db-user]</li>
                                <li>DB_PASS = [your-db-password]</li>
                            </ul>
                        </li>
                    </ol>
                    <a href="javascript:location.reload()" class="btn btn-primary rounded-pill px-4">
                        <i class="bi bi-arrow-clockwise me-1"></i> Retry Connection
                    </a>
                </div>
            </div>
        </div>
    </div>
</body>
</html>';
        exit;
    }
    die('Database connection failed: ' . $errorMsg);
}
