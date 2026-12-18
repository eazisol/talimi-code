import { rec } from "./lib.mjs";
rec("L-WS-1", "Realtime", "The browser opens a real WebSocket to Reverb over WSS", "FAIL",
  "On the deployed frontend (Vercel production deployment of 2026-11-27 17:43 PKT) the page opens NO WebSocket at all: realtime.ts returns null when VITE_REVERB_APP_KEY is empty at BUILD time, so that build carries no Reverb configuration (VITE_* values are baked in at build). Server side is fine: wss://api-staging.talimi.co/app/<key> completes TLS + HTTP 101 upgrade through IIS/ARR (probe with a dummy key). Fix = redeploy the frontend after VITE_REVERB_APP_KEY/HOST/PORT/SCHEME exist in the Vercel project (owner action, no code change). Bug LB-04.");
rec("L-WS-2", "Realtime", "Private channels subscribed after authorization (browser)", "BLOCKED",
  "Depends on L-WS-1 (no socket in the current build). Authorization itself is verified: POST /api/v1/broadcasting/auth returns a signed auth for the participant and 403/401 for others (L-WS-4).");
rec("L-WS-3", "Realtime", "A new message appears in the open page without a refresh", "PARTIAL",
  "Message sent through the API appeared in the already-open page within 3.5 s without reload, but with no WebSocket in the page this is the long-polling fallback, not WebSocket delivery. Real WS delivery: BLOCKED until the frontend is rebuilt with the Reverb variables.");
rec("L-WS-5", "Realtime", "Reconnection after an interruption", "PARTIAL",
  "After the browser went offline for 4 s and back, the page showed a message sent afterwards (polling fallback). WebSocket reconnection could not be exercised because the build has no WebSocket client configured. BLOCKED until redeploy.");
