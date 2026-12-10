<?php
session_start();
require_once __DIR__ . '/config.php';

$companyName   = get_system_company_name();
$portalBaseUrl = fa_get_portal_base_url();
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <title>Attendance Terminal · <?= htmlspecialchars($companyName) ?></title>
    <link rel="icon" type="image/svg+xml" href="assets/img/default-avatar.svg" />

    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" />
    <script defer src="https://cdn.jsdelivr.net/npm/@vladmandic/face-api@1.7.14/dist/face-api.js"></script>

    <style>
        body {
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, sans-serif;
            background-color: #f4f4f5;
            color: #18181b;
        }
        .mono {
            font-variant-numeric: tabular-nums;
            font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
        }
        .terminal-frame {
            background: #ffffff;
            border: 1px solid #e4e4e7;
            box-shadow: 0 1px 3px rgba(0, 0, 0, 0.05);
        }
        .seg-track {
            background: #ffffff;
            border: 1px solid #e4e4e7;
        }
        .mode-pill {
            padding: 0.45rem 0.85rem;
            border-radius: 0.5rem;
            font-size: 12px;
            font-weight: 600;
            color: #52525b;
            background: transparent;
            transition: background-color 0.12s ease, color 0.12s ease;
        }
        .mode-pill:hover {
            color: #18181b;
            background: #f4f4f5;
        }
        .mode-pill.active {
            color: #ffffff;
            background: #18181b;
        }
    </style>
</head>

