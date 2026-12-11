<?php

declare(strict_types=1);

/**
 * Pure-PHP .env Loader & MySQLi Connector for WorkSync Face Attendance.
 * Works standalone (no Composer dependency required) and also reads ../time/.env if present.
 */

if (!function_exists('fa_load_env_file')) {
    function fa_load_env_file(string $path): void
    {
        static $definedKeys = [];
        if (!is_file($path) || !is_readable($path)) {
            return;
        }
        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (!is_array($lines)) {
            return;
        }
        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || $trimmed[0] === '#') {
                continue;
            }
            $eqPos = strpos($trimmed, '=');
            if ($eqPos === false) {
                continue;
            }
            $key = trim(substr($trimmed, 0, $eqPos));
            $val = trim(substr($trimmed, $eqPos + 1));
            if ($key === '') {
                continue;
            }
            if ((str_starts_with($val, '"') && str_ends_with($val, '"')) ||
                (str_starts_with($val, "'") && str_ends_with($val, "'"))) {
                $val = substr($val, 1, -1);
            }
            if (!isset($definedKeys[$key]) && (!array_key_exists($key, $_ENV) || $_ENV[$key] === '')) {
                $definedKeys[$key] = true;
                $_ENV[$key] = $val;
                @putenv("{$key}={$val}");
            }
        }
    }
}

if (!function_exists('load_system_env')) {
    function load_system_env(): void
    {
        static $loaded = false;
        if ($loaded) return;
        $loaded = true;

        // 1. Standalone local .env in face_attendance/ takes priority
        fa_load_env_file(__DIR__ . '/../.env');
        // 2. Fallback to sibling ../time/.env when colocated with WorkSync HR Portal
        fa_load_env_file(__DIR__ . '/../../time/.env');
        // 3. Fallback to ../time/modules/.env when portal DB config lives in modules/
        fa_load_env_file(__DIR__ . '/../../time/modules/.env');
    }
}

if (!function_exists('get_system_company_name')) {
    function get_system_company_name(): string
    {
        load_system_env();
        $v = trim((string)($_ENV['COMPANY_NAME'] ?? getenv('COMPANY_NAME') ?: ''));
        return $v !== '' ? $v : 'WorkSync';
    }
}

if (!function_exists('resolve_user_avatar_url')) {
    function resolve_user_avatar_url(?string $imagePath, string $portalBaseUrl = ''): string
    {
        $img = trim((string)$imagePath);
        if ($img === '') {
            return 'assets/img/default-avatar.svg';
        }
        if (preg_match('#^(https?://|data:|/)#i', $img)) {
            return $img;
        }
        $prefix = rtrim($portalBaseUrl, '/');
        if ($prefix !== '') {
            return $prefix . '/' . ltrim($img, '/');
        }
        if (is_dir(__DIR__ . '/../../time')) {
            return '../time/' . ltrim($img, '/');
        }
        return ltrim($img, '/');
    }
}

if (!function_exists('getDatabaseConnection')) {
    function getDatabaseConnection(): mysqli
    {
        load_system_env();
        $host = $_ENV['DB_HOST'] ?? getenv('DB_HOST') ?: 'localhost';
        $user = $_ENV['DB_USER'] ?? getenv('DB_USER') ?: 'root';
        $pass = $_ENV['DB_PASS'] ?? getenv('DB_PASS') ?: '';
        $name = $_ENV['DB_NAME'] ?? getenv('DB_NAME') ?: 'time';

        $conn = new mysqli((string)$host, (string)$user, (string)$pass, (string)$name);
        if ($conn->connect_error) {
            throw new Exception('Database connection failed: ' . $conn->connect_error);
        }
        $conn->set_charset('utf8mb4');
        return $conn;
    }
}
