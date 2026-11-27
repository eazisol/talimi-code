# Reverb on staging: why chat reports `broadcasted: false`, and what the server needs

Status 25 Nov 2026. App code is correct; every change below is **server-side** and needs the
server owner. Nothing here has been applied. No secrets are written in this file.

## Evidence (read-only, from outside)

| Probe against `https://api-staging.talimi.co` | Result |
| --- | --- |
| `GET /app/<app-key>` with WebSocket upgrade headers (this is the browser socket path) | `404`, served by **IIS -> PHP -> Laravel's 404 page** |
| `GET /apps/<app-id>/events` (this is the publish path Laravel's broadcaster calls) | `404`, same Laravel 404 page |
| `GET /up` | `200` |
| Every chat send (`POST /conversations/{id}/messages`) | `201` with `"broadcasted": false`, 1.4 - 2.2 s |

So IIS hands `/app/*` and `/apps/*` to PHP, nothing proxies them to a Reverb process. Either Reverb is
not running, or no reverse proxy exists, or both.

## What has to be true

1. **A Reverb process is running** on `127.0.0.1:8081` (`deploy/windows/Run-Reverb.ps1`, installed by
   `Install-BackgroundServices.ps1 -Enable`, which has not been approved). Check with:
   `netstat -ano | findstr :8081` on the server.
2. **Laravel publishes to the local Reverb**, not to the public host (server `.env`, no quotes needed):
   ```
   BROADCAST_CONNECTION=reverb
   REVERB_HOST=127.0.0.1
   REVERB_PORT=8081
   REVERB_SCHEME=http
   REVERB_SERVER_HOST=127.0.0.1
   REVERB_SERVER_PORT=8081
   REVERB_ALLOWED_ORIGINS=https://staging.talimi.co
   ```
   (`REVERB_APP_ID`, `REVERB_APP_KEY`, `REVERB_APP_SECRET` must already be set and identical for the
   server and for the Vercel build key.) Then `php artisan config:clear` (or `optimize`) and recycle
   the app pool. With this, the **publish no longer depends on IIS at all**.
3. **Browsers reach Reverb over WSS through IIS.** Install *URL Rewrite*, *Application Request Routing*
   (enable proxy) and the *WebSocket Protocol* Windows feature, then add rules **above** Laravel's
   `index.php` rule in the site's `web.config`:
   ```xml
   <rule name="Reverb socket" stopProcessing="true">
     <match url="^app/(.*)" />
     <action type="Rewrite" url="http://127.0.0.1:8081/app/{R:1}" />
   </rule>
   <rule name="Reverb events" stopProcessing="true">
     <match url="^apps/(.*)" />
     <action type="Rewrite" url="http://127.0.0.1:8081/apps/{R:1}" />
   </rule>
   ```
   and keep `webSocket` enabled for the site. `/broadcasting/auth` stays on Laravel (it is under
   `/api/v1/broadcasting/auth`).
4. **The frontend build knows the public socket host** (Vercel project env, rebuilt after changing):
   ```
   VITE_REVERB_APP_KEY=<same public key>
   VITE_REVERB_HOST=api-staging.talimi.co
   VITE_REVERB_PORT=443
   VITE_REVERB_SCHEME=https
   ```
   `VITE_REVERB_HOST` must **not** be `127.0.0.1`: that value is for the server `.env` only.

## How to verify after the change

1. On the server: `php artisan realtime:check` (new command, committed in 0a1cf5c). Expected last line:
   `Reverb answered (...)`. A 404 means the publish path is still not routed; "connection refused" or a
   timeout means Reverb is not running or host/port are wrong; 401 means key/secret mismatch.
2. Send a chat message: the response must say `"broadcasted": true` and take well under a second.
3. Open the same conversation as two users in two browsers: the message must appear on the other side
   without waiting for the long poll (check the Network tab for a `wss://api-staging.talimi.co/app/...`
   connection in state 101).

## Fallback

Chat keeps working without Reverb (long polling). The only effects of the current state are the 1.4-2.2 s
publish wait on every send and no instant delivery.
