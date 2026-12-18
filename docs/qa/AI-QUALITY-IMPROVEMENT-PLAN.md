# Talimi AI summary quality: improvement plan (2026-12-14)

Written for: the project owner and the engineers who will build it. Status: **plan only**. No code was changed and **no paid AI call was made** for this document.

Sources read in full: the client's `feedbacks.zip` (README, `lecture_clean.py` = the original code, `Lecture-Studio.zip` = the improved code, `results/` = the reference study guide, flashcards, review sheet, reading map, checks, the Hebrew comparison, `edition.json`), and Talimi's `GeminiService`, `ChunkedTranscription`, `PdfService`, `pdf/summary.blade.php` and the 2026-12-08 AI cost report.

Not available to me: the client's `LAWYER.pdf` (Talimi's output that the comparison criticises) is **not in the zip or the repository**, and I did not listen to the 71 min 54 s recording. Statements about Talimi's output below that come from the client's comparison are labelled "client-reported" and have to be re-measured on a real run.

## 1. What the client's reference actually is (read this before comparing)

| Fact | Evidence |
| --- | --- |
| The reference study guide is an **edited publication**: local Whisper transcription + "additional multilingual checking and editorial research" + manual editing. | `README.md`: "an edited publication ... A paid generation attempt returned an exhausted balance. The automated writing and review stages were tested with mock responses." |
| The client's own comparison says it is **not a controlled comparison of two automated systems**. | `Comparison-he.md`, conclusion: a fair comparison needs unedited automated output on several lectures with blind scoring. |
| The six source links (Israel Tax Authority letter, Chambers, Cooley GO, YC, Stripe, SEC) and the worked examples ("price 10 dollars, 8,000 shares") were added **by hand**; the code strips model-made links (`draft.pop('sources')`) and the prompt says "No external URLs". | `studio/editor.py` lines 189-191; `edition.json` `sources`. |
| So the target "equal to or better than the reference" is a **human-edited document**. An automated pipeline can match its structure, timestamps and checking. It cannot match its externally researched content unless that content is a separate, human-reviewed, clearly labelled layer. | |

Everything in this plan keeps three labels apart: **AUTOMATED** (model output, validated by code), **REVIEWED** (a person checked it), **RESEARCHED** (external sources added by a person). Talimi must never present AUTOMATED text as REVIEWED or RESEARCHED.

## 2. Side by side: client code vs Talimi

| Stage | Original client code (`lecture_clean.py`) | Improved client code (`studio/`) | Talimi today |
| --- | --- | --- | --- |
| Transcription | Local Whisper large-v3, plain text | Local faster-whisper on CPU; **segments with start/end times**; `asr-review.json` flags repeats, language switches and gaps | Gemini transcribe model (`gemini-3.5-transcribe`), `verbatim` mode, optional single language hint, **plain text, no segment times**; recordings over 30 min in persistent chunks |
| Splitting | 3,500-token slices, each summarised alone (no global view) | Batches on segment boundaries, never cut a segment, **coverage check** that every segment is present once | Whole transcript in one prompt |
| Understanding | none | Optional evidence extraction per batch (over 36k tokens), then an **outline/plan** across the whole lecture | none |
| Writing | gpt-4-turbo, temperature 0.5, free Markdown | JSON schema: pages, blocks (`text`, `case`, `table`, `flow`), per-page lead, recall question and answer, glossary (up to 14); temperature 0.1; "anchor facts in segment IDs" | One prompt asking for topics, concepts, terms, sections as Markdown (`GeminiService::summarize`) |
| Checking | none | **Review stage** returns minimal verbatim edits; edits apply only when the string is unique; **deterministic checks** (acronym drift such as SBA, discount inversion, missing currency, boilerplate, artefacts); validator rejects repeated paragraphs, bad tables/flows | Only an empty-summary check |
| Time links | none | every page has a `ref`, rendered as a time button; local reader seeks the audio (58 buttons in the reference) | none |
| Tables / diagrams | none | model supplies **data** (table rows, 2-5 step flows); the program draws them | tables only if the model writes Markdown; diagrams client-reported as broken (question marks) |
| Study material | none | 21 flashcards, one-page review sheet, glossary, reading map | 8-15 flashcards; no review sheet |
| Output | DOCX | PDF, DOCX, HTML, CSV | Rich text; PDF through dompdf (DejaVu Sans, no bidi/shaping) |
| Reproducibility | none | prompt+model+cap fingerprint cache; `usage.json` per stage; replay without a key | `ai_requests` rows with cost status |
| Language | English output only; mixed-language passages "need review" | English only (`Output notes target English`) | Output in the summary's language (EN/AR/HE) |

