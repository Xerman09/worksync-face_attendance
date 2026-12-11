<?php

declare(strict_types=1);

/**
 * Bootstrap configuration for the standalone Face Attendance System (/face_attendance).
 * Uses self-contained modules inside ./modules/, and seamlessly bridges to ../time/ when colocated.
 */

require_once __DIR__ . '/modules/env_db.php';
require_once __DIR__ . '/modules/face_crypto.php';
require_once __DIR__ . '/modules/mac_acl.php';

function fa_get_portal_base_url(): string
{
    load_system_env();
    $cfg = trim((string)($_ENV['WORKSYNC_PORTAL_URL'] ?? getenv('WORKSYNC_PORTAL_URL') ?: ''));
    if ($cfg !== '') {
        return rtrim($cfg, '/');
    }
    if (is_dir(__DIR__ . '/../time')) {
        return '../time';
    }
    return '';
}

function fa_get_verify_threshold(): float
{
    load_system_env();
    $raw = trim((string)($_ENV['FACE_VERIFY_THRESHOLD'] ?? getenv('FACE_VERIFY_THRESHOLD') ?: ''));
    if ($raw !== '' && is_numeric($raw)) {
        $v = (float)$raw;
        if ($v >= 0.55 && $v <= 0.99) {
            return $v;
        }
    }
    return 0.82;
}

function fa_get_default_branch_id(): int
{
    load_system_env();
    $raw = trim((string)($_ENV['FACE_KIOSK_DEFAULT_BRANCH'] ?? getenv('FACE_KIOSK_DEFAULT_BRANCH') ?: ''));
    if ($raw !== '' && is_numeric($raw) && (int)$raw > 0) {
        return (int)$raw;
    }
    return 1;
}

