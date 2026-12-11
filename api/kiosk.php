<?php

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');
session_start();

require_once __DIR__ . '/../config.php';

function fa_json_out(array $payload, int $statusCode = 200): void
{
    http_response_code($statusCode);
    echo json_encode($payload);
    exit;
}

function fa_read_input(): array
{
    $raw = file_get_contents('php://input');
    if (is_string($raw) && trim($raw) !== '') {
        $dec = json_decode($raw, true);
        if (is_array($dec)) {
            return array_merge($_POST, $dec);
        }
    }
    return $_POST;
}

function fa_is_virtual_camera_label(string $label): bool
{
    $l = strtolower(trim($label));
    if ($l === '') return false;
    $blocked = [
        'obs virtual', 'obs-camera', 'obs studio', 'manycam', 'snap camera',
        'splitcam', 'youcam', 'camtwist', 'droidcam', 'iriun', 'epoccam',
        'virtual camera', 'virtual webcam', 'fake video', 'screen capture',
        'xsplit vcam', 'ndi video',
    ];
    foreach ($blocked as $needle) {
        if (str_contains($l, $needle)) return true;
    }
    return false;
}

function fa_hms(int $sec): string
{
    $sec = max(0, $sec);
    $h = intdiv($sec, 3600);
    $m = intdiv($sec % 3600, 60);
    $s = $sec % 60;
    return sprintf('%02d:%02d:%02d', $h, $m, $s);
}

function fa_compute_worked_sec(array $row, ?int $nowTs = null): int
{
    if (empty($row['time_in'])) return 0;
    $nowTs = $nowTs ?? time();
    $ti = strtotime((string)$row['time_in']);
    $to = !empty($row['time_out']) ? strtotime((string)$row['time_out']) : $nowTs;
    if ($ti === false || $to === false || $to < $ti) return 0;

    $base = $to - $ti;
    $breakDur = 0;
    if (!empty($row['break_in'])) {
        $bi = strtotime((string)$row['break_in']);
        $bo = !empty($row['break_out']) ? strtotime((string)$row['break_out']) : (!empty($row['time_out']) ? $to : $nowTs);
        if ($bi !== false && $bo !== false && $bo > $bi) {
            $breakDur = $bo - $bi;
        }
    }
    return max(0, $base - $breakDur);
}

function fa_resolve_next_punch(array $row): ?string
{
    $ti = $row['time_in'] ?? null;
    $bi = $row['break_in'] ?? null;
    $bo = $row['break_out'] ?? null;
    $to = $row['time_out'] ?? null;

    if (empty($ti)) return 'time_in';
    if (!empty($to)) return null; // shift completed
    if (empty($bi)) return 'break_in';
    if (empty($bo)) return 'break_out';
    return 'time_out';
}

function fa_save_kiosk_capture(?string $dataUrl, int $branchId, string $workDate): ?string
{
    $raw = trim((string)$dataUrl);
    if ($raw === '' || !preg_match('#^data:image/(jpeg|jpg|png|webp);base64,([A-Za-z0-9+/=]+)$#i', $raw, $m)) {
        return null;
    }

    $bin = base64_decode($m[2], true);
    if (!is_string($bin) || $bin === '' || strlen($bin) > 650 * 1024) {
        return null;
    }

    $ext = strtolower($m[1]) === 'png' ? 'png' : (strtolower($m[1]) === 'webp' ? 'webp' : 'jpg');
    if (function_exists('getimagesizefromstring')) {
        $info = @getimagesizefromstring($bin);
        if (!is_array($info) || empty($info[0]) || empty($info[1])) {
            return null;
        }
    }

    $safeDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', $workDate) ? $workDate : date('Y-m-d');
    $baseDir  = __DIR__ . '/../uploads/captures';
    if (!is_dir($baseDir)) {
        @mkdir($baseDir, 0755, true);
    }
    $htaccessPath = $baseDir . '/.htaccess';
    if (is_dir($baseDir) && !is_file($htaccessPath)) {
        @file_put_contents($htaccessPath, "<FilesMatch \"\\.(php|phtml|php3|php4|php5|php7|phar|cgi|pl)$\">\n    Require all denied\n</FilesMatch>\nOptions -Indexes\n");
    }

    $relDir   = 'uploads/captures/' . $safeDate;
    $absDir   = __DIR__ . '/../' . $relDir;
    if (!is_dir($absDir) && !@mkdir($absDir, 0755, true) && !is_dir($absDir)) {
        return null;
    }

    try {
        $rand = bin2hex(random_bytes(5));
    } catch (\Throwable $e) {
        $rand = substr(md5((string)mt_rand() . microtime()), 0, 10);
    }
    $filename = sprintf('b%d_%s_%s.%s', $branchId, date('His'), $rand, $ext);
    $absPath  = $absDir . '/' . $filename;

    if ($ext === 'jpg' && function_exists('imagecreatefromstring') && function_exists('imagejpeg')) {
        $im = @imagecreatefromstring($bin);
        if ($im) {
            $ok = @imagejpeg($im, $absPath, 82);
            imagedestroy($im);
            if ($ok) {
                return $relDir . '/' . $filename;
            }
        }
    }

    if (@file_put_contents($absPath, $bin) !== false) {
        return $relDir . '/' . $filename;
    }

    return null;
}

