> **SUPERSEDED (2026-11-27):** the status counts in this file are a snapshot and no longer match the requirement rows.
> The single authoritative 114-ID tracker is `docs/requirements/CLIENT_MEETING_2026-11-25.md`
> (CSV: `audit/remediation/meeting-114-tracker-2026-11-27.csv`). Do not quote counts from this file.

# Talimi — Client Meeting Deliverables 2026-11-25

Prepared: 2026-11-26 | Status: **Implemented; not committed / not deployed**

---

## Batch 4 — Advanced Summary Editor (CM-B4)

### What was built

| Feature | File(s) | Status |
|---|---|---|
| Multi-colour highlighting (yellow/green/blue/pink palette) | `frontend/src/routes/summaries.$id.tsx` | ✅ Implemented |
| Undo / redo buttons in selection toolbar | `frontend/src/routes/summaries.$id.tsx` | ✅ Implemented |
| Table insertion (2-column table scaffolded at caret) | `frontend/src/routes/summaries.$id.tsx` | ✅ Implemented |
| Image insertion — secure upload → public URL → `<img>` | `frontend/src/routes/summaries.$id.tsx`, `SummaryController::storeImage` | ✅ Implemented |
| Math formula insertion ($…$ placeholder) | `frontend/src/routes/summaries.$id.tsx` | ✅ Implemented |
| Purify allowlist — `img`, `mark[style]`, `background-color` CSS | `backend/config/purify.php` | ✅ Implemented |
| PDF export — coloured marks, images | `backend/resources/views/pdf/summary.blade.php` | ✅ Implemented |
| FRONTEND_URL footer (no hardcoded domain) | `backend/resources/views/pdf/summary.blade.php` | ✅ Already present, verified |
| `POST /summaries/{id}/images` endpoint | `backend/routes/api.php`, `SummaryController` | ✅ Implemented |
| student-api.ts `uploadSummaryImage()` | `frontend/src/lib/student-api.ts` | ✅ Implemented |

### Key design decisions

- **Colour highlights** use inline `background-color` on `<mark>` elements (4-colour palette matching the PDF blade CSS).  Purify now permits `background-color` in the `summary` CSS allowlist.
- **Image upload** (`POST /summaries/{id}/images`) stores files on the `public` disk under `summary-images/{id}/`.  Files are served from the public URL so dompdf can embed them in PDF exports.  Only the owner of the summary can upload.
- **Undo/redo** delegates to `document.execCommand('undo'/'redo')` — compatible with all modern browsers and the existing contentEditable approach.
- **Table** inserts a 2×3 HTML table scaffold.  The purify `summary` profile already allows table elements.
- **Math** inserts `$formula$` which the existing `simplifyInlineMath` pipeline converts to typeset output on page load.
- **Data URI scheme** (`data:`) added to Purify's `URI.AllowedSchemes` so base64-encoded images survive the sanitiser.

### Tests

**`tests/Feature/B4SummaryEditorTest.php`** — 11 tests, 30 assertions  
- Image upload: accepts jpeg/png/gif/webp, rejects non-image, rejects oversized (>5 MB), enforces ownership, rejects unauthenticated
- Colour highlights: green `#bbf7d0` persisted, all 4 palette colours survive Purify
- Table HTML round-trip through Purify
- `<img>` allowed, `<script>` stripped
- PDF endpoint returns 200 for summary with coloured marks

**`tests/Feature/SummaryRichTextTest.php`** — updated 1 existing test  
- `test_it_strips_inline_styles_and_disallowed_elements`: updated to reflect that `<img src="...">` is now intentionally allowed; dangerous CSS/elements still asserted stripped

**Result: `php artisan test tests/Feature/B4SummaryEditorTest.php` → 11/11 passed**

### Blockers / Not done

- **Graph insertion** (CM-B4): the existing `suggestGraph` AI endpoint returns chart data; a frontend chart component (e.g. recharts) is not yet wired to the editor toolbar.  Marked as a next step.
- **Live Gemini** PDF export: tested locally with dompdf; not live-verified on staging without a real key.

---

## Batch 5 — PDF / Text Summary Generation (CM-B5)

### What was built

| Feature | File(s) | Status |
|---|---|---|
| `source_type` column on lectures (audio/pdf/text/manual) | `database/migrations/2026_11_26_000001_add_source_type_to_lectures_table.php` | ✅ Migration created (NOT run) |
| `document_path` nullable column on lectures | Same migration | ✅ Migration created (NOT run) |
| `audio_path`/`audio_mime`/`audio_size` made nullable | Same migration | ✅ Migration created (NOT run) |
| `Lecture.$fillable` updated | `backend/app/Models/Lecture.php` | ✅ Implemented |
| `GeminiService::extractFromDocument()` | `backend/app/Services/GeminiService.php` | ✅ Implemented |
| `GeminiService::extractTextFromPdf()` — Gemini Files API, native PDF | Same | ✅ Implemented |
| `GeminiService::uploadDocument()` — PDF/generic file upload | Same | ✅ Implemented |
| `AiService::extractFromDocument()` | `backend/app/Services/AiService.php` | ✅ Implemented |
| `ProcessLectureJob` — document branch (pdf/text/manual) | `backend/app/Jobs/ProcessLectureJob.php` | ✅ Implemented |
| `DocumentUploadController` | `backend/app/Http/Controllers/Api/V1/DocumentUploadController.php` | ✅ Implemented |
| `POST /documents`, `GET /documents/{id}` routes | `backend/routes/api.php` | ✅ Implemented |
| `student-api.ts uploadDocument()` | `frontend/src/lib/student-api.ts` | ✅ Implemented |
| `LectureDto.source_type` field | `frontend/src/lib/student-api.ts` | ✅ Implemented |

