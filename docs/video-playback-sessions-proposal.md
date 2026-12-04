# Technical Proposal: Server-Side Video Playback Progress Sessions

**Status:** Proposed (Follow-up to PR03.1)  
**Scope:** Future enhancement — not implemented in PR03.1

## 1. Current Limitation

In the current implementation (`LearningProgressionService::issueVideoTrackingToken()` and `assertValidVideoTrackingSession()`):

- When a student requests asset access (`LessonAssetAccessController`), the server issues an encrypted `tracking_token` containing `center_id`, `lesson_id`, `asset_id`, `student_profile_id`, `issued_at`, and `expires_at`.
- When the client submits `POST .../steps/{step}/complete` with `event = video_watched` and `tracking_token`, the server decrypts the token, checks identity claims, checks expiration, and verifies that wall-clock elapsed time (`now()->timestamp - $issuedAt`) is at least `max(1, ceil(duration_seconds * 0.5))` (or `10` seconds if `duration_seconds` is null).
- **What this does NOT prove:** It does not prove that the video player actually played the video, nor that a human watched it. A student (or script) can request the asset access endpoint, wait the required wall-clock duration without playing the video, and submit the `tracking_token` to complete the step. Additionally, the token is stateless and not single-use/revoked on completion.

## 2. Proposed Architecture: Stateful Server-Side Playback Sessions

1. **Session Creation (`video_playback_sessions` table):**
   - Create a DB-backed session when asset access is granted, storing `id` (UUID), `center_id`, `student_profile_id`, `lesson_id`, `lesson_revision_step_id`, `lesson_asset_id`, `provider`, `duration_seconds`, `accumulated_watched_seconds`, `last_position_seconds`, `last_heartbeat_at`, `completed_at`, and `expires_at`.
2. **Periodic Playback Heartbeats:**
   - During active playback (YouTube IFrame API / Cloudflare Stream SDK), the player sends periodic heartbeats (e.g. every 5–10 seconds) with `{ session_id, current_time, playback_state }`.
   - The server validates monotonic/bounded position progression relative to wall-clock delta since `last_heartbeat_at` (rejecting large forward seeks or impossible playback speeds) and increments `accumulated_watched_seconds`.
3. **Provider-Side Verification (Where Available):**
   - For **Cloudflare Stream**, optionally correlate with Cloudflare Stream signed playback / analytics or webhook/token-scoped session IDs.
   - For **YouTube** (where server-side playback telemetry from YouTube is not available), heartbeats still raise the bar over a single `issued_at` wait, though client-side player telemetry remains inherently client-reported.
4. **Completion Binding & Idempotency:**
   - `completeViewedStep()` requires a valid, unconsumed `session_id` whose `accumulated_watched_seconds >= required_seconds`, marks `completed_at` atomically inside a DB transaction, and prevents token/session replay.
