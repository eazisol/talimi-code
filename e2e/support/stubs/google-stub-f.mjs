#!/usr/bin/env node
/**
 * Minimal local stand-in for Google (OAuth consent + token + revoke + userinfo +
 * Calendar v3 events). Test-only; no network access. Agent G may replace it.
 *
 *   node e2e/support/stubs/google-stub-f.mjs [port=8496]
 *
 * Point the API at it with:
 *   GOOGLE_API_BASE=http://127.0.0.1:8496
 *   GOOGLE_OAUTH_AUTH_URL=http://127.0.0.1:8496/o/oauth2/v2/auth
 *   GOOGLE_OAUTH_TOKEN_URL=http://127.0.0.1:8496/token
 *   GOOGLE_OAUTH_REVOKE_URL=http://127.0.0.1:8496/revoke
 *
 * Control (GET/POST, JSON):
 *   /__state                 -> { events, revoked, tokenCalls, mode }
 *   /__mode?deny=1           -> next consent redirects with error=access_denied
 *   /__mode?withhold=1       -> consent succeeds but without the calendar scope
 *   /__mode?invalid_grant=1  -> /token answers 400 invalid_grant (grant revoked)
 *   /__mode?rate=1           -> Calendar API answers 429
 *   /__mode?reset=1          -> clear all modes, events and counters
 *   /__event (POST body)     -> insert a Google-side event
 */
import http from "node:http";

const port = Number(process.argv[2] ?? process.env.GOOGLE_STUB_PORT ?? 8496);
const ACCOUNT = { sub: "stub-google-1", email: "stub.user@gmail.example", name: "Stub User" };

const state = {
  events: new Map(),
  revoked: [],
  tokenCalls: 0,
  seq: 0,
  mode: { deny: false, withhold: false, invalid_grant: false, rate: false },
};

const CAL_SCOPE = "https://www.googleapis.com/auth/calendar.events";

function send(res, status, body, headers = {}) {
  const payload = body === undefined ? "" : JSON.stringify(body);
  res.writeHead(status, { "Content-Type": "application/json", ...headers });
  res.end(payload);
}

function readBody(req) {
  return new Promise((resolve) => {
    const chunks = [];
    req.on("data", (c) => chunks.push(c));
    req.on("end", () => resolve(Buffer.concat(chunks).toString("utf8")));
  });
}

function parseBody(raw, contentType = "") {
  if (!raw) return {};
  if (contentType.includes("application/json")) {
    try {
      return JSON.parse(raw);
    } catch {
      return {};
    }
  }
  return Object.fromEntries(new URLSearchParams(raw));
}

const server = http.createServer(async (req, res) => {
  const url = new URL(req.url ?? "/", `http://127.0.0.1:${port}`);
  const raw = await readBody(req);
  const body = parseBody(raw, req.headers["content-type"] ?? "");
  const path = url.pathname;

  // --- control ---------------------------------------------------------------
  if (path === "/__state") {
    return send(res, 200, {
      events: [...state.events.values()],
      revoked: state.revoked,
      tokenCalls: state.tokenCalls,
      mode: state.mode,
    });
  }
  if (path === "/__mode") {
    if (url.searchParams.get("reset")) {
      state.events.clear();
      state.revoked = [];
      state.tokenCalls = 0;
      state.mode = { deny: false, withhold: false, invalid_grant: false, rate: false };
    }
    for (const key of Object.keys(state.mode)) {
      if (url.searchParams.has(key)) state.mode[key] = url.searchParams.get(key) === "1";
    }
    return send(res, 200, state.mode);
  }
  if (path === "/__event" && req.method === "POST") {
    const id = `gstub${++state.seq}`;
    state.events.set(id, { id, status: "confirmed", ...body });
    return send(res, 201, state.events.get(id));
  }

  // --- OAuth consent screen: immediately "approves" and bounces back -----------
  if (path === "/o/oauth2/v2/auth") {
    const redirect = url.searchParams.get("redirect_uri");
    const stateParam = url.searchParams.get("state") ?? "";
    if (!redirect) return send(res, 400, { error: "redirect_uri_mismatch" });
    const target = new URL(redirect);
    target.searchParams.set("state", stateParam);
    if (state.mode.deny) {
      target.searchParams.set("error", "access_denied");
    } else {
      target.searchParams.set("code", "stub-auth-code");
      const asked = (url.searchParams.get("scope") ?? "").split(" ").filter(Boolean);
      const granted = state.mode.withhold ? asked.filter((s) => s !== CAL_SCOPE) : asked;
      target.searchParams.set("scope", granted.join(" "));
      state.lastGranted = granted; // reported in the token response, as Google does
    }
    res.writeHead(302, { Location: target.toString() });
    return res.end();
  }

  // --- token / revoke / userinfo --------------------------------------------
  if (path === "/token" && req.method === "POST") {
    state.tokenCalls += 1;
    if (state.mode.invalid_grant) return send(res, 400, { error: "invalid_grant" });
    const refreshing = body.grant_type === "refresh_token";
    return send(res, 200, {
      access_token: `stub-access-${state.tokenCalls}`,
      expires_in: 3600,
      token_type: "Bearer",
      ...(refreshing ? {} : { refresh_token: "stub-refresh-token" }),
      scope: ["openid", "email", "profile", ...(state.lastGranted ?? [CAL_SCOPE])].join(" "),
    });
  }
  if (path === "/revoke" && req.method === "POST") {
    state.revoked.push(body.token ?? null);
    return send(res, 200, {});
  }
  if (path === "/oauth2/v3/userinfo") {
    return send(res, 200, { ...ACCOUNT, picture: null, email_verified: true });
  }

  // --- Calendar v3 ------------------------------------------------------------
  const events = path.match(/^\/calendar\/v3\/calendars\/primary\/events(?:\/([^/]+))?$/);
  if (events) {
    if (!(req.headers.authorization ?? "").startsWith("Bearer ")) {
      return send(res, 401, { error: { errors: [{ reason: "authError" }] } });
    }
    if (state.mode.rate) {
      return send(
        res,
        429,
        { error: { errors: [{ reason: "rateLimitExceeded" }] } },
        { "Retry-After": "30" },
      );
    }
    const id = events[1] ? decodeURIComponent(events[1]) : null;

    if (req.method === "GET" && !id) {
      return send(res, 200, {
        items: [...state.events.values()].filter((e) => e.status !== "cancelled"),
      });
    }
    if (req.method === "POST" && !id) {
      const newId = `gstub${++state.seq}`;
      state.events.set(newId, { ...body, id: newId, status: body.status ?? "confirmed" });
      return send(res, 200, state.events.get(newId));
    }
    if (req.method === "PATCH" && id) {
      if (!state.events.has(id)) return send(res, 404, { error: { code: 404 } });
      state.events.set(id, { ...state.events.get(id), ...body, id });
      return send(res, 200, state.events.get(id));
    }
    if (req.method === "DELETE" && id) {
      if (!state.events.has(id)) return send(res, 410, { error: { code: 410 } });
      state.events.delete(id);
      return send(res, 204);
    }
  }

  return send(res, 404, { error: "stub: unknown route", path });
});

server.listen(port, "127.0.0.1", () => {
  console.log(`google-stub-f listening on http://127.0.0.1:${port}`);
});
