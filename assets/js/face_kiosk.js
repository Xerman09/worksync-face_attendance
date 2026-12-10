/**
 * WorkSync Continuous Hands-Free Face Attendance Kiosk Engine (/face_attendance)
 *
 * Opens straight into live webcam scanning with zero required button clicks:
 *  - Auto-loads TensorFlow.js face models & hardware getUserMedia camera on page open.
 *  - Continuously monitors for a single live human face.
 *  - On face entry: acquires a single-use server nonce, validates passive anti-spoof + quality +
 *    quick randomized active liveness (`blink_once` or `smile`), extracts 3 consistent 128-D
 *    vectors, matches against encrypted AES-256-GCM branch biometrics, shows confirmation,
 *    pauses briefly for cooldown, and automatically returns to scanning for the next employee.
 */
(function () {
    'use strict';

    const API_URL   = 'api/kiosk.php';
    const MODEL_URL = 'https://cdn.jsdelivr.net/npm/@vladmandic/face-api@1.7.14/model/';

    const VIRTUAL_CAM_PATTERNS = [
        'obs virtual', 'obs-camera', 'obs studio', 'manycam', 'snap camera',
        'splitcam', 'youcam', 'camtwist', 'droidcam', 'iriun', 'epoccam',
        'virtual camera', 'virtual webcam', 'fake video', 'screen capture',
        'xsplit vcam', 'ndi video'
    ];

    let modelsLoaded = false;
    let modelsLoadingPromise = null;

    const ALLOWED_TZS = ['America/Chicago', 'Asia/Manila', 'America/New_York', 'America/Los_Angeles', 'UTC'];
    const TZ_STORAGE_KEY = 'worksync_kiosk_tz';

    function getSavedTz() {
        try {
            const v = localStorage.getItem(TZ_STORAGE_KEY);
            return v && ALLOWED_TZS.includes(v) ? v : '';
        } catch (_) {
            return '';
        }
    }

    function setSavedTz(tz) {
        try {
            if (tz && ALLOWED_TZS.includes(tz)) {
                localStorage.setItem(TZ_STORAGE_KEY, tz);
            }
        } catch (_) {}
    }

    // Clock & metadata
    let serverOffsetMs = 0;
    let currentTzName  = getSavedTz() || 'America/Chicago';
    let currentTzOffsetMin = null;
    let selectedPunchType = 'auto';

    // Camera & loop state
    let mediaStream = null;
    let rafId = null;
    let cameraReady = false;
    let loopRunning = false;
    let submitting = false;
    let cooldownUntilMs = 0;
    let offscreenCanvas = null;
    let offscreenCtx = null;

    // Active challenge session (allocated automatically when a face appears)
    let activeSession = null; // { nonce, challenges, idx, completed, startMs, expiresAtMs }
    let requestingSession = false;

    // Per-scan biometric telemetry
    let baselineEAR = null;
    let baselineMouthRatio = null;
    let blinkState = 'open';
    let blinkCount = 0;
    let holdCounter = 0;
    let frameCount = 0;
    let uniqueFrameCount = 0;
    let lastFrameSig = '';
    let landmarkJitterSamples = [];
    let lastNosePos = null;
    let glareScores = [];
    let qualityScores = [];
    let capturedDescriptors = [];
    let capturingNeutral = false;

    const el = (id) => document.getElementById(id);

    function escapeHtml(s) {
        return String(s ?? '').replace(/[&<>"']/g, m => ({
            '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;'
        }[m]));
    }

    function dist(a, b) {
        return Math.hypot(a.x - b.x, a.y - b.y);
    }

    function computeEAR(eyePts) {
        const v1 = dist(eyePts[1], eyePts[5]);
        const v2 = dist(eyePts[2], eyePts[4]);
        const h  = dist(eyePts[0], eyePts[3]);
        return h > 0 ? (v1 + v2) / (2.0 * h) : 0.3;
    }

    function cosineSimilarity(a, b) {
        let dot = 0, na = 0, nb = 0;
        for (let i = 0; i < a.length; i++) {
            dot += a[i] * b[i];
            na  += a[i] * a[i];
            nb  += b[i] * b[i];
        }
        const d = Math.sqrt(na) * Math.sqrt(nb);
        return d > 1e-12 ? dot / d : 0;
    }

    function averageAndNormalize(vectors) {
        const dim = vectors[0].length;
        const avg = new Array(dim).fill(0);
        for (const v of vectors) {
            for (let i = 0; i < dim; i++) avg[i] += v[i];
        }
        let normSq = 0;
        for (let i = 0; i < dim; i++) {
            avg[i] /= vectors.length;
            normSq += avg[i] * avg[i];
        }
        const norm = Math.sqrt(normSq) || 1;
        return avg.map(x => Number((x / norm).toFixed(7)));
    }

    function isVirtualCamera(label) {
        const l = String(label || '').toLowerCase().trim();
        return l !== '' && VIRTUAL_CAM_PATTERNS.some(p => l.includes(p));
    }

    function playChime(ok = true) {
        try {
            const Ctx = window.AudioContext || window.webkitAudioContext;
            if (!Ctx) return;
            const ctx = new Ctx();
            const now = ctx.currentTime;
            const freqs = ok ? [523.25, 659.25, 783.99] : [260, 210];
            freqs.forEach((f, i) => {
                const osc = ctx.createOscillator();
                const gain = ctx.createGain();
                osc.type = 'sine';
                osc.frequency.setValueAtTime(f, now + i * 0.08);
                gain.gain.setValueAtTime(0.001, now + i * 0.08);
                gain.gain.exponentialRampToValueAtTime(0.11, now + i * 0.08 + 0.02);
                gain.gain.exponentialRampToValueAtTime(0.0001, now + i * 0.08 + 0.22);
                osc.connect(gain);
                gain.connect(ctx.destination);
                osc.start(now + i * 0.08);
                osc.stop(now + i * 0.08 + 0.24);
            });
            setTimeout(() => { try { ctx.close(); } catch (_) {} }, 800);
        } catch (_) {}
    }

    function apiUrl(action) {
        const tz = getSavedTz() || currentTzName;
        const tzParam = tz && ALLOWED_TZS.includes(tz) ? `&tz=${encodeURIComponent(tz)}` : '';
        return `${API_URL}?action=${encodeURIComponent(action)}${tzParam}&_t=${Date.now()}`;
    }

    function getTzShortInfo(dateObj, tzName) {
        const shortLabels = { 'Asia/Manila': 'PHT', 'UTC': 'UTC' };
        let abbr = shortLabels[tzName] || '';
        if (!abbr) {
            try {
                const parts = new Intl.DateTimeFormat('en-US', {
                    timeZone: tzName,
                    timeZoneName: 'short',
                }).formatToParts(dateObj);
                const tzPart = parts.find(p => p.type === 'timeZoneName');
                abbr = tzPart ? tzPart.value : '';
            } catch (_) {}
        }

        let offsetLabel = '';
        if (typeof currentTzOffsetMin === 'number' && !Number.isNaN(currentTzOffsetMin)) {
            const sign = currentTzOffsetMin >= 0 ? '+' : '-';
            const absMin = Math.abs(currentTzOffsetMin);
            const h = Math.floor(absMin / 60);
            const m = absMin % 60;
            offsetLabel = m === 0
                ? `UTC${sign}${h}`
                : `UTC${sign}${String(h).padStart(2, '0')}:${String(m).padStart(2, '0')}`;
        } else {
            try {
                const parts = new Intl.DateTimeFormat('en-US', {
                    timeZone: tzName,
                    timeZoneName: 'shortOffset',
                }).formatToParts(dateObj);
                const tzPart = parts.find(p => p.type === 'timeZoneName');
                if (tzPart && tzPart.value) {
                    offsetLabel = tzPart.value.replace(/^GMT/, 'UTC');
                }
            } catch (_) {}
        }

        if (abbr && offsetLabel && abbr !== offsetLabel && abbr !== 'UTC') {
            return `${abbr} · ${offsetLabel}`;
        }
        return abbr || offsetLabel || tzName;
    }

    function updateClockDisplay() {
        const now = new Date(Date.now() + serverOffsetMs);
        const clockEl = el('kioskClock');
        const dateEl  = el('kioskDate');
        const badgeEl = el('kioskTzBadge');
        if (clockEl) {
            clockEl.textContent = now.toLocaleTimeString('en-US', {
                timeZone: currentTzName,
                hour: '2-digit',
                minute: '2-digit',
                second: '2-digit',
                hour12: true,
            });
        }
        if (dateEl) {
            dateEl.textContent = now.toLocaleDateString('en-US', {
                timeZone: currentTzName,
                weekday: 'short',
                month: 'short',
                day: '2-digit',
                year: 'numeric',
            });
        }
        if (badgeEl) {
            badgeEl.textContent = getTzShortInfo(now, currentTzName);
        }
    }

    function syncTzUi() {
        const tzLbl   = el('tzLabel');
        const kSelect = el('kioskTzSelect');
        const aSelect = el('adminTzSelect');
        if (tzLbl) tzLbl.textContent = currentTzName;
        if (kSelect && ALLOWED_TZS.includes(currentTzName)) kSelect.value = currentTzName;
        if (aSelect && ALLOWED_TZS.includes(currentTzName)) aSelect.value = currentTzName;
        updateClockDisplay();
    }

    function startClockLoop() {
        updateClockDisplay();
        setInterval(updateClockDisplay, 1000);
    }

    function fmtTimeOnly(dtStr) {
        if (!dtStr) return '—';
        const parts = String(dtStr).split(' ');
        if (parts.length !== 2) return dtStr;
        const [hh, mm, ss] = parts[1].split(':').map(Number);
        const ampm = hh >= 12 ? 'PM' : 'AM';
        const h12  = (hh % 12) || 12;
        return `${h12}:${String(mm).padStart(2, '0')}:${String(ss || 0).padStart(2, '0')} ${ampm}`;
    }

    function resetScanTelemetry() {
        activeSession = null;
        baselineEAR = null;
        baselineMouthRatio = null;
        blinkState = 'open';
        blinkCount = 0;
        holdCounter = 0;
        frameCount = 0;
        uniqueFrameCount = 0;
        lastFrameSig = '';
        landmarkJitterSamples = [];
        lastNosePos = null;
        glareScores = [];
        qualityScores = [];
        capturedDescriptors = [];
        capturingNeutral = false;
        if (offscreenCtx && offscreenCanvas) {
            offscreenCtx.clearRect(0, 0, offscreenCanvas.width, offscreenCanvas.height);
        }
    }

    function setOverlay(prompt, sub = '', ok = false) {
        const p = el('camOverlayPrompt');
        const s = el('camOverlaySub');
        const ring = el('camOvalRing');
        const dot = el('statusDot');
        if (p) p.textContent = prompt;
        if (s) s.textContent = sub;
        if (ring) {
            ring.classList.toggle('border-emerald-400', ok);
            ring.classList.toggle('border-2', ok);
            ring.classList.toggle('border-white/45', !ok);
            ring.classList.toggle('border', !ok);
        }
        if (dot) {
            dot.className = ok
                ? 'w-2.5 h-2.5 rounded-full bg-emerald-600 shrink-0'
                : 'w-2.5 h-2.5 rounded-full bg-zinc-300 shrink-0';
        }
    }

    function setFacePill(ok, text) {
        const pill = el('pillFace');
        if (!pill) return;
        pill.className = ok
            ? 'text-[11px] font-semibold text-emerald-700 mono'
            : 'text-[11px] font-medium text-zinc-500 mono';
        pill.textContent = text;
    }

    function setQualityPill(show, ok = false, text = '') {
        if (show && !ok && text) {
            const dot = el('statusDot');
            if (dot) dot.className = 'w-2.5 h-2.5 rounded-full bg-amber-500 shrink-0';
        }
    }

    async function ensureModelsLoaded() {
        if (modelsLoaded) return;
        if (modelsLoadingPromise) return modelsLoadingPromise;
        if (typeof window.faceapi === 'undefined') {
            throw new Error('Face recognition AI library did not load. Check network access.');
        }

        setOverlay('Loading Face Recognition AI...', 'Preparing biometric scanner');
        modelsLoadingPromise = (async () => {
            await Promise.all([
                window.faceapi.nets.tinyFaceDetector.loadFromUri(MODEL_URL),
                window.faceapi.nets.faceLandmark68TinyNet.loadFromUri(MODEL_URL),
                window.faceapi.nets.faceExpressionNet.loadFromUri(MODEL_URL),
                window.faceapi.nets.faceRecognitionNet.loadFromUri(MODEL_URL),
            ]);
            modelsLoaded = true;
        })();

        try {
            await modelsLoadingPromise;
        } catch (err) {
            modelsLoadingPromise = null;
            throw err;
        }
    }

    function analyzeFrameQualityAndPassive(video, box) {
        const vw = video.videoWidth || 640;
        const vh = video.videoHeight || 480;
        if (!offscreenCanvas) {
            offscreenCanvas = document.createElement('canvas');
            offscreenCtx = offscreenCanvas.getContext('2d', { willReadFrequently: true });
        }
        const scale = Math.min(1, 320 / vw);
        const cw = Math.max(160, Math.round(vw * scale));
        const ch = Math.max(120, Math.round(vh * scale));
        if (offscreenCanvas.width !== cw || offscreenCanvas.height !== ch) {
            offscreenCanvas.width = cw;
            offscreenCanvas.height = ch;
        }

        offscreenCtx.drawImage(video, 0, 0, cw, ch);
        const imgData = offscreenCtx.getImageData(0, 0, cw, ch);
        const d = imgData.data;

        let sig = '';
        const step = Math.floor(d.length / 64);
        for (let i = 0; i < d.length; i += Math.max(4, step)) {
            sig += String.fromCharCode(65 + (d[i] >> 4));
        }
        if (sig !== lastFrameSig) {
            uniqueFrameCount++;
            lastFrameSig = sig;
        }

        const fx = Math.max(0, Math.floor(box.x * scale));
        const fy = Math.max(0, Math.floor(box.y * scale));
        const fw = Math.max(16, Math.min(cw - fx, Math.floor(box.width * scale)));
        const fh = Math.max(16, Math.min(ch - fy, Math.floor(box.height * scale)));

        let sumLuma = 0, leftLuma = 0, rightLuma = 0, leftN = 0, rightN = 0;
        let glarePixels = 0, totalPixels = 0, sharpSum = 0, sharpN = 0;
        let eyeLuma = 0, eyeN = 0, cheekLuma = 0, cheekN = 0;

        const midX = fx + (fw >> 1);
        const eyeTopY = fy + Math.floor(fh * 0.22);
        const eyeBotY = fy + Math.floor(fh * 0.45);
        const cheekBotY = fy + Math.floor(fh * 0.72);

        const lumaAt = (x, y) => {
            const idx = (y * cw + x) * 4;
            return 0.299 * d[idx] + 0.587 * d[idx + 1] + 0.114 * d[idx + 2];
        };

        for (let y = fy + 1; y < fy + fh - 1; y += 2) {
            for (let x = fx + 1; x < fx + fw - 1; x += 2) {
                const l = lumaAt(x, y);
                sumLuma += l;
                totalPixels++;
                if (l >= 248) glarePixels++;
                if (x < midX) { leftLuma += l; leftN++; } else { rightLuma += l; rightN++; }
                if (y >= eyeTopY && y <= eyeBotY) { eyeLuma += l; eyeN++; }
                else if (y > eyeBotY && y <= cheekBotY) { cheekLuma += l; cheekN++; }
                sharpSum += Math.abs(4 * l - lumaAt(x - 1, y) - lumaAt(x + 1, y) - lumaAt(x, y - 1) - lumaAt(x, y + 1));
                sharpN++;
            }
        }

        offscreenCtx.clearRect(0, 0, cw, ch);

        const meanLuma   = totalPixels ? sumLuma / totalPixels : 0;
        const shadowDiff = (leftN && rightN) ? Math.abs((leftLuma / leftN) - (rightLuma / rightN)) : 0;
        const glareRatio = totalPixels ? glarePixels / totalPixels : 0;
        const sharpness  = sharpN ? sharpSum / sharpN : 0;
        const eyeMean    = eyeN ? eyeLuma / eyeN : meanLuma;
        const cheekMean  = cheekN ? cheekLuma / cheekN : meanLuma;

        const lightingOk = meanLuma >= 45 && meanLuma <= 230 && shadowDiff <= 78;
        const sharpnessOk = sharpness >= 7.0;
        const glareOk = glareRatio <= 0.15;
        const sunglassesSuspected = (eyeMean < 38 && cheekMean > 75 && (eyeMean / Math.max(1, cheekMean)) < 0.44);

        const lumaScore = 1 - Math.min(1, Math.abs(meanLuma - 135) / 115);
        const shadowScore = 1 - Math.min(1, shadowDiff / 95);
        const sharpScore = Math.min(1, sharpness / 22);
        const qualityScore = Math.max(0, Math.min(1, (lumaScore * 0.4) + (shadowScore * 0.3) + (sharpScore * 0.3)));
        const glareScore = Math.max(0, Math.min(1, 1 - (glareRatio / 0.18)));

        return { lightingOk, sharpnessOk, glareOk, sunglassesSuspected, qualityScore, glareScore };
    }

    function computePassiveScore() {
        const avgGlare = glareScores.length ? glareScores.reduce((a, b) => a + b, 0) / glareScores.length : 0.7;
        let microScore = 0.65;
        if (landmarkJitterSamples.length >= 4) {
            const mean = landmarkJitterSamples.reduce((a, b) => a + b, 0) / landmarkJitterSamples.length;
            microScore = mean < 0.12 ? 0.25 : (mean > 45 ? 0.55 : Math.min(1.0, 0.65 + Math.min(0.35, mean / 10)));
        }
        const uniqRatio = frameCount > 0 ? Math.min(1, uniqueFrameCount / frameCount) : 0;
        return Math.max(0, Math.min(1, (avgGlare * 0.35) + (microScore * 0.35) + (uniqRatio * 0.30)));
    }

    function setSelectedPunchMode(mode) {
        selectedPunchType = mode || 'auto';
        document.querySelectorAll('#punchModeStrip .mode-pill').forEach(btn => {
            btn.classList.toggle('active', btn.dataset.punch === selectedPunchType);
        });
    }

    function showKioskOverlayResult(isSuccess, opts) {
        const ov = el('kioskResultOverlay');
        if (!ov) return;

        const iconWrap  = el('resStatusIconWrap');
        const iconEl    = el('resStatusIcon');
        const badge     = el('resPunchBadge');
        const avatar    = el('resAvatar');
        const noticeBox = el('resNoticeBox');
        const noticeTxt = el('resNoticeText');

        if (isSuccess && opts.limitReached) {
            avatar.src = opts.avatarUrl || 'assets/img/default-avatar.svg';
            avatar.className = 'w-16 h-16 rounded-xl object-cover border border-amber-300 bg-zinc-100';
            iconWrap.className = 'absolute -bottom-1.5 -right-1.5 w-6 h-6 rounded-full bg-amber-500 text-white flex items-center justify-center border-2 border-white';
            iconEl.className   = 'fa-solid fa-calendar-check text-[10px]';
            badge.className    = 'text-[11px] font-bold uppercase tracking-wider text-amber-700';
            badge.textContent  = opts.badgeText || 'Already Done for Today';
        } else if (isSuccess) {
            avatar.src = opts.avatarUrl || 'assets/img/default-avatar.svg';
            avatar.className = 'w-16 h-16 rounded-xl object-cover border border-zinc-200 bg-zinc-100';
            iconWrap.className = 'absolute -bottom-1.5 -right-1.5 w-6 h-6 rounded-full bg-emerald-600 text-white flex items-center justify-center border-2 border-white';
            iconEl.className   = 'fa-solid fa-check text-[10px]';
            badge.className    = 'text-[11px] font-bold uppercase tracking-wider text-emerald-700';
            badge.textContent  = opts.badgeText || 'Verified';
        } else {
            avatar.src = 'assets/img/default-avatar.svg';
            avatar.className = 'w-16 h-16 rounded-xl object-cover border border-rose-200 bg-rose-50';
            iconWrap.className = 'absolute -bottom-1.5 -right-1.5 w-6 h-6 rounded-full bg-rose-600 text-white flex items-center justify-center border-2 border-white';
            iconEl.className   = 'fa-solid fa-xmark text-[10px]';
            badge.className    = 'text-[11px] font-bold uppercase tracking-wider text-rose-700';
            badge.textContent  = 'Not Recognized';
        }

        if (noticeBox && noticeTxt) {
            if (opts.noticeMessage) {
                noticeTxt.textContent = opts.noticeMessage;
                noticeBox.classList.remove('hidden');
            } else {
                noticeTxt.textContent = '';
                noticeBox.classList.add('hidden');
            }
        }

        el('resFullName').textContent = opts.title || '—';
        el('resSubLine').textContent  = opts.subtitle || '';
        el('resTimeIn').textContent   = opts.timeInText || '—';
        el('resBreakIn').textContent  = opts.breakInText || '—';
        el('resBreakOut').textContent = opts.breakOutText || '—';
        el('resTimeOut').textContent  = opts.timeOutText || '—';
        el('resWorked').textContent   = opts.workedText || '00:00:00';
        el('resMatchPct').textContent = opts.confidenceText || '—';

        ov.classList.remove('hidden');

        // Hold confirmation smoothly on screen, then reset to Auto standby capture
        cooldownUntilMs = performance.now() + (isSuccess ? 4200 : 3000);
        setTimeout(() => {
            ov.classList.add('hidden');
            setSelectedPunchMode('auto');
            resetScanTelemetry();
        }, isSuccess ? 3800 : 2700);
    }

    async function allocateChallengeSession() {
        if (requestingSession) return;
        requestingSession = true;
        try {
            const res = await fetch(apiUrl('challenge'), {
                method: 'POST',
                credentials: 'same-origin',
            });
            const json = await res.json();
            if (!json.success) {
                throw new Error(json.error || 'Could not start scan session.');
            }
            const nowMs = performance.now();
            activeSession = {
                nonce: json.data.nonce,
                challenges: json.data.challenges || [],
                idx: 0,
                completed: [],
                startMs: nowMs,
                expiresAtMs: nowMs + ((json.data.ttl_sec || 60) * 1000),
            };
        } catch (err) {
            setOverlay('Hold on...', err.message || 'Retrying security token', false);
            cooldownUntilMs = performance.now() + 2000;
        } finally {
            requestingSession = false;
        }
    }

    async function submitCapturedFace(video) {
        if (submitting || !activeSession) return;
        submitting = true;

        try {
            let minSim = 1.0;
            for (let i = 0; i < capturedDescriptors.length; i++) {
                for (let j = i + 1; j < capturedDescriptors.length; j++) {
                    const s = cosineSimilarity(capturedDescriptors[i], capturedDescriptors[j]);
                    if (s < minSim) minSim = s;
                }
            }

            const finalEmbedding = averageAndNormalize(capturedDescriptors);
            const track = mediaStream ? mediaStream.getVideoTracks()[0] : null;
            const settings = track && track.getSettings ? track.getSettings() : {};
            const streamMeta = {
                label: track ? (track.label || '') : '',
                width: video.videoWidth || settings.width || 0,
                height: video.videoHeight || settings.height || 0,
                frame_rate: Number(settings.frameRate || 30),
            };

            const avgQuality   = qualityScores.length ? qualityScores.reduce((a, b) => a + b, 0) / qualityScores.length : 0.7;
            const passiveScore = computePassiveScore();
            const uniqueRatio  = frameCount > 0 ? (uniqueFrameCount / frameCount) : 0;
            const durationMs   = Math.round(performance.now() - activeSession.startMs);

            setOverlay('Verifying Identity...', 'Matching encrypted face vector', true);

            const res = await fetch(apiUrl('verify_and_punch'), {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    nonce: activeSession.nonce,
                    punch_type: selectedPunchType,
                    embedding: finalEmbedding,
                    stream_meta: streamMeta,
                    liveness: {
                        completed_challenges: activeSession.completed,
                        duration_ms: durationMs,
                        frame_count: frameCount,
                        unique_frame_ratio: Number(uniqueRatio.toFixed(4)),
                        passive_score: Number(passiveScore.toFixed(4)),
                        quality_score: Number(avgQuality.toFixed(4)),
                        embedding_consistency: Number(minSim.toFixed(4)),
                    },
                }),
            });

            const json = await res.json();
            if (!json.success) {
                throw new Error(json.error || 'Face verification failed.');
            }

            const d = json.data;
            const emp = d.employee || {};
            const rec = d.record || {};
            const simPct = ((Number(d.similarity) || 0) * 100).toFixed(1) + '%';

            playChime(true);
            showKioskOverlayResult(true, {
                avatarUrl: emp.avatar_url,
                badgeText: d.punch_label || 'Checked',
                limitReached: !!d.limit_reached,
                noticeMessage: d.limit_message || '',
                title: emp.full_name || emp.username || 'Employee',
                subtitle: '@' + (emp.username || '') + (emp.dept_name ? ` · ${emp.dept_name}` : ''),
                timeInText: fmtTimeOnly(rec.time_in),
                breakInText: fmtTimeOnly(rec.break_in),
                breakOutText: fmtTimeOnly(rec.break_out),
                timeOutText: fmtTimeOnly(rec.time_out),
                workedText: rec.worked_hms || '00:00:00',
                confidenceText: simPct,
            });
        } catch (err) {
            playChime(false);
            showKioskOverlayResult(false, {
                title: 'Verification Failed',
                subtitle: err.message || 'Please look straight at the camera in even light.',
                timeInText: '—',
                breakInText: '—',
                breakOutText: '—',
                timeOutText: '—',
                workedText: '—',
                confidenceText: 'Rejected',
            });
        } finally {
            submitting = false;
        }
    }

    async function continuousDetectionLoop() {
        if (!loopRunning) return;

        const video = el('kioskVideo');
        if (!cameraReady || !video || video.readyState < 2 || submitting || performance.now() < cooldownUntilMs) {
            rafId = requestAnimationFrame(continuousDetectionLoop);
            return;
        }

        try {
            const opts = new window.faceapi.TinyFaceDetectorOptions({ inputSize: 320, scoreThreshold: 0.5 });
            const dets = await window.faceapi
                .detectAllFaces(video, opts)
                .withFaceLandmarks(true)
                .withFaceExpressions();

            if (!dets || dets.length === 0) {
                setFacePill(false, 'Waiting for Face');
                setQualityPill(false);
                setOverlay('Step in front of the camera', 'Attendance checks automatically once your face is detected', false);
                if (activeSession) {
                    resetScanTelemetry();
                }
                rafId = requestAnimationFrame(continuousDetectionLoop);
                return;
            }

            if (dets.length > 1) {
                setFacePill(false, `${dets.length} Faces`);
                setQualityPill(false);
                setOverlay('One person at a time', 'Please make sure only one face is in the frame', false);
                rafId = requestAnimationFrame(continuousDetectionLoop);
                return;
            }

            const det = dets[0];
            const box = det.detection.box;
            const pts = det.landmarks.positions;
            const vw  = video.videoWidth || 640;

            if (box.width < 105 || (box.width / vw) < 0.16) {
                setFacePill(false, 'Too Far');
                setQualityPill(false);
                setOverlay('Move slightly closer', 'Center your face inside the oval guide', false);
                rafId = requestAnimationFrame(continuousDetectionLoop);
                return;
            }

            // Ensure a live challenge session exists now that a single face is in view
            if (!activeSession || performance.now() >= activeSession.expiresAtMs) {
                setFacePill(true, 'Face Detected');
                if (!requestingSession) {
                    resetScanTelemetry();
                    allocateChallengeSession();
                }
                rafId = requestAnimationFrame(continuousDetectionLoop);
                return;
            }

            setFacePill(true, '1 Face Locked');
            frameCount++;

            const qm = analyzeFrameQualityAndPassive(video, box);
            glareScores.push(qm.glareScore);
            qualityScores.push(qm.qualityScore);

            if (qm.sunglassesSuspected) {
                setQualityPill(true, false, 'Remove Eyewear');
                setOverlay('Remove sunglasses', 'Both eyes must be visible', false);
                rafId = requestAnimationFrame(continuousDetectionLoop);
                return;
            }
            if (!qm.lightingOk) {
                setQualityPill(true, false, 'Adjust Lighting');
                setOverlay('Move to even lighting', 'Avoid heavy shadows or backlight', false);
                rafId = requestAnimationFrame(continuousDetectionLoop);
                return;
            }
            if (!qm.sharpnessOk) {
                setQualityPill(true, false, 'Hold Still');
                setOverlay('Hold still briefly', 'Focusing face details...', false);
                rafId = requestAnimationFrame(continuousDetectionLoop);
                return;
            }

            setQualityPill(true, true, 'Good Light');

            const nose = pts[30];
            if (lastNosePos) landmarkJitterSamples.push(dist(nose, lastNosePos));
            lastNosePos = { x: nose.x, y: nose.y };

            const ear = (computeEAR(pts.slice(36, 42)) + computeEAR(pts.slice(42, 48))) / 2.0;
            const eyeMidX = (pts[36].x + pts[45].x) / 2.0;
            const eyeDist = Math.max(1, dist(pts[36], pts[45]));
            const yaw = (nose.x - eyeMidX) / eyeDist;
            const mouthRatio = dist(pts[48], pts[54]) / Math.max(1, dist(pts[2], pts[14]));

            if (baselineEAR === null && Math.abs(yaw) < 0.14) {
                baselineEAR = ear;
                baselineMouthRatio = mouthRatio;
            } else if (baselineEAR !== null && ear > baselineEAR * 0.92 && Math.abs(yaw) < 0.12) {
                baselineEAR = baselineEAR * 0.9 + ear * 0.1;
            }

            // Step 1: Active Liveness Challenge
            if (!capturingNeutral && activeSession.idx < activeSession.challenges.length) {
                const ch = activeSession.challenges[activeSession.idx];
                let passed = false;

                if (ch.code === 'blink_once') {
                    const closeThresh = Math.min(0.245, (baselineEAR || 0.29) * 0.80);
                    const openThresh  = Math.min(0.275, (baselineEAR || 0.29) * 0.88);
                    if (blinkState === 'open' && ear < closeThresh) {
                        blinkState = 'closed';
                    } else if (blinkState === 'closed' && ear > openThresh) {
                        blinkState = 'open';
                        blinkCount++;
                    }
                    setOverlay(ch.label, 'Quick liveness check', blinkCount > 0);
                    if (blinkCount >= 1) passed = true;
                } else if (ch.code === 'smile') {
                    const happy = det.expressions ? (det.expressions.happy || 0) : 0;
                    const smiling = happy >= 0.50 || (baselineMouthRatio && mouthRatio >= baselineMouthRatio * 1.12);
                    setOverlay(ch.label, smiling ? 'Smile detected! Hold...' : 'Quick liveness check', smiling);
                    if (smiling) {
                        holdCounter++;
                        if (holdCounter >= 2) passed = true;
                    } else {
                        holdCounter = 0;
                    }
                }

                if (passed) {
                    activeSession.completed.push({
                        code: ch.code,
                        completed_at_ms: Math.round(performance.now() - activeSession.startMs),
                    });
                    activeSession.idx++;
                    blinkCount = 0;
                    blinkState = 'open';
                    holdCounter = 0;
                    if (activeSession.idx >= activeSession.challenges.length) {
                        capturingNeutral = true;
                    }
                }
            }
            // Step 2: Capture 3 neutral 128-D descriptors & verify
            else if (capturingNeutral) {
                if (Math.abs(yaw) > 0.20) {
                    setOverlay('Look straight at the camera', 'Center your face', false);
                } else {
                    setOverlay('Capturing Face...', `Reading biometric vector (${capturedDescriptors.length + 1}/3)`, true);
                    const fullDet = await window.faceapi
                        .detectSingleFace(video, opts)
                        .withFaceLandmarks(true)
                        .withFaceDescriptor();

                    if (fullDet && fullDet.descriptor && fullDet.descriptor.length === 128) {
                        capturedDescriptors.push(Array.from(fullDet.descriptor));
                        if (capturedDescriptors.length >= 3) {
                            await submitCapturedFace(video);
                        }
                    }
                }
            }
        } catch (err) {
            console.warn('Kiosk detection warning:', err);
        }

        if (loopRunning) {
            rafId = requestAnimationFrame(continuousDetectionLoop);
        }
    }

    async function startKioskCamera() {
        const fallbackEl = el('cameraFallbackOverlay');
        const fallbackMsg = el('cameraFallbackMsg');
        if (fallbackEl) fallbackEl.classList.add('hidden');

        try {
            if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
                throw new Error('Webcam access requires HTTPS or localhost.');
            }

            await ensureModelsLoaded();

            setOverlay('Opening Kiosk Camera...', 'Starting continuous face capture');
            if (mediaStream) {
                mediaStream.getTracks().forEach(t => { try { t.stop(); } catch (_) {} });
            }

            mediaStream = await navigator.mediaDevices.getUserMedia({
                video: { facingMode: 'user', width: { ideal: 640, min: 320 }, height: { ideal: 480, min: 240 }, frameRate: { ideal: 30, min: 15 } },
                audio: false,
            });

            const track = mediaStream.getVideoTracks()[0];
            if (track && isVirtualCamera(track.label)) {
                mediaStream.getTracks().forEach(t => t.stop());
                mediaStream = null;
                throw new Error(`Virtual camera blocked ("${track.label}"). Connect a real webcam.`);
            }

            const video = el('kioskVideo');
            video.srcObject = mediaStream;
            await video.play();

            cameraReady = true;
            setFacePill(false, 'Waiting for Face');
            setOverlay('Step in front of the camera', 'Attendance checks automatically once your face is detected');

            if (!loopRunning) {
                loopRunning = true;
                rafId = requestAnimationFrame(continuousDetectionLoop);
            }
        } catch (err) {
            cameraReady = false;
            setFacePill(false, 'Camera Offline');
            if (fallbackMsg) fallbackMsg.textContent = err.message || 'Unable to start webcam.';
            if (fallbackEl) fallbackEl.classList.remove('hidden');
        }
    }

    async function loadBootstrap() {
        try {
            const res = await fetch(apiUrl('bootstrap'), {
                credentials: 'same-origin',
                cache: 'no-store',
            });
            const json = await res.json();
            if (!json.success) return;

            const d = json.data;
            currentTzName      = d.tz_name || currentTzName || 'America/Chicago';
            currentTzOffsetMin = typeof d.tz_offset === 'number' ? d.tz_offset : null;
            serverOffsetMs     = (Number(d.server_time || 0) * 1000) - Date.now();

            el('branchNameLabel').textContent = d.branch ? d.branch.name : 'WorkSync Kiosk';
            const enr = d.stats ? Number(d.stats.enrolled_faces || 0) : 0;
            el('enrolledLabel').textContent = `${enr} registered`;

            syncTzUi();

            const admForm   = el('adminLoginForm');
            const brPanel   = el('adminBranchPanel');
            const brSelect  = el('adminBranchSelect');

            if (d.is_admin && Array.isArray(d.branches) && d.branches.length) {
                admForm.classList.add('hidden');
                brPanel.classList.remove('hidden');
                brSelect.innerHTML = d.branches.map(b =>
                    `<option value="${b.acc_no}" ${Number(b.acc_no) === Number(d.branch.acc_no) ? 'selected' : ''}>${escapeHtml(b.name)} (#${b.acc_no})</option>`
                ).join('');
            } else {
                admForm.classList.remove('hidden');
                brPanel.classList.add('hidden');
            }
        } catch (_) {}
    }

    function bindEvents() {
        document.querySelectorAll('#punchModeStrip .mode-pill').forEach(btn => {
            btn.addEventListener('click', () => {
                setSelectedPunchMode(btn.dataset.punch || 'auto');
            });
        });

        const retryBtn = el('retryCameraBtn');
        if (retryBtn) retryBtn.addEventListener('click', startKioskCamera);

        const gearBtn  = el('supervisorTriggerBtn');
        const supModal = el('supervisorModal');
        const closeSup = el('closeSupModalBtn');
        const admForm  = el('adminLoginForm');
        const brSelect = el('adminBranchSelect');
        const tzSelect = el('adminTzSelect');

        if (gearBtn && supModal) {
            gearBtn.addEventListener('click', () => supModal.classList.remove('hidden'));
        }
        if (closeSup && supModal) {
            closeSup.addEventListener('click', () => supModal.classList.add('hidden'));
        }
        if (supModal) {
            supModal.addEventListener('click', (e) => {
                if (e.target === supModal) supModal.classList.add('hidden');
            });
        }
        if (admForm) {
            admForm.addEventListener('submit', async (e) => {
                e.preventDefault();
                const errEl = el('admLoginErr');
                errEl.classList.add('hidden');
                try {
                    const res = await fetch(`${API_URL}?action=admin_login`, {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({
                            username: el('admUser').value.trim(),
                            password: el('admPass').value,
                        }),
                    });
                    const json = await res.json();
                    if (!json.success) throw new Error(json.error || 'Invalid credentials.');
                    el('admPass').value = '';
                    await loadBootstrap();
                } catch (err) {
                    errEl.textContent = err.message;
                    errEl.classList.remove('hidden');
                }
            });
        }
        if (brSelect) {
            brSelect.addEventListener('change', async () => {
                const res = await fetch(`${API_URL}?action=select_branch`, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ branch_id: Number(brSelect.value) }),
                });
                const json = await res.json();
                if (json.success) {
                    await loadBootstrap();
                    supModal.classList.add('hidden');
                }
            });
        }
        if (tzSelect) {
            tzSelect.addEventListener('change', async () => {
                const chosenTz = tzSelect.value;
                const res = await fetch(`${API_URL}?action=select_tz`, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ tz: chosenTz }),
                });
                const json = await res.json();
                if (json.success) {
                    currentTzName = chosenTz;
                    currentTzOffsetMin = null;
                    setSavedTz(chosenTz);
                    syncTzUi();
                    await loadBootstrap();
                    supModal.classList.add('hidden');
                }
            });
        }

        const kioskTzSelect = el('kioskTzSelect');
        if (kioskTzSelect) {
            kioskTzSelect.addEventListener('change', async () => {
                const chosenTz = kioskTzSelect.value;
                if (!ALLOWED_TZS.includes(chosenTz)) return;
                currentTzName = chosenTz;
                currentTzOffsetMin = null;
                setSavedTz(chosenTz);
                syncTzUi();
                await loadBootstrap();
            });
        }
    }

    (async function init() {
        bindEvents();
        syncTzUi();
        await loadBootstrap();
        startClockLoop();
        await startKioskCamera();
        setInterval(loadBootstrap, 60000);
    })();
})();
