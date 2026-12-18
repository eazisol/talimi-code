#!/usr/bin/env node
/**
 * Batch 5 local stand-in for Google: OAuth consent (per-account), token, revoke, userinfo,
 * Calendar v3 events and Drive v3 files with paging. Test-only, no network, no dependencies.
 *
 *   node e2e/support/stubs/google-stub-b5.mjs [port=8594]
 *
 * Point the API at it with GOOGLE_API_BASE / GOOGLE_OAUTH_AUTH_URL (…/o/oauth2/v2/auth) /
 * GOOGLE_OAUTH_TOKEN_URL (…/token) / GOOGLE_OAUTH_REVOKE_URL (…/revoke).
 *
 * Control (GET, JSON):
 *   /__account?email=x@y     next consent signs this Google account in (default stub.user@gmail.example)
 *   /__mode?deny=1|withhold=cal|drive|unverified=1|invalid_grant=1|rate=1|drive_rate=1|drive_down=1|drive_401=1
 *   /__mode?reset=1          clear modes, events, revoked list and drive files
 *   /__drive?count=N         Drive holds N files named "File 001.pdf"... (+ folders when folders=1)
 *   /__state                 { events: {email: [...]}, revoked, tokenCalls, mode, driveCalls, requests }
 *   /__event (POST)          { user, summary, start, end }  an event created "inside Google"
 */
import http from "node:http";

const port = Number(process.argv[2] ?? process.env.GOOGLE_STUB_PORT ?? 8594);
const CAL = "https://www.googleapis.com/auth/calendar.events";
const DRIVE = "https://www.googleapis.com/auth/drive.readonly";
const DEFAULT_ACCOUNT = "stub.user@gmail.example";

const fresh = () => ({
  deny: false,
  withhold: "",
  unverified: false,
  invalid_grant: false,
  rate: false,
  drive_rate: false,
  drive_down: false,
  drive_401: false,
});
const state = {
  account: DEFAULT_ACCOUNT,
  events: new Map(), // email -> Map(id -> event)
  revoked: [],
  tokenCalls: 0,
  driveCalls: 0,
  seq: 0,
  driveCount: 0,
  custom: new Map(), // id -> { id, name, mimeType, bytes: Buffer }
  folders: false,
  mode: fresh(),
  requests: [],
};

const b64 = (s) => Buffer.from(s).toString("base64url");
const unb64 = (s) => Buffer.from(s, "base64url").toString("utf8");
const send = (res, status, body, headers = {}) => {
  res.writeHead(status, { "Content-Type": "application/json", ...headers });
  res.end(body === undefined ? "" : JSON.stringify(body));
};
const readBody = (req) =>
  new Promise((resolve) => {
    const chunks = [];
    req.on("data", (c) => chunks.push(c));
    req.on("end", () => resolve(Buffer.concat(chunks).toString("utf8")));
  });
const parseBody = (raw, ct = "") => {
  if (!raw) return {};
  if (ct.includes("application/json")) {
    try {
      return JSON.parse(raw);
    } catch {
      return {};
    }
  }
  return Object.fromEntries(new URLSearchParams(raw));
};
const emailOf = (req) => {
  const m = (req.headers.authorization ?? "").match(/^Bearer (?:acc|stub-access)-(.+)$/);
  return m ? unb64(m[1].split(".")[0]) : null;
};
const calendarOf = (email) => {
  if (!state.events.has(email)) state.events.set(email, new Map());
  return state.events.get(email);
};
const customFiles = () =>
  [...state.custom.values()].map((f) => ({
    id: f.id,
    name: f.name,
    mimeType: f.mimeType,
    size: String(f.bytes.length),
    modifiedTime: "2026-11-02T10:00:00Z",
    webViewLink: `https://drive.google.test/${f.id}`,
    owners: [{ displayName: "Stub Owner", me: true }],
  }));
const driveFiles = () => [
  ...customFiles(),
  ...generatedFiles(),
];
const generatedFiles = () =>
  Array.from({ length: state.driveCount }, (_, i) => {
    const n = String(i + 1).padStart(3, "0");
    const folder = state.folders && i < 2;
    return {
      id: `file-${n}`,
      name: folder ? `Folder ${n}` : `File ${n}.pdf`,
      mimeType: folder ? "application/vnd.google-apps.folder" : "application/pdf",
      size: folder ? undefined : String(1024 * (i + 1)),
      modifiedTime: "2026-11-01T10:00:00Z",
      webViewLink: `https://drive.google.test/${n}`,
      owners: [{ displayName: "Stub Owner", me: true }],
    };
  });

