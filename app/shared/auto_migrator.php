<?php
/**
 * AUTO_MIGRATOR.PHP — Instant In-Memory Database Auto-Provisioner
 * Ensures fresh cloud databases (HostForge / Railway / Aiven) automatically
 * provision all tables and official accounts without manual setup.
 */

require_once __DIR__ . '/org_db_manager.php';

function auto_initialize_database(mysqli $conn): bool {
    try {
        // Check table exists first before touching indexes
        $tblChk = @$conn->query("SHOW TABLES LIKE 'users'");
        $need_full_init = (!$tblChk || $tblChk->num_rows === 0);

        // Only alter the index if the 'users' table already exists AND the old unique index is still present
        if (!$need_full_init) {
            $idxCheck = @$conn->query("SHOW INDEX FROM users WHERE Key_name = 'uq_users_email'");
            if ($idxCheck && $idxCheck->num_rows > 0) {
                @$conn->query("ALTER TABLE users DROP INDEX uq_users_email");
                @$conn->query("ALTER TABLE users ADD INDEX idx_users_email (email)");
            }

            // Ensure role ENUM accommodates super_admin and staff
            @$conn->query("ALTER TABLE users MODIFY COLUMN role ENUM('super_admin', 'admin', 'staff', 'ssc', 'club_adviser', 'student') NOT NULL DEFAULT 'student'");

            // Ensure super.admin exists
            $chkSuper = @$conn->query("SELECT id FROM users WHERE username = 'super.admin' LIMIT 1");
            if (!$chkSuper || $chkSuper->num_rows === 0) {
                $super_hash = password_hash('Bcp@SuperAdmin2026!', PASSWORD_DEFAULT);
                @$conn->query("INSERT INTO users (username, email, first_name, last_name, password_hash, role, status) VALUES ('super.admin', 'pangilinanarisguillersaret@gmail.com', 'Super', 'Admin', '$super_hash', 'super_admin', 'Active')");
            }

            // Ensure operational accounts & primary test student route to real Gmail
            @$conn->query("UPDATE users SET email = 'pangilinanarisguillersaret@gmail.com' WHERE role IN ('super_admin', 'admin', 'staff', 'ssc') OR username IN ('super.admin', 'scc.admin', 'osa.staff', 'ssc.officer', 'admin', 'ssc', 'bsit.student')");

            // Ensure primary student test password is valid
            $chkStudentPass = @$conn->query("SELECT password_hash FROM users WHERE username = 'bsit.student' LIMIT 1");
            if ($chkStudentPass && $srow = $chkStudentPass->fetch_assoc()) {
                if (!password_verify('Bcp@Test2026!', $srow['password_hash']) && !password_verify('Student@123', $srow['password_hash'])) {
                    $std_hash = password_hash('Bcp@Test2026!', PASSWORD_DEFAULT);
                    @$conn->query("UPDATE users SET password_hash = '$std_hash' WHERE username = 'bsit.student'");
                }
            }

            // Ensure system_settings has mail & MFA defaults without overwriting configured values
            $env_mailer = function_exists('bcp_get_env') ? (bcp_get_env('MAIL_MAILER', '') ?: '') : (getenv('MAIL_MAILER') ?: '');
            $env_resend = function_exists('bcp_get_env') ? (bcp_get_env('RESEND_API_KEY', '') ?: '') : (getenv('RESEND_API_KEY') ?: '');
            $env_from   = function_exists('bcp_get_env') ? (bcp_get_env('MAIL_FROM_ADDRESS', '') ?: '') : (getenv('MAIL_FROM_ADDRESS') ?: '');
            $default_mailer = $env_mailer ?: (!empty($env_resend) ? 'resend' : 'smtp');
            $default_from   = $env_from ?: (!empty($env_resend) ? 'onboarding@resend.dev' : 'cgales923@gmail.com');

            $mail_defaults = [
                'mail_mailer'           => $default_mailer,
                'resend_api_key'        => $env_resend,
                'smtp_host'             => 'smtp.gmail.com',
                'smtp_port'             => '587',
                'smtp_user'             => 'cgales923@gmail.com',
                'smtp_pass'             => 'grmm zqtb worn wxie',
                'smtp_crypto'           => 'tls',
                'mail_from_name'        => 'Bestlink College of the Philippines',
                'mail_from_email'       => $default_from,
                'mfa_enabled'           => '1',
                'mfa_allow_dev_preview' => '0',
                'mfa_expiry_minutes'    => '5',
                'mfa_resend_cooldown'   => '60',
                'mfa_test_recipient'    => 'pangilinanarisguillersaret@gmail.com',
            ];
            $m_stmt = @$conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = IF(setting_value = '' OR setting_value IS NULL, VALUES(setting_value), setting_value)");
            if ($m_stmt) {
                foreach ($mail_defaults as $mk => $mv) {
                    $m_stmt->bind_param('ss', $mk, $mv);
                    @$m_stmt->execute();
                }
                $m_stmt->close();
            }

            // Ensure high-performance composite indexes exist safely across MySQL 8.0 & MariaDB
            if (!function_exists('bcp_safe_add_index')) {
                function bcp_safe_add_index(mysqli $conn, string $table, string $index_name, string $columns_sql): void {
                    try {
                        $chk = @$conn->query("SHOW INDEX FROM `{$table}` WHERE Key_name = '{$index_name}'");
                        if (!$chk || $chk->num_rows === 0) {
                            @$conn->query("ALTER TABLE `{$table}` ADD INDEX `{$index_name}` ({$columns_sql})");
                        }
                    } catch (Throwable $e) {}
                }
            }

            bcp_safe_add_index($conn, 'events', 'idx_events_status_del_date', 'status, deleted_at, event_date');
            bcp_safe_add_index($conn, 'events', 'idx_events_del_created', 'deleted_at, created_at');
            bcp_safe_add_index($conn, 'club_memberships', 'idx_cm_user_status', 'user_id, status');
            bcp_safe_add_index($conn, 'clubs', 'idx_clubs_del_status', 'deleted_at, status');
            bcp_safe_add_index($conn, 'notifications', 'idx_notif_user_created', 'user_id, created_at');
        }

        if (!function_exists('executeSQLScript')) {
            require_once __DIR__ . '/setup.php';
        }

        $messages = [];
        $errors = [];

        if ($need_full_init) {
            // 1. Run master schema
            try {
                $masterSql = dirname(__DIR__, 2) . '/database/sms_db.sql';
                if (file_exists($masterSql) && function_exists('executeSQLScript')) {
                    executeSQLScript($conn, $masterSql, $errors);
                }
            } catch (Throwable $e) {
                error_log("Master schema warning: " . $e->getMessage());
            }

            // 2. Run RBAC schema
            try {
                $rbacSql = dirname(__DIR__, 2) . '/database/modules/12_rbac_and_master_data.sql';
                if (file_exists($rbacSql) && function_exists('executeSQLScript')) {
                    executeSQLScript($conn, $rbacSql, $errors);
                }
            } catch (Throwable $e) {
                error_log("RBAC schema warning: " . $e->getMessage());
            }
        }

        // Always ensure database schemas, new tables, and multi-stage workflow columns are fully synchronized
        try {
            if (function_exists('patchSystemDatabaseSchemas')) {
                patchSystemDatabaseSchemas($conn, $messages, $errors);
            }
        } catch (Throwable $e) {
            error_log("Patch system schemas warning: " . $e->getMessage());
        }

        // Always ensure system accounts & clubs from SYSTEM_ACCOUNTS.md are active and passwords synchronized
        try {
            if (function_exists('seedSystemAccountsAndClubs')) {
                seedSystemAccountsAndClubs($conn, $messages, $errors);
            }
        } catch (Throwable $e) {
            error_log("Seed accounts warning: " . $e->getMessage());
        }

        // Ensure volunteer tables and opportunities exist and are initialized
        try {
            if (file_exists(__DIR__ . '/init_volunteer.php')) {
                require_once __DIR__ . '/init_volunteer.php';
            }
        } catch (Throwable $e) {
            error_log("Init volunteer warning: " . $e->getMessage());
        }

        $uCount = @$conn->query("SELECT COUNT(*) FROM users");
        $totalUsers = $uCount ? (int)$uCount->fetch_row()[0] : 0;
        if ($totalUsers < 50) {
            try {
                if (function_exists('seedLiveSystemData')) {
                    seedLiveSystemData($conn, $messages, $errors);
                }
            } catch (Throwable $e) {
                error_log("Seed system data warning: " . $e->getMessage());
            }
        }

        return true;
    } catch (Throwable $e) {
        error_log("Auto-migrator notice: " . $e->getMessage());
    }
    return false;
}
