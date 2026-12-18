# Client feedback of 13 Dec 2026 (received 14 Dec): analysis of all 43 points

Written for: the project owner. Source: `feedbacks.zip` > `Talimi feedbacks on student.pdf` (24 pages, author Miyas Nassar, 43 items, 9 open questions) plus the AI-quality material (see `AI-QUALITY-IMPROVEMENT-PLAN.md`). Tracker: `CLIENT-FEEDBACK-2026-12-13-TRACKER.csv` (one row per item, 43 rows).

The "evidence basis" column matters: **19 items were checked against the code** (not reproduced live), **13 rest on the client's report only**, and **11 are design requests** with nothing to reproduce. No item was fixed or built in this pass.

## 1. Classification

| Class | Count | Items |
| --- | --- | --- |
| Translation or localization defect | 9 | L-1 to L-8, AI-3 |
| Existing functionality defect | 11 | L-9, AI-2, AI-4, ST-2, F-3, F-4, C-1, C-2, SP-3, M-1, I-1 |
| Approved enhancement (extends a feature inside the approved scope; owner go-ahead still needed under the scope lock) | 13 | AI-1, AI-5, ST-1, ST-3, ST-4, ST-5, ST-6, ST-7, F-1, F-2, P-1, SP-1, SP-2 |
| New scope (not in the original 70 or the four modules) | 9 | AI-6, C-3, C-4, C-5, M-2, M-3, M-4, M-5, D-1 |
| Client decision required | 1 | F-5 (Q1) |

"Approved enhancement" is my classification, **not** an owner approval. AGENTS.md scope lock: new or conflicting scope is recorded and the owner is told first; nothing in the new-scope or enhancement rows is started.

## 2. Findings that came from reading the code

| Item | Finding |
| --- | --- |
| **M-1** | Root cause found: `mentors.index.tsx` navigates to `/messages` with `search {mentor: id}`, but `messages.tsx` only accepts `c` (conversation id), so the default conversation opens. Small fix. |
| **C-1** | `GET /students` (`StudentDirectoryController`) returns name, university, field, study year and country to **any signed-in user**. This is a privacy exposure of an existing feature; removal is cheap and I recommend doing it first. |
| **L-1 / L-5** | The frontend has **no `DirectionProvider`** at all, so Radix parts default to LTR. One root change fixes tabs, selects, menus and (with L-2/L-3) the knob and bars. |
| **L-8** | PDF export uses dompdf with DejaVu Sans: no bidirectional ordering or Arabic shaping. Fix needs a headless browser, which is an infrastructure decision (see capacity assessment). |
| **AI-2** | No markdown renderer or sanitizer in `frontend/package.json`. |
| **F-3** | The client says files cannot be deleted. The API has delete routes for lectures, books, folders, decks, cards, glossary and summaries; **only quizzes lack a delete route**. Part is a UI gap. |
| **ST-5 / L-9** | Quiz generator is multiple-choice only and takes no language parameter. |
| **SP-3 / I-1** | Could not be tested: the QA provider is not bookable (D-02) and no Google QA account exists. Both are retested after the D-01 deployment / when credentials arrive. |

## 3. Conflicts and risks to raise with the owner

- **M-4 student-to-student chat** and **C-4 anonymous posts with a hidden identity** change the safety profile of the product (harassment, anonymity, moderation). The approved chat module is student to provider only. Needs an explicit owner decision and a moderation/report design before any work.
- **C-5 / M-5** depend on "paid plan", but paid plan prices and tiers are undecided; and shared lecture content raises copyright questions.
- **D-1** needs source rights for the Council for Higher Education list and each institution's catalogue; the client says the team will attach the lists. No scraping without approval.
- **ST-5** AI grading of open answers adds AI cost per answer: needs the cost controls from the AI plan and the remaining authorised budget.
- **AI-6** "General AI" mode answers are not grounded in the student's material; each answer must be labelled.
- Items touching the student level bar (L-3) refer only to fill direction; the level feature itself (#70) stays excluded.

## 4. The client's nine open questions

| # | Question | Affects | Note |
| --- | --- | --- | --- |
| 1 | Does "Move" for selected text become "Add to glossary"? | F-5 | open |
| 2 | Anonymous author accepts a request: identity revealed? | C-4, M-4 | client already decided: stays anonymous unless the author agrees |
| 3 | Which plans are "subscribers"? | C-5 | client decided: any paid plan (plans themselves undecided) |
| 4 | Shared material: own copy or view-only; subscribers only? | M-5 | open |
| 5 | Combine several uploaded files into one summary? | F-1 | open |
| 6 | Deleting a summary: delete its flashcards, quizzes, glossary terms too? | F-3 | open |
| 7 | Username search exact or suggestions? | M-3 | open; exact match recommended (anti-scraping) |
| 8 | Minimum ratings for the top 100; where do unrated providers go? | SP-1 | open |
| 9 | Arabic brand spelling | L-7, AI-3 | open (the PDF text lost the Arabic characters in extraction; confirm the two spellings visually) |

Recorded for the client in the existing decisions list as new questions: 1, 4, 5, 6, 7, 8, 9 (Q2 and Q3 already answered).

## 5. Suggested order once the owner approves

1. Small defects with clear causes: M-1, C-1, L-1/L-5 (+L-2, L-3, L-4, L-6), AI-2, AI-3 (after Q9), L-7.
2. Defects needing reproduction: F-4, SP-3, I-1, AI-4 (QA steps from the client).
3. Study enhancements as one batch: ST-1 to ST-7, F-1 to F-3, AI-1, AI-5, P-1.
4. Reference data D-1 with SP-1/SP-2 once lists arrive.
5. New scope (C-3, C-4, C-5, M-2 to M-5, AI-6) only after written owner approval and the safety design.
6. L-8 together with the renderer in the AI plan, after the infrastructure decision.
