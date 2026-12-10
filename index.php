<?php
session_start();
require_once __DIR__ . '/config.php';

$companyName   = get_system_company_name();
$portalBaseUrl = fa_get_portal_base_url();
?>
<!DOCTYPE html>
<html lang="en" class="dark">

<head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <title>Face Attendance Kiosk · <?= htmlspecialchars($companyName) ?></title>
    <link rel="icon" type="image/svg+xml" href="assets/img/default-avatar.svg" />

    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Outfit:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" />
    <script defer src="https://cdn.jsdelivr.net/npm/@vladmandic/face-api@1.7.14/dist/face-api.js"></script>

    <style>
        body {
            font-family: 'Outfit', sans-serif;
            background: radial-gradient(circle at 20% 20%, rgba(79, 70, 229, 0.16), transparent 45%),
                        radial-gradient(circle at 80% 80%, rgba(16, 185, 129, 0.12), transparent 45%),
                        #060913;
            color: #f1f5f9;
        }
        .mono {
            font-variant-numeric: tabular-nums;
            font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, "Liberation Mono", "Courier New", monospace;
        }
        .kiosk-shell {
            background: rgba(15, 23, 42, 0.78);
            backdrop-filter: blur(18px);
            border: 1px solid rgba(51, 65, 85, 0.65);
            box-shadow: 0 28px 60px rgba(0, 0, 0, 0.55);
        }
        @keyframes pulseRing {
            0%, 100% { box-shadow: 0 0 0 9999px rgba(2, 6, 23, 0.45), 0 0 0 0 rgba(99, 102, 241, 0.35); }
            50%      { box-shadow: 0 0 0 9999px rgba(2, 6, 23, 0.45), 0 0 26px 4px rgba(99, 102, 241, 0.55); }
        }
        .kiosk-oval-scanning {
            animation: pulseRing 2.2s ease-in-out infinite;
        }
        .kiosk-oval-ok {
            box-shadow: 0 0 0 9999px rgba(2, 6, 23, 0.42), 0 0 28px 4px rgba(16, 185, 129, 0.55);
        }
        .mode-pill {
            padding: 0.38rem 0.7rem;
            border-radius: 9999px;
            font-size: 11px;
            font-weight: 700;
            color: #94a3b8;
            background: transparent;
            transition: all 0.15s ease;
        }
        .mode-pill:hover {
            color: #f8fafc;
            background: rgba(51, 65, 85, 0.5);
        }
        .mode-pill.active {
            color: #ffffff;
            background: #4f46e5;
            box-shadow: 0 4px 12px rgba(79, 70, 229, 0.35);
        }
    </style>
</head>

