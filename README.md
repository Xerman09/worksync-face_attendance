# WorkSync Face Recognition Attendance Kiosk (`worksync-face_attendance`)

Dedicated hands-free **Facial Recognition Attendance Kiosk** powered by encrypted 128-D face embeddings (`user_face_biometrics`) and the WorkSync database (`time`).

## Kiosk Behavior
- **Instant Live Camera Screen:** Opens directly into a clutter-free, full-focus webcam attendance terminal with live server clock and zero extra buttons.
- **Hands-Free Capture:** Automatically detects when an employee steps in front of the camera, runs passive anti-spoofing + a quick liveness prompt (`blink once` or `smile`), extracts 3 consistent 128-D vectors, matches 1:N against AES-256-GCM encrypted branch biometrics, displays confirmation, and resets cleanly for the next employee.
- **Anti-Double-Punch Protection:** Automatic punches enforce a 60-second cooldown (`Already Checked In`) so lingering in front of the camera never accidentally triggers an immediate `Time Out`.
- **Zero Raw Image Uploads:** All neural inference runs client-side in the browser; only numerical vectors are transmitted.

## Setup (Standalone, Remote API, or Colocated)
1. Copy `.env.example` to `.env` when deploying standalone (when placed alongside `../time/.env`, WorkSync loads `../time/.env` automatically).
2. **Remote Server Mode (no MySQL access required):** If `face_attendance/` runs on a different computer/server than `time/`, set `TIME_API_URL=https://your-server/time/api/face_kiosk_api.php` and match either `FACE_KIOSK_API_KEY` or `JWT_SECRET` with the remote `time/.env`. Direct DB connection is skipped completely.
3. Ensure `JWT_SECRET` (or `FACE_ENCRYPTION_KEY`) matches your WorkSync HR Portal so enrolled face embeddings decrypt identically.
4. *(Optional)* Restrict kiosk access to approved workstation MAC addresses on your local network by setting `FACE_KIOSK_ALLOWED_MACS=AA:BB:CC:DD:EE:FF,11:22:33:44:55:66` in `.env` (leave blank for unrestricted access).
5. Open `https://your-domain/face_attendance/` (or `http://localhost/time_system/face_attendance/` locally — `getUserMedia` requires HTTPS or localhost).