function fa_ensure_tables(mysqli $conn): void
{
    try {
        @$conn->query("
            CREATE TABLE IF NOT EXISTS `user_face_biometrics` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `branch_id` INT NOT NULL,
                `user_id` VARCHAR(20) NOT NULL,
                `model_name` VARCHAR(64) NOT NULL DEFAULT 'face-api-resnet34-128d',
                `embedding_dim` SMALLINT NOT NULL DEFAULT 128,
                `embedding_cipher` MEDIUMTEXT NOT NULL,
                `embedding_iv` VARCHAR(32) NOT NULL,
                `embedding_tag` VARCHAR(32) NOT NULL,
                `key_version` VARCHAR(20) NOT NULL DEFAULT 'v1',
                `liveness_score` DECIMAL(5,4) NOT NULL DEFAULT 0.0000,
                `quality_score` DECIMAL(5,4) NOT NULL DEFAULT 0.0000,
                `challenges_passed` VARCHAR(255) NOT NULL DEFAULT '',
                `is_active` TINYINT(1) NOT NULL DEFAULT 1,
                `registered_by` VARCHAR(50) NULL,
                `registered_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY `uq_face_branch_user` (`branch_id`, `user_id`),
                KEY `idx_face_branch_active` (`branch_id`, `is_active`)
            )
        ");
        @$conn->query("
            CREATE TABLE IF NOT EXISTS `face_attendance_nonces` (
                `id` BIGINT AUTO_INCREMENT PRIMARY KEY,
                `nonce` VARCHAR(64) NOT NULL,
                `branch_id` INT NOT NULL,
                `challenges_json` VARCHAR(255) NOT NULL,
                `status` VARCHAR(20) NOT NULL DEFAULT 'issued',
                `ip_address` VARCHAR(45) NULL,
                `expires_at` DATETIME NOT NULL,
                `used_at` DATETIME NULL,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY `uq_fan_nonce` (`nonce`),
                KEY `idx_fan_branch_time` (`branch_id`, `created_at`)
            )
        ");
        @$conn->query("
            CREATE TABLE IF NOT EXISTS `face_attendance_logs` (
                `id` BIGINT AUTO_INCREMENT PRIMARY KEY,
                `branch_id` INT NOT NULL,
                `user_id` VARCHAR(20) NULL,
                `punch_type` VARCHAR(20) NOT NULL,
                `similarity_score` DECIMAL(5,4) NOT NULL DEFAULT 0.0000,
                `liveness_score` DECIMAL(5,4) NOT NULL DEFAULT 0.0000,
                `quality_score` DECIMAL(5,4) NOT NULL DEFAULT 0.0000,
                `status` VARCHAR(20) NOT NULL DEFAULT 'accepted',
                `reason` VARCHAR(255) NULL,
                `ip_address` VARCHAR(45) NULL,
                `capture_image` VARCHAR(255) NULL DEFAULT NULL,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                KEY `idx_fal_branch_date` (`branch_id`, `created_at`),
                KEY `idx_fal_user` (`user_id`, `created_at`)
            )
        ");
        $chkCap = @$conn->query("SHOW COLUMNS FROM `face_attendance_logs` LIKE 'capture_image'");
        if ($chkCap && $chkCap->num_rows === 0) {
            @$conn->query("ALTER TABLE `face_attendance_logs` ADD COLUMN `capture_image` VARCHAR(255) NULL DEFAULT NULL AFTER `ip_address`");
        }
        $chkCol = @$conn->query("SHOW COLUMNS FROM `attendance_shift` LIKE 'attendance_source'");
        if ($chkCol && $chkCol->num_rows === 0) {
            @$conn->query("ALTER TABLE `attendance_shift` ADD COLUMN `attendance_source` VARCHAR(32) NULL DEFAULT NULL AFTER `time_in_address`");
        }
    } catch (\Throwable $ignored) {
    }
}

function fa_fetch_branch_info(mysqli $conn, int $branchId): array
{
    $info = [
        'acc_no'   => $branchId,
        'name'     => get_system_company_name(),
        'timezone' => null,
    ];
    try {
        $stmt = $conn->prepare("SELECT acc_no, name FROM business_information WHERE acc_no = ? LIMIT 1");
        if ($stmt) {
            $stmt->bind_param('i', $branchId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if ($row) {
                $info['acc_no'] = (int)$row['acc_no'];
                $info['name']   = trim((string)($row['name'] ?? '')) ?: $info['name'];
            }
        }
    } catch (\Throwable $ignored) {
    }

    // Match time/api/attendance_shift.php: read branches.timezone if `branches` table exists
    try {
        $tbl = $conn->query("SHOW TABLES LIKE 'branches'");
        if ($tbl && $tbl->num_rows > 0) {
            $bStmt = $conn->prepare("SELECT timezone FROM branches WHERE id = ? LIMIT 1");
            if ($bStmt) {
                $bStmt->bind_param('i', $branchId);
                $bStmt->execute();
                $tz = ($bStmt->get_result()->fetch_assoc()['timezone'] ?? null);
                $bStmt->close();
                if ($tz && trim((string)$tz) !== '') {
                    $info['timezone'] = trim((string)$tz);
                }
            }
        }
    } catch (\Throwable $ignored) {
    }
    return $info;
}

/**
 * Align timezone resolution with WorkSync web app (shifts.php / attendance_shift.php).
 * Priority: ?tz override > admin session selection > .env FACE_KIOSK_TIMEZONE/APP_TIMEZONE > branches.timezone > America/Chicago default.
 */
function fa_apply_branch_timezone(mysqli $conn, ?string $dbTz, int $branchId): array
{
    load_system_env();
    $safeList = ['America/Chicago', 'Asia/Manila', 'America/New_York', 'America/Los_Angeles', 'UTC'];

    $override = trim((string)($_GET['tz'] ?? ''));
    $sessTz   = trim((string)($_SESSION['kiosk_tz'] ?? ''));
    $envTz    = trim((string)($_ENV['FACE_KIOSK_TIMEZONE'] ?? getenv('FACE_KIOSK_TIMEZONE') ?: ($_ENV['APP_TIMEZONE'] ?? getenv('APP_TIMEZONE') ?: '')));

    if ($override !== '' && in_array($override, $safeList, true)) {
        $tzName = $override;
    } elseif ($sessTz !== '' && in_array($sessTz, $safeList, true)) {
        $tzName = $sessTz;
    } elseif ($envTz !== '' && @timezone_open($envTz)) {
        $tzName = $envTz;
    } elseif ($dbTz && @timezone_open($dbTz)) {
        $tzName = $dbTz;
    } else {
        // Matches time/api/attendance_shift.php fallbackTimezoneForBranch(): defaults to America/Chicago
        $tzName = 'America/Chicago';
    }

    date_default_timezone_set($tzName);
    $tz   = new DateTimeZone($tzName);
    $now  = new DateTime('now', $tz);
    $offs = $tz->getOffset($now);
    $sign = $offs >= 0 ? '+' : '-';
    $hh   = str_pad((string)intdiv(abs($offs), 3600), 2, '0', STR_PAD_LEFT);
    $mm   = str_pad((string)intdiv(abs($offs) % 3600, 60), 2, '0', STR_PAD_LEFT);
    @$conn->query("SET time_zone = '{$sign}{$hh}:{$mm}'");

    return ['name' => $tzName, 'offset_min' => intdiv($offs, 60)];
}

/**
 * Resolve active kiosk branch:
 * Priority: $_SESSION['kiosk_branch_id'] (admin) > $_SESSION['acc_no'] > FACE_KIOSK_DEFAULT_BRANCH
 */
function fa_resolve_active_branch_id(): int
{
    $role = strtolower(trim((string)($_SESSION['role'] ?? '')));
    $isAdmin = in_array($role, ['admin', 'superadmin'], true);

    if ($isAdmin && !empty($_SESSION['kiosk_branch_id']) && (int)$_SESSION['kiosk_branch_id'] > 0) {
        return (int)$_SESSION['kiosk_branch_id'];
    }
    if (!empty($_SESSION['acc_no']) && (int)$_SESSION['acc_no'] > 0) {
        return (int)$_SESSION['acc_no'];
    }
    if (!empty($_SESSION['kiosk_branch_id']) && (int)$_SESSION['kiosk_branch_id'] > 0) {
        return (int)$_SESSION['kiosk_branch_id'];
    }
    return fa_get_default_branch_id();
}