Important differences for Talimi's product: the client's tool writes **English only**. Talimi serves Hebrew, Arabic and English students, so ideas must be ported, not the code.

## 3. Gaps and fixes, by the ten areas you listed

| Area | Gap (evidence) | Improvement | Needs paid AI to build? |
| --- | --- | --- | --- |
| Transcription accuracy | Client-reported: "SBA" instead of "SPA" came from the first-pass transcript. Talimi has no way to bias the recogniser or to flag doubtful passages. | (a) pass course/subject vocabulary as a hint wherever the provider supports it (to be verified by one cheap 3-5 min test); (b) after transcription, run a **term normaliser** against an admin-managed subject lexicon (SPA, AOA, CLA, SAFE, MFN ...); (c) add an `asr-review` style report: repeated phrases, long gaps, language switches | (a) one test only |
| Technical terminology | Hard-coded legal checks exist only in the client's code. | Subject **lexicons and "verify" rules as Platform Settings / admin data** (per AGENTS.md "admin-manageable"), not constants: expansions, forbidden confusions (SBA to SPA), unit/currency rules | no |
| Content completeness | Talimi summarises the whole text at once: long lectures lose detail. Client README: "Automatic checks cannot establish that every word was recognised." | Segment the transcript, number segments, **coverage check** (every segment referenced or deliberately dropped), map-reduce evidence for long lectures, keep audience questions and examples | needs a test run (see section 7) |
| Structure and depth | Prompt asks for four generic bullets. | Planned outline first, then a **fixed JSON structure**: per page lead, blocks, recall question; length targets by lecture duration (client: 6-9 pages/hour "study", 9-14 "full") | test run |
| Tables and diagrams | Model draws diagrams as text; client-reported "question marks instead of arrows". | The model returns **data** (rows, 2-5 step flows). Talimi renders tables and flow diagrams itself (SVG/HTML), so no glyph or direction problem. Same renderer for RTL. | no |
| Timestamp references | None: the transcript has no times. | Obtain segment times (see section 4 options), store them per lecture, keep `ref` per page/block, show clickable time chips that seek the stored recording on the summary page | one cheap test for provider timestamps |
| Study material quality | 8-15 generic flashcards; quiz is multiple choice only (ST-5). | Cards built from pitfalls and contrasts, plus glossary cards; stored answers, key points; one-page review sheet; reading map (all supplied by the same validated JSON, one extra pass) | test run |
| Multilingual accuracy | One language hint per lecture; Hebrew question inside an English lecture (client reference at 45:42) is a code-switch case. Arabic/Hebrew PDF scrambled (L-8). | test whether more than one language code is accepted; keep Latin terms in their original script inside RTL text (the client's prompt rule); fix RTL rendering (L-8) before judging Arabic/Hebrew quality | one cheap test |
| Quality validation | No post-checks. | Port the validator ideas: structural validation, duplicate paragraph rejection, **numbers/currency check** (every number in the summary must appear in the transcript), acronym-expansion check, unresolved-issue list shown to the student as "verify" flags; plus a **golden check set** (section 6) | no |
| Processing time and cost | Summary today is about USD 0.014 per lecture (measured, 30 min); pipeline total 0.0142 + 0.00531 per minute (extrapolated). | See section 5. A multi-stage pipeline raises the text cost but transcription stays 80-85 % of the total. | estimate only |

## 4. Recommended architecture (extend, do not replace)

Keep: queued jobs, chunked transcription, the provider contract (`AiSummaryProvider`), the fallback models, usage/cost recording, the admin-managed model settings. Add stages **behind the same job**, each cached and individually retryable, each writing an `ai_requests` row:

1. **Transcribe** (existing). Option A: ask the transcribe model for timestamps (needs one cheap test). Option B: keep text-only and obtain times by splitting at the chunk boundaries we already persist (`lecture_transcript_chunks`) and aligning sentences, which only gives chunk-level times (every 15 minutes at most, too coarse). Option C: a local aligner on the server, **not recommended** (CPU on the shared server, see the capacity assessment). Decision depends on test A.
2. **Segment and number** the transcript (code, no AI).
3. **Plan** the lecture across all segments (outline, examples, term mapping).
4. **Write** to a JSON schema (Gemini structured output), 2-5 blocks per page; tables and flows as data.
5. **Review**: model returns minimal verbatim edits; code applies only unique matches (client method); plus deterministic checks and the lexicon.
6. **Render** in Talimi's own renderer (HTML to PDF through a headless browser, which also fixes L-8), with time chips, flows and tables.
7. **Label** the output AUTOMATED in the UI and exports. A teacher/provider or the student may mark sections REVIEWED. External references are a separate optional layer, written by people.

Why not copy the client's local Whisper: it runs on CPU at the cost of server time, and Talimi shares a Windows VPS with another application (see `docs/release/CPA-ISOLATION.md`). A local aligner or Whisper there would need the owner's capacity decision first.

## 5. Cost and time (all figures are labelled; none is billed)

Baseline (MEASURED/CALCULATED, FINAL-AI-COST-REPORT 2026-12-08): about USD 0.0142 + 0.00531 per audio minute; 31.2 min = 0.180. For the client's 71.9 minute recording the **extrapolated** current pipeline cost is about USD 0.40.

Added stages, **ESTIMATED from token arithmetic** (not measured): for about 16k transcript tokens, plan + draft + review is roughly 75k input and 17k output tokens. At the listed gemini-3.6-flash rates (USD 0.75 / 3.75 per million, to 2026-12-31) that is about USD 0.12 for the text stages, against about USD 0.014 for the single-prompt summary today. Net extra about USD 0.10 per lecture hour (roughly +25 %); from 2027-01-01 the text price doubles (USD 1.50 / 7.50), so about +USD 0.2. Hebrew and Arabic tokenise longer, so treat the figure as a lower bound. Wall-clock time grows by the extra calls (estimate 1-3 minutes per lecture on top of transcription, **unmeasured**).

Controls: stage-level cache so a retry never repeats paid work; one `Unknown` cost is never 0; each stage visible in Admin > Expenses; a per-lecture cap in Platform Settings.

## 6. Proving "equal to or better than the reference"

1. **Golden checklist** from the client's own comparison (`Comparison-he.md`, 8 spot checks): SPA expansion (not SBA); the 100-share down-round example at 11:18-12:46; no-shop of two months as the lecturer's example; the secret-recipe data-room example at 25:02-26:50; the 8 % interest on USD 1 million nuance (41:42, 45:42, 60:16); discount versus price paid (56:47-59:50); the USD 20 million test as an individual-investor figure (64:30-65:50); the MFN election example (69:46-71:25). These are **the client's readings of the recording**; a person must confirm each against the audio before they become test oracles.
2. **Blind, multi-lecture test** as the client's own conclusion asks: at least three different lectures (Law plus two other subjects, one Hebrew, one Arabic), automated-only output, scored on a shared rubric (accuracy, completeness, structure, terminology, usefulness for revision) by someone who does not know which system wrote it.
3. **Automatic gates** in CI: numbers present in the source, acronyms expanded, no duplicate paragraphs, flows and tables valid, every page has a time reference, zero rendering artefacts in EN/AR/HE PDFs.

## 7. Budget and what I did not do

- Authorised test budget on record: **at most USD 5 total** (about USD 1.3 already used, calculated, as of 2026-12-08, `FINAL-AI-COST-REPORT.md` section 6). Spend after that date is **not reconciled**; the Admin > Expenses dashboard on staging is the source and I have no admin session. Until the owner gives the remaining figure, **no paid call is made**.
- If approved, the cheapest useful first run is not the 72 minute file. Order: (1) a 3-5 minute clip for the timestamp and multi-language-hint tests (about USD 0.03-0.05 each, extrapolated); (2) one full run of the client recording through the new stages (about USD 0.5-0.6 including the extra stages, extrapolated; this recording also needs the chunked path, so FFmpeg on staging must exist).
- Free work available now: segmenter, validators, lexicon rules, renderer, golden checks and unit tests with canned model outputs (mocked, never reported as live quality).

## 8. Delivery order

| Step | Content | Paid AI | Depends on |
| --- | --- | --- | --- |
| 1 | RTL-safe renderer + flows/tables as data (L-8) | no | owner OK for a headless browser |
| 2 | Segmenter, validators, lexicon (admin data), golden checks | no | none |
| 3 | JSON-schema writing + review stage behind a Platform Setting (off by default) | tests only, mocked | step 2 |
| 4 | Timestamps and time chips | one small test | provider test result |
| 5 | Study material (cards, review sheet, stored answers) tied to ST-5 | later run | owner go-ahead on ST-5 |
| 6 | Quality run on three lectures | yes, budgeted | remaining budget confirmed |
| 7 | External research layer | not planned | outside current scope; legal-claims modules are on hold |

Everything above is a proposal inside the approved AI scope. Step 7 and anything that adds legal or external claims stays out until the owner approves.
