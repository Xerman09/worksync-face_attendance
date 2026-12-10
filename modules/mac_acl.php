<?php

declare(strict_types=1);

/**
 * Hardware MAC-Address Access Control for WorkSync Face Attendance Kiosk.
 *
 * Reads FACE_KIOSK_ALLOWED_MACS (fallback: FACE_ALLOWED_MACS) from .env
 * (loaded via load_system_env() from ./face_attendance/.env or ../time/.env).
 *
 * Behavior:
 *  - Empty / unset / "*" / "all": unrestricted (backward compatible).
 *  - "none" / "off": access disabled for all devices.
 *  - Comma/whitespace-separated MAC list (e.g. "AA:BB:CC:DD:EE:FF, 11-22-33-44-55-66"):
 *    Only devices whose resolved MAC matches an allowlisted entry can load the kiosk or call kiosk APIs.
 *
 * Notes on Layer-2 MAC resolution:
 *  - Localhost / same-host requests resolve from the local machine's network adapters.
 *  - Same-subnet LAN requests resolve via the OS ARP table (`arp -a` on Windows, `/proc/net/arp` / `ip neigh` on Linux).
 *  - Multi-hop WAN / reverse-proxied requests cannot resolve client MAC addresses across L3 routers and are denied when strict MAC mode is active.
 */

if (!function_exists('fa_normalize_mac')) {
    function fa_normalize_mac(?string $raw): ?string
    {
        $hex = strtoupper((string)preg_replace('/[^a-f0-9]/i', '', (string)$raw));
        if (strlen($hex) !== 12) {
            return null;
        }
        if ($hex === '000000000000' || $hex === 'FFFFFFFFFFFF') {
            return null;
        }
        return implode(':', str_split($hex, 2));
    }
}

if (!function_exists('fa_get_mac_policy')) {
    /**
     * @return array{mode: 'open'|'deny_all'|'allowlist', allowed: string[], raw: string}
     */
    function fa_get_mac_policy(): array
    {
        if (function_exists('load_system_env')) {
            load_system_env();
        }

        $raw = trim((string)(
            $_ENV['FACE_KIOSK_ALLOWED_MACS']
            ?? (getenv('FACE_KIOSK_ALLOWED_MACS') ?: '')
        ));
        if ($raw === '') {
            $raw = trim((string)(
                $_ENV['FACE_ALLOWED_MACS']
                ?? (getenv('FACE_ALLOWED_MACS') ?: '')
            ));
        }

        if ($raw === '' || $raw === '*' || strtolower($raw) === 'all') {
            return ['mode' => 'open', 'allowed' => [], 'raw' => $raw];
        }

        if (in_array(strtolower($raw), ['none', 'off', 'false', '0'], true)) {
            return ['mode' => 'deny_all', 'allowed' => [], 'raw' => $raw];
        }

        $parts = preg_split('/[\s,;]+/', $raw) ?: [];
        $allowed = [];
        foreach ($parts as $p) {
            $norm = fa_normalize_mac($p);
            if ($norm !== null) {
                $allowed[$norm] = true;
            }
        }

        // Non-empty setting containing only invalid MACs must fail closed.
        if (empty($allowed)) {
            return ['mode' => 'deny_all', 'allowed' => [], 'raw' => $raw];
        }

        return ['mode' => 'allowlist', 'allowed' => array_keys($allowed), 'raw' => $raw];
    }
}

if (!function_exists('fa_is_local_host_ip')) {
    function fa_is_local_host_ip(string $ip): bool
    {
        if ($ip === '127.0.0.1' || $ip === '::1') {
            return true;
        }
        if (str_starts_with($ip, '127.')) {
            return true;
        }
        $serverAddr = trim((string)($_SERVER['SERVER_ADDR'] ?? ''));
        if ($serverAddr !== '' && $ip === $serverAddr) {
            return true;
        }
        $host = @gethostname();
        if (is_string($host) && $host !== '') {
            $hostIps = @gethostbynamel($host);
            if (is_array($hostIps) && in_array($ip, $hostIps, true)) {
                return true;
            }
        }
        return false;
    }
}