function fa_log_biometric_event(
    mysqli $conn,
    int $branchId,
    ?string $userId,
    string $punchType,
    float $sim,
    float $liveness,
    float $quality,
    string $status,
    string $reason,
    string $ip,
    ?string $captureImage = null
): void {
    try {
        $stmt = $conn->prepare("
            INSERT INTO face_attendance_logs
                (branch_id, user_id, punch_type, similarity_score, liveness_score, quality_score, status, reason, ip_address, capture_image, created_at)
            VALUES
                (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
        ");
        if ($stmt) {
            $s = max(0.0, min(1.0, round($sim, 4)));
            $l = max(0.0, min(1.0, round($liveness, 4)));
            $q = max(0.0, min(1.0, round($quality, 4)));
            $rShort = mb_substr($reason, 0, 255);
            $capShort = $captureImage !== null ? mb_substr($captureImage, 0, 255) : null;
            $stmt->bind_param('issdddssss', $branchId, $userId, $punchType, $s, $l, $q, $status, $rShort, $ip, $capShort);
            $stmt->execute();
            $stmt->close();
        }
    } catch (\Throwable $ignored) {
    }
}

function fa_build_feed_and_stats(mysqli $conn, int $branchId, string $today): array
{
    $hasUserNameCols = false;
    try {
        $c1 = $conn->query("SHOW COLUMNS FROM `users` LIKE 'first_name'");
        $hasUserNameCols = ($c1 && $c1->num_rows > 0);
    } catch (\Throwable $ignored) {}

    $firstExpr  = $hasUserNameCols ? "COALESCE(NULLIF(ui.first_name COLLATE utf8mb4_general_ci, ''), NULLIF(u.first_name COLLATE utf8mb4_general_ci, ''), '')" : "COALESCE(ui.first_name COLLATE utf8mb4_general_ci, '')";
    $middleExpr = $hasUserNameCols ? "COALESCE(NULLIF(ui.middle_name COLLATE utf8mb4_general_ci, ''), NULLIF(u.middle_name COLLATE utf8mb4_general_ci, ''), '')" : "COALESCE(ui.middle_name COLLATE utf8mb4_general_ci, '')";
    $lastExpr   = $hasUserNameCols ? "COALESCE(NULLIF(ui.last_name COLLATE utf8mb4_general_ci, ''), NULLIF(u.last_name COLLATE utf8mb4_general_ci, ''), '')" : "COALESCE(ui.last_name COLLATE utf8mb4_general_ci, '')";
    $fullNameSql = "
        TRIM(CONCAT(
            {$firstExpr},
            CASE WHEN {$middleExpr} <> '' THEN CONCAT(' ', {$middleExpr}) ELSE '' END,
            CASE WHEN {$lastExpr} <> '' THEN CONCAT(' ', {$lastExpr}) ELSE '' END
        ))
    ";

    // Enrolled face count
    $enrolledCount = 0;
    try {
        $ec = $conn->prepare("SELECT COUNT(*) AS c FROM user_face_biometrics WHERE branch_id = ? AND is_active = 1");
        $ec->bind_param('i', $branchId);
        $ec->execute();
        $enrolledCount = (int)($ec->get_result()->fetch_assoc()['c'] ?? 0);
        $ec->close();
    } catch (\Throwable $ignored) {}

    // Today's shifts in this branch
    $sql = "
        SELECT
            a.id, a.user_id, a.work_date, a.time_in, a.break_in, a.break_out, a.time_out,
            a.updated_at,
            COALESCE(u.username, '') AS username,
            COALESCE(d.dept_name, '') AS dept_name,
            COALESCE(ui.image, '') AS image,
            {$fullNameSql} AS full_name,
            (
                SELECT l.similarity_score
                FROM face_attendance_logs l
                WHERE l.branch_id = a.branch_id
                  AND l.user_id COLLATE utf8mb4_general_ci = a.user_id COLLATE utf8mb4_general_ci
                  AND l.status COLLATE utf8mb4_general_ci = 'accepted'
                  AND DATE(l.created_at) = a.work_date
                ORDER BY l.id DESC LIMIT 1
            ) AS last_similarity
        FROM attendance_shift a
        LEFT JOIN users u ON u.user_id COLLATE utf8mb4_general_ci = a.user_id COLLATE utf8mb4_general_ci AND u.acc_no = a.branch_id
        LEFT JOIN user_information ui ON ui.user_id COLLATE utf8mb4_general_ci = a.user_id COLLATE utf8mb4_general_ci
        LEFT JOIN departments d ON d.id = u.department_id
        WHERE a.branch_id = ? AND a.work_date = ?
        ORDER BY COALESCE(a.updated_at, a.created_at) DESC, a.id DESC
        LIMIT 50
    ";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param('is', $branchId, $today);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    $feed = [];
    $presentCount = 0;
    $workingCount = 0;
    $onBreakCount = 0;
    $completedCount = 0;
    $nowTs = time();

    foreach ($rows as $r) {
        if (empty($r['time_in'])) continue;
        $presentCount++;
        $status = 'working';
        if (!empty($r['time_out'])) {
            $status = 'completed';
            $completedCount++;
        } elseif (!empty($r['break_in']) && empty($r['break_out'])) {
            $status = 'on_break';
            $onBreakCount++;
        } else {
            $workingCount++;
        }

        $name = trim((string)($r['full_name'] ?? ''));
        if ($name === '') $name = (string)($r['username'] ?: ('User #' . $r['user_id']));
        $workedSec = fa_compute_worked_sec($r, $nowTs);
        $portalBase = fa_get_portal_base_url();

        $feed[] = [
            'id'              => (int)$r['id'],
            'user_id'         => (string)$r['user_id'],
            'username'        => (string)($r['username'] ?? ''),
            'full_name'       => $name,
            'dept_name'       => (string)($r['dept_name'] ?? ''),
            'avatar_url'      => resolve_user_avatar_url((string)($r['image'] ?? ''), $portalBase),
            'time_in'         => $r['time_in'],
            'break_in'        => $r['break_in'],
            'break_out'       => $r['break_out'],
            'time_out'        => $r['time_out'],
            'worked_hms'      => fa_hms($workedSec),
            'status'          => $status,
            'last_similarity' => $r['last_similarity'] !== null ? round((float)$r['last_similarity'], 4) : null,
        ];
    }

    return [
        'stats' => [
            'enrolled_faces' => $enrolledCount,
            'present_today'  => $presentCount,
            'working'        => $workingCount,
            'on_break'       => $onBreakCount,
            'completed'      => $completedCount,
        ],
        'feed' => $feed,
    ];
}

$lastCaptureUrl = null;

try {
    fa_enforce_mac_access(true);

    // Reject raw image/file uploads strictly
    if (!empty($_FILES)) {
        fa_json_out(['success' => false, 'data' => null, 'error' => 'Raw image/video uploads are strictly prohibited.'], 400);
    }

    $input    = fa_read_input();
    $action   = trim((string)($_GET['action'] ?? $input['action'] ?? 'bootstrap'));
    $clientIp = substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
    $branchId = fa_resolve_active_branch_id();

    // Remote API Mode: forward to `time/api/face_kiosk_api.php` instead of direct MySQL
    $remoteApiUrl = fa_get_remote_api_url();
    if ($remoteApiUrl !== '') {
        $fwd = fa_forward_remote_kiosk_api(
            $remoteApiUrl,
            $action,
            $branchId,
            $input,
            $clientIp,
            (string)($_SERVER['REQUEST_METHOD'] ?? 'GET')
        );
        fa_json_out($fwd['payload'], $fwd['http_code']);
    }

    $conn = getDatabaseConnection();
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $conn->set_charset('utf8mb4');
    @$conn->query("SET NAMES utf8mb4 COLLATE utf8mb4_general_ci");
    fa_ensure_tables($conn);

    $branchInfo = fa_fetch_branch_info($conn, $branchId);
    $tzMeta     = fa_apply_branch_timezone($conn, $branchInfo['timezone'], $branchId);
    $today      = date('Y-m-d');

    $sessRole = strtolower(trim((string)($_SESSION['role'] ?? '')));
    $isAdmin  = in_array($sessRole, ['admin', 'superadmin'], true);

    switch ($action) {
        // ---------- Initial bootstrap state ----------
        case 'bootstrap':
        case 'feed': {
            $branches = [];
            if ($isAdmin) {
                $bRes = $conn->query("SELECT acc_no, name FROM business_information ORDER BY acc_no ASC");
                if ($bRes) {
                    foreach ($bRes->fetch_all(MYSQLI_ASSOC) as $b) {
                        $branches[] = [
                            'acc_no' => (int)$b['acc_no'],
                            'name'   => trim((string)$b['name']) ?: ('Branch #' . $b['acc_no']),
                        ];
                    }
                }
            }

            $feedData = fa_build_feed_and_stats($conn, $branchId, $today);

            fa_json_out([
                'success' => true,
                'data'    => [
                    'branch'      => $branchInfo,
                    'branches'    => $branches,
                    'tz_name'     => $tzMeta['name'],
                    'tz_offset'   => $tzMeta['offset_min'],
                    'server_time' => time(),
                    'today'       => $today,
                    'is_admin'    => $isAdmin,
                    'admin_user'  => $isAdmin ? (string)($_SESSION['username'] ?? '') : '',
                    'threshold'   => fa_get_verify_threshold(),
                    'stats'       => $feedData['stats'],
                    'feed'        => $feedData['feed'],
                ],
                'error'   => null,
            ]);
        }

        // ---------- Admin Supervisor Sign-In to Switch Kiosk Branch ----------
        case 'admin_login': {
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                throw new Exception('POST method required.');
            }
            $loginUser = trim((string)($input['username'] ?? ''));
            $loginPass = (string)($input['password'] ?? '');
            if ($loginUser === '' || $loginPass === '') {
                throw new Exception('Username and password are required.');
            }

            $stmt = $conn->prepare("
                SELECT user_id, acc_no, username, password, role, status
                FROM users
                WHERE (username = ? OR email = ?)
                  AND LOWER(role) IN ('admin', 'superadmin')
                LIMIT 1
            ");
            $stmt->bind_param('ss', $loginUser, $loginUser);
            $stmt->execute();
            $u = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if (!$u || !password_verify($loginPass, (string)$u['password'])) {
                throw new Exception('Invalid admin credentials.');
            }
            if ((string)$u['status'] === '0') {
                throw new Exception('This admin account is inactive.');
            }

            $_SESSION['user_id_crm']     = (string)$u['user_id'];
            $_SESSION['id']              = (string)$u['user_id'];
            $_SESSION['username']        = (string)$u['username'];
            $_SESSION['role']            = strtolower((string)$u['role']);
            $_SESSION['acc_no']          = (int)$u['acc_no'];
            $_SESSION['account']         = (int)$u['acc_no'];
            $_SESSION['kiosk_branch_id'] = (int)$u['acc_no'];

            fa_json_out([
                'success' => true,
                'data'    => [
                    'username'  => (string)$u['username'],
                    'role'      => strtolower((string)$u['role']),
                    'branch_id' => (int)$u['acc_no'],
                ],
                'error'   => null,
            ]);
        }

        // ---------- Switch Active Kiosk Branch (Admin Only) ----------
        case 'select_branch': {
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                throw new Exception('POST method required.');
            }
            if (!$isAdmin) {
                throw new Exception('Admin authentication required to switch branch.');
            }
            $newBranch = (int)($input['branch_id'] ?? 0);
            if ($newBranch <= 0) {
                throw new Exception('Valid branch ID is required.');
            }
            $chk = $conn->prepare("SELECT acc_no FROM business_information WHERE acc_no = ? LIMIT 1");
            $chk->bind_param('i', $newBranch);
            $chk->execute();
            $ok = $chk->get_result()->fetch_assoc();
            $chk->close();
            if (!$ok) {
                throw new Exception('Selected branch was not found.');
            }
            $_SESSION['kiosk_branch_id'] = $newBranch;

            fa_json_out([
                'success' => true,
                'data'    => ['branch_id' => $newBranch],
                'error'   => null,
            ]);
        }

        // ---------- Switch Active Kiosk Timezone (Admin Only) ----------
        case 'select_tz': {
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                throw new Exception('POST method required.');
            }
            if (!$isAdmin) {
                throw new Exception('Admin authentication required to switch timezone.');
            }
            $newTz = trim((string)($input['tz'] ?? ''));
            $safeList = ['America/Chicago', 'Asia/Manila', 'America/New_York', 'America/Los_Angeles', 'UTC'];
            if ($newTz === '' || !in_array($newTz, $safeList, true)) {
                throw new Exception('Unsupported timezone selected.');
            }
            $_SESSION['kiosk_tz'] = $newTz;

            fa_json_out([
                'success' => true,
                'data'    => ['tz_name' => $newTz],
                'error'   => null,
            ]);
        }

        // ---------- Issue One-Time Anti-Replay Challenge Nonce ----------
        case 'challenge': {
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                throw new Exception('POST method required.');
            }

            // Rate limit: max 40 challenges per IP per minute
            $rl = $conn->prepare("
                SELECT COUNT(*) AS cnt
                FROM face_attendance_nonces
                WHERE branch_id = ? AND ip_address = ? AND created_at >= (NOW() - INTERVAL 1 MINUTE)
            ");
            $rl->bind_param('is', $branchId, $clientIp);
            $rl->execute();
            $cnt = (int)($rl->get_result()->fetch_assoc()['cnt'] ?? 0);
            $rl->close();
            if ($cnt >= 40) {
                fa_json_out([
                    'success' => false,
                    'data'    => null,
                    'error'   => 'Too many scan attempts. Please wait a few seconds.',
                ], 429);
            }

            // Fast randomized active liveness micro-challenge for kiosk ergonomics
            $pool = [
                ['code' => 'blink_once', 'label' => 'Blink once naturally', 'icon' => 'fa-eye'],
                ['code' => 'smile',      'label' => 'Give a brief smile',   'icon' => 'fa-face-smile'],
            ];
            $chosen = $pool[random_int(0, count($pool) - 1)];
            $challenges = [$chosen];
            $codesJson  = json_encode([$chosen['code']]);

            $nonce  = bin2hex(random_bytes(32));
            $ttlSec = 60;

            $ins = $conn->prepare("
                INSERT INTO face_attendance_nonces
                    (nonce, branch_id, challenges_json, status, ip_address, expires_at, created_at)
                VALUES
                    (?, ?, ?, 'issued', ?, DATE_ADD(NOW(), INTERVAL ? SECOND), NOW())
            ");
            $ins->bind_param('sissi', $nonce, $branchId, $codesJson, $clientIp, $ttlSec);
            $ins->execute();
            $ins->close();

            fa_json_out([
                'success' => true,
                'data'    => [
                    'nonce'      => $nonce,
                    'ttl_sec'    => $ttlSec,
                    'challenges' => $challenges,
                ],
                'error'   => null,
            ]);
        }

        // ---------- Verify Liveness, Match 1:N Encrypted Embeddings, and Record Punch ----------
        case 'verify_and_punch': {
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                throw new Exception('POST method required.');
            }

            // Reject raw image fields unconditionally
            foreach (['image', 'raw_image', 'frame', 'frames', 'photo', 'snapshot', 'video'] as $forbiddenKey) {
                if (array_key_exists($forbiddenKey, $input) && !empty($input[$forbiddenKey])) {
                    throw new Exception('Privacy violation: raw camera frames must not be sent to the server.');
                }
            }

            $nonce        = trim((string)($input['nonce'] ?? ''));
            $reqPunchType = strtolower(trim((string)($input['punch_type'] ?? 'auto')));
            $embeddingRaw = $input['embedding'] ?? null;
            $liveness     = is_array($input['liveness'] ?? null) ? $input['liveness'] : [];
            $streamMeta   = is_array($input['stream_meta'] ?? null) ? $input['stream_meta'] : [];

            if (!in_array($reqPunchType, ['auto', 'time_in', 'break_in', 'break_out', 'time_out'], true)) {
                $reqPunchType = 'auto';
            }
            if (!preg_match('/^[a-f0-9]{64}$/', $nonce)) {
                throw new Exception('Invalid or missing scan session token.');
            }

            // 1. Validate & atomically consume one-time nonce
            $cStmt = $conn->prepare("
                SELECT id, challenges_json, status, (expires_at < NOW()) AS is_expired
                FROM face_attendance_nonces
                WHERE nonce = ? AND branch_id = ?
                LIMIT 1
            ");
            $cStmt->bind_param('si', $nonce, $branchId);
            $cStmt->execute();
            $cRow = $cStmt->get_result()->fetch_assoc();
            $cStmt->close();

            if (!$cRow) {
                throw new Exception('Scan session not found. Please start scan again.');
            }

            $captureRelPath = fa_save_kiosk_capture(is_string($input['snapshot'] ?? null) ? $input['snapshot'] : null, $branchId, $today);
            $lastCaptureUrl = $captureRelPath;

            if ((string)$cRow['status'] !== 'issued') {
                fa_log_biometric_event($conn, $branchId, null, $reqPunchType, 0.0, 0.0, 0.0, 'rejected', 'Replay token rejected', $clientIp, $captureRelPath);
                throw new Exception('Scan token already used or expired (replay blocked).');
            }
            if ((int)$cRow['is_expired'] === 1) {
                $exp = $conn->prepare("UPDATE face_attendance_nonces SET status = 'expired' WHERE id = ?");
                $exp->bind_param('i', $cRow['id']);
                $exp->execute();
                $exp->close();
                fa_log_biometric_event($conn, $branchId, null, $reqPunchType, 0.0, 0.0, 0.0, 'rejected', 'Scan session timed out', $clientIp, $captureRelPath);
                throw new Exception('Scan session timed out (60s). Please tap Start Scan again.');
            }

            $consume = $conn->prepare("UPDATE face_attendance_nonces SET status = 'used', used_at = NOW() WHERE id = ? AND status = 'issued' LIMIT 1");
            $consume->bind_param('i', $cRow['id']);
            $consume->execute();
            $affected = $consume->affected_rows;
            $consume->close();
            if ($affected !== 1) {
                throw new Exception('Concurrent replay blocked. Please scan again.');
            }

            // 2. Verify active challenge & anti-spoofing telemetry
            $expectedCodes = json_decode((string)$cRow['challenges_json'], true);
            $completedRaw  = is_array($liveness['completed_challenges'] ?? null) ? $liveness['completed_challenges'] : [];
            $completedCodes = [];
            foreach ($completedRaw as $item) {
                if (is_array($item) && !empty($item['code'])) {
                    $completedCodes[] = (string)$item['code'];
                }
            }
            if (!is_array($expectedCodes) || $completedCodes !== $expectedCodes) {
                fa_log_biometric_event($conn, $branchId, null, $reqPunchType, 0.0, 0.0, 0.0, 'rejected', 'Active liveness incomplete', $clientIp, $captureRelPath);
                throw new Exception('Liveness check not completed. Please perform the on-screen prompt.');
            }

            $durationMs       = (float)($liveness['duration_ms'] ?? 0);
            $frameCount       = (int)($liveness['frame_count'] ?? 0);
            $passiveScore     = (float)($liveness['passive_score'] ?? 0);
            $qualityScore     = (float)($liveness['quality_score'] ?? 0);
            $selfConsistency  = (float)($liveness['embedding_consistency'] ?? 0);
            $uniqueFrameRatio = (float)($liveness['unique_frame_ratio'] ?? 0);

            $camLabel  = (string)($streamMeta['label'] ?? '');
            $camWidth  = (int)($streamMeta['width'] ?? 0);
            $camHeight = (int)($streamMeta['height'] ?? 0);
            $camFps    = (float)($streamMeta['frame_rate'] ?? 0);

            if (fa_is_virtual_camera_label($camLabel)) {
                fa_log_biometric_event($conn, $branchId, null, $reqPunchType, 0.0, $passiveScore, $qualityScore, 'rejected', 'Virtual camera blocked: ' . $camLabel, $clientIp, $captureRelPath);
                throw new Exception('Virtual camera blocked ("' . $camLabel . '"). Use a real physical webcam.');
            }
            if ($camWidth < 320 || $camHeight < 240 || ($camFps > 0 && $camFps < 8)) {
                fa_log_biometric_event($conn, $branchId, null, $reqPunchType, 0.0, $passiveScore, $qualityScore, 'rejected', 'Camera resolution/FPS too low', $clientIp, $captureRelPath);
                throw new Exception('Camera resolution or frame rate is too low for biometric verification.');
            }
            if ($durationMs < 500 || $frameCount < 8 || $uniqueFrameRatio < 0.70) {
                fa_log_biometric_event($conn, $branchId, null, $reqPunchType, 0.0, $passiveScore, $qualityScore, 'rejected', 'Static/insufficient frames', $clientIp, $captureRelPath);
                throw new Exception('Live stream check failed (insufficient or static video frames).');
            }
            if ($passiveScore < 0.50 || $qualityScore < 0.50 || $selfConsistency < 0.85) {
                fa_log_biometric_event($conn, $branchId, null, $reqPunchType, 0.0, $passiveScore, $qualityScore, 'rejected', 'Passive spoof or poor quality', $clientIp, $captureRelPath);
                throw new Exception('Anti-spoofing or lighting quality check failed. Ensure good lighting and hold steady.');
            }

            // 3. Validate & normalize 128-D probe embedding
            if (!is_array($embeddingRaw)) {
                throw new Exception('Missing face embedding.');
            }
            $probeVec = face_validate_and_normalize_embedding($embeddingRaw, FACE_EMBEDDING_DIM_DEFAULT);

            // 4. 1:N Cosine Similarity Search across active branch enrollees
            $stmtFaces = $conn->prepare("
                SELECT b.user_id, b.embedding_cipher, b.embedding_iv, b.embedding_tag, b.key_version, b.embedding_dim,
                       u.username, u.status AS user_status, u.first_name, u.last_name,
                       COALESCE(ui.first_name COLLATE utf8mb4_general_ci, u.first_name COLLATE utf8mb4_general_ci, '') AS disp_first,
                       COALESCE(ui.last_name COLLATE utf8mb4_general_ci, u.last_name COLLATE utf8mb4_general_ci, '') AS disp_last,
                       COALESCE(ui.image, '') AS image,
                       COALESCE(d.dept_name, '') AS dept_name
                FROM user_face_biometrics b
                INNER JOIN users u ON u.user_id COLLATE utf8mb4_general_ci = b.user_id COLLATE utf8mb4_general_ci AND u.acc_no = b.branch_id
                LEFT JOIN user_information ui ON ui.user_id COLLATE utf8mb4_general_ci = b.user_id COLLATE utf8mb4_general_ci
                LEFT JOIN departments d ON d.id = u.department_id
                WHERE b.branch_id = ? AND b.is_active = 1 AND u.status <> '0'
            ");
            $stmtFaces->bind_param('i', $branchId);
            $stmtFaces->execute();
            $candidates = $stmtFaces->get_result()->fetch_all(MYSQLI_ASSOC);
            $stmtFaces->close();

            if (empty($candidates)) {
                throw new Exception('No employees in this branch have registered Face ID yet. Register faces in User Management first.');
            }

            $bestMatch = null;
            $bestSim   = -1.0;
            $secondSim = -1.0;

            foreach ($candidates as $cand) {
                try {
                    $storedVec = face_decrypt_embedding(
                        (string)$cand['embedding_cipher'],
                        (string)$cand['embedding_iv'],
                        (string)$cand['embedding_tag'],
                        $branchId,
                        (string)$cand['user_id'],
                        (string)($cand['key_version'] ?: FACE_KEY_VERSION_CURRENT),
                        (int)($cand['embedding_dim'] ?: FACE_EMBEDDING_DIM_DEFAULT)
                    );
                    $sim = face_cosine_similarity($probeVec, $storedVec);
                    if ($sim > $bestSim) {
                        $secondSim = $bestSim;
                        $bestSim   = $sim;
                        $bestMatch = $cand;
                    } elseif ($sim > $secondSim) {
                        $secondSim = $sim;
                    }
                } catch (\Throwable $ignored) {
                }
            }

            $verifyThreshold = fa_get_verify_threshold();
            if (!$bestMatch || $bestSim < $verifyThreshold) {
                $bestPct = $bestSim > 0 ? number_format($bestSim * 100, 1) . '%' : '0%';
                fa_log_biometric_event($conn, $branchId, null, $reqPunchType, max(0.0, $bestSim), $passiveScore, $qualityScore, 'rejected', 'Unrecognized face (best=' . $bestPct . ')', $clientIp, $captureRelPath);
                throw new Exception("Face not recognized (best match {$bestPct}, required " . number_format($verifyThreshold * 100, 0) . "%). Make sure your Face ID is registered in User Management.");
            }

            // Guard against ultra-close ambiguous top-2 collision
            if ($secondSim >= $verifyThreshold && ($bestSim - $secondSim) < 0.025) {
                fa_log_biometric_event($conn, $branchId, null, $reqPunchType, $bestSim, $passiveScore, $qualityScore, 'rejected', 'Ambiguous 1:N match margin too tight', $clientIp, $captureRelPath);
                throw new Exception('Ambiguous match between multiple profiles. Please step into even lighting and try again.');
            }

            $matchedUserId   = (string)$bestMatch['user_id'];
            $matchedUsername = (string)($bestMatch['username'] ?? '');
            $matchedFullName = trim((string)($bestMatch['disp_first'] ?? '') . ' ' . (string)($bestMatch['disp_last'] ?? ''));
            if ($matchedFullName === '') $matchedFullName = $matchedUsername ?: ('User #' . $matchedUserId);

            // Enforce per-user Face Recognition Kiosk time-in restriction
            try {
                $rStmt = $conn->prepare("SELECT allow_face_timein, allow_web_timein FROM users WHERE user_id COLLATE utf8mb4_general_ci = ? AND acc_no = ? LIMIT 1");
                if ($rStmt) {
                    $rStmt->bind_param('si', $matchedUserId, $branchId);
                    $rStmt->execute();
                    $rRow = $rStmt->get_result()->fetch_assoc();
                    $rStmt->close();
                    if ($rRow && isset($rRow['allow_face_timein']) && (int)$rRow['allow_face_timein'] === 0) {
                        $webAllowed = !isset($rRow['allow_web_timein']) || (int)$rRow['allow_web_timein'] === 1;
                        $msg = $webAllowed
                            ? 'Face Recognition Kiosk time-in is restricted for your account. Please use the Web Portal to record your attendance.'
                            : 'Attendance time-in is currently restricted for your account. Please contact your administrator.';
                        fa_log_biometric_event($conn, $branchId, $matchedUserId, $reqPunchType, $bestSim, $passiveScore, $qualityScore, 'rejected', 'Face kiosk time-in restricted for user', $clientIp, $captureRelPath);
                        throw new Exception($msg);
                    }
                }
            } catch (Exception $restrictEx) {
                if (stripos($restrictEx->getMessage(), 'restricted') !== false) {
                    throw $restrictEx;
                }
            }

            // 5. Fetch or create today's attendance_shift row for the matched employee
            $rowStmt = $conn->prepare("SELECT * FROM attendance_shift WHERE branch_id = ? AND user_id = ? AND work_date = ? LIMIT 1");
            $rowStmt->bind_param('iss', $branchId, $matchedUserId, $today);
            $rowStmt->execute();
            $shiftRow = $rowStmt->get_result()->fetch_assoc();
            $rowStmt->close();

            if (!$shiftRow) {
                $insShift = $conn->prepare("INSERT INTO attendance_shift (branch_id, user_id, work_date, attendance_source, created_at, created_by) VALUES (?, ?, ?, 'face_recognition', NOW(), ?)");
                $insShift->bind_param('isss', $branchId, $matchedUserId, $today, $matchedUserId);
                $insShift->execute();
                $insShift->close();

                $rowStmt = $conn->prepare("SELECT * FROM attendance_shift WHERE branch_id = ? AND user_id = ? AND work_date = ? LIMIT 1");
                $rowStmt->bind_param('iss', $branchId, $matchedUserId, $today);
                $rowStmt->execute();
                $shiftRow = $rowStmt->get_result()->fetch_assoc();
                $rowStmt->close();
            }

            // Resolve punch type & enforce daily limit (1 completed shift per day)
            $ti = $shiftRow['time_in'];
            $bi = $shiftRow['break_in'];
            $bo = $shiftRow['break_out'];
            $to = $shiftRow['time_out'];
            $nowStr = date('Y-m-d H:i:s');
            $kioskAddr = 'Face Kiosk (' . $branchInfo['name'] . ')';

            $alreadyRecorded      = false;
            $multipleScanned      = false;
            $cooldownRemainingSec = 0;
            $limitReached         = false;
            $limitMessage         = '';
            $isDayCompleted       = (!empty($ti) && !empty($to));

            $stepNames = [
                'time_in'   => 'Time In',
                'break_in'  => 'Break Start',
                'break_out' => 'Break End',
                'time_out'  => 'Time Out',
            ];

            if ($isDayCompleted) {
                $alreadyRecorded = true;
                $multipleScanned = true;
                $limitReached    = true;
                $punchType       = 'completed';
                $limitMessage    = "You are already done for the day ({$today}). Daily attendance time keeping is already completed.";
            } else {
                $punchType = $reqPunchType === 'auto' ? fa_resolve_next_punch($shiftRow) : $reqPunchType;

                if ($reqPunchType === 'auto') {
                    // Find latest punch timestamp and label on today's row
                    $lastPunchTs  = null;
                    $lastPunchKey = null;
                    foreach (['time_in' => $ti, 'break_in' => $bi, 'break_out' => $bo, 'time_out' => $to] as $k => $tsRaw) {
                        if (!empty($tsRaw)) {
                            $t = strtotime((string)$tsRaw);
                            if ($t !== false && ($lastPunchTs === null || $t >= $lastPunchTs)) {
                                $lastPunchTs  = $t;
                                $lastPunchKey = $k;
                            }
                        }
                    }
                    if ($punchType === null) {
                        $alreadyRecorded = true;
                        $multipleScanned = true;
                        $limitReached    = true;
                        $punchType       = 'completed';
                        $limitMessage    = "You are already done for the day ({$today}). Daily attendance time keeping is already completed.";
                    } elseif ($lastPunchTs !== null && (time() - $lastPunchTs) < 60) {
                        // Prevent accidental immediate next-step punch while standing in front of kiosk
                        $elapsedSec           = max(0, time() - $lastPunchTs);
                        $cooldownRemainingSec = max(1, 60 - $elapsedSec);
                        $alreadyRecorded      = true;
                        $multipleScanned      = true;
                        $punchType            = 'cooldown_' . ($lastPunchKey ?: 'checked');
                        $lastLabel            = $stepNames[$lastPunchKey] ?? 'attendance check';
                        $limitMessage         = "Multiple scan detected — {$matchedFullName}'s {$lastLabel} was already recorded {$elapsedSec}s ago. Please wait {$cooldownRemainingSec}s before scanning again.";
                    }
                } elseif ($punchType === null) {
                    $alreadyRecorded = true;
                    $multipleScanned = true;
                    $limitReached    = true;
                    $punchType       = 'completed';
                    $limitMessage    = "You are already done for the day ({$today}). Daily attendance time keeping is already completed.";
                }
            }

            if (!$alreadyRecorded) {
                if ($punchType === 'time_in') {
                    if (!empty($ti)) {
                        $alreadyRecorded = true;
                        $multipleScanned = true;
                        $punchType       = 'cooldown_time_in';
                        $limitMessage    = "Multiple scan detected — {$matchedFullName} has already clocked Time In today.";
                    } elseif (!empty($to)) {
                        $alreadyRecorded = true;
                        $multipleScanned = true;
                        $limitReached    = true;
                        $punchType       = 'completed';
                        $limitMessage    = "You are already done for the day ({$today}). Daily attendance time keeping is already completed.";
                    } else {
                        $upd = $conn->prepare("UPDATE attendance_shift SET time_in = ?, time_in_address = ?, attendance_source = 'face_recognition', updated_at = NOW(), updated_by = ? WHERE id = ? LIMIT 1");
                        $upd->bind_param('sssi', $nowStr, $kioskAddr, $matchedUserId, $shiftRow['id']);
                        $upd->execute();
                        $upd->close();
                    }
                } elseif ($punchType === 'break_in') {
                    if (empty($ti)) throw new Exception("{$matchedFullName} must Time In before starting break.");
                    if (!empty($to)) {
                        $alreadyRecorded = true;
                        $multipleScanned = true;
                        $limitReached    = true;
                        $punchType       = 'completed';
                        $limitMessage    = "You are already done for the day ({$today}). Daily attendance time keeping is already completed.";
                    } elseif (!empty($bi)) {
                        $alreadyRecorded = true;
                        $multipleScanned = true;
                        $punchType       = 'cooldown_break_in';
                        $limitMessage    = empty($bo)
                            ? "Multiple scan detected — {$matchedFullName} is already on break today."
                            : "Multiple scan detected — {$matchedFullName} already completed break today.";
                    } else {
                        $upd = $conn->prepare("UPDATE attendance_shift SET break_in = ?, break_out = NULL, attendance_source = COALESCE(NULLIF(attendance_source, ''), 'face_recognition'), updated_at = NOW(), updated_by = ? WHERE id = ? LIMIT 1");
                        $upd->bind_param('ssi', $nowStr, $matchedUserId, $shiftRow['id']);
                        $upd->execute();
                        $upd->close();
                    }
                } elseif ($punchType === 'break_out') {
                    if (empty($ti)) throw new Exception("{$matchedFullName} must Time In first.");
                    if (!empty($to)) {
                        $alreadyRecorded = true;
                        $multipleScanned = true;
                        $limitReached    = true;
                        $punchType       = 'completed';
                        $limitMessage    = "You are already done for the day ({$today}). Daily attendance time keeping is already completed.";
                    } elseif (empty($bi)) {
                        throw new Exception("{$matchedFullName} is not currently on break.");
                    } elseif (!empty($bo)) {
                        $alreadyRecorded = true;
                        $multipleScanned = true;
                        $punchType       = 'cooldown_break_out';
                        $limitMessage    = "Multiple scan detected — {$matchedFullName} already ended break today.";
                    } else {
                        $upd = $conn->prepare("UPDATE attendance_shift SET break_out = ?, attendance_source = COALESCE(NULLIF(attendance_source, ''), 'face_recognition'), updated_at = NOW(), updated_by = ? WHERE id = ? LIMIT 1");
                        $upd->bind_param('ssi', $nowStr, $matchedUserId, $shiftRow['id']);
                        $upd->execute();
                        $upd->close();
                    }
                } elseif ($punchType === 'time_out') {
                    if (empty($ti)) throw new Exception("{$matchedFullName} must Time In first.");
                    if (!empty($to)) {
                        $alreadyRecorded = true;
                        $multipleScanned = true;
                        $limitReached    = true;
                        $punchType       = 'cooldown_time_out';
                        $limitMessage    = "Multiple scan detected — {$matchedFullName} has already clocked Time Out today.";
                    } else {
                        if (!empty($bi) && empty($bo)) {
                            $upd = $conn->prepare("UPDATE attendance_shift SET break_out = ?, time_out = ?, attendance_source = COALESCE(NULLIF(attendance_source, ''), 'face_recognition'), updated_at = NOW(), updated_by = ? WHERE id = ? LIMIT 1");
                            $upd->bind_param('sssi', $nowStr, $nowStr, $matchedUserId, $shiftRow['id']);
                        } else {
                            $upd = $conn->prepare("UPDATE attendance_shift SET time_out = ?, attendance_source = COALESCE(NULLIF(attendance_source, ''), 'face_recognition'), updated_at = NOW(), updated_by = ? WHERE id = ? LIMIT 1");
                            $upd->bind_param('ssi', $nowStr, $matchedUserId, $shiftRow['id']);
                        }
                        $upd->execute();
                        $upd->close();
                    }
                }
            }

            if (!$alreadyRecorded) {

                // Re-fetch updated shift row
                $rowStmt = $conn->prepare("SELECT * FROM attendance_shift WHERE id = ? LIMIT 1");
                $rowStmt->bind_param('i', $shiftRow['id']);
                $rowStmt->execute();
                $updatedRow = $rowStmt->get_result()->fetch_assoc();
                $rowStmt->close();

                fa_log_biometric_event($conn, $branchId, $matchedUserId, $punchType, $bestSim, $passiveScore, $qualityScore, 'accepted', 'Face match & liveness passed', $clientIp, $captureRelPath);
            } else {
                $updatedRow = $shiftRow;
                fa_log_biometric_event($conn, $branchId, $matchedUserId, 'status_check', $bestSim, $passiveScore, $qualityScore, 'accepted', 'Attendance verified (cooldown/completed)', $clientIp, $captureRelPath);
            }

            $punchLabels = [
                'time_in'            => 'Time In',
                'break_in'           => 'Break Start',
                'break_out'          => 'Break End',
                'time_out'           => 'Time Out',
                'cooldown_time_in'   => 'Multiple Scan · Already Timed In',
                'cooldown_break_in'  => 'Multiple Scan · Break Already Started',
                'cooldown_break_out' => 'Multiple Scan · Break Already Ended',
                'cooldown_time_out'  => 'Multiple Scan · Already Timed Out',
                'cooldown_checked'   => 'Multiple Scan · Already Checked',
                'completed'          => 'Multiple Scan · Already Done for Today',
            ];

            $feedData = fa_build_feed_and_stats($conn, $branchId, $today);
            $portalBase = fa_get_portal_base_url();

            fa_json_out([
                'success' => true,
                'data'    => [
                    'punch_type'             => $punchType,
                    'punch_label'            => $punchLabels[$punchType] ?? $punchType,
                    'already_recorded'       => $alreadyRecorded,
                    'multiple_scanned'       => $multipleScanned,
                    'cooldown_remaining_sec' => $cooldownRemainingSec,
                    'limit_reached'          => $limitReached,
                    'limit_message'          => $limitMessage,
                    'capture_image_url'      => $captureRelPath,
                    'punch_time'       => $nowStr,
                    'similarity'  => round($bestSim, 4),
                    'liveness'    => round($passiveScore, 4),
                    'quality'     => round($qualityScore, 4),
                    'employee'    => [
                        'user_id'    => $matchedUserId,
                        'username'   => $matchedUsername,
                        'full_name'  => $matchedFullName,
                        'dept_name'  => (string)($bestMatch['dept_name'] ?? ''),
                        'avatar_url' => resolve_user_avatar_url((string)($bestMatch['image'] ?? ''), $portalBase),
                    ],
                    'record' => [
                        'work_date'  => (string)$updatedRow['work_date'],
                        'time_in'    => $updatedRow['time_in'],
                        'break_in'   => $updatedRow['break_in'],
                        'break_out'  => $updatedRow['break_out'],
                        'time_out'   => $updatedRow['time_out'],
                        'worked_hms' => fa_hms(fa_compute_worked_sec($updatedRow, time())),
                    ],
                    'stats' => $feedData['stats'],
                    'feed'  => $feedData['feed'],
                ],
                'error' => null,
            ]);
        }

        // ---------- Audit Snapshot on Failed / Expired Scan Attempt ----------
        case 'capture_attempt': {
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                throw new Exception('POST method required.');
            }
            $nonce  = trim((string)($input['nonce'] ?? ''));
            $reason = mb_substr(trim((string)($input['reason'] ?? 'Incomplete scan attempt')), 0, 200);
            if (!preg_match('/^[a-f0-9]{64}$/', $nonce)) {
                throw new Exception('Invalid scan token.');
            }

            $cStmt = $conn->prepare("SELECT id, status FROM face_attendance_nonces WHERE nonce = ? AND branch_id = ? LIMIT 1");
            $cStmt->bind_param('si', $nonce, $branchId);
            $cStmt->execute();
            $cRow = $cStmt->get_result()->fetch_assoc();
            $cStmt->close();
            if (!$cRow || (string)$cRow['status'] !== 'issued') {
                fa_json_out(['success' => true, 'data' => ['capture_image_url' => null], 'error' => null]);
            }

            // Mark nonce expired so it cannot be replayed
            $exp = $conn->prepare("UPDATE face_attendance_nonces SET status = 'expired' WHERE id = ? AND status = 'issued' LIMIT 1");
            $exp->bind_param('i', $cRow['id']);
            $exp->execute();
            $exp->close();

            $captureRelPath = fa_save_kiosk_capture(is_string($input['snapshot'] ?? null) ? $input['snapshot'] : null, $branchId, $today);
            $lastCaptureUrl = $captureRelPath;
            fa_log_biometric_event($conn, $branchId, null, 'failed_attempt', 0.0, 0.0, 0.0, 'rejected', $reason, $clientIp, $captureRelPath);

            fa_json_out([
                'success' => true,
                'data'    => ['capture_image_url' => $captureRelPath],
                'error'   => null,
            ]);
        }

        default:
            throw new Exception('Unknown action.');
    }
} catch (\Throwable $e) {
    $msg = $e->getMessage();
    if (stripos($msg, 'Unknown database') !== false && fa_get_remote_api_url() === '') {
        $msg .= ' — TIME_API_URL is not configured in face_attendance/.env on this machine.';
    }
    fa_json_out([
        'success' => false,
        'data'    => $lastCaptureUrl !== null ? ['capture_image_url' => $lastCaptureUrl] : null,
        'error'   => $msg,
    ], 200);
}