const server = http.createServer(async (req, res) => {
  const url = new URL(req.url ?? "/", `http://127.0.0.1:${port}`);
  const body = parseBody(await readBody(req), req.headers["content-type"] ?? "");
  const path = url.pathname;
  if (!path.startsWith("/__")) state.requests.push(`${req.method} ${path}`);

  if (path === "/__state") {
    return send(res, 200, {
      events: Object.fromEntries([...state.events].map(([k, v]) => [k, [...v.values()]])),
      revoked: state.revoked,
      tokenCalls: state.tokenCalls,
      driveCalls: state.driveCalls,
      downloads: state.downloads ?? 0,
      mode: state.mode,
      requests: state.requests,
    });
  }
  if (path === "/__account") {
    state.account = url.searchParams.get("email") || DEFAULT_ACCOUNT;
    return send(res, 200, { account: state.account });
  }
  if (path === "/__mode") {
    if (url.searchParams.get("reset")) {
      state.events.clear();
      state.revoked = [];
      state.tokenCalls = 0;
      state.driveCalls = 0;
      state.driveCount = 0;
      state.custom.clear();
      state.folders = false;
      state.account = DEFAULT_ACCOUNT;
      state.requests = [];
      state.mode = fresh();
    }
    for (const key of Object.keys(state.mode)) {
      if (!url.searchParams.has(key)) continue;
      const v = url.searchParams.get(key);
      state.mode[key] = key === "withhold" ? v : v === "1";
    }
    return send(res, 200, state.mode);
  }
  if (path === "/__drive") {
    state.driveCount = Number(url.searchParams.get("count") ?? 0);
    state.folders = url.searchParams.get("folders") === "1";
    return send(res, 200, { count: state.driveCount });
  }
  // POST /__drivefile {id,name,mimeType,content_b64|content}: a file with real bytes that can be listed and downloaded
  if (path === "/__drivefile" && req.method === "POST") {
    const bytes = body.content_b64 ? Buffer.from(String(body.content_b64), "base64") : Buffer.from(String(body.content ?? ""), "utf8");
    state.custom.set(String(body.id), { id: String(body.id), name: String(body.name), mimeType: String(body.mimeType), bytes });
    return send(res, 201, { id: body.id, size: bytes.length });
  }
  if (path === "/__event" && req.method === "POST") {
    const id = `gstub${++state.seq}`;
    calendarOf(body.user ?? DEFAULT_ACCOUNT).set(id, {
      id,
      status: "confirmed",
      summary: body.summary,
      start: body.start,
      end: body.end,
    });
    return send(res, 201, { id });
  }

  if (path === "/o/oauth2/v2/auth") {
    const redirect = url.searchParams.get("redirect_uri");
    if (!redirect) return send(res, 400, { error: "redirect_uri_mismatch" });
    const target = new URL(redirect);
    target.searchParams.set("state", url.searchParams.get("state") ?? "");
    if (state.mode.deny) {
      target.searchParams.set("error", "access_denied");
    } else {
      target.searchParams.set(
        "code",
        `code-${b64(state.account)}${state.mode.unverified ? ".u" : ""}`,
      );
      let granted = (url.searchParams.get("scope") ?? "").split(" ").filter(Boolean);
      if (state.mode.withhold === "cal") granted = granted.filter((s) => s !== CAL);
      if (state.mode.withhold === "drive") granted = granted.filter((s) => s !== DRIVE);
      target.searchParams.set("scope", granted.join(" "));
      // The app reads the granted scopes from the TOKEN response (never the redirect query), as Google does.
      (state.grants ??= {})[target.searchParams.get("code")] = granted;
    }
    res.writeHead(302, { Location: target.toString() });
    return res.end();
  }

  if (path === "/token" && req.method === "POST") {
    state.tokenCalls += 1;
    if (state.mode.invalid_grant) return send(res, 400, { error: "invalid_grant" });
    if (body.grant_type === "refresh_token") {
      const email = unb64(String(body.refresh_token ?? "").replace(/^ref-/, ""));
      return send(res, 200, {
        access_token: `acc-${b64(email)}.${state.tokenCalls}`,
        expires_in: 3600,
        token_type: "Bearer",
      });
    }
    const raw = String(body.code ?? "").replace(/^code-/, "");
    const unverified = raw.endsWith(".u");
    const email = unb64(unverified ? raw.slice(0, -2) : raw);
    const grantedScopes = (state.grants ?? {})[String(body.code ?? "")] ?? [];
    return send(res, 200, {
      scope: ["openid", "email", "profile", ...grantedScopes].join(" "),
      access_token: `acc-${b64(email)}${unverified ? ".u" : ""}.${state.tokenCalls}`,
      expires_in: 3600,
      token_type: "Bearer",
      refresh_token: `ref-${b64(email)}`,
    });
  }
  if (path === "/revoke" && req.method === "POST") {
    state.revoked.push(body.token ?? null);
    return send(res, 200, {});
  }
  if (path === "/oauth2/v3/userinfo") {
    const email = emailOf(req);
    if (!email) return send(res, 401, { error: "invalid_token" });
    const unverified = (req.headers.authorization ?? "").includes(".u.");
    return send(res, 200, {
      sub: `sub-${b64(email)}`,
      email,
      name: email.split("@")[0],
      picture: null,
      email_verified: !unverified,
    });
  }

  // --- Drive v3 -----------------------------------------------------------------
  if (path === "/drive/v3/files" && req.method === "GET") {
    const email = emailOf(req);
    if (!email || state.mode.drive_401)
      return send(res, 401, { error: { errors: [{ reason: "authError" }] } });
    state.driveCalls += 1;
    if (state.mode.drive_rate)
      return send(
        res,
        429,
        { error: { errors: [{ reason: "rateLimitExceeded" }] } },
        { "Retry-After": "30" },
      );
    if (state.mode.drive_down) return send(res, 503, { error: { code: 503 } });
    let files = driveFiles();
    const search = (url.searchParams.get("q") ?? "").match(/name contains '((?:[^'\\]|\\.)*)'/);
    if (search) files = files.filter((f) => f.name.toLowerCase().includes(search[1].toLowerCase()));
    const size = Number(url.searchParams.get("pageSize") ?? 50);
    const offset = Number(url.searchParams.get("pageToken") ?? 0);
    const page = files.slice(offset, offset + size);
    return send(res, 200, {
      files: page,
      ...(offset + size < files.length ? { nextPageToken: String(offset + size) } : {}),
    });
  }

  // One file: metadata, or its bytes with ?alt=media
  const one = path.match(/^\/drive\/v3\/files\/([^/]+)$/);
  if (one && req.method === "GET") {
    const email = emailOf(req);
    if (!email || state.mode.drive_401)
      return send(res, 401, { error: { errors: [{ reason: "authError" }] } });
    state.driveCalls += 1;
    if (state.mode.drive_rate)
      return send(res, 429, { error: { errors: [{ reason: "rateLimitExceeded" }] } }, { "Retry-After": "30" });
    if (state.mode.drive_down) return send(res, 503, { error: { code: 503 } });
    const id = decodeURIComponent(one[1]);
    const file = driveFiles().find((f) => f.id === id);
    if (!file) return send(res, 404, { error: { code: 404, message: "File not found" } });
    if (url.searchParams.get("alt") === "media") {
      const bytes = state.custom.get(id)?.bytes ?? Buffer.from(`%PDF-1.4
${id}
%%EOF
`);
      state.downloads = (state.downloads ?? 0) + 1;
      res.writeHead(200, { "Content-Type": file.mimeType, "Content-Length": bytes.length });
      return res.end(bytes);
    }
    return send(res, 200, { id: file.id, name: file.name, mimeType: file.mimeType, size: file.size });
  }

  // --- Calendar v3 --------------------------------------------------------------
  const events = path.match(/^\/calendar\/v3\/calendars\/primary\/events(?:\/([^/]+))?$/);
  if (events) {
    const email = emailOf(req);
    if (!email) return send(res, 401, { error: { errors: [{ reason: "authError" }] } });
    if (state.mode.rate)
      return send(
        res,
        429,
        { error: { errors: [{ reason: "rateLimitExceeded" }] } },
        { "Retry-After": "30" },
      );
    const cal = calendarOf(email);
    const id = events[1] ? decodeURIComponent(events[1]) : null;
    if (req.method === "GET" && !id)
      return send(res, 200, { items: [...cal.values()].filter((e) => e.status !== "cancelled") });
    if (req.method === "POST" && !id) {
      const newId = `gstub${++state.seq}`;
      cal.set(newId, { ...body, id: newId, status: body.status ?? "confirmed" });
      return send(res, 200, cal.get(newId));
    }
    if (req.method === "PATCH" && id) {
      if (!cal.has(id)) return send(res, 404, { error: { code: 404 } });
      cal.set(id, { ...cal.get(id), ...body, id });
      return send(res, 200, cal.get(id));
    }
    if (req.method === "DELETE" && id) {
      if (!cal.has(id)) return send(res, 410, { error: { code: 410 } });
      cal.delete(id);
      return send(res, 204);
    }
  }

  return send(res, 404, { error: "stub: unknown route", path });
});

server.listen(port, "127.0.0.1", () =>
  console.log(`google-stub-b5 listening on http://127.0.0.1:${port}`),
);
