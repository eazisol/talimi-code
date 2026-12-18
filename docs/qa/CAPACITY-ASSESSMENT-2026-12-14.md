# Talimi + NOA shared-server capacity assessment (2026-12-14)

Written for: the project owner and the server administrator. Status: **partial. Server-side measurements are not taken yet** (they need an administrator on the server). Nothing was load-tested, nothing on the server or NOA (CPA) was touched, and no request was made to NOA.

## 1. What is known (evidence)

| Fact | Source |
| --- | --- |
| Talimi and the NOA/CPA application share one Windows VPS running IIS; Talimi's pool is isolated by ACL design that is **designed but not applied**. | `docs/release/CPA-ISOLATION.md` section 1, 6 |
| CPU, RAM, disk and pool sizing of the VPS are **not recorded** anywhere in the repository. | repository search (no hits) |
| External view of Talimi staging API under a single sequential client (138 GET calls, student and provider, 69 routes): median 680 ms, p95 951 ms, max 2,271 ms, 0 x HTTP 5xx. This is **not a load test** and includes the internet round trip from the tester's PC. | `live-acceptance-2026-12-14/api-sweep.json` |
| Heavy AI work runs at Google (Gemini). The server's own heavy work is: PHP request handling, queue workers, FFmpeg/FFprobe for recordings over 30 minutes (chunks of 15 min), PDF generation (dompdf), the Reverb WebSocket process and MySQL. | `config/media.php`, `docs/deployment/FFMPEG_SETUP.md`, `PdfService`, AGENTS.md |
| Scheduler is **off** (no owner approval), so no scheduled jobs add load today. | AGENTS.md (Zoom section) |

## 2. What is not known (do not quote as fact)

CPU model and cores, RAM, free disk, IIS pool limits, PHP settings (OPcache, FastCGI processes), how many queue workers run, MySQL placement and memory, NOA's own peak hours and resource use, and whether both sites peak together. The 680 ms median could come from the network, cold PHP, no OPcache or a loaded server: **the data cannot separate these**.

## 3. How to measure without disrupting anything

`deploy/windows/Measure-Capacity.ps1` (new, read-only, parse-checked here, **not run**). The server administrator runs it for 30-60 minutes that include a busy period and, ideally, one lecture upload:

- samples CPU, run queue, memory, disk, network, IIS request queues every 15 s;
- groups `w3wp` memory by application pool so Talimi and NOA are separated (names and memory only);
- watches php, ffmpeg, mysqld, node processes;
- writes `capacity.json` and `capacity.csv`; reads nothing inside any web root; changes nothing; adds about 1-2 % CPU.

Owner approval needed only to run it on the server (it is read-only, but it is the owner's server).

## 4. Workload model for the sizing (assumptions, to be replaced by the measurements)

| Activity | Server resource | Notes |
| --- | --- | --- |
| Browsing the app (API calls) | CPU + RAM per PHP request | about 0.7 s per call seen from outside |
| Lecture processing | FFmpeg CPU for recordings over 30 min; upload bandwidth and disk; one queue worker per job | transcription itself is at Google |
| PDF export | dompdf memory; **a headless browser (needed for Hebrew/Arabic PDFs, L-8) adds roughly a few hundred MB per render and CPU spikes** | this is the main new capacity risk from the client feedback |
| Background question generation (ST-1) | queue workers and notifications | more concurrent jobs |
| Realtime chat | Reverb process, many idle sockets | light per socket |
| Zoom/Google/Stripe webhooks | short PHP requests | light |
| AI quality plan | extra Gemini calls, little server load; **no local Whisper/aligner on this server** | see `AI-QUALITY-IMPROVEMENT-PLAN.md` |

## 5. Recommendations (conditional on the measurements)

1. Run the measurement first. Decide with these thresholds: sustained CPU above 70 % or memory committed above 80 % at normal load means the machine is already the limit for two applications.
2. Keep local transcription/alignment (client's Whisper approach) **off** this server.
3. For the headless-browser PDF renderer: run it in a separate queue with concurrency 1 and a memory limit, or on a small separate worker, so it cannot starve NOA's pool.
4. Cap concurrent lecture processing per server (queue workers fixed, not auto-scaling) until the numbers exist.
5. If NOA and Talimi both peak in the same hours or the measurements show headroom below the thresholds, move Talimi to its own VPS first (this also removes the ACL-isolation dependency). A proposal for sizes can only follow the real figures; sizes quoted without them would be guesses.
6. A **load test** (to know how many concurrent students fit) needs a separate approval, a window agreed with NOA's owner, and a disposable copy or a staging window. Not done.

## 6. Status

| Item | Status |
| --- | --- |
| Measurement script prepared | done (not run) |
| Server measurements | BLOCKED_EXTERNAL: administrator must run the script |
| External latency baseline | done (single client) |
| Scaling recommendation | conditional, final only after measurements |
| Load test | not approved, not run |