if (!function_exists('fa_get_local_server_macs')) {
    /**
     * Collect physical/active NIC MAC addresses of the host running Apache/PHP.
     *
     * @return string[]
     */
    function fa_get_local_server_macs(): array
    {
        $macs = [];

        if (PHP_OS_FAMILY === 'Windows') {
            $out = [];
            @exec('getmac /NH /FO CSV 2>NUL', $out);
            foreach ($out as $line) {
                if (preg_match('/"([0-9A-Fa-f]{2}(?:[:-][0-9A-Fa-f]{2}){5})"/', $line, $m)) {
                    $norm = fa_normalize_mac($m[1]);
                    if ($norm !== null) {
                        $macs[$norm] = true;
                    }
                }
            }
            if (empty($macs)) {
                $out2 = [];
                @exec('ipconfig /all 2>NUL', $out2);
                foreach ($out2 as $line) {
                    if (preg_match('/Physical Address[^:]*:\s*([0-9A-Fa-f]{2}(?:[:-][0-9A-Fa-f]{2}){5})/i', $line, $m)) {
                        $norm = fa_normalize_mac($m[1]);
                        if ($norm !== null) {
                            $macs[$norm] = true;
                        }
                    }
                }
            }
        } else {
            $paths = glob('/sys/class/net/*/address') ?: [];
            foreach ($paths as $path) {
                $iface = basename(dirname($path));
                if ($iface === 'lo') {
                    continue;
                }
                $raw = @file_get_contents($path);
                if (is_string($raw)) {
                    $norm = fa_normalize_mac($raw);
                    if ($norm !== null) {
                        $macs[$norm] = true;
                    }
                }
            }
            if (empty($macs)) {
                $out = [];
                @exec('ip link 2>/dev/null', $out);
                foreach ($out as $line) {
                    if (preg_match('/link\/ether\s+([0-9a-f:]{17})/i', $line, $m)) {
                        $norm = fa_normalize_mac($m[1]);
                        if ($norm !== null) {
                            $macs[$norm] = true;
                        }
                    }
                }
            }
        }

        return array_keys($macs);
    }
}

