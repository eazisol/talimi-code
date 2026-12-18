# FFmpeg / FFprobe for chunked lecture transcription (owner installs manually)

Why: `gemini-3.5-transcribe` accepts at most 98,304 input tokens (about 65 minutes at 25 audio tokens/s, 1 hour documented) per request.
Recordings longer than 30 minutes are cut into 15-minute chunks (hard maximum 30 minutes) with FFmpeg, transcribed one chunk at a
time, and merged in order. A chunk the model still refuses is split in two automatically. Without FFmpeg, recordings over 30 minutes
are refused with a clear message and **nothing is sent to or billed by Google**; shorter lectures are not affected.

Scope: portable install in its own folder. **No global PATH change, no IIS, PHP or CPA change.** The application reads two absolute
paths from `backend/.env` (infrastructure settings, not editable from the Admin UI).

## Verified on 2026-12-08 (developer machine, same commands as below)
- Download `https://www.gyan.dev/ffmpeg/builds/ffmpeg-release-essentials.zip` (119,467,219 bytes) matched the published
  `ffmpeg-release-essentials.zip.sha256`: `b9bbbb3acece000cbeec994f856649354e52c773807841e78908374b24d658fd`.
- Build: `ffmpeg version 9.1-essentials_build-www.gyan.dev` (gcc 16.2.0). `ffmpeg.exe` SHA-256 `ed8f66cb877087a96f5bbb40a2944f0e764f2ad8870d5cb647360d912e62bc07`,
  `ffprobe.exe` SHA-256 `df0199f606faa88e9ad192732a7c3987acfb647663534c297772e17730611a08`. A newer release will have other hashes: always compare the zip with the checksum file published next to it.
- Used by absolute path only (`TALIMI_TEST_FFMPEG_DIR` for the tests, `FFMPEG_BINARY`/`FFPROBE_BINARY` for the app); PATH was never changed.
- Real-media suite `backend/tests/Feature/RealFfmpegMediaTest.php` (16 tests, Gemini mocked, FFmpeg NOT mocked): WAV, MP3, M4A, WebM/Opus, MP4 and WebM with a real video track
  (only the audio track is uploaded), 30/60/90/120-minute recordings with a silent stretch, speech crossing every chunk boundary, corrupted and truncated files, wrong declared length, interrupted-and-resumed.
  Run: `TALIMI_TEST_FFMPEG_DIR=<folder with ffmpeg and ffprobe> php artisan test tests/Feature/RealFfmpegMediaTest.php` (skipped when unset).
- What FFmpeg does here: `ffprobe` length, `ffmpeg ... -f null -` decode pass (real decoded length), `silencedetect` (silent chunks are never sent), and per chunk
  `-ss <start> -t <length> -i <file> -vn -ac 1 -ar 16000 -c:a libmp3lame -b:a 48k` (argument arrays, no shell).

## Windows server (portable)

Run in an elevated or normal PowerShell as the user that owns the app folder. Adjust `$Dir` if you prefer another folder.

```powershell
$Dir = 'C:\talimi\tools\ffmpeg'
New-Item -ItemType Directory -Force $Dir | Out-Null
$Zip = Join-Path $env:TEMP 'ffmpeg-release-essentials.zip'

# 1. Download the official essentials build (gyan.dev, linked from ffmpeg.org/download.html) and its published SHA-256.
Invoke-WebRequest 'https://www.gyan.dev/ffmpeg/builds/ffmpeg-release-essentials.zip' -OutFile $Zip
$Expected = (Invoke-WebRequest 'https://www.gyan.dev/ffmpeg/builds/ffmpeg-release-essentials.zip.sha256').Content.Trim()

# 2. Verify the checksum BEFORE extracting. Stop if it differs.
$Actual = (Get-FileHash $Zip -Algorithm SHA256).Hash
if ($Actual -ne $Expected.ToUpper()) { throw "Checksum mismatch: $Actual vs $Expected" }

# 3. Extract only ffmpeg.exe and ffprobe.exe into the portable folder.
Expand-Archive $Zip -DestinationPath (Join-Path $env:TEMP 'ffmpeg-extract') -Force
Get-ChildItem (Join-Path $env:TEMP 'ffmpeg-extract') -Recurse -Include ffmpeg.exe, ffprobe.exe | Copy-Item -Destination $Dir -Force

# 4. Smoke test (prints versions; does not touch PATH).
& "$Dir\ffmpeg.exe" -version | Select-Object -First 1
& "$Dir\ffprobe.exe" -version | Select-Object -First 1
```

Add to `backend\.env` (same folder as the other infrastructure values):

```
FFMPEG_BINARY=C:\talimi\tools\ffmpeg\ffmpeg.exe
FFPROBE_BINARY=C:\talimi\tools\ffmpeg\ffprobe.exe
# Optional tuning (defaults shown): chunk length in seconds (max 1800), attempts per chunk
TRANSCRIBE_CHUNK_SECONDS=900
TRANSCRIBE_MAX_CHUNK_ATTEMPTS=3
```

Then, from `backend\`:

```powershell
php artisan migrate --force          # creates lecture_transcript_chunks and ai_requests.thought_tokens (additive)
php artisan config:clear; php artisan config:cache
php artisan queue:restart            # workers pick up the new code and paths
```

The worker account must be able to execute both files and write to `backend\storage\app\tmp` (chunks are written there and deleted
after each lecture).

## Linux server (static build)

```bash
D=/opt/talimi/ffmpeg; sudo mkdir -p $D && cd /tmp
curl -fLO https://johnvansickle.com/ffmpeg/releases/ffmpeg-release-amd64-static.tar.xz
curl -fLO https://johnvansickle.com/ffmpeg/releases/ffmpeg-release-amd64-static.tar.xz.md5
md5sum -c ffmpeg-release-amd64-static.tar.xz.md5          # must print OK
sudo tar -xJf ffmpeg-release-amd64-static.tar.xz --strip-components=1 -C $D --wildcards '*/ffmpeg' '*/ffprobe'
$D/ffmpeg -version | head -1
# backend/.env:  FFMPEG_BINARY=/opt/talimi/ffmpeg/ffmpeg   FFPROBE_BINARY=/opt/talimi/ffmpeg/ffprobe
```

## Verify after deployment (owner-approved live test, inside the USD 5 budget)
1. Upload a 90-minute compressed (MP3/M4A) QA recording with a dedicated QA account.
2. The lecture shows progress moving between 20 % and 54 % while chunks complete; status ends `ready`.
3. Admin > Expenses: one `transcribe` row per chunk with input/output/thinking tokens and `calculated` cost.
4. If the worker log shows `Transcription chunk exceeded the model input limit and was split`, adaptive splitting worked.

## Rollback
Remove the two `.env` lines and run `php artisan config:cache; php artisan queue:restart`. Lectures up to 30 minutes continue as before;
longer ones are refused with the "temporarily unavailable" message. The migration is additive and can stay.
