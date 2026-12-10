# WorkSync Face Recognition Attendance System (`worksync-face_attendance`)

Dedicated, self-contained biometric attendance tracking terminal using anti-spoofing facial recognition, designed to run alongside **WorkSync HR Portal** (`../time`) or standalone on any PHP 8.1+ / MySQL server.

## Features
- **Zero Raw Image Uploads:** Uses client-side neural inference (`@vladmandic/face-api` ResNet-34 128-D descriptors + 68-point landmarks + expression net). Only numerical vectors ever reach the server.
- **Anti-Spoofing Protections:**
  - Virtual camera blocklist (`OBS`, `ManyCam`, `Snap Camera`, `DroidCam`, etc.).
  - Passive checks (lighting/shadow balance, Laplacian sharpness blur filter, sunglasses/occlusion check, glare detection, landmark micro-movement, unique frame ratio).
  - Randomized active liveness micro-challenge (`Blink once` or `Give a brief smile`).
  - Server-side single-use 60s cryptographic nonces + rate limiting (`face_attendance_nonces`).
- **Encryption at Rest & 1:N Matching:** Decrypts enrolled **AES-256-GCM** face vectors (`user_face_biometrics`) using per-user Additional Authenticated Data (AAD) and runs 1:N cosine similarity matching with ambiguity protection.
- **Direct Shift Logging:** Records `Time In`, `Break In`, `Break Out`, and `Time Out` directly into `attendance_shift` and logs every biometric check in `face_attendance_logs`.

## Setup (Standalone or Colocated)
1. Copy `.env.example` to `.env` if deploying standalone (if placed inside the same parent directory as `../time/.env`, WorkSync loads `../time/.env` automatically).
2. Ensure `JWT_SECRET` (or `FACE_ENCRYPTION_KEY`) matches your WorkSync HR Portal so enrolled face embeddings decrypt seamlessly.
3. Access via `https://your-domain/face_attendance/` (or `http://localhost/time_system/face_attendance/` for local development — `getUserMedia` requires HTTPS or localhost).