### Key design decisions

- **Reuses Gemini pipeline**: PDF extraction uses Gemini's native Files API (upload PDF → `generateContent` with `file_data`); no server-side PDF parser library is needed.
- **Text/manual**: the uploaded file or pasted body is read directly from private storage; no AI call for extraction.
- **ProcessLectureJob unchanged contract**: the same job handles all source types.  When `source_type !== 'audio'`, it calls `ai->extractFromDocument()` instead of `ai->transcribe()`. All downstream steps (summarize, flashcards, quiz, glossary, Ask AI) operate on the extracted `transcript` exactly as they do for audio.
- **Duplicate-job prevention**: a `Cache::lock` keyed on `user_id + md5(title)` prevents concurrent double-submits (60-second window).
- **Queue, retry, fail**: inherited from `ProcessLectureJob` — 3 attempts, 60s backoff, `failOnTimeout = true`, `NotificationService::lectureFailed` on permanent failure.
- **Source association**: `Summary.transcript` stores the extracted text; flashcards, quiz, glossary, Ask AI all consume `Summary.content_markdown` and work unchanged.

### Migration (NOT run on live database)

```
backend/database/migrations/2026_11_26_000001_add_source_type_to_lectures_table.php
```

Run only on a copy of the database or on staging after a backup:
```bash
php artisan migrate
```

### Supported sources

| source_type | Input | Extraction method |
|---|---|---|
| `audio` | audio file (unchanged path) | Gemini transcription |
| `pdf` | PDF file ≤ 50 MB | Gemini Files API (native PDF understanding) |
| `text` | .txt / .md file ≤ 2 MB | Read from private storage directly |
| `manual` | raw text body ≤ 150 000 chars | Stored as .txt, read from private storage |

### Tests

**`tests/Feature/B5DocumentSummaryTest.php`** — 14 tests, 58 assertions  
- Validation: pdf/text/manual accept correct inputs; reject wrong mime, missing body/file, invalid source_type, unauthenticated
- `source_type` stored correctly on lecture row
- Duplicate-job prevention via Cache lock → 409
- `ProcessLectureJob` calls `extractFromDocument` for pdf source (mocked AiService)
- `ProcessLectureJob` calls `extractFromDocument` for text source
- `ProcessLectureJob` calls `transcribe` for audio source (extractFromDocument NOT called)
- Flashcards generated from document transcript

**Result: `php artisan test tests/Feature/B5DocumentSummaryTest.php` → 14/14 passed**

### Full regression

```
php artisan test --no-coverage
```
**Result: 1147/1147 passed** (includes B4 + B5 + all existing suites)

TypeScript: `npx tsc --noEmit` → **exit 0**

### Blockers

- **Live Gemini** (PDF extraction): the `GeminiService::extractTextFromPdf()` path requires `GEMINI_API_KEY`. Marked **BLOCKED** without key. The mock test verifies the job routing; real PDF extraction is unverified locally.
- **Migration not applied**: `2026_11_26_000001_add_source_type_to_lectures_table.php` must be run before `DocumentUploadController` can create rows without DB errors (the `source_type` and `document_path` columns do not exist on the current database).
- **Frontend UI**: `uploadDocument()` is in `student-api.ts` but no dedicated upload UI page has been built for Batch 5 yet. The API is functional and testable via curl/Postman.

---

## Files changed

### New files
- `backend/database/migrations/2026_11_26_000001_add_source_type_to_lectures_table.php`
- `backend/app/Http/Controllers/Api/V1/DocumentUploadController.php`
- `backend/tests/Feature/B4SummaryEditorTest.php`
- `backend/tests/Feature/B5DocumentSummaryTest.php`
- `docs/CLIENT_MEETING_2026-11-25.md` (this file)

### Modified files
- `backend/config/purify.php` — `summary` profile: added `img`, `mark[style]`, `background-color`, `data:` URI
- `backend/resources/views/pdf/summary.blade.php` — coloured mark CSS, `img` style
- `backend/app/Http/Controllers/Api/V1/SummaryController.php` — `storeImage()` method
- `backend/app/Models/Lecture.php` — `source_type`, `document_path` in `$fillable`
- `backend/app/Services/GeminiService.php` — `extractFromDocument`, `extractTextFromPdf`, `uploadDocument`
- `backend/app/Services/AiService.php` — `extractFromDocument`
- `backend/app/Jobs/ProcessLectureJob.php` — document branch
- `backend/routes/api.php` — `POST /documents`, `GET /documents/{id}`, `POST /summaries/{id}/images`
- `frontend/src/routes/summaries.$id.tsx` — undo/redo, multi-colour highlight, table insert, image insert, math insert
- `frontend/src/lib/student-api.ts` — `uploadSummaryImage`, `uploadDocument`, `LectureDto.source_type`
- `backend/tests/Feature/SummaryRichTextTest.php` — updated 1 assertion for intentional img-allow change