if (!function_exists('fa_lookup_lan_arp_macs')) {
    /**
     * Query OS ARP table for a validated IPv4 client address on the same LAN.
     * Triggers one lightweight UDP packet if the ARP cache is cold.
     *
     * @return string[]
     */
    function fa_lookup_lan_arp_macs(string $ipv4): array
    {
        if (!filter_var($ipv4, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return [];
        }

        $scanOnce = static function (string $ip): array {
            $found = [];
            if (PHP_OS_FAMILY === 'Windows') {
                $out = [];
                @exec('arp -a ' . escapeshellarg($ip) . ' 2>NUL', $out);
                $re = '/^\s*' . preg_quote($ip, '/') . '\s+([0-9a-f]{2}(?:[:-][0-9a-f]{2}){5})\s+/i';
                foreach ($out as $line) {
                    if (preg_match($re, $line, $m)) {
                        $norm = fa_normalize_mac($m[1]);
                        if ($norm !== null) {
                            $found[$norm] = true;
                        }
                    }
                }
            } else {
                $arpText = @file_get_contents('/proc/net/arp');
                if (is_string($arpText)) {
                    foreach (explode("\n", $arpText) as $line) {
                        $cols = preg_split('/\s+/', trim($line));
                        if (is_array($cols) && count($cols) >= 4 && $cols[0] === $ip) {
                            // Flag 0x0 = incomplete ARP entry
                            if (($cols[2] ?? '') === '0x0') {
                                continue;
                            }
                            $norm = fa_normalize_mac($cols[3]);
                            if ($norm !== null) {
                                $found[$norm] = true;
                            }
                        }
                    }
                }
                if (empty($found)) {
                    $out = [];
                    @exec('ip neigh show ' . escapeshellarg($ip) . ' 2>/dev/null', $out);
                    foreach ($out as $line) {
                        if (preg_match('/lladdr\s+([0-9a-f:]{17})/i', $line, $m)) {
                            $norm = fa_normalize_mac($m[1]);
                            if ($norm !== null) {
                                $found[$norm] = true;
                            }
                        }
                    }
                }
            }
            return array_keys($found);
        };

        $macs = $scanOnce($ipv4);
        if (!empty($macs)) {
            return $macs;
        }

        // Trigger kernel ARP lookup if client recently connected without warm ARP entry
        $sock = @fsockopen('udp://' . $ipv4, 1, $errno, $errstr, 0.05);
        if ($sock) {
            @fwrite($sock, "\0");
            @fclose($sock);
            usleep(40000);
            $macs = $scanOnce($ipv4);
        }

        return $macs;
    }
}

if (!function_exists('fa_resolve_client_macs')) {
    /**
     * Resolve client IP + detected hardware MAC address(es) safely from REMOTE_ADDR.
     *
     * @return array{ip: string, is_local: bool, macs: string[], method: string}
     */
    function fa_resolve_client_macs(?string $overrideIp = null): array
    {
        $rawIp = trim((string)($overrideIp ?? ($_SERVER['REMOTE_ADDR'] ?? '')));
        if (str_starts_with(strtolower($rawIp), '::ffff:')) {
            $rawIp = substr($rawIp, 7);
        }

        if ($rawIp === '') {
            return ['ip' => '', 'is_local' => false, 'macs' => [], 'method' => 'none'];
        }

        if (fa_is_local_host_ip($rawIp)) {
            return [
                'ip'       => $rawIp,
                'is_local' => true,
                'macs'     => fa_get_local_server_macs(),
                'method'   => 'local_host',
            ];
        }

        return [
            'ip'       => $rawIp,
            'is_local' => false,
            'macs'     => fa_lookup_lan_arp_macs($rawIp),
            'method'   => 'lan_arp',
        ];
    }
}

if (!function_exists('fa_check_mac_access')) {
    /**
     * Evaluate whether the requesting computer is authorized by FACE_KIOSK_ALLOWED_MACS.
     *
     * @return array{allowed: bool, mode: string, client_ip: string, client_macs: string[], matched_mac: ?string, reason: string}
     */
    function fa_check_mac_access(?string $overrideIp = null): array
    {
        $policy = fa_get_mac_policy();
        if ($policy['mode'] === 'open') {
            return [
                'allowed'     => true,
                'mode'        => 'open',
                'client_ip'   => trim((string)($overrideIp ?? ($_SERVER['REMOTE_ADDR'] ?? ''))),
                'client_macs' => [],
                'matched_mac' => null,
                'reason'      => '',
            ];
        }

        $resolved = fa_resolve_client_macs($overrideIp);

        if ($policy['mode'] === 'deny_all') {
            return [
                'allowed'     => false,
                'mode'        => 'deny_all',
                'client_ip'   => $resolved['ip'],
                'client_macs' => $resolved['macs'],
                'matched_mac' => null,
                'reason'      => 'Face Attendance Kiosk access is disabled by terminal configuration (FACE_KIOSK_ALLOWED_MACS).',
            ];
        }

        $matched = null;
        foreach ($resolved['macs'] as $mac) {
            if (in_array($mac, $policy['allowed'], true)) {
                $matched = $mac;
                break;
            }
        }

        if ($matched !== null) {
            return [
                'allowed'     => true,
                'mode'        => 'allowlist',
                'client_ip'   => $resolved['ip'],
                'client_macs' => $resolved['macs'],
                'matched_mac' => $matched,
                'reason'      => '',
            ];
        }

        if (empty($resolved['macs'])) {
            return [
                'allowed'     => false,
                'mode'        => 'allowlist',
                'client_ip'   => $resolved['ip'],
                'client_macs' => [],
                'matched_mac' => null,
                'reason'      => 'Unauthorized terminal: this computer\'s MAC address could not be verified on the local network.',
            ];
        }

        return [
            'allowed'     => false,
            'mode'        => 'allowlist',
            'client_ip'   => $resolved['ip'],
            'client_macs' => $resolved['macs'],
            'matched_mac' => null,
            'reason'      => 'Unauthorized terminal: this computer\'s MAC address is not listed in FACE_KIOSK_ALLOWED_MACS.',
        ];
    }
}

if (!function_exists('fa_enforce_mac_access')) {
    function fa_enforce_mac_access(bool $asJson = false): array
    {
        $check = fa_check_mac_access();
        if ($check['allowed']) {
            return $check;
        }

        http_response_code(403);
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

        if ($asJson) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode([
                'success' => false,
                'data'    => null,
                'error'   => $check['reason'],
            ]);
            exit;
        }

        $companyName = function_exists('get_system_company_name') ? get_system_company_name() : 'WorkSync';
        $detectedLabel = !empty($check['client_macs']) ? implode(', ', $check['client_macs']) : 'Unavailable (off-LAN or routed)';
        $clientIp = $check['client_ip'] !== '' ? $check['client_ip'] : 'Unknown';

        header('Content-Type: text/html; charset=utf-8');
        echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8" /><meta name="viewport" content="width=device-width, initial-scale=1" />'
            . '<title>Unauthorized Terminal · ' . htmlspecialchars($companyName) . '</title>'
            . '<script src="https://cdn.tailwindcss.com"></script></head>'
            . '<body class="min-h-screen bg-zinc-100 text-zinc-900 flex items-center justify-center p-6 font-sans">'
            . '<div class="max-w-md w-full bg-white border border-zinc-200 rounded-2xl shadow-sm p-6 space-y-4">'
            . '<div class="w-11 h-11 rounded-xl bg-rose-50 border border-rose-200 text-rose-600 flex items-center justify-center text-lg font-bold">!</div>'
            . '<div class="space-y-1">'
            . '<div class="text-[11px] font-bold uppercase tracking-wider text-rose-600">Access Restricted</div>'
            . '<h1 class="text-lg font-bold text-zinc-900">Unregistered Kiosk Device</h1>'
            . '<p class="text-xs text-zinc-600 leading-relaxed">' . htmlspecialchars($check['reason']) . '</p>'
            . '</div>'
            . '<div class="bg-zinc-50 border border-zinc-200 rounded-xl p-3.5 text-xs space-y-1.5 font-mono">'
            . '<div class="flex justify-between gap-2"><span class="text-zinc-500">Client IP:</span><span class="text-zinc-900 font-semibold">' . htmlspecialchars($clientIp) . '</span></div>'
            . '<div class="flex justify-between gap-2"><span class="text-zinc-500">Detected MAC:</span><span class="text-zinc-900 font-semibold text-right break-all">' . htmlspecialchars($detectedLabel) . '</span></div>'
            . '</div>'
            . '<p class="text-[11px] text-zinc-500">To authorize this computer, add its MAC address to <code class="px-1 py-0.5 bg-zinc-100 rounded text-zinc-800">FACE_KIOSK_ALLOWED_MACS</code> in <code class="px-1 py-0.5 bg-zinc-100 rounded text-zinc-800">.env</code> (requires localhost or same-LAN connection).</p>'
            . '</div></body></html>';
        exit;
    }
}
