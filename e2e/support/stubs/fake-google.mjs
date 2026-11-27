#!/usr/bin/env node
/**
 * Fake Google OAuth + userinfo + Calendar v3 + Drive v3 for local E2E runs. No dependencies.
 *
 *   node e2e/support/stubs/fake-google.mjs [--port 8498]      (or STUB_PORT / PORT)
 *
 * Endpoints (mirroring backend/app/Services/GoogleService.php, GoogleCalendarService.php and
 * the Socialite Google driver used by GoogleAuthController):
 *   GET    /o/oauth2/v2/auth                  consent: 302 -> redirect_uri?code&state&scope
 *   POST   /token                             authorization_code + refresh_token grants (form)
 *   POST   /revoke                            token revoke (form: token)
 *   GET    /oauth2/v3/userinfo                {sub,name,email,picture,email_verified}
 *   GET    /calendar/v3/calendars/primary/events         list (timeMin,timeMax,pageToken,syncToken,showDeleted)
 *   POST   /calendar/v3/calendars/primary/events         insert  -> {id,...}
 *   GET    /calendar/v3/calendars/primary/events/{id}
 *   PATCH  /calendar/v3/calendars/primary/events/{id}    merge   (404 when unknown/deleted)
 *   PUT    /calendar/v3/calendars/primary/events/{id}
 *   DELETE /calendar/v3/calendars/primary/events/{id}    204     (410 when already deleted)
 *   GET    /drive/v3/files                    {files:[]}
 *
 * Identity: the consent step chooses the Google account from `login_hint` (an email), falling
 * back to the control default. Codes and tokens embed the identity, so one stub serves many
 * users at once; every identity has its own in-memory calendar.
 *
 * Control / inspection (never called by the backend):
 *   GET  /__health
 *   GET  /__requests                       recorded requests
 *   GET  /__events?user=<email>            that identity's stored events (incl. cancelled)
 *   POST /__seed {user,summary,start,end}  an event created "inside Google"
 *   POST /__control {expireSync, failNext:{status,times,reason}, refreshFails, expiresIn, defaultUser}
 *   POST /__reset
 */
import http from "node:http";
import process from "node:process";

function argPort() {
  const i = process.argv.indexOf("--port");
  if (i >= 0) return Number(process.argv[i + 1]);
  return Number(process.env.STUB_PORT ?? process.env.PORT ?? 8498);
}

const b64 = (s) => Buffer.from(s, "utf8").toString("base64url");
const unb64 = (s) => Buffer.from(s, "base64url").toString("utf8");

function freshState() {
  return {
    requests: [],
    calendars: new Map(), // email -> {version, events: Map<id,event>}
    accessTokens: new Map(), // token -> email
    revoked: new Set(),
    seq: 0,
    control: {
      expireSync: false,
      failNext: null,
      refreshFails: false,
      expiresIn: 3600,
      defaultUser: "stub.user@example.test",
    },
  };
}
// consent -> token: the scopes the person actually granted, per authorization code
const grantedByCode = new Map();
let state = freshState();

function calendarOf(email) {
  let cal = state.calendars.get(email);
  if (!cal) {
    cal = { version: 0, events: new Map() };
    state.calendars.set(email, cal);
  }
  return cal;
}

function issueAccess(email) {
  const token = `at-${++state.seq}-${b64(email)}`;
  state.accessTokens.set(token, email);
  return token;
}

function send(res, status, payload, headers = {}) {
  if (status === 204) {
    res.writeHead(204, headers);
    return res.end();
  }
  res.writeHead(status, { "content-type": "application/json", ...headers });
  res.end(typeof payload === "string" ? payload : JSON.stringify(payload));
}

function readBody(req) {
  return new Promise((resolve) => {
    const chunks = [];
    req.on("data", (c) => chunks.push(c));
    req.on("end", () => resolve(Buffer.concat(chunks).toString("utf8")));
  });
}

function bearer(req) {
  return /^Bearer (.+)$/i.exec(req.headers.authorization ?? "")?.[1] ?? null;
}

function eventBounds(event) {
  const s = event.start?.dateTime ?? event.start?.date;
  const e = event.end?.dateTime ?? event.end?.date;
  return [s ? new Date(s).getTime() : NaN, e ? new Date(e).getTime() : NaN];
}

function googleError(status, reason, message) {
  return { error: { code: status, message, errors: [{ domain: "global", reason, message }] } };
}