<body class="min-h-screen flex flex-col justify-between antialiased selection:bg-indigo-500/30">

    <!-- Minimal Kiosk Top Bar -->
    <header class="w-full px-5 sm:px-8 py-3.5 flex items-center justify-between gap-4 border-b border-slate-800/70 bg-slate-950/60 backdrop-blur-md z-20">
        <div class="flex items-center gap-3 min-w-0">
            <div class="w-9 h-9 rounded-xl bg-indigo-500/15 border border-indigo-400/30 text-indigo-400 flex items-center justify-center shrink-0">
                <i class="fa-solid fa-camera-retro text-base"></i>
            </div>
            <div class="min-w-0">
                <div class="flex items-center gap-2">
                    <span class="font-bold text-sm sm:text-base text-white truncate" id="branchNameLabel"><?= htmlspecialchars($companyName) ?></span>
                    <span class="hidden sm:inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[10px] font-bold bg-emerald-500/15 text-emerald-300 border border-emerald-500/30">
                        <span class="w-1.5 h-1.5 rounded-full bg-emerald-400 animate-pulse"></span> KIOSK LIVE
                    </span>
                </div>
                <div class="text-[11px] text-slate-400 flex items-center gap-2">
                    <span id="tzLabel" class="mono">—</span>
                    <span>&middot;</span>
                    <span id="enrolledLabel">0 Face IDs enrolled</span>
                </div>
            </div>
        </div>

        <div class="flex items-center gap-3 shrink-0">
            <div class="text-right">
                <div id="kioskClock" class="text-lg sm:text-2xl font-extrabold text-white mono leading-none">--:--:--</div>
                <div id="kioskDate" class="text-[11px] text-slate-400 mt-0.5">—</div>
            </div>

            <!-- Subtle Supervisor Settings Trigger -->
            <button type="button" id="supervisorTriggerBtn"
                class="w-9 h-9 rounded-xl bg-slate-900 hover:bg-slate-800 text-slate-400 hover:text-white border border-slate-800 flex items-center justify-center transition-colors"
                title="Kiosk Settings / Switch Branch">
                <i class="fa-solid fa-gear text-sm"></i>
            </button>
        </div>
    </header>

    <!-- Main Full-Focus Face Capture Kiosk Screen -->
    <main class="flex-1 flex items-center justify-center px-4 py-5 sm:py-8">
        <div class="w-full max-w-2xl space-y-4">

            <!-- Single Clean Kiosk Viewport Card -->
            <div class="kiosk-shell rounded-3xl overflow-hidden relative">

                <!-- Top Live Indicators Overlay -->
                <div class="absolute top-3.5 inset-x-4 z-20 flex items-center justify-between gap-2 pointer-events-none">
                    <div class="flex flex-wrap items-center gap-1.5">
                        <span id="pillFace" class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-[11px] font-bold bg-slate-950/75 backdrop-blur-md text-slate-300 border border-white/10">
                            <i class="fa-solid fa-camera text-[10px] text-indigo-400"></i> Initializing...
                        </span>
                        <span id="pillQuality" class="hidden inline-flex items-center gap-1 px-2.5 py-1 rounded-full text-[11px] font-semibold bg-slate-950/75 backdrop-blur-md text-slate-300 border border-white/10"></span>
                    </div>
                    <span class="px-2.5 py-1 rounded-full text-[10px] font-bold bg-slate-950/75 backdrop-blur-md text-emerald-300 border border-emerald-500/30">
                        <i class="fa-solid fa-shield-halved mr-1"></i>Liveness Active
                    </span>
                </div>

                <!-- Live Hardware Camera Viewport -->
                <div class="relative w-full aspect-[4/3] bg-slate-950 overflow-hidden">
                    <video id="kioskVideo" autoplay playsinline muted class="w-full h-full object-cover" style="transform: scaleX(-1);"></video>

                    <!-- Face Guide Oval -->
                    <div id="ovalGuideWrap" class="absolute inset-0 pointer-events-none flex items-center justify-center">
                        <div id="camOvalRing" class="w-52 h-68 sm:w-60 sm:h-76 rounded-[50%] border-[3px] border-dashed border-indigo-400/90 kiosk-oval-scanning transition-colors duration-200" style="height: 66%; width: 42%;"></div>
                    </div>

                    <!-- Bottom Live Instructional Prompt Inside Frame -->
                    <div class="absolute bottom-4 inset-x-4 sm:inset-x-8 pointer-events-none z-10">
                        <div id="overlayPromptCard" class="bg-slate-950/82 backdrop-blur-md rounded-2xl px-5 py-3 text-center border border-white/10 shadow-xl">
                            <div id="camOverlayPrompt" class="text-base sm:text-lg font-extrabold text-white tracking-tight">Starting camera...</div>
                            <div id="camOverlaySub" class="text-xs text-slate-300 mt-0.5">Look at the camera to check in or out automatically</div>
                        </div>
                    </div>

                    <!-- Recognized / Error Result Full Overlay (brief 4s card after each scan) -->
                    <div id="kioskResultOverlay" class="hidden absolute inset-0 z-30 bg-slate-950/92 backdrop-blur-md flex items-center justify-center p-6">
                        <div class="w-full max-w-md text-center space-y-4">
                            <div class="relative inline-block">
                                <img id="resAvatar" src="assets/img/default-avatar.svg" alt="" class="w-24 h-24 rounded-2xl object-cover border-2 border-emerald-400 shadow-lg bg-slate-800 mx-auto" onerror="this.src='assets/img/default-avatar.svg';" />
                                <span id="resStatusIconWrap" class="absolute -bottom-2 -right-2 w-9 h-9 rounded-full bg-emerald-500 text-slate-950 flex items-center justify-center border-2 border-slate-950 shadow">
                                    <i id="resStatusIcon" class="fa-solid fa-check text-sm"></i>
                                </span>
                            </div>

                            <div>
                                <div id="resPunchBadge" class="inline-flex items-center px-3.5 py-1 rounded-full text-xs font-extrabold uppercase tracking-wider bg-emerald-500/20 text-emerald-300 border border-emerald-400/40 mb-2">
                                    Time In Recorded
                                </div>
                                <h2 id="resFullName" class="text-2xl font-extrabold text-white">—</h2>
                                <p id="resSubLine" class="text-xs text-slate-400 mt-0.5">—</p>
                            </div>

                            <div class="grid grid-cols-2 sm:grid-cols-4 gap-2 pt-3 border-t border-slate-800 text-xs">
                                <div class="p-2 rounded-xl bg-slate-900/90 border border-slate-800">
                                    <div class="text-[10px] uppercase font-bold text-emerald-400">Time In</div>
                                    <div id="resTimeIn" class="mono font-bold text-white mt-0.5">—</div>
                                </div>
                                <div class="p-2 rounded-xl bg-slate-900/90 border border-slate-800">
                                    <div class="text-[10px] uppercase font-bold text-amber-400">Break Start</div>
                                    <div id="resBreakIn" class="mono font-bold text-white mt-0.5">—</div>
                                </div>
                                <div class="p-2 rounded-xl bg-slate-900/90 border border-slate-800">
                                    <div class="text-[10px] uppercase font-bold text-sky-400">Break End</div>
                                    <div id="resBreakOut" class="mono font-bold text-white mt-0.5">—</div>
                                </div>
                                <div class="p-2 rounded-xl bg-slate-900/90 border border-slate-800">
                                    <div class="text-[10px] uppercase font-bold text-rose-400">Time Out</div>
                                    <div id="resTimeOut" class="mono font-bold text-white mt-0.5">—</div>
                                </div>
                            </div>

                            <div class="flex items-center justify-center gap-4 text-[11px] text-slate-400 pt-1">
                                <span>Worked: <strong id="resWorked" class="mono text-indigo-300">00:00:00</strong></span>
                                <span>&middot;</span>
                                <span>Match: <strong id="resMatchPct" class="mono text-emerald-400">—</strong></span>
                            </div>
                        </div>
                    </div>

                    <!-- Camera Permission / Blocked Fallback Overlay (only shown if browser blocks auto-start) -->
                    <div id="cameraFallbackOverlay" class="hidden absolute inset-0 z-30 bg-slate-950/92 backdrop-blur-md flex flex-col items-center justify-center p-6 text-center space-y-4">
                        <div class="w-16 h-16 rounded-2xl bg-indigo-500/15 border border-indigo-400/30 text-indigo-400 flex items-center justify-center text-3xl">
                            <i class="fa-solid fa-video"></i>
                        </div>
                        <div class="space-y-1 max-w-sm">
                            <h2 class="text-lg font-bold text-white">Camera Access Required</h2>
                            <p id="cameraFallbackMsg" class="text-xs text-slate-400">
                                Allow webcam access so the kiosk can automatically scan and record employee attendance.
                            </p>
                        </div>
                        <button type="button" id="retryCameraBtn"
                            class="px-6 py-3 rounded-xl bg-indigo-600 hover:bg-indigo-500 text-white text-sm font-bold inline-flex items-center gap-2 shadow-lg transition-colors">
                            <i class="fa-solid fa-camera"></i>
                            <span>Enable Camera</span>
                        </button>
                    </div>
                </div>
            </div>

            <!-- Minimalist Segmented Punch Alignment Strip (defaults to Auto sequence) -->
            <div class="flex flex-col items-center gap-2">
                <div id="punchModeStrip" class="inline-flex flex-wrap items-center justify-center gap-1 p-1 rounded-full bg-slate-900/90 border border-slate-800 shadow-lg">
                    <button type="button" class="mode-pill active" data-punch="auto" title="Automatically follows Time In → Break Start → Break End → Time Out">Auto</button>
                    <button type="button" class="mode-pill" data-punch="time_in">Time In</button>
                    <button type="button" class="mode-pill" data-punch="break_in">Break Start</button>
                    <button type="button" class="mode-pill" data-punch="break_out">Break End</button>
                    <button type="button" class="mode-pill" data-punch="time_out">Time Out</button>
                </div>
                <p class="text-center text-[11px] text-slate-500">
                    <i class="fa-solid fa-lock mr-1 text-slate-400"></i>
                    Hands-free kiosk &middot; Auto-aligns Time In &rarr; Break Start &rarr; Break End &rarr; Time Out &middot; Zero photos saved
                </p>
            </div>
        </div>
    </main>

    <!-- Hidden / Optional Supervisor Settings Modal (accessed only via corner gear icon) -->
    <div id="supervisorModal" class="fixed inset-0 z-50 hidden bg-black/75 backdrop-blur-sm flex items-center justify-center p-4">
        <div class="kiosk-shell rounded-2xl max-w-sm w-full overflow-hidden">
            <div class="px-5 py-4 border-b border-slate-800 flex items-center justify-between">
                <div class="flex items-center gap-2">
                    <i class="fa-solid fa-user-shield text-indigo-400"></i>
                    <h3 class="text-sm font-bold text-white">Kiosk Settings</h3>
                </div>
                <button type="button" id="closeSupModalBtn" class="text-slate-400 hover:text-white text-lg leading-none px-1">&times;</button>
            </div>

            <div class="p-5 space-y-4">
                <!-- Shown when not yet authenticated as supervisor -->
                <form id="adminLoginForm" class="space-y-3">
                    <p class="text-xs text-slate-400">Sign in as Admin/Superadmin to switch the kiosk branch.</p>
                    <div id="admLoginErr" class="hidden p-2.5 rounded-lg bg-rose-500/15 border border-rose-500/40 text-rose-300 text-xs"></div>
                    <div>
                        <label for="admUser" class="block text-[11px] font-bold uppercase text-slate-400 mb-1">Admin Username / Email</label>
                        <input type="text" id="admUser" required class="w-full rounded-xl bg-slate-900 border border-slate-700 px-3 py-2 text-sm text-white focus:outline-none focus:border-indigo-500" />
                    </div>
                    <div>
                        <label for="admPass" class="block text-[11px] font-bold uppercase text-slate-400 mb-1">Password</label>
                        <input type="password" id="admPass" required class="w-full rounded-xl bg-slate-900 border border-slate-700 px-3 py-2 text-sm text-white focus:outline-none focus:border-indigo-500" />
                    </div>
                    <button type="submit" class="w-full py-2.5 rounded-xl bg-indigo-600 hover:bg-indigo-500 text-white text-xs font-bold transition-colors">
                        Unlock Settings
                    </button>
                </form>

                <!-- Shown when authenticated as supervisor -->
                <div id="adminBranchPanel" class="hidden space-y-3">
                    <div>
                        <label for="adminBranchSelect" class="block text-[11px] font-bold uppercase text-slate-400 mb-1">Active Kiosk Branch</label>
                        <select id="adminBranchSelect" class="w-full rounded-xl bg-slate-900 border border-slate-700 text-xs font-semibold text-white px-3 py-2.5 focus:outline-none focus:border-indigo-500"></select>
                    </div>
                    <?php if ($portalBaseUrl !== ''): ?>
                    <div class="pt-2 border-t border-slate-800 flex items-center gap-2">
                        <a href="<?= htmlspecialchars($portalBaseUrl . '/pages/users.php') ?>"
                            class="flex-1 text-center py-2 rounded-xl text-xs font-semibold bg-slate-800 hover:bg-slate-700 text-indigo-300 border border-slate-700">
                            Enroll Faces
                        </a>
                        <a href="<?= htmlspecialchars($portalBaseUrl . '/pages/attendance_report_today.php') ?>"
                            class="flex-1 text-center py-2 rounded-xl text-xs font-semibold bg-slate-800 hover:bg-slate-700 text-slate-200 border border-slate-700">
                            Today's Report
                        </a>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <script src="assets/js/face_kiosk.js?v=20261210_v3"></script>
</body>

</html>
