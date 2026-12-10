/**
 * WorkSync Face Attendance Terminal Engine (/face_attendance)
 *
 * Security & Privacy guarantees:
 *  - All AI landmark, liveness, quality, and 128-D ResNet-34 descriptor extraction runs in the browser.
 *  - Zero raw camera frames or images ever leave the browser or touch disk.
 *  - Enforces server-issued single-use 60s nonces + randomized active liveness + passive anti-spoof checks.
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

    // Server clock offset
    let serverOffsetMs = 0;
    let currentTzName  = 'America/Chicago';

    // Selected punch mode: 'auto' | 'time_in' | 'break_in' | 'break_out' | 'time_out'
    let selectedPunchType = 'auto';

    // Camera / scan state
    let mediaStream = null;
    let rafId = null;
    let scanning = false;
    let submitting = false;
    let offscreenCanvas = null;
    let offscreenCtx = null;

    // Active liveness & telemetry
    let sessionNonce = '';
    let sessionChallenges = [];
    let currentChallengeIdx = 0;
    let completedChallenges = [];
    let sessionStartMs = 0;
    let sessionDeadlineMs = 0;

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
    let yawSamples = [];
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

    function startClockLoop() {
        const update = () => {
            const now = new Date(Date.now() + serverOffsetMs);
            const clockEl = el('kioskClock');
            const dateEl  = el('kioskDate');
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
                    weekday: 'long',
                    month: 'short',
                    day: '2-digit',
                    year: 'numeric',
                });
            }
        };
        update();
        setInterval(update, 1000);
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

    function setBanner(msg, level = 'info') {
        const box = el('scanBanner');
        const txt = el('scanBannerText');
        const ico = el('scanBannerIcon');
        if (!box || !txt) return;

        box.className = 'p-3.5 rounded-xl border text-xs sm:text-sm font-medium flex items-center gap-2.5 transition-colors';
        if (level === 'success') {
            box.classList.add('bg-emerald-500/15', 'border-emerald-500/40', 'text-emerald-200');
            if (ico) ico.className = 'fa-solid fa-circle-check text-emerald-400 shrink-0';
        } else if (level === 'error') {
            box.classList.add('bg-rose-500/15', 'border-rose-500/40', 'text-rose-200');
            if (ico) ico.className = 'fa-solid fa-triangle-exclamation text-rose-400 shrink-0';
        } else if (level === 'active') {
            box.classList.add('bg-indigo-500/15', 'border-indigo-400/40', 'text-indigo-100');
            if (ico) ico.className = 'fa-solid fa-shield-halved text-indigo-400 shrink-0';
        } else {
            box.classList.add('bg-slate-800/70', 'border-slate-700', 'text-slate-300');
            if (ico) ico.className = 'fa-solid fa-circle-info text-slate-400 shrink-0';
        }
        txt.textContent = msg;
    }

    function setOverlay(prompt, sub = '', ok = false) {
        const p = el('camOverlayPrompt');
        const s = el('camOverlaySub');
        const ring = el('camOvalRing');
        if (p) p.textContent = prompt;
        if (s) s.textContent = sub;
        if (ring) {
            ring.classList.toggle('border-emerald-400', ok);
            ring.classList.toggle('border-indigo-400', !ok);
        }
    }

    function updateCheckPill(id, ok, label) {
        const node = el(id);
        if (!node) return;
        node.className = ok
            ? 'inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full text-[11px] font-bold bg-emerald-500/20 text-emerald-300 border border-emerald-500/40'
            : 'inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full text-[11px] font-semibold bg-amber-500/15 text-amber-300 border border-amber-500/30';
        node.innerHTML = `<i class="fa-solid ${ok ? 'fa-check' : 'fa-circle-exclamation'} text-[9px]"></i> ${escapeHtml(label)}`;
    }

    async function ensureModelsLoaded() {
        if (modelsLoaded) return;
        if (modelsLoadingPromise) return modelsLoadingPromise;
        if (typeof window.faceapi === 'undefined') {
            throw new Error('Face recognition AI library did not load. Check network access.');
        }

        setBanner('Loading biometric neural models (first scan only)...', 'active');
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
            throw new Error('Failed to load AI models: ' + (err.message || err));
        }
    }

    function stopCameraAndPurge() {
        scanning = false;
        if (rafId) {
            cancelAnimationFrame(rafId);
            rafId = null;
        }
        if (mediaStream) {
            mediaStream.getTracks().forEach(t => {
                try { t.stop(); } catch (_) {}
            });
            mediaStream = null;
        }
        const video = el('kioskVideo');
        if (video) {
            try { video.pause(); } catch (_) {}
            video.srcObject = null;
        }
        if (offscreenCtx && offscreenCanvas) {
            offscreenCtx.clearRect(0, 0, offscreenCanvas.width, offscreenCanvas.height);
        }
        capturedDescriptors = [];
        const activeView = el('cameraActiveWrap');
        const idleView   = el('cameraIdleWrap');
        if (activeView) activeView.classList.add('hidden');
        if (idleView)   idleView.classList.remove('hidden');
        const startBtn = el('startScanBtn');
        if (startBtn) startBtn.disabled = false;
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

    function showPunchSuccessCard(data) {
        const card = el('matchResultCard');
        if (!card) return;
        const simPct = ((Number(data.similarity) || 0) * 100).toFixed(1);
        const emp = data.employee || {};
        const rec = data.record || {};

        el('resAvatar').src = emp.avatar_url || 'assets/img/default-avatar.svg';
        el('resFullName').textContent = emp.full_name || emp.username || 'Employee';
        el('resUsername').textContent = '@' + (emp.username || '') + (emp.dept_name ? ` · ${emp.dept_name}` : '');
        el('resPunchBadge').textContent = data.punch_label || 'Verified';
        el('resPunchTime').textContent  = fmtTimeOnly(data.punch_time);
        el('resMatchPct').textContent   = `${simPct}% match`;
        el('resShiftIn').textContent    = fmtTimeOnly(rec.time_in);
        el('resShiftOut').textContent   = fmtTimeOnly(rec.time_out);
        el('resWorked').textContent     = rec.worked_hms || '00:00:00';

        card.classList.remove('hidden');
    }

    async function submitVerifyAndPunch(video) {
        if (submitting) return;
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

            const avgQuality = qualityScores.length ? qualityScores.reduce((a, b) => a + b, 0) / qualityScores.length : 0.7;
            const passiveScore = computePassiveScore();
            const uniqueRatio  = frameCount > 0 ? (uniqueFrameCount / frameCount) : 0;
            const durationMs   = Math.round(performance.now() - sessionStartMs);

            stopCameraAndPurge();
            setBanner('Matching encrypted 128-D face vector against branch directory...', 'active');

            const res = await fetch(`${API_URL}?action=verify_and_punch&_t=${Date.now()}`, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    nonce: sessionNonce,
                    punch_type: selectedPunchType,
                    embedding: finalEmbedding,
                    stream_meta: streamMeta,
                    liveness: {
                        completed_challenges: completedChallenges,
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
                throw new Error(json.error || 'Verification failed.');
            }

            playChime(true);
            showPunchSuccessCard(json.data);
            renderStatsAndFeed(json.data.stats, json.data.feed);
            setBanner(`${json.data.punch_label} recorded for ${json.data.employee.full_name}!`, 'success');
        } catch (err) {
            playChime(false);
            stopCameraAndPurge();
            setBanner(err.message || 'Face verification failed.', 'error');
        } finally {
            submitting = false;
        }
    }

    async function detectionLoop() {
        if (!scanning) return;

        const video = el('kioskVideo');
        if (!video || video.readyState < 2) {
            rafId = requestAnimationFrame(detectionLoop);
            return;
        }

        const remSec = Math.max(0, Math.ceil((sessionDeadlineMs - performance.now()) / 1000));
        const timerEl = el('scanTimerPill');
        if (timerEl) timerEl.textContent = `${remSec}s`;
        if (remSec <= 0) {
            stopCameraAndPurge();
            setBanner('Scan timed out (60s). Tap Start Face Scan to try again.', 'error');
            return;
        }

        try {
            const opts = new window.faceapi.TinyFaceDetectorOptions({ inputSize: 320, scoreThreshold: 0.5 });
            const dets = await window.faceapi
                .detectAllFaces(video, opts)
                .withFaceLandmarks(true)
                .withFaceExpressions();

            frameCount++;

            if (!dets || dets.length === 0) {
                updateCheckPill('pillFace', false, 'No Face');
                setOverlay('Position your face inside the oval', 'Look straight at the camera', false);
                rafId = requestAnimationFrame(detectionLoop);
                return;
            }
            if (dets.length > 1) {
                updateCheckPill('pillFace', false, `${dets.length} Faces`);
                setOverlay('One person at a time', 'Multiple faces detected in view', false);
                rafId = requestAnimationFrame(detectionLoop);
                return;
            }

            updateCheckPill('pillFace', true, '1 Face');
            const det = dets[0];
            const box = det.detection.box;
            const pts = det.landmarks.positions;
            const vw  = video.videoWidth || 640;

            if (box.width < 105 || (box.width / vw) < 0.16) {
                updateCheckPill('pillLight', false, 'Move Closer');
                setOverlay('Step slightly closer', 'Fill the oval frame with your face', false);
                rafId = requestAnimationFrame(detectionLoop);
                return;
            }

            const qm = analyzeFrameQualityAndPassive(video, box);
            glareScores.push(qm.glareScore);
            qualityScores.push(qm.qualityScore);

            updateCheckPill('pillLight', qm.lightingOk && qm.glareOk, qm.lightingOk ? (qm.glareOk ? 'Light OK' : 'Glare') : 'Dark / Shadow');
            updateCheckPill('pillClarity', qm.sharpnessOk && !qm.sunglassesSuspected, qm.sunglassesSuspected ? 'No Sunglasses' : (qm.sharpnessOk ? 'Sharp' : 'Hold Still'));

            if (qm.sunglassesSuspected) {
                setOverlay('Remove sunglasses / tinted eyewear', 'Eyes must be visible for liveness', false);
                rafId = requestAnimationFrame(detectionLoop);
                return;
            }
            if (!qm.lightingOk) {
                setOverlay('Improve lighting', 'Face an even light source', false);
                rafId = requestAnimationFrame(detectionLoop);
                return;
            }
            if (!qm.sharpnessOk) {
                setOverlay('Hold steady', 'Frame is too blurry', false);
                rafId = requestAnimationFrame(detectionLoop);
                return;
            }

            const nose = pts[30];
            if (lastNosePos) landmarkJitterSamples.push(dist(nose, lastNosePos));
            lastNosePos = { x: nose.x, y: nose.y };

            const ear = (computeEAR(pts.slice(36, 42)) + computeEAR(pts.slice(42, 48))) / 2.0;
            const eyeMidX = (pts[36].x + pts[45].x) / 2.0;
            const eyeDist = Math.max(1, dist(pts[36], pts[45]));
            const yaw = (nose.x - eyeMidX) / eyeDist;
            yawSamples.push(yaw);

            const mouthRatio = dist(pts[48], pts[54]) / Math.max(1, dist(pts[2], pts[14]));

            if (baselineEAR === null && Math.abs(yaw) < 0.14) {
                baselineEAR = ear;
                baselineMouthRatio = mouthRatio;
            } else if (baselineEAR !== null && ear > baselineEAR * 0.92 && Math.abs(yaw) < 0.12) {
                baselineEAR = baselineEAR * 0.9 + ear * 0.1;
            }

            if (!capturingNeutral && currentChallengeIdx < sessionChallenges.length) {
                const ch = sessionChallenges[currentChallengeIdx];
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
                    completedChallenges.push({
                        code: ch.code,
                        completed_at_ms: Math.round(performance.now() - sessionStartMs),
                    });
                    currentChallengeIdx++;
                    blinkCount = 0;
                    blinkState = 'open';
                    holdCounter = 0;
                    if (currentChallengeIdx >= sessionChallenges.length) {
                        capturingNeutral = true;
                    }
                }
            } else if (capturingNeutral) {
                if (Math.abs(yaw) > 0.20) {
                    setOverlay('Look straight ahead', 'Center your face to match', false);
                } else {
                    setOverlay('Liveness Verified — Matching Face...', `Capturing vector ${capturedDescriptors.length + 1} / 3`, true);
                    const fullDet = await window.faceapi
                        .detectSingleFace(video, opts)
                        .withFaceLandmarks(true)
                        .withFaceDescriptor();
                    if (fullDet && fullDet.descriptor && fullDet.descriptor.length === 128) {
                        capturedDescriptors.push(Array.from(fullDet.descriptor));
                        if (capturedDescriptors.length >= 3) {
                            await submitVerifyAndPunch(video);
                            return;
                        }
                    }
                }
            }
        } catch (err) {
            console.warn('Kiosk loop warning:', err);
        }

        if (scanning) {
            rafId = requestAnimationFrame(detectionLoop);
        }
    }

    async function startFaceScan() {
        const startBtn = el('startScanBtn');
        if (startBtn) startBtn.disabled = true;

        try {
            if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
                throw new Error('Webcam access requires HTTPS or localhost.');
            }

            await ensureModelsLoaded();

            setBanner('Issuing anti-replay security nonce...', 'active');
            const chRes = await fetch(`${API_URL}?action=challenge&_t=${Date.now()}`, {
                method: 'POST',
                credentials: 'same-origin',
            });
            const chJson = await chRes.json();
            if (!chJson.success) throw new Error(chJson.error || 'Could not start scan session.');

            sessionNonce        = chJson.data.nonce;
            sessionChallenges   = chJson.data.challenges || [];
            currentChallengeIdx = 0;
            completedChallenges = [];
            baselineEAR         = null;
            baselineMouthRatio  = null;
            blinkState          = 'open';
            blinkCount          = 0;
            holdCounter         = 0;
            frameCount          = 0;
            uniqueFrameCount    = 0;
            lastFrameSig        = '';
            landmarkJitterSamples = [];
            lastNosePos         = null;
            glareScores         = [];
            qualityScores       = [];
            yawSamples          = [];
            capturedDescriptors = [];
            capturingNeutral    = false;
            submitting          = false;

            setBanner('Starting hardware camera...', 'active');
            mediaStream = await navigator.mediaDevices.getUserMedia({
                video: { facingMode: 'user', width: { ideal: 640, min: 320 }, height: { ideal: 480, min: 240 }, frameRate: { ideal: 30, min: 15 } },
                audio: false,
            });

            const track = mediaStream.getVideoTracks()[0];
            if (track && isVirtualCamera(track.label)) {
                stopCameraAndPurge();
                throw new Error(`Virtual camera blocked ("${track.label}").`);
            }

            const video = el('kioskVideo');
            video.srcObject = mediaStream;
            await video.play();

            const activeView = el('cameraActiveWrap');
            const idleView   = el('cameraIdleWrap');
            if (idleView)   idleView.classList.add('hidden');
            if (activeView) activeView.classList.remove('hidden');

            sessionStartMs    = performance.now();
            sessionDeadlineMs = sessionStartMs + ((chJson.data.ttl_sec || 60) * 1000);
            scanning = true;

            setBanner('Complete the quick liveness prompt shown over the camera.', 'active');
            rafId = requestAnimationFrame(detectionLoop);
        } catch (err) {
            stopCameraAndPurge();
            setBanner(err.message || 'Could not start camera.', 'error');
        }
    }

    function renderStatsAndFeed(stats, feed) {
        if (stats) {
            el('statEnrolled').textContent  = String(stats.enrolled_faces ?? 0);
            el('statPresent').textContent   = String(stats.present_today ?? 0);
            el('statOnBreak').textContent   = String(stats.on_break ?? 0);
            el('statCompleted').textContent = String(stats.completed ?? 0);
        }

        const tbody = el('feedTbody');
        if (!tbody) return;
        if (!feed || !feed.length) {
            tbody.innerHTML = `
                <tr>
                    <td colspan="5" class="py-12 text-center text-slate-400 text-sm">
                        No attendance punches recorded yet today.
                    </td>
                </tr>`;
            return;
        }

        tbody.innerHTML = feed.map(row => {
            let statusBadge = '<span class="px-2 py-0.5 rounded-full text-[11px] font-bold bg-indigo-500/20 text-indigo-300 border border-indigo-400/30">Working</span>';
            if (row.status === 'on_break') {
                statusBadge = '<span class="px-2 py-0.5 rounded-full text-[11px] font-bold bg-amber-500/20 text-amber-300 border border-amber-400/30">On Break</span>';
            } else if (row.status === 'completed') {
                statusBadge = '<span class="px-2 py-0.5 rounded-full text-[11px] font-bold bg-emerald-500/20 text-emerald-300 border border-emerald-400/30">Completed</span>';
            }

            const simHtml = row.last_similarity != null
                ? `<span class="text-[10px] font-mono text-emerald-400">${(row.last_similarity * 100).toFixed(1)}% face</span>`
                : '<span class="text-[10px] text-slate-500">standard</span>';

            return `
                <tr class="hover:bg-slate-800/40 transition-colors">
                    <td class="px-4 py-3">
                        <div class="flex items-center gap-2.5">
                            <img src="${escapeHtml(row.avatar_url)}" alt="" class="w-8 h-8 rounded-lg object-cover bg-slate-800 border border-slate-700 shrink-0" onerror="this.src='assets/img/default-avatar.svg';" />
                            <div class="min-w-0">
                                <div class="font-semibold text-white text-xs truncate">${escapeHtml(row.full_name)}</div>
                                <div class="text-[11px] text-slate-400 truncate">@${escapeHtml(row.username)}${row.dept_name ? ' · ' + escapeHtml(row.dept_name) : ''}</div>
                            </div>
                        </div>
                    </td>
                    <td class="px-3 py-3 text-center font-mono text-xs text-slate-200">${escapeHtml(fmtTimeOnly(row.time_in))}</td>
                    <td class="px-3 py-3 text-center font-mono text-xs text-slate-300">${escapeHtml(fmtTimeOnly(row.time_out))}</td>
                    <td class="px-3 py-3 text-center font-mono text-xs font-semibold text-indigo-300">${escapeHtml(row.worked_hms)}</td>
                    <td class="px-3 py-3 text-right">
                        <div class="flex flex-col items-end gap-1">
                            ${statusBadge}
                            ${simHtml}
                        </div>
                    </td>
                </tr>`;
        }).join('');
    }

    async function loadBootstrap() {
        try {
            const res = await fetch(`${API_URL}?action=bootstrap&_t=${Date.now()}`, {
                credentials: 'same-origin',
                cache: 'no-store',
            });
            const json = await res.json();
            if (!json.success) throw new Error(json.error || 'Failed to load kiosk.');

            const d = json.data;
            currentTzName  = d.tz_name || 'America/Chicago';
            serverOffsetMs = (Number(d.server_time || 0) * 1000) - Date.now();

            el('branchNameLabel').textContent = d.branch ? `${d.branch.name} (Branch #${d.branch.acc_no})` : 'WorkSync Branch';
            el('tzLabel').textContent = currentTzName;

            const branchSelWrap = el('adminBranchSelectWrap');
            const branchSel     = el('adminBranchSelect');
            const unlockBtn     = el('adminUnlockBtn');

            if (d.is_admin && Array.isArray(d.branches) && d.branches.length) {
                branchSelWrap.classList.remove('hidden');
                unlockBtn.classList.add('hidden');
                branchSel.innerHTML = d.branches.map(b =>
                    `<option value="${b.acc_no}" ${Number(b.acc_no) === Number(d.branch.acc_no) ? 'selected' : ''}>${escapeHtml(b.name)} (#${b.acc_no})</option>`
                ).join('');
            } else {
                branchSelWrap.classList.add('hidden');
                unlockBtn.classList.remove('hidden');
            }

            renderStatsAndFeed(d.stats, d.feed);
        } catch (err) {
            setBanner(err.message || 'Could not load kiosk status.', 'error');
        }
    }

    function bindEvents() {
        document.querySelectorAll('.punch-mode-btn').forEach(btn => {
            btn.addEventListener('click', () => {
                selectedPunchType = btn.dataset.punch || 'auto';
                document.querySelectorAll('.punch-mode-btn').forEach(b => {
                    b.classList.toggle('active-mode', b.dataset.punch === selectedPunchType);
                });
            });
        });

        const startBtn = el('startScanBtn');
        const stopBtn  = el('stopScanBtn');
        const refreshFeedBtn = el('refreshFeedBtn');
        if (startBtn) startBtn.addEventListener('click', startFaceScan);
        if (stopBtn)  stopBtn.addEventListener('click', () => {
            stopCameraAndPurge();
            setBanner('Camera stopped.', 'info');
        });
        if (refreshFeedBtn) refreshFeedBtn.addEventListener('click', loadBootstrap);

        // Admin switch branch
        const branchSel = el('adminBranchSelect');
        if (branchSel) {
            branchSel.addEventListener('change', async () => {
                const res = await fetch(`${API_URL}?action=select_branch`, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ branch_id: Number(branchSel.value) }),
                });
                const json = await res.json();
                if (json.success) {
                    await loadBootstrap();
                    setBanner('Switched kiosk branch.', 'success');
                }
            });
        }

        // Supervisor Unlock Modal
        const unlockBtn  = el('adminUnlockBtn');
        const adminModal = el('adminLoginModal');
        const closeAdm   = el('closeAdminModalBtn');
        const admForm    = el('adminLoginForm');
        if (unlockBtn && adminModal) {
            unlockBtn.addEventListener('click', () => adminModal.classList.remove('hidden'));
        }
        if (closeAdm && adminModal) {
            closeAdm.addEventListener('click', () => adminModal.classList.add('hidden'));
        }
        if (admForm) {
            admForm.addEventListener('submit', async (e) => {
                e.preventDefault();
                const username = el('admUser').value.trim();
                const password = el('admPass').value;
                const errEl    = el('admLoginErr');
                errEl.classList.add('hidden');
                try {
                    const res = await fetch(`${API_URL}?action=admin_login`, {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({ username, password }),
                    });
                    const json = await res.json();
                    if (!json.success) throw new Error(json.error || 'Login failed.');
                    adminModal.classList.add('hidden');
                    el('admPass').value = '';
                    await loadBootstrap();
                    setBanner(`Supervisor signed in (@${json.data.username}).`, 'success');
                } catch (err) {
                    errEl.textContent = err.message;
                    errEl.classList.remove('hidden');
                }
            });
        }
    }

    (async function init() {
        bindEvents();
        await loadBootstrap();
        startClockLoop();
        setInterval(loadBootstrap, 30000);
    })();
})();
