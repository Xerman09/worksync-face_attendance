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
    <title>Face Recognition Attendance Terminal · <?= htmlspecialchars($companyName) ?></title>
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
            background: radial-gradient(circle at 15% 15%, rgba(79, 70, 229, 0.16), transparent 45%),
                        radial-gradient(circle at 85% 85%, rgba(16, 185, 129, 0.12), transparent 45%),
                        #070b14;
            color: #e2e8f0;
        }
        .glass-card {
            background: rgba(15, 23, 42, 0.82);
            backdrop-filter: blur(16px);
            border: 1px solid rgba(51, 65, 85, 0.65);
            border-radius: 1.25rem;
            box-shadow: 0 20px 40px rgba(0, 0, 0, 0.35);
        }
        .mono {
            font-variant-numeric: tabular-nums;
            font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, "Liberation Mono", "Courier New", monospace;
        }
        .punch-mode-btn {
            padding: 0.55rem 0.8rem;
            border-radius: 0.75rem;
            font-size: 0.75rem;
            font-weight: 700;
            background: rgba(30, 41, 59, 0.7);
            color: #cbd5e1;
            border: 1px solid rgba(51, 65, 85, 0.9);
            transition: all 0.15s ease;
        }
        .punch-mode-btn:hover {
            background: rgba(51, 65, 85, 0.85);
            color: #ffffff;
        }
        .punch-mode-btn.active-mode {
            background: linear-gradient(135deg, #4f46e5 0%, #6366f1 100%);
            color: #ffffff;
            border-color: #818cf8;
            box-shadow: 0 6px 16px rgba(79, 70, 229, 0.35);
        }
        .btn-scan {
            background: linear-gradient(135deg, #10b981 0%, #059669 100%);
            color: #ffffff;
            box-shadow: 0 8px 24px rgba(16, 185, 129, 0.35);
        }
        .btn-scan:hover:not(:disabled) {
            box-shadow: 0 12px 28px rgba(16, 185, 129, 0.5);
            transform: translateY(-1px);
        }
    </style>
</head>

<body class="min-h-screen antialiased">

    <!-- Top Terminal Bar -->
    <header class="border-b border-slate-800/90 bg-slate-950/80 backdrop-blur-md sticky top-0 z-30">
        <div class="mx-auto max-w-[1440px] px-4 sm:px-6 py-3 flex flex-wrap items-center justify-between gap-3">
            <div class="flex items-center gap-3">
                <div class="w-10 h-10 rounded-xl bg-indigo-500/15 border border-indigo-400/30 flex items-center justify-center text-indigo-400 shrink-0">
                    <i class="fa-solid fa-face-smile-beam text-lg"></i>
                </div>
                <div>
                    <div class="flex items-center gap-2 flex-wrap">
                        <span class="text-base sm:text-lg font-extrabold tracking-tight text-white">WorkSync Face Attendance</span>
                        <span class="px-2 py-0.5 rounded-full text-[10px] font-bold uppercase tracking-wider bg-emerald-500/15 text-emerald-300 border border-emerald-500/30">
                            Anti-Spoofing AES-256
                        </span>
                    </div>
                    <div class="flex items-center gap-2 text-xs text-slate-400">
                        <span id="branchNameLabel" class="font-semibold text-indigo-300"><?= htmlspecialchars($companyName) ?></span>
                        <span>&middot;</span>
                        <span id="tzLabel" class="mono">—</span>
                    </div>
                </div>
            </div>

            <div class="flex flex-wrap items-center gap-2.5">
                <!-- Live Server Clock -->
                <div class="text-right mr-1 hidden sm:block">
                    <div id="kioskClock" class="text-lg font-extrabold text-white mono leading-tight">--:--:--</div>
                    <div id="kioskDate" class="text-[11px] text-slate-400">—</div>
                </div>

                <!-- Admin Branch Switcher (visible when supervisor authenticated) -->
                <div id="adminBranchSelectWrap" class="hidden">
                    <select id="adminBranchSelect" class="rounded-xl bg-slate-900 border border-slate-700 text-xs font-semibold text-slate-200 px-3 py-2 focus:outline-none focus:border-indigo-500"></select>
                </div>

                <button type="button" id="adminUnlockBtn"
                    class="px-3 py-2 rounded-xl text-xs font-semibold bg-slate-800 hover:bg-slate-700 text-slate-200 border border-slate-700 inline-flex items-center gap-1.5 transition-colors">
                    <i class="fa-solid fa-lock text-amber-400"></i>
                    <span>Supervisor</span>
                </button>

                <?php if ($portalBaseUrl !== ''): ?>
                <a href="<?= htmlspecialchars($portalBaseUrl . '/pages/users.php') ?>"
                    class="px-3 py-2 rounded-xl text-xs font-semibold bg-indigo-500/15 hover:bg-indigo-500/25 text-indigo-300 border border-indigo-400/30 inline-flex items-center gap-1.5 transition-colors"
                    title="Register new faces in WorkSync User Management">
                    <i class="fa-solid fa-user-plus"></i>
                    <span class="hidden md:inline">Enroll Faces</span>
                </a>

                <a href="<?= htmlspecialchars($portalBaseUrl . '/pages/shifts.php') ?>"
                    class="px-3 py-2 rounded-xl text-xs font-semibold bg-slate-800 hover:bg-slate-700 text-slate-300 border border-slate-700 inline-flex items-center gap-1.5 transition-colors">
                    <i class="fa-solid fa-arrow-up-right-from-square"></i>
                    <span class="hidden md:inline">HR Portal</span>
                </a>
                <?php endif; ?>
            </div>
        </div>
    </header>

    <main class="mx-auto max-w-[1440px] px-4 sm:px-6 py-6 space-y-5">

        <!-- KPI Strip -->
        <div class="grid grid-cols-2 lg:grid-cols-4 gap-3.5">
            <div class="glass-card p-4 flex items-center justify-between">
                <div>
                    <div class="text-[11px] font-bold uppercase tracking-wider text-slate-400">Enrolled Face IDs</div>
                    <div id="statEnrolled" class="text-2xl font-extrabold text-white mono mt-1">0</div>
                </div>
                <div class="w-10 h-10 rounded-xl bg-indigo-500/15 text-indigo-400 flex items-center justify-center">
                    <i class="fa-solid fa-id-card-clip"></i>
                </div>
            </div>
            <div class="glass-card p-4 flex items-center justify-between">
                <div>
                    <div class="text-[11px] font-bold uppercase tracking-wider text-emerald-400">Present Today</div>
                    <div id="statPresent" class="text-2xl font-extrabold text-emerald-400 mono mt-1">0</div>
                </div>
                <div class="w-10 h-10 rounded-xl bg-emerald-500/15 text-emerald-400 flex items-center justify-center">
                    <i class="fa-solid fa-user-check"></i>
                </div>
            </div>
            <div class="glass-card p-4 flex items-center justify-between">
                <div>
                    <div class="text-[11px] font-bold uppercase tracking-wider text-amber-400">On Break</div>
                    <div id="statOnBreak" class="text-2xl font-extrabold text-amber-400 mono mt-1">0</div>
                </div>
                <div class="w-10 h-10 rounded-xl bg-amber-500/15 text-amber-400 flex items-center justify-center">
                    <i class="fa-solid fa-mug-hot"></i>
                </div>
            </div>
            <div class="glass-card p-4 flex items-center justify-between">
                <div>
                    <div class="text-[11px] font-bold uppercase tracking-wider text-sky-400">Completed Shifts</div>
                    <div id="statCompleted" class="text-2xl font-extrabold text-sky-400 mono mt-1">0</div>
                </div>
                <div class="w-10 h-10 rounded-xl bg-sky-500/15 text-sky-400 flex items-center justify-center">
                    <i class="fa-solid fa-flag-checkered"></i>
                </div>
            </div>
        </div>

        <!-- Main Kiosk Workspace: Scanner (Left) + Live Feed (Right) -->
        <div class="grid grid-cols-1 lg:grid-cols-12 gap-5 items-start">

            <!-- LEFT: Facial Recognition Terminal -->
            <section class="lg:col-span-7 glass-card p-5 space-y-4">
                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                    <div>
                        <h1 class="text-lg font-bold text-white">Biometric Attendance Scanner</h1>
                        <p class="text-xs text-slate-400">Select your punch type below, then tap Start Face Scan. No photos are ever stored.</p>
                    </div>
                </div>

                <!-- Punch Mode Selector -->
                <div class="grid grid-cols-2 sm:grid-cols-5 gap-2">
                    <button type="button" class="punch-mode-btn active-mode" data-punch="auto">
                        <i class="fa-solid fa-wand-magic-sparkles mr-1"></i>Auto Next
                    </button>
                    <button type="button" class="punch-mode-btn" data-punch="time_in">
                        <i class="fa-solid fa-right-to-bracket mr-1 text-emerald-400"></i>Time In
                    </button>
                    <button type="button" class="punch-mode-btn" data-punch="break_in">
                        <i class="fa-solid fa-mug-saucer mr-1 text-amber-400"></i>Break In
                    </button>
                    <button type="button" class="punch-mode-btn" data-punch="break_out">
                        <i class="fa-solid fa-person-walking-arrow-right mr-1 text-sky-400"></i>Break Out
                    </button>
                    <button type="button" class="punch-mode-btn" data-punch="time_out">
                        <i class="fa-solid fa-right-from-bracket mr-1 text-rose-400"></i>Time Out
                    </button>
                </div>

                <!-- Status Banner -->
                <div id="scanBanner" class="p-3.5 rounded-xl border bg-slate-800/70 border-slate-700 text-slate-300 text-xs sm:text-sm font-medium flex items-center gap-2.5">
                    <i id="scanBannerIcon" class="fa-solid fa-circle-info text-slate-400 shrink-0"></i>
                    <span id="scanBannerText">Ready. Tap Start Face Scan to clock in or out.</span>
                </div>

                <!-- Camera Idle View -->
                <div id="cameraIdleWrap" class="rounded-2xl border border-dashed border-slate-700 bg-slate-900/70 p-8 sm:p-10 text-center space-y-4">
                    <div class="w-16 h-16 mx-auto rounded-2xl bg-emerald-500/15 border border-emerald-500/30 text-emerald-400 flex items-center justify-center text-3xl">
                        <i class="fa-solid fa-camera"></i>
                    </div>
                    <div class="space-y-1">
                        <div class="text-base font-bold text-white">Camera Standby</div>
                        <p class="text-xs text-slate-400 max-w-md mx-auto">
                            Uses local neural landmark + liveness detection and AES-256-GCM 1:N vector matching against enrolled employees.
                        </p>
                    </div>
                    <div>
                        <button type="button" id="startScanBtn"
                            class="btn-scan px-6 py-3.5 rounded-xl text-sm font-extrabold inline-flex items-center gap-2.5 transition-all">
                            <i class="fa-solid fa-expand"></i>
                            <span>Start Face Scan</span>
                        </button>
                    </div>
                </div>

                <!-- Active Camera Stream View -->
                <div id="cameraActiveWrap" class="hidden space-y-3">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div class="flex flex-wrap items-center gap-1.5">
                            <span id="pillFace" class="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full text-[11px] font-semibold bg-amber-500/15 text-amber-300 border border-amber-500/30">
                                <i class="fa-solid fa-circle-exclamation text-[9px]"></i> Scanning...
                            </span>
                            <span id="pillLight" class="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full text-[11px] font-semibold bg-amber-500/15 text-amber-300 border border-amber-500/30">
                                <i class="fa-solid fa-sun text-[9px]"></i> Lighting
                            </span>
                            <span id="pillClarity" class="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full text-[11px] font-semibold bg-amber-500/15 text-amber-300 border border-amber-500/30">
                                <i class="fa-solid fa-eye text-[9px]"></i> Clarity
                            </span>
                        </div>
                        <div class="flex items-center gap-2">
                            <span class="px-2.5 py-0.5 rounded-lg bg-slate-950 text-amber-300 border border-slate-700 font-mono text-xs font-bold" id="scanTimerPill">60s</span>
                            <button type="button" id="stopScanBtn"
                                class="px-3 py-1 rounded-lg text-xs font-semibold bg-rose-500/15 hover:bg-rose-500/25 text-rose-300 border border-rose-500/30 transition-colors">
                                <i class="fa-solid fa-stop mr-1"></i>Cancel
                            </button>
                        </div>
                    </div>

                    <div class="relative mx-auto max-w-lg aspect-[4/3] rounded-2xl overflow-hidden bg-black border-2 border-slate-700 shadow-2xl">
                        <video id="kioskVideo" autoplay playsinline muted class="w-full h-full object-cover" style="transform: scaleX(-1);"></video>
                        <div class="absolute inset-0 pointer-events-none flex items-center justify-center">
                            <div id="camOvalRing" class="w-48 h-60 rounded-[50%] border-[3px] border-dashed border-indigo-400 shadow-[0_0_0_9999px_rgba(2,6,23,0.48)] transition-colors duration-200"></div>
                        </div>
                        <div class="absolute bottom-3 inset-x-4 pointer-events-none">
                            <div class="bg-slate-950/85 backdrop-blur-md text-white rounded-xl px-4 py-2.5 text-center border border-white/10">
                                <div id="camOverlayPrompt" class="text-sm font-extrabold">Initializing camera...</div>
                                <div id="camOverlaySub" class="text-[11px] text-slate-300 mt-0.5">Look straight at the lens</div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Last Matched Employee Confirmation Card -->
                <div id="matchResultCard" class="hidden rounded-2xl border border-emerald-500/40 bg-emerald-500/10 p-4 space-y-3">
                    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                        <div class="flex items-center gap-3">
                            <img id="resAvatar" src="assets/img/default-avatar.svg" alt="" class="w-12 h-12 rounded-xl object-cover border-2 border-emerald-400/60 bg-slate-800 shrink-0" onerror="this.src='assets/img/default-avatar.svg';" />
                            <div>
                                <div id="resFullName" class="text-base font-extrabold text-white">—</div>
                                <div id="resUsername" class="text-xs text-emerald-200/80">@—</div>
                            </div>
                        </div>
                        <div class="flex items-center gap-2 flex-wrap">
                            <span id="resPunchBadge" class="px-3 py-1 rounded-full text-xs font-extrabold bg-emerald-500 text-slate-950">—</span>
                            <span id="resMatchPct" class="px-2.5 py-1 rounded-full text-xs font-bold mono bg-slate-900 text-emerald-300 border border-emerald-500/40">0%</span>
                        </div>
                    </div>
                    <div class="grid grid-cols-2 sm:grid-cols-4 gap-2 text-xs pt-2 border-t border-emerald-500/20">
                        <div>
                            <div class="text-[10px] uppercase text-slate-400 font-bold">Recorded At</div>
                            <div id="resPunchTime" class="mono font-bold text-white mt-0.5">—</div>
                        </div>
                        <div>
                            <div class="text-[10px] uppercase text-slate-400 font-bold">Time In</div>
                            <div id="resShiftIn" class="mono font-semibold text-slate-200 mt-0.5">—</div>
                        </div>
                        <div>
                            <div class="text-[10px] uppercase text-slate-400 font-bold">Time Out</div>
                            <div id="resShiftOut" class="mono font-semibold text-slate-200 mt-0.5">—</div>
                        </div>
                        <div>
                            <div class="text-[10px] uppercase text-slate-400 font-bold">Worked</div>
                            <div id="resWorked" class="mono font-bold text-indigo-300 mt-0.5">00:00:00</div>
                        </div>
                    </div>
                </div>
            </section>

            <!-- RIGHT: Today's Attendance Feed -->
            <section class="lg:col-span-5 glass-card overflow-hidden">
                <div class="px-5 py-4 border-b border-slate-800 flex items-center justify-between">
                    <div>
                        <h2 class="text-base font-bold text-white">Today's Attendance Feed</h2>
                        <p class="text-xs text-slate-400">Live biometric &amp; shift records for this branch</p>
                    </div>
                    <button type="button" id="refreshFeedBtn"
                        class="px-3 py-1.5 rounded-lg text-xs font-semibold bg-slate-800 hover:bg-slate-700 text-slate-200 border border-slate-700 inline-flex items-center gap-1.5">
                        <i class="fa-solid fa-rotate"></i>
                        <span>Refresh</span>
                    </button>
                </div>

                <div class="overflow-x-auto max-h-[540px] overflow-y-auto">
                    <table class="min-w-full text-left">
                        <thead class="sticky top-0 bg-slate-900/95 text-[11px] font-bold uppercase tracking-wider text-slate-400 border-b border-slate-800">
                            <tr>
                                <th class="px-4 py-3">Employee</th>
                                <th class="px-3 py-3 text-center">In</th>
                                <th class="px-3 py-3 text-center">Out</th>
                                <th class="px-3 py-3 text-center">Worked</th>
                                <th class="px-3 py-3 text-right">Status</th>
                            </tr>
                        </thead>
                        <tbody id="feedTbody" class="divide-y divide-slate-800/80">
                            <tr>
                                <td colspan="5" class="py-12 text-center text-slate-400 text-sm">Loading today's feed...</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>
        </div>
    </main>

    <!-- Supervisor Unlock Modal -->
    <div id="adminLoginModal" class="fixed inset-0 z-50 hidden bg-black/70 backdrop-blur-sm flex items-center justify-center p-4">
        <div class="glass-card max-w-sm w-full overflow-hidden">
            <div class="px-5 py-4 border-b border-slate-800 flex items-center justify-between">
                <div class="flex items-center gap-2">
                    <i class="fa-solid fa-user-shield text-amber-400"></i>
                    <h3 class="text-sm font-bold text-white">Supervisor Sign-In</h3>
                </div>
                <button type="button" id="closeAdminModalBtn" class="text-slate-400 hover:text-white text-lg leading-none px-1">&times;</button>
            </div>
            <form id="adminLoginForm" class="p-5 space-y-3.5">
                <p class="text-xs text-slate-400">Sign in with an Admin or Superadmin account to switch the active kiosk branch.</p>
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
                    Unlock Supervisor Controls
                </button>
            </form>
        </div>
    </div>

    <script src="assets/js/face_kiosk.js?v=20261210_v1"></script>
</body>

</html>