export function createServer(port) {
  return http.createServer(async (req, res) => {
    const url = new URL(req.url ?? "/", `http://${req.headers.host ?? "127.0.0.1"}`);
    const p = url.pathname;
    const raw = await readBody(req);
    const contentType = req.headers["content-type"] ?? "";
    let body = {};
    if (raw) {
      try {
        body = contentType.includes("json")
          ? JSON.parse(raw)
          : Object.fromEntries(new URLSearchParams(raw));
      } catch {
        body = {};
      }
    }

    // --- inspection / control -----------------------------------------------------------
    if (p === "/__health") return send(res, 200, { ok: true, port });
    if (p === "/__requests") return send(res, 200, { data: state.requests });
    if (p === "/__reset") {
      state = freshState();
      return send(res, 200, { ok: true });
    }
    if (p === "/__control" && req.method === "POST") {
      const c = body;
      if (c.expireSync !== undefined) state.control.expireSync = !!c.expireSync;
      if (c.refreshFails !== undefined) state.control.refreshFails = !!c.refreshFails;
      if (c.expiresIn !== undefined) state.control.expiresIn = Number(c.expiresIn);
      if (c.defaultUser) state.control.defaultUser = String(c.defaultUser);
      if (c.failNext)
        state.control.failNext = { status: 500, times: 1, reason: "backendError", ...c.failNext };
      if (c.failNext === null) state.control.failNext = null;
      return send(res, 200, { ok: true, control: state.control });
    }
    if (p === "/__events") {
      const email = url.searchParams.get("user") ?? state.control.defaultUser;
      const cal = calendarOf(email);
      return send(res, 200, { data: [...cal.events.values()], version: cal.version });
    }
    if (p === "/__seed" && req.method === "POST") {
      const email = body.user ?? state.control.defaultUser;
      const cal = calendarOf(email);
      const id = `ext${++state.seq}`;
      cal.version += 1;
      const event = {
        kind: "calendar#event",
        id,
        status: "confirmed",
        summary: body.summary ?? "External event",
        start: { dateTime: body.start },
        end: { dateTime: body.end },
        _v: cal.version,
      };
      cal.events.set(id, event);
      return send(res, 200, event);
    }

    state.requests.push({
      method: req.method,
      path: p,
      query: Object.fromEntries(url.searchParams),
    });

    // --- OAuth -----------------------------------------------------------------------------
    if (p === "/o/oauth2/v2/auth") {
      const redirect = url.searchParams.get("redirect_uri");
      if (!redirect) return send(res, 400, { error: "redirect_uri_mismatch" });
      const email = url.searchParams.get("login_hint") || state.control.defaultUser;
      const target = new URL(redirect);
      target.searchParams.set("code", `code-${b64(email)}`);
      target.searchParams.set("state", url.searchParams.get("state") ?? "");
      target.searchParams.set("scope", url.searchParams.get("scope") ?? "");
      // Google reports the granted scopes in the TOKEN response, and the app reads them from there
      grantedByCode.set(target.searchParams.get("code") ?? "", url.searchParams.get("scope") ?? "");
      res.writeHead(302, { location: target.toString() });
      return res.end();
    }
    if ((p === "/token" || p === "/oauth2/v4/token") && req.method === "POST") {
      if (body.grant_type === "refresh_token") {
        if (state.control.refreshFails)
          return send(res, 400, {
            error: "invalid_grant",
            error_description: "Token has been expired or revoked.",
          });
        const email = body.refresh_token?.startsWith("rt-")
          ? unb64(body.refresh_token.slice(3))
          : null;
        if (!email || state.revoked.has(body.refresh_token))
          return send(res, 400, { error: "invalid_grant" });
        return send(res, 200, {
          access_token: issueAccess(email),
          expires_in: state.control.expiresIn,
          token_type: "Bearer",
        });
      }
      const email = body.code?.startsWith("code-") ? unb64(body.code.slice(5)) : null;
      if (!email) return send(res, 400, { error: "invalid_grant", error_description: "Bad code" });
      return send(res, 200, {
        access_token: issueAccess(email),
        refresh_token: `rt-${b64(email)}`,
        expires_in: state.control.expiresIn,
        token_type: "Bearer",
        scope: `openid email profile ${grantedByCode.get(String(body.code)) ?? ""}`.trim(),
        id_token: "stub.id.token",
      });
    }
    if (p === "/revoke" && req.method === "POST") {
      if (body.token) state.revoked.add(body.token);
      return send(res, 200, {});
    }
    if (p === "/oauth2/v3/userinfo" || p === "/oauth2/v2/userinfo") {
      const email = state.accessTokens.get(bearer(req) ?? "");
      if (!email) return send(res, 401, googleError(401, "authError", "Invalid Credentials"));
      return send(res, 200, {
        sub: `stub-sub-${b64(email)}`,
        id: `stub-sub-${b64(email)}`,
        name: email.split("@")[0],
        email,
        email_verified: true,
        picture: "",
      });
    }

    // --- Authenticated APIs ---------------------------------------------------------------------
    if (p.startsWith("/calendar/v3/") || p.startsWith("/drive/v3/")) {
      const email = state.accessTokens.get(bearer(req) ?? "");
      if (!email) return send(res, 401, googleError(401, "authError", "Invalid Credentials"));
      const fail = state.control.failNext;
      if (fail && fail.times !== 0) {
        if (fail.times > 0) fail.times -= 1;
        return send(
          res,
          fail.status,
          googleError(fail.status, fail.reason, "stub forced failure"),
          fail.status === 429 ? { "retry-after": "1" } : {},
        );
      }

      if (p.startsWith("/drive/v3/files")) return send(res, 200, { files: [] });

      const cal = calendarOf(email);
      const base = "/calendar/v3/calendars/primary/events";
      if (p === base && req.method === "GET") {
        const syncToken = url.searchParams.get("syncToken");
        if (syncToken && state.control.expireSync) {
          return send(
            res,
            410,
            googleError(
              410,
              "fullSyncRequired",
              "Sync token is no longer valid, a full sync is required.",
            ),
          );
        }
        const since = syncToken ? Number(/^sync-(\d+)$/.exec(syncToken)?.[1] ?? 0) : 0;
        const showDeleted = url.searchParams.get("showDeleted") === "true" || !!syncToken;
        const min = url.searchParams.get("timeMin")
          ? new Date(url.searchParams.get("timeMin")).getTime()
          : -Infinity;
        const max = url.searchParams.get("timeMax")
          ? new Date(url.searchParams.get("timeMax")).getTime()
          : Infinity;
        const items = [...cal.events.values()]
          .filter((ev) => (syncToken ? ev._v > since : true))
          .filter((ev) => showDeleted || ev.status !== "cancelled")
          .filter((ev) => {
            if (syncToken) return true;
            const [s, e] = eventBounds(ev);
            return Number.isNaN(s) || (s < max && (Number.isNaN(e) ? s : e) > min);
          })
          .sort((a, b) => eventBounds(a)[0] - eventBounds(b)[0])
          .map(({ _v, ...ev }) => ev);
        return send(res, 200, {
          kind: "calendar#events",
          items,
          nextSyncToken: `sync-${cal.version}`,
          timeZone: "UTC",
        });
      }
      if (p === base && req.method === "POST") {
        const id = body.id ?? `ev${++state.seq}`;
        cal.version += 1;
        const event = {
          kind: "calendar#event",
          etag: `"${cal.version}"`,
          status: "confirmed",
          htmlLink: `https://calendar.stub/event?eid=${id}`,
          created: new Date().toISOString(),
          updated: new Date().toISOString(),
          ...body,
          id,
          _v: cal.version,
        };
        cal.events.set(id, event);
        const { _v, ...out } = event;
        return send(res, 200, out);
      }
      const one = new RegExp(`^${base}/([^/]+)$`).exec(p);
      if (one) {
        const id = decodeURIComponent(one[1]);
        const existing = cal.events.get(id);
        if (req.method === "GET") {
          if (!existing || existing.status === "cancelled")
            return send(res, 404, googleError(404, "notFound", "Not Found"));
          const { _v, ...out } = existing;
          return send(res, 200, out);
        }
        if (req.method === "PATCH" || req.method === "PUT") {
          if (!existing) return send(res, 404, googleError(404, "notFound", "Not Found"));
          if (existing.status === "cancelled")
            return send(res, 410, googleError(410, "deleted", "Resource has been deleted"));
          cal.version += 1;
          const merged = req.method === "PUT" ? { ...body, id } : { ...existing, ...body, id };
          merged.status = merged.status ?? "confirmed";
          merged.updated = new Date().toISOString();
          merged.etag = `"${cal.version}"`;
          merged._v = cal.version;
          cal.events.set(id, merged);
          const { _v, ...out } = merged;
          return send(res, 200, out);
        }
        if (req.method === "DELETE") {
          if (!existing) return send(res, 404, googleError(404, "notFound", "Not Found"));
          if (existing.status === "cancelled")
            return send(res, 410, googleError(410, "deleted", "Resource has been deleted"));
          cal.version += 1;
          existing.status = "cancelled";
          existing._v = cal.version;
          return send(res, 204, null);
        }
      }
    }

    return send(res, 404, googleError(404, "notFound", `stub: no route ${req.method} ${p}`));
  });
}

if (process.argv[1]?.endsWith("fake-google.mjs")) {
  const port = argPort();
  createServer(port).listen(port, "127.0.0.1", () => {
    console.log(`fake-google listening on http://127.0.0.1:${port}`);
  });
}
