<?php
/**
 * CLI_SETUP.PHP — Automated Headless CLI Setup & Migration Runner
 * Designed for Docker, HostForge, Cloud Container Deployments & CI/CD
 */

if (php_sapi_name() !== 'cli' && !empty($_SERVER['REMOTE_ADDR'])) {
    http_response_code(403);
    die("This script can only be executed via the command line (CLI).\n");
}

echo "====================================================\n";
echo "  BCP Co-Curricular System — Automated DB Initializer\n";
echo "====================================================\n";

$configFile = __DIR__ . '/db.php';
if (!file_exists($configFile)) {
    fwrite(STDERR, "❌ Critical: db.php configuration file not found.\n");
    exit(1);
}

// 1. Load environment and database config
require_once $configFile;
require_once __DIR__ . '/org_db_manager.php';
require_once __DIR__ . '/setup.php';

$host = bcp_get_env('MYSQLHOST') ?: (bcp_get_env('DB_HOST') ?: (defined('DB_HOST') ? DB_HOST : '127.0.0.1'));
$port = (int)(bcp_get_env('MYSQLPORT') ?: (bcp_get_env('DB_PORT') ?: (defined('DB_PORT') ? DB_PORT : 3306)));
$user = bcp_get_env('MYSQLUSER') ?: (bcp_get_env('DB_USER') ?: (bcp_get_env('DB_USERNAME') ?: (defined('DB_USER') ? DB_USER : 'root')));
$pass = bcp_get_env('MYSQLPASSWORD');
if ($pass === false || $pass === null || $pass === '') {
    $pass = bcp_get_env('DB_PASS');
}
if ($pass === false || $pass === null || $pass === '') {
    $pass = bcp_get_env('DB_PASSWORD') ?: (defined('DB_PASS') ? DB_PASS : '');
}
$db = bcp_get_env('DB_NAME') ?: (bcp_get_env('MYSQLDATABASE') ?: (bcp_get_env('DB_DATABASE') ?: (defined('DB_NAME') ? DB_NAME : 'sms_db')));

$is_railway = (bool)(
    bcp_get_env('RAILWAY_ENVIRONMENT') ||
    bcp_get_env('RAILWAY_PROJECT_ID') ||
    bcp_get_env('RAILWAY_SERVICE_NAME') ||
    bcp_get_env('RAILWAY_PUBLIC_DOMAIN') ||
    bcp_get_env('RAILWAY_STATIC_URL') ||
    (bcp_get_env('MYSQLHOST') && strpos(bcp_get_env('MYSQLHOST'), 'railway') !== false)
);

$explicit_db = bcp_get_env('DB_NAME');
if (!empty($explicit_db)) {
    $db = $explicit_db;
} elseif (empty($db) || $db === 'test') {
    $db = 'sms_db';
}

echo "🔍 Target Database Host: {$host}:{$port}\n";
echo "🔍 Target Database Name: {$db}\n";
echo "🔍 Connecting user: {$user}\n";

// 2. Reuse active connection from db.php if already established
$connected = false;
$mysqli = null;

if (!empty($conn) && $conn instanceof mysqli && !$conn->connect_error && @$conn->ping()) {
    $mysqli = $conn;
    $connected = true;
    echo "✅ Reusing active database connection ({$host}:{$port}).\n";
} else {
    // Candidate host list (prioritize configured host, local dev, and container hosts)
    $candidate_hosts = [$host, '127.0.0.1', 'localhost', 'db'];
    if ($is_railway) {
        $candidate_hosts[] = 'mysql.railway.internal';
        $candidate_hosts[] = 'mariadb.railway.internal';
        $candidate_hosts[] = 'db.railway.internal';
        $candidate_hosts[] = 'database.railway.internal';
    }
    $candidate_hosts = array_unique(array_filter($candidate_hosts));

    // 3. Retry loop waiting for MySQL availability
    $max_retries = 30;
    $retry_count = 0;

    while ($retry_count < $max_retries) {
        foreach ($candidate_hosts as $cand_h) {
            $probe_profile = [
                'host' => $cand_h,
                'port' => $port,
                'user' => $user,
                'pass' => $pass,
                'db'   => $db,
                'ssl'  => (bcp_get_env('DB_SSL') === 'true' || bcp_get_env('MYSQL_SSL') === 'true')
            ];
            $cand_conn = function_exists('bcp_probe_db_profile') ? bcp_probe_db_profile($probe_profile, true, 2) : @new mysqli($cand_h, $user, $pass, '', $port);
            if ($cand_conn && !$cand_conn->connect_error) {
                $mysqli = $cand_conn;
                $connected = true;
                $host = $cand_h;
                break 2;
            }
        }
        $retry_count++;
        echo "⏳ Waiting for MySQL to become ready... (attempt {$retry_count}/{$max_retries})\n";
        sleep(2);
    }
}