<body class="min-h-screen flex flex-col justify-between antialiased selection:bg-zinc-900 selection:text-white">

    <!-- Quiet Architectural Header -->
    <header class="w-full px-4 sm:px-8 py-3.5 sm:py-4 flex flex-wrap items-center justify-between gap-3 sm:gap-4 border-b border-zinc-200 bg-white">
        <div class="flex items-center gap-3 min-w-0">
            <div class="w-2.5 h-7 rounded-sm bg-zinc-900 shrink-0"></div>
            <div class="min-w-0">
                <div class="font-semibold text-sm sm:text-base text-zinc-900 truncate" id="branchNameLabel">
                    <?= htmlspecialchars($companyName) ?>
                </div>
                <div class="text-xs text-zinc-500 flex items-center gap-1.5 flex-wrap">
                    <span id="tzLabel" class="mono">—</span>
                    <span>&middot;</span>
                    <span id="enrolledLabel">0 registered</span>
                </div>
            </div>
        </div>

        <div class="flex items-center gap-3 sm:gap-4 shrink-0">
            <div class="text-right">
                <div class="flex items-center justify-end gap-2">
                    <span id="kioskClock" class="text-lg sm:text-xl font-semibold text-zinc-900 mono leading-none tracking-tight">--:--:--</span>
                    <span id="kioskTzBadge" class="inline-flex items-center px-1.5 py-0.5 rounded bg-zinc-100 border border-zinc-200 text-[10px] font-semibold text-zinc-700 mono uppercase tracking-wide">—</span>
                </div>
                <div id="kioskDate" class="text-xs text-zinc-500 mt-1">—</div>
            </div>

            <div class="relative flex items-center">
                <label for="kioskTzSelect" class="sr-only">Timezone</label>
                <i class="fa-regular fa-clock text-[11px] text-zinc-500 absolute left-2.5 pointer-events-none"></i>
                <select id="kioskTzSelect" title="Active Kiosk Timezone"
                    class="appearance-none h-9 pl-7 pr-7 rounded-lg bg-zinc-100 hover:bg-zinc-200/80 text-zinc-800 border border-zinc-200 text-xs font-medium focus:outline-none focus:border-zinc-900 cursor-pointer transition-colors">
                    <option value="America/Chicago">America/Chicago (CST/CDT)</option>
                    <option value="Asia/Manila">Asia/Manila (PHT)</option>
                    <option value="America/New_York">America/New_York (EST/EDT)</option>
                    <option value="America/Los_Angeles">America/Los_Angeles (PST/PDT)</option>
                    <option value="UTC">UTC</option>
                </select>
                <i class="fa-solid fa-chevron-down text-[9px] text-zinc-500 absolute right-2.5 pointer-events-none"></i>
            </div>

            <button type="button" id="supervisorTriggerBtn"
                class="w-9 h-9 rounded-lg bg-zinc-100 hover:bg-zinc-200 text-zinc-600 hover:text-zinc-900 border border-zinc-200 flex items-center justify-center transition-colors"
                title="Terminal Settings">
                <i class="fa-solid fa-sliders text-xs"></i>
            </button>
        </div>
    </header>

    <!-- Center Terminal Stage -->
    <main class="flex-1 flex items-center justify-center px-4 py-6">
        <div class="w-full max-w-xl space-y-3.5">

            <!-- Mode Switcher (Quiet Tactile Segmented Track) -->
            <div class="flex justify-center">
                <div id="punchModeStrip" class="seg-track inline-flex flex-wrap items-center justify-center gap-1 p-1 rounded-xl">
                    <button type="button" class="mode-pill active" data-punch="auto">Auto</button>
                    <button type="button" class="mode-pill" data-punch="time_in">Time In</button>
                    <button type="button" class="mode-pill" data-punch="break_in">Break Start</button>
                    <button type="button" class="mode-pill" data-punch="break_out">Break End</button>
                    <button type="button" class="mode-pill" data-punch="time_out">Time Out</button>
                </div>
            </div>

            <!-- Hardware Camera Terminal Frame -->
            <div class="terminal-frame rounded-2xl overflow-hidden">

                <!-- Viewfinder -->
                <div class="relative w-full aspect-[4/3] bg-zinc-950 overflow-hidden">
                    <video id="kioskVideo" autoplay playsinline muted class="w-full h-full object-cover" style="transform: scaleX(-1);"></video>

                    <!-- Clean Architectural Reticle Frame (zero neon/glow) -->
                    <div id="ovalGuideWrap" class="absolute inset-0 pointer-events-none flex items-center justify-center">
                        <div id="camOvalRing" class="rounded-[48%] border border-white/45 transition-colors duration-150"
                            style="height: 64%; width: 40%; box-shadow: 0 0 0 9999px rgba(9, 9, 11, 0.34);"></div>
                    </div>

                    <!-- Post-Scan Confirmation / Rejection Screen -->
                    <div id="kioskResultOverlay" class="hidden absolute inset-0 z-30 bg-white flex items-center justify-center p-6">
                        <div class="w-full max-w-md space-y-5">
                            <div class="flex items-center gap-4">
                                <div class="relative shrink-0">
                                    <img id="resAvatar" src="assets/img/default-avatar.svg" alt="" class="w-16 h-16 rounded-xl object-cover border border-zinc-200 bg-zinc-100" onerror="this.src='assets/img/default-avatar.svg';" />
                                    <span id="resStatusIconWrap" class="absolute -bottom-1.5 -right-1.5 w-6 h-6 rounded-full bg-emerald-600 text-white flex items-center justify-center border-2 border-white">
                                        <i id="resStatusIcon" class="fa-solid fa-check text-[10px]"></i>
                                    </span>
                                </div>
                                <div class="min-w-0 flex-1">
                                    <div id="resPunchBadge" class="text-[11px] font-bold uppercase tracking-wider text-emerald-700">
                                        Time In
                                    </div>
                                    <h2 id="resFullName" class="text-xl font-bold text-zinc-900 truncate">—</h2>
                                    <p id="resSubLine" class="text-xs text-zinc-500 truncate">—</p>
                                </div>
                            </div>

                            <!-- Notice Banner (for Completed-Day Limit or Cooldown) -->
                            <div id="resNoticeBox" class="hidden px-3.5 py-2.5 rounded-lg border border-amber-200 bg-amber-50 text-amber-800 text-xs font-medium flex items-start gap-2">
                                <i class="fa-solid fa-circle-info mt-0.5 shrink-0"></i>
                                <span id="resNoticeText"></span>
                            </div>

                            <!-- Sharp 4-column Timetable with 1px Hairline Dividers -->
                            <div class="grid grid-cols-4 border border-zinc-200 rounded-xl divide-x divide-zinc-200 bg-zinc-50 text-center">
                                <div class="py-2.5 px-1.5">
                                    <div class="text-[10px] font-semibold uppercase tracking-wide text-zinc-500">Time In</div>
                                    <div id="resTimeIn" class="mono text-xs font-semibold text-zinc-900 mt-1">—</div>
                                </div>
                                <div class="py-2.5 px-1.5">
                                    <div class="text-[10px] font-semibold uppercase tracking-wide text-zinc-500">Break Start</div>
                                    <div id="resBreakIn" class="mono text-xs font-semibold text-zinc-900 mt-1">—</div>
                                </div>
                                <div class="py-2.5 px-1.5">
                                    <div class="text-[10px] font-semibold uppercase tracking-wide text-zinc-500">Break End</div>
                                    <div id="resBreakOut" class="mono text-xs font-semibold text-zinc-900 mt-1">—</div>
                                </div>
                                <div class="py-2.5 px-1.5">
                                    <div class="text-[10px] font-semibold uppercase tracking-wide text-zinc-500">Time Out</div>
                                    <div id="resTimeOut" class="mono text-xs font-semibold text-zinc-900 mt-1">—</div>
                                </div>
                            </div>

                            <div class="flex items-center justify-between text-xs text-zinc-500 pt-1">
                                <span>Worked: <strong id="resWorked" class="mono font-semibold text-zinc-900">00:00:00</strong></span>
                                <span>Match: <strong id="resMatchPct" class="mono font-semibold text-zinc-900">—</strong></span>
                            </div>
                        </div>
                    </div>

                    <!-- Camera Blocked Fallback -->
                    <div id="cameraFallbackOverlay" class="hidden absolute inset-0 z-30 bg-white flex flex-col items-center justify-center p-6 text-center space-y-4">
                        <div class="w-12 h-12 rounded-xl bg-zinc-100 border border-zinc-200 text-zinc-700 flex items-center justify-center text-lg">
                            <i class="fa-solid fa-video-slash"></i>
                        </div>
                        <div class="space-y-1 max-w-sm">
                            <h2 class="text-base font-semibold text-zinc-900">Camera Unavailable</h2>
                            <p id="cameraFallbackMsg" class="text-xs text-zinc-500">
                                Allow webcam access to scan employee faces.
                            </p>
                        </div>
                        <button type="button" id="retryCameraBtn"
                            class="px-5 py-2.5 rounded-lg bg-zinc-900 hover:bg-zinc-800 text-white text-xs font-semibold inline-flex items-center gap-2 transition-colors">
                            <i class="fa-solid fa-camera"></i>
                            <span>Enable Camera</span>
                        </button>
                    </div>
                </div>

                <!-- Docked Status Strip (Clean below-frame bar, zero overlapping floating boxes) -->
                <div class="px-4 sm:px-5 py-3.5 bg-white border-t border-zinc-200 flex items-center justify-between gap-4">
                    <div class="flex items-center gap-3 min-w-0">
                        <span id="statusDot" class="w-2.5 h-2.5 rounded-full bg-zinc-300 shrink-0"></span>
                        <div class="min-w-0">
                            <div id="camOverlayPrompt" class="text-sm font-semibold text-zinc-900 truncate">Starting camera...</div>
                            <div id="camOverlaySub" class="text-xs text-zinc-500 truncate">Look straight at the camera</div>
                        </div>
                    </div>

                    <div class="flex items-center gap-2 shrink-0">
                        <span id="pillFace" class="text-[11px] font-medium text-zinc-500 mono">Standby</span>
                    </div>
                </div>
            </div>

        </div>
    </main>

    <!-- Quiet Footer -->
    <footer class="w-full py-3 px-5 text-center text-[11px] text-zinc-400">
        WorkSync Attendance Terminal &middot; Local biometric check, no photos retained
    </footer>

    <!-- Minimal Settings Modal -->
    <div id="supervisorModal" class="fixed inset-0 z-50 hidden bg-zinc-950/50 flex items-center justify-center p-4">
        <div class="bg-white border border-zinc-200 rounded-xl shadow-xl max-w-sm w-full overflow-hidden">
            <div class="px-5 py-3.5 border-b border-zinc-200 flex items-center justify-between">
                <h3 class="text-sm font-semibold text-zinc-900">Terminal Settings</h3>
                <button type="button" id="closeSupModalBtn" class="text-zinc-400 hover:text-zinc-700 text-lg leading-none px-1">&times;</button>
            </div>

            <div class="p-5 space-y-4">
                <form id="adminLoginForm" class="space-y-3">
                    <p class="text-xs text-zinc-500">Sign in as Admin to change the active branch.</p>
                    <div id="admLoginErr" class="hidden p-2.5 rounded-lg bg-rose-50 border border-rose-200 text-rose-700 text-xs"></div>
                    <div>
                        <label for="admUser" class="block text-[11px] font-semibold uppercase text-zinc-500 mb-1">Username or Email</label>
                        <input type="text" id="admUser" required class="w-full rounded-lg bg-white border border-zinc-300 px-3 py-2 text-sm text-zinc-900 focus:outline-none focus:border-zinc-900" />
                    </div>
                    <div>
                        <label for="admPass" class="block text-[11px] font-semibold uppercase text-zinc-500 mb-1">Password</label>
                        <input type="password" id="admPass" required class="w-full rounded-lg bg-white border border-zinc-300 px-3 py-2 text-sm text-zinc-900 focus:outline-none focus:border-zinc-900" />
                    </div>
                    <button type="submit" class="w-full py-2 rounded-lg bg-zinc-900 hover:bg-zinc-800 text-white text-xs font-semibold transition-colors">
                        Sign In
                    </button>
                </form>

                <div id="adminBranchPanel" class="hidden space-y-3">
                    <div>
                        <label for="adminBranchSelect" class="block text-[11px] font-semibold uppercase text-zinc-500 mb-1">Branch</label>
                        <select id="adminBranchSelect" class="w-full rounded-lg bg-white border border-zinc-300 text-xs font-medium text-zinc-900 px-3 py-2 focus:outline-none focus:border-zinc-900"></select>
                    </div>
                    <div>
                        <label for="adminTzSelect" class="block text-[11px] font-semibold uppercase text-zinc-500 mb-1">Timezone</label>
                        <select id="adminTzSelect" class="w-full rounded-lg bg-white border border-zinc-300 text-xs font-medium text-zinc-900 px-3 py-2 focus:outline-none focus:border-zinc-900">
                            <option value="America/Chicago">America/Chicago (Central US / Illinois)</option>
                            <option value="Asia/Manila">Asia/Manila (Philippines)</option>
                            <option value="America/New_York">America/New_York (Eastern US)</option>
                            <option value="America/Los_Angeles">America/Los_Angeles (Pacific US)</option>
                            <option value="UTC">UTC</option>
                        </select>
                    </div>
                    <?php if ($portalBaseUrl !== ''): ?>
                    <div class="pt-2 border-t border-zinc-200 flex items-center gap-2">
                        <a href="<?= htmlspecialchars($portalBaseUrl . '/pages/users.php') ?>"
                            class="flex-1 text-center py-2 rounded-lg text-xs font-semibold bg-zinc-100 hover:bg-zinc-200 text-zinc-800 border border-zinc-200">
                            User Management
                        </a>
                        <a href="<?= htmlspecialchars($portalBaseUrl . '/pages/attendance_report_today.php') ?>"
                            class="flex-1 text-center py-2 rounded-lg text-xs font-semibold bg-zinc-100 hover:bg-zinc-200 text-zinc-800 border border-zinc-200">
                            Today's Report
                        </a>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <script src="assets/js/face_kiosk.js?v=20261210_v7"></script>
</body>

</html>
