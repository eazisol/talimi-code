# Talimi AI Learning — Tech Stack

## Frontend (`frontend/`)
- **Framework:** React 19 + TanStack Start / Router (SSR), TypeScript 5.8
- **Build:** Vite 8, Nitro (node-server / Cloudflare Workers via Wrangler)
- **UI:** Tailwind CSS 4, shadcn/ui (Radix), Recharts
- **Data:** TanStack Query, Zod, react-hook-form
- **Realtime:** Laravel Echo + Pusher protocol (Reverb)
- **Media:** ffmpeg.wasm (in-browser audio processing)
- **Auth/other:** Laravel Sanctum bearer tokens (`src/lib/api.ts`), custom i18n (EN/AR/HE)
- **Dev:** `cd frontend && npm run dev` → http://localhost:8080
- **Build:** `npm run build` (Cloudflare preset default), `NITRO_PRESET=vercel npm run build` (Vercel, see README), `npm run build:node` (Node server)
- **Build wiring:** `@lovable.dev/vite-tanstack-config` is kept only as a Vite/TanStack/Nitro config helper (it bundles the plugin setup); no Lovable service is used

## Backend (`backend/`)
- **Framework:** Laravel 13, PHP 8.3
- **Auth:** Sanctum (token), Socialite (Google login)
- **Database:** SQLite (local dev, `backend/database/database.sqlite`); MySQL 8 (production, per `backend/README.md`); queue on database driver
- **Realtime:** Laravel Reverb (WebSockets)
- **Queue:** database queue — `ProcessLectureJob` (lecture transcription + summary)
- **AI:** Google Gemini + OpenAI (transcription, summaries)
- **Integrations:** Google Calendar, payments (`PaymentService`, webhooks), email (`EmailService`)
- **Files/PDF:** S3-compatible storage (AWS), DomPDF, HTML Purifier
- **Tests:** PHPUnit 12 · **Lint:** Pint
- **Dev:** `php artisan serve` → http://127.0.0.1:8000/api/v1

## Mobile (`mobile/`)
- Capacitor 8 wrapper (Android + iOS) around the web build

### Mobile run
Mobile app ek WebView hai jo `capacitor.config.ts` ke `server.url` (abhi **production** `https://beta.talimi.co`) ko load karti hai, local app ko nahi.

```bash
cd mobile
npm install
npm run doctor          # setup check
npm run sync            # config/plugins native projects mein sync
npm run open:android    # Android Studio (JDK 21 chahiye)
npm run open:ios        # Xcode (sirf macOS)
# ya direct: npm run run:android / npm run run:ios
# debug APK: npm run build:android:debug
```

**Local app mobile par test karne ke liye:**
1. Phone/emulator aur PC same Wi-Fi par hon; frontend (`cd frontend && npm run dev`) chalay (port 8080).
2. `mobile/capacitor.config.ts` mein `server.url` = `http://<PC-LAN-IP>:8080/login?talimi_app=1`, `cleartext: true`, aur `allowNavigation` mein wahi IP add karein.
3. `frontend/.env.local` mein `VITE_API_BASE_URL=http://<PC-LAN-IP>:8000/api/v1` rakhein, aur backend `php artisan serve --host=0.0.0.0` se chalayein.
4. `npm run sync` phir app run karein. (Android emulator mein PC ka IP `10.0.2.2` hota hai.)

Test ke baad `server.url` wapas production par kar dein.

## Testing
- E2E: Playwright (`e2e/`) — `node e2e/run-all.mjs` from the repo root (disposable DB copy, starts its own servers); manual setup in `e2e/README.md`
- Backend: PHPUnit (`backend/tests`) — `cd backend && php artisan test`
- Frontend: `npx tsc --noEmit` and `npm run lint` from `frontend/`

## Requirements

| Tool | Version | Kis liye |
|---|---|---|
| Node.js | 22+ (tested 22.x) | Frontend, mobile CLI |
| npm | 10+ (ya bun, `bun.lock` hai) | Packages |
| PHP | 8.3+ (ext: sqlite, mbstring, openssl, curl, fileinfo, gd/zip) | Backend |
| Composer | 2.x | PHP packages |
| Git | any | Version control |
| Chrome/Chromium | latest | Web testing, Playwright |

### Windows
- Sab kuch chalta hai (web + backend + Android). iOS **nahi** ban sakti.
- Install: `winget install OpenJS.NodeJS.LTS PHP.PHP.8.3 Composer.Composer Git.Git`
- Android: Android Studio + JDK 21

### macOS
- Web + backend + Android + **iOS** (sirf yahan).
- Install: `brew install node php composer git`
- iOS: Xcode (latest) + Command Line Tools (`xcode-select --install`), iOS Simulator; deployment target iOS 15+. Dependencies Swift Package Manager (`CapApp-SPM`) se aati hain, CocoaPods zaroori nahi.
- Android: Android Studio + JDK 21

### Linux
- Web + backend + Android (iOS nahi).
- Install (Ubuntu): `sudo apt install nodejs npm php8.3-cli php8.3-sqlite3 php8.3-mbstring php8.3-curl php8.3-xml php8.3-zip composer git`
- Android: Android Studio + JDK 21

### Android (mobile)
- Android Studio (latest) + JDK **21** (`JAVA_HOME` set)
- Android SDK Platform **36**, Build-Tools, Platform-Tools (`adb`)
- minSdk 24 (Android 7.0+), targetSdk 36
- Emulator ya USB-debugging wala phone

### iOS (mobile, sirf macOS)
- Xcode + iOS Simulator ya real device (Apple ID / signing profile)
- iOS 15.0+

### Optional services (full features ke liye)
- Reverb (WebSocket) — `php artisan reverb:start`
- Queue worker — `php artisan queue:work`
- API keys in `backend/.env`: Gemini, OpenAI, Google OAuth (Calendar/login), payments webhook secret, AWS S3 (optional)

## Repository layout
See [README.md](README.md): `frontend/`, `backend/`, `mobile/`, `e2e/`, `docs/`, `audit/` are separate modules.

## Roles
Student · Mentor · Admin

## Local run
```bash
# backend
cd backend && php artisan migrate && php artisan serve
# optional: php artisan reverb:start --port=8081 ; php artisan queue:work
# frontend
cd frontend && npm install && npm run dev
```