if (!$connected || !$mysqli) {
    fwrite(STDERR, "❌ Fatal: Could not connect to MySQL server at {$host}:{$port} after {$max_retries} attempts.\n");
    fwrite(STDERR, "Error: " . ($mysqli ? $mysqli->connect_error : 'Unknown connection error') . "\n");
    exit(1);
}

echo "✅ Connected to MySQL server successfully.\n";

// 3. Ensure database exists & select active database
@$mysqli->query("CREATE DATABASE IF NOT EXISTS `{$db}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
if (!$mysqli->select_db($db)) {
    // If selecting $db failed (e.g. cloud restricted permissions), auto-discover available database
    $dbs = [];
    $q = @$mysqli->query("SHOW DATABASES");
    if ($q) {
        while ($r = $q->fetch_row()) $dbs[] = $r[0];
    }
    $user_dbs = array_diff($dbs, ['information_schema', 'mysql', 'performance_schema', 'sys']);
    $chosen_db = null;
    $env_db = bcp_get_env('MYSQLDATABASE') ?: bcp_get_env('DB_NAME');
    if ($env_db && in_array($env_db, $dbs, true)) {
        $chosen_db = $env_db;
    } elseif (in_array('railway', $dbs, true)) {
        $chosen_db = 'railway';
    } elseif (in_array('sms_db', $dbs, true)) {
        $chosen_db = 'sms_db';
    } elseif (!empty($user_dbs)) {
        $chosen_db = reset($user_dbs);
    }

    if ($chosen_db && @$mysqli->select_db($chosen_db)) {
        $db = $chosen_db;
        echo "ℹ️ Using existing cloud database: {$db}\n";
    }
}
$mysqli->set_charset('utf8mb4');

// 4. Check if tables exist
$tblChk = $mysqli->query("SHOW TABLES LIKE 'users'");
$needs_full_install = (!$tblChk || $tblChk->num_rows === 0);

$messages = [];
$errors = [];

if ($needs_full_install) {
    echo "📦 Database is empty. Running full system installation...\n";
    
    $masterSql = dirname(__DIR__, 2) . '/database/sms_db.sql';
    if (file_exists($masterSql)) {
        echo "📄 Executing master schema: sms_db.sql...\n";
        executeSQLScript($mysqli, $masterSql, $errors);
    }
    
    $rbacSql = dirname(__DIR__, 2) . '/database/modules/12_rbac_and_master_data.sql';
    if (file_exists($rbacSql)) {
        echo "📄 Executing RBAC schema: 12_rbac_and_master_data.sql...\n";
        executeSQLScript($mysqli, $rbacSql, $errors);
    }
    
    echo "🌱 Seeding system accounts and clubs...\n";
    seedSystemAccountsAndClubs($mysqli, $messages, $errors);
    
    echo "🌱 Seeding system data and inter-club communications...\n";
    seedLiveSystemData($mysqli, $messages, $errors);

    if (file_exists(__DIR__ . '/init_volunteer.php')) {
        echo "🌱 Initializing volunteer tracking opportunities...\n";
        require_once __DIR__ . '/init_volunteer.php';
    }
    
    echo "🏢 Provisioning organization databases...\n";
    $org_res = provision_all_org_databases($mysqli);
    $org_ready = count(array_filter($org_res, fn($o) => $o['status'] === 'Ready'));
    echo "✅ {$org_ready} Organization databases provisioned.\n";
    
} else {
    echo "🔄 Existing database detected. Synchronizing schemas and patches...\n";
    patchSystemDatabaseSchemas($mysqli, $messages, $errors);
    seedSystemAccountsAndClubs($mysqli, $messages, $errors);
    seedLiveSystemData($mysqli, $messages, $errors);

    if (file_exists(__DIR__ . '/init_volunteer.php')) {
        echo "🌱 Synchronizing volunteer tracking opportunities...\n";
        require_once __DIR__ . '/init_volunteer.php';
    }

    $org_res = provision_all_org_databases($mysqli);
}

if (!empty($errors)) {
    echo "⚠️ Setup encountered some non-fatal warnings:\n";
    foreach ($errors as $err) {
        echo "   - $err\n";
    }
}

echo "✨ System database initialization completed successfully!\n";
exit(0);
