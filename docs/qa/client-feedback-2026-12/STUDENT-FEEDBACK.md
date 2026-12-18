# Talimi — Student feedback requirements

Baseline: 17 Dec 2026 | Source: Talimi feedbacks on student.pdf (24 pages, 13 Dec) | 43 original IDs.

Each section preserves the client text, adds engineering acceptance, and records only reported status. Text is extracted from the PDF; use original page visuals for mixed-script strings, diagrams and tables. Suggested proposals remain suggestions. No item is live-verified by this file.

Status keys: `OPEN`, `REPORTED_LOCAL_CHANGE_UNVERIFIED`, `BLOCKED_DECISION` (only dependent part), `BLOCKED_EXTERNAL` (live portion only). Update status and evidence after each batch.

## STUDENT-L-1 — Tabs and select boxes display left-to-right in Hebrew and Arabic

**Status:** `REPORTED_LOCAL_CHANGE_UNVERIFIED`. DirectionProvider reported added; all Radix components and visual RTL still unverified.  

**Source:** PDF page region 3–4.

### Client requirement (source extract)

```text
Where: Community (all 3 tabs), Study (all 7 tabs), Study planner (all tabs), Recordings
(tabs and the "Choose a book" select), My sessions (tab row), Notifications (tab row) ·
Source: Audit

Now: The page has <html dir="rtl"> , but the Radix Tabs root renders with dir="ltr" ,
so everything inside it is laid out left-to-right. On Community, all 231 elements inside the
tabs computed as LTR. The first tab sits on the left, and search icons, buttons and cards
are mirrored. Punctuation lands on the wrong side, for example "?‫טיפים‬...".

Required: Radix components take their direction from a DirectionProvider or their own
dir prop, and otherwise default to LTR. Wrap the app root in DirectionProvider with
dir set from the active language ( rtl for he and ar, ltr for en). This also covers Select,
DropdownMenu and the other Radix parts.

Done when:

    In Hebrew and Arabic the first tab is on the right, and the content inside every tab is
    mirrored.
    No element inside <main> has dir="ltr" , except LTR content such as code or links.
    User-written text uses dir="auto" .
    English is unchanged.
```

### Engineering acceptance (additional verification)

- [ ] Exercise every listed tab/select/menu in EN/HE/AR; inspect computed direction, first tab and mixed user text.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## STUDENT-L-2 — Switch knob sits outside the switch

**Status:** `REPORTED_LOCAL_CHANGE_UNVERIFIED`. Switch RTL fix reported; verify geometry.  

**Source:** PDF page region 4–4.

### Client requirement (source extract)

```text
Where: Recordings ("Use cumulative course context" and "Use the course book as a
reference"), and likely every switch · Source: Audit

Now: In Arabic, a switch that is on has its track at 66–102 px and its knob at 100–116 px, so
the knob sits mostly outside the track.

Required: Mirror the knob's movement in RTL. With Tailwind, which the site already uses
with rtl: classes, that is a negative translate in RTL, e.g. rtl:data-[state=checked]:-
translate-x-4 .

Done when: In Hebrew and Arabic the knob is on the right when off and on the left when
on, and always inside the track.
```

### Engineering acceptance (additional verification)

- [ ] Check on/off thumb stays within track in each locale and toggle persists.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## STUDENT-L-3 — Progress bars fill from the wrong side

**Status:** `REPORTED_LOCAL_CHANGE_UNVERIFIED`. Progress RTL fix reported; verify all bars.  

**Source:** PDF page region 4–4.

### Client requirement (source extract)

```text
Where: Profile (Student level), Dashboard (Weekly goal); check every other progress bar
too · Source: Audit

Now: In Hebrew and Arabic the bars fill from left to right.

Required: Fill from right to left in RTL. If the bar uses the common translateX(-(100 −
value)%) pattern, flip the sign in RTL, or size the filled part by width from the inline start.

Done when: Bars fill from the right in Hebrew and Arabic, and from the left in English.
```

### Engineering acceptance (additional verification)

- [ ] Check 0/50/100% progress direction in each locale.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## STUDENT-L-4 — "View profile & book" button text is cut off

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 4–5.

### Client requirement (source extract)

```text
Where: Provider cards on the Service providers page and in Community → Service
providers · Source: Audit (seen in Arabic)

Required: The full label fits: let the button grow or wrap, or shorten the label.

Done when: The whole label shows in all three languages, at desktop width and on mobile.
```

### Engineering acceptance (additional verification)

- [ ] Full CTA visible on both provider surfaces at 390/768/1440.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## STUDENT-L-5 — Language menu text is left-aligned

**Status:** `REPORTED_LOCAL_CHANGE_UNVERIFIED`. Shared direction change reported; menu-specific verification pending.  

**Source:** PDF page region 5–5.

### Client requirement (source extract)

```text
Where: Language menu in the top bar · Source: Audit (seen in Hebrew)

Required: In Hebrew and Arabic, menu items align right and the check mark sits on the
correct side. L-1's DirectionProvider should cover this.

Done when: The menu mirrors in Hebrew and Arabic.
```

### Engineering acceptance (additional verification)

- [ ] Check alignment, checkmark and keyboard selection in both RTL locales.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## STUDENT-L-6 — "Up to 150MB" text is out of order

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 5–5.

### Client requirement (source extract)

```text
Where: Recordings → Upload, the line with file formats and the size limit · Source: Audit
(seen in Arabic)

Now: In Arabic, the word, number and unit display out of order.

Required: Put a space between the number and the unit, and wrap the Latin part ( 150 MB
and the format list) in <bdi> , or format the size with Intl.NumberFormat .

Done when: The line reads naturally in Hebrew, Arabic and English.
```

### Engineering acceptance (additional verification)

- [ ] Verify file extensions and 150 MB display in all locales; preserve actual limit.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## STUDENT-L-7 — Untranslated interface text

**Status:** `REPORTED_LOCAL_CHANGE_UNVERIFIED`. Brand/terminology partly reported fixed; full sweep pending.  

**Source:** PDF page region 5–6.

### Client requirement (source extract)

```text
Source: Audit

 Text now                      Where                         What to do

 "3rd Year"                    Community forum, next to      Use the existing translation key;
                               the post author's name        the Students tab already shows
                                                             it translated

 "Reminder"                    Notifications, the type tag   Translate the tag

 "- Flashcards", "— practice   Titles that Study creates     Build titles in the summary's
 quiz", "- Quiz"               automatically                 language (see L-9)

 "Meeting link for our         Chat, system message          Translate the template and
 session on 2026-11-26                                       format the date for the
 10:00: …"                                                   language

 "Question for …"              Chat, conversation subtitle   Translate the template

 "Israel"                      Profile, country              Store the country code (IL) and
                                                             show the name in the UI
                                                             language with
                                                             Intl.DisplayNames

 Text now                      Where                        What to do

 "Highlight colour", "Insert   Summary editor toolbar,      Translate the labels
 table", "Insert image",       button labels and tooltips
  Insert math formula
 ($…$)

 "Talimi" and "‫"ِتّلمي‬         Arabic interface, both       Use one spelling everywhere
                               spellings in use             (open question 9)

Done when: In Hebrew and Arabic, no English interface text remains apart from the brand
name and what users wrote.
```

### Engineering acceptance (additional verification)

- [ ] Audit every listed label, persisted system message templates, country code, toolbar and brand; no raw UI keys.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## STUDENT-L-8 — Downloaded files in Hebrew or Arabic come out scrambled

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 6–6.

### Client requirement (source extract)

```text
Where: File downloads and exports, such as a summary exported to PDF · Source: Note 15

Now: In files that are not in English, words and letters appear in the wrong order.

Required:

    Set the document direction from the content's language.
    Embed fonts that cover Hebrew and Arabic, such as Noto Sans Hebrew and Noto
    Naskh Arabic.
    Apply bidirectional ordering and Arabic letter joining, and keep English terms inside
    RTL sentences in their correct place.
    If the current PDF library cannot do this, render HTML to PDF with a headless browser
    such as Playwright or Puppeteer.

Done when: A Hebrew summary, an Arabic summary and a summary that mixes Hebrew
and English each download reading exactly as on screen.
```

### Engineering acceptance (additional verification)

- [ ] Export HE, AR, HE+EN and EN fixtures including tables, math, punctuation and links; visually compare to editor; no remote assets or broken glyphs.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## STUDENT-L-9 — Generated questions follow the summary's language

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 6–7.

### Client requirement (source extract)

```text
Where: Quiz, flashcard and practice-question generation · Source: Note 14

Required:

    Questions and answers are generated in the summary's language by default.
    Each question, or the whole quiz, can be switched or translated to another language
    (Hebrew, Arabic, English), and the answers are translated with it.

Done when: A Hebrew summary produces Hebrew questions and answers by default, and
translating a question also translates its answers.

Summary page and AI chat
The summary page has actions along the top (Generate questions, Flashcards, Ask AI,
Download PDF, Rename, Move to course, Move to folder, Share, Delete). It also has a side
column with three cards: Ask AI, Turn this into a quiz, and AI history.
```

### Engineering acceptance (additional verification)

- [ ] Default to source language; translate question plus all options/answers/explanations together; persist and retain originals.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## STUDENT-AI-1 — Keep the AI actions visible while scrolling

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 7–7.

### Client requirement (source extract)

```text
Where: Summary page, side column · Source: Note 2

Now: The Ask AI, Turn this into a quiz and AI history cards scroll out of view, while a long
summary carries on below them.

Required: The three actions stay reachable at any scroll position, either as a sticky side
column or as a compact toolbar that follows the reader. On mobile, use a bar or button
pinned to the bottom of the screen.

Done when: Halfway down a long summary, all three actions are visible and work, and
they cover no summary text.
```

### Engineering acceptance (additional verification)

- [ ] Scroll long summary on desktop and phone; all three actions work without overlap.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## STUDENT-AI-2 — Chat shows raw formatting symbols

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 7–7.

### Client requirement (source extract)

```text
Where: AI chat · Source: Note 3

Now: Formatting in the AI's answers is not rendered. For example, a bold word shows as
the word wrapped in four asterisks ( **word** ).

Required: Render Markdown in chat answers: bold, italics, headings, lists, tables and code,
plus math if the summary editor supports it. Text direction follows each answer's
language. Sanitize the output.

Done when: An answer with bold text, a list and a table shows formatted, with no literal
asterisks, in all three languages.
```

### Engineering acceptance (additional verification)

- [ ] Render sanitized Markdown tables/code/math/RTL; malicious HTML and links remain inert.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## STUDENT-AI-3 — Rename "Ask AI" to "Ask Talimi"

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 7–8.

### Client requirement (source extract)

```text
Where: Every place the assistant is named: the summary page action, the side card, the
editor toolbar and the chat header · Source: Note 3

Required: Use "Ask Talimi" in English and the matching wording in Hebrew and Arabic,
using the brand spelling chosen in L-7. Suggested: rename "Open AI chat" to "Ask Talimi"
too, so the assistant has one name.

Done when: The label "Ask AI" no longer appears in any language.
```

### Engineering acceptance (additional verification)

- [ ] Audit all assistant entry points and locales; no old Ask AI label.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## STUDENT-AI-4 — Chat says a change was made, but nothing changes

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 8–8.

### Client requirement (source extract)

```text
Where: AI chat, when asking it to change the summary or other content · Source: Note 4

Now: The assistant replies that the change is done, but the content stays the same.

Required:

    A request to change content calls the real save action.
    The assistant confirms only after the save succeeds, and the page refreshes to show
    the change.
    If the save fails, or the assistant cannot make that change, it says so.
    Suggested: show what changed and offer Undo.

Done when: Asking "make the title shorter" changes the title on the page, the change
stays after a reload, and a failed save shows an error in the chat.
```

### Engineering acceptance (additional verification)

- [ ] Save title/body through authorized typed edit actions, refresh and reload; simulated failed save must never claim success; concurrent edit safety.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## STUDENT-AI-5 — Select text to ask, edit or create a visual

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 8–9.

### Client requirement (source extract)

```text
Where: Summary page, and other study material with text · Source: Note 5

Now: Selecting text in the summary opens a toolbar at the bottom of the screen with
formatting, Ask AI and Move. Asking about a passage or changing only that passage still
needs copying and pasting into the chat.

Required: When the user selects a word, sentence or paragraph, a small menu opens next
to the selection with:

    Ask Talimi about this: opens the chat with the selection attached as a quote, and the
    answer is about it.
    Change this: rewrites only the selected part, following the instruction (simplify,
    shorten, translate, fix) and saving as in AI-4.
    Create a visual: makes a chart or diagram from the selection to help learning, and the
    user can insert it into the summary.

The menu also works on touch screens with long-press selection.

Done when: Each of the three actions works on a selected paragraph without any copying
or pasting, and only the selected part is affected.
```

### Engineering acceptance (additional verification)

- [ ] Select text with mouse/touch; ask/edit/visual each use correct selection; no mutation outside selection; persist inserted visual.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## STUDENT-AI-6 — Choose the answer source: my material or general AI

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 9–9.

### Client requirement (source extract)

```text
Where: AI chat · Source: Note 6

Required: A switch in the chat input with two modes:

   Based on my material: answers only from the current summary and the course's
   materials. If the answer isn't there, the assistant says so and offers to answer
   generally.
   General AI: answers from general knowledge.

Each answer shows which mode produced it. Suggested: default to "Based on my
material" and remember the user's last choice.

Done when: The same question gives a material-only answer in one mode and a general
answer in the other, and each answer is labelled with its mode.
```

### Engineering acceptance (additional verification)

- [ ] Use same question in both modes; enforce authorized material-only retrieval; no silent general answer; display mode per answer.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## STUDENT-ST-1 — Generate questions in the background and notify when ready

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 9–10.

### Client requirement (source extract)

```text
Where: Generate questions (summary page) and Create quiz (Study → Quiz) · Source:
Note 7

Now: Generating questions is slow, and the user has to wait on the screen.

Required:

   Generation runs as a background job, and the user can leave the page or keep
   studying.
   The summary and the quiz list show a "Generating…" status.
   When the questions are ready, the user gets an in-app notification, and the bell count
   goes up. The notification opens the quiz.
   If generation fails, a notification offers "Try again".
   Suggested: show the first questions as soon as they are ready, and keep generating
   the rest.

Done when: A user starts generating, moves to another page, gets a notification when it
finishes, and opens the quiz from it.
```

### Engineering acceptance (additional verification)

- [ ] Navigate away during generation; job finishes once, notification deep-links; failure retry is safe and quota not double charged.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## STUDENT-ST-2 — Practice inside a summary uses the interactive quiz

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 10–10.

### Client requirement (source extract)

```text
Where: Summary page (Turn this into a quiz) · Source: Note 7

Now: Practicing from inside the summary shows a static list of questions with their
answers. In Study → Quiz, the same questions are interactive: you choose an answer and
get feedback.

Required: Use the Study quiz component inside the summary: one question at a time,
choose an answer, get feedback, see a score, then the review screen (ST-3).

Done when: Practicing from the summary and from Study → Quiz looks and behaves the
same.
```

### Engineering acceptance (additional verification)

- [ ] Same interactive component from summary and Study; answer feedback, score, review.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## STUDENT-ST-3 — Review answers after a quiz

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 10–10.

### Client requirement (source extract)

```text
Where: End of every quiz · Source: Note 8

Now: The end screen shows only how many answers were correct.

Required: A review screen that lists every question with the user's answer, the correct
answer, a correct or wrong mark, and an explanation where one exists. Include a "Show
only wrong answers" filter and a "Practice wrong questions again" button.

Done when: After finishing a quiz, the user can open the review and see the correct
answer to every question.
```

### Engineering acceptance (additional verification)

- [ ] Review correct/wrong answers, explanations, wrong-only filter and retry; preserve attempt history.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## STUDENT-ST-4 — Merge Flashcards and Review

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 10–10.

### Client requirement (source extract)

```text
Where: Study page, the Flashcards and Review tabs · Source: Note 9

Now: Flashcards lists the decks ("Lecture 2 - Flashcards" and so on). Review is a separate
tab with the spaced-repetition session and its counts (today, due, learning, mastered).

Required: One Flashcards tab. The review counts and a "Review due cards" button go at
the top, the decks are listed below, and each deck can be studied on its own.

Done when: Study has one flashcards tab with both deck study and due-card review, and
the review counts are kept.
```

### Engineering acceptance (additional verification)

- [ ] Decks and due counts remain intact in merged tab; study one deck or due cards.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## STUDENT-ST-5 — Multiple-choice and open questions, with stored answers

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 10–11.

### Client requirement (source extract)

```text
Where: Quiz generation · Source: Note 10

Required:

   When creating a quiz, the user chooses the question type (multiple choice, open, or
   mixed) and the number of questions.
   Every generated question is saved with its answer. Multiple-choice questions store
   the correct option and an explanation. Open questions store a model answer and the
   key points it must cover.
   Open answers are checked by AI against the model answer and key points, with a
   score and short feedback.

Done when: A mixed quiz contains both types, every question has a stored answer, and
open answers get graded with feedback.
```

### Engineering acceptance (additional verification)

- [ ] Create mixed quiz; store correct option, explanation, model answer/key points; open grading handles failures and persists results.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## STUDENT-ST-6 — Name and rename quizzes

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 11–11.

### Client requirement (source extract)

```text
Where: Create quiz, and the quiz cards in Study → Quiz · Source: Note 11

Now: Quizzes get automatic names such as "Lecture 1 — practice quiz", and they can't be
changed.

Required: A name field when creating a quiz, pre-filled with a suggested name in the
summary's language, plus Rename in the quiz card's menu.

Done when: A quiz can be named when it is created and renamed later, and the name
shows in lists and notifications.
```

### Engineering acceptance (additional verification)

- [ ] Create custom name and rename; list and notifications reflect name after reload.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## STUDENT-ST-7 — Explain the glossary and how to create one

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 11–12.

### Client requirement (source extract)

```text
Where: Study → Glossary, and the summary page · Source: Note 18

Now: Users don't understand what the glossary is or how terms get into it. The tab shows
term cards with an "AI" badge, a Generate button, a "From summary" filter and Add term,
with no explanation.

Required:

   A one-line description at the top of the tab, e.g. "Key terms and their definitions from
   your summaries, for quick review."
   An empty state that explains the feature, with a main button "Generate a glossary
   from a summary".
   A "Generate glossary" action on the summary page.
   Each term keeps showing which summary it came from (this exists today).
   See also F-5.

Done when: A new user can tell what the glossary is and create one without help.
```

### Engineering acceptance (additional verification)

- [ ] First-use and empty state, generate from summary, provenance persists.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## STUDENT-F-1 — Upload several files at once

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 12–12.

### Client requirement (source extract)

```text
Where: Recordings → Upload, Recordings → Document / notes, and My books (Upload
book) · Source: Note 1

Now: Each upload takes a single file.

Required:

    Multi-select in the file picker, and drag-and-drop of several files at once.
    A progress bar and status for each file. One failed file doesn't stop the others.
    By default, each file becomes its own item. Whether files can be combined into one
    summary is open question 5.
    Suggested: the plan's weekly limits apply per file, with a clear message when a file
    goes over the limit.

Done when: Dropping three files starts three uploads with separate progress, and each
one finishes or fails on its own.
```

### Engineering acceptance (additional verification)

- [ ] Upload three mixed files including one failure; independent progress, limits and retry; no unintended combining.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## STUDENT-F-2 — Merge Courses with Study

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 12–13.

### Client requirement (source extract)

```text
Where: Courses page and Study page · Source: Note 12

Now: Courses lists course folders, each showing its number of lectures. Study has its own
tabs (Summaries, My books, Flashcards, Review, Quiz, Glossary, WhatsApp) with a course
filter.

Required:

    Opening a course shows the Study layout for that course: the same tabs, showing
    only that course's material.
    The page has a way back to all courses.
    Study without a chosen course keeps showing everything, across all courses.

Done when: Opening any course shows its summaries, books, flashcards, quizzes and
glossary in the Study tabs.
```

### Engineering acceptance (additional verification)

- [ ] Open course, exercise each scoped Study tab; back to all courses and global Study; no cross-owner data.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## STUDENT-F-3 — Delete any file or study item

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 13–13.

### Client requirement (source extract)

```text
Where: Every list of the user's material · Source: Notes 13 and 20

Now: Files can't be deleted. Flashcard deck cards show only "Open deck" and quiz cards
only "Start", with no delete. Summaries, courses and glossary terms already have Delete.

Required:

    Delete in the menu of every item type: uploaded files and recordings, summaries,
    books, folders, flashcard decks and single cards, quizzes, and glossary terms.
    A confirmation that says what will be removed. Whether deleting a summary also
    deletes its flashcards, quizzes and glossary terms is open question 6.
    The data and stored files are removed on the server, not only hidden.
    Suggested: a Trash where deleted items can be restored for 30 days.

Done when: Every item type can be deleted from its menu and disappears from every list,
including after a reload.
```

### Engineering acceptance (additional verification)

- [ ] Delete each item type with confirmation, server/storage cleanup and reload; protect unrelated/shared data; no cascade until Q6 settled.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## STUDENT-F-4 — "Move to folder" does not work properly

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 13–13.

### Client requirement (source extract)

```text
Where: Summary page (Move to folder), and Move for selected text in the editor · Source:
Note 16

Now: The note says Move to folder doesn't work properly. The exact failure isn't
described; QA to add the steps or a screen recording.

Required: Moving an item lists the user's folders, puts the item in the chosen folder, and
removes it from the old one. The item then shows under that folder. Errors show a
message.

Done when: A summary moved to another folder shows only there, including after a
reload.
```

### Engineering acceptance (additional verification)

- [ ] Move between owned folders, reload, invalid folder and other-user folder rejected; no duplicates.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## STUDENT-F-5 — Glossary instead of folders

**Status:** `BLOCKED_DECISION`. No completion evidence in latest report.  

**Source:** PDF page region 13–14.

### Client requirement (source extract)

```text
Where: Summary editor, Move for selected text · Source: Note 19

The note: "Move to folders should be the glossary instead of folders."

Our reading: When you select text in a summary, the editor offers Move. The page's tip
says "select any text to format it, ask the AI about it, or move it to a folder." The note asks
that this action add the selected text to the glossary instead of moving it to a folder. This
needs confirming (open question 1).

Required, if confirmed:

    The selection menu offers "Add to glossary" in place of Move.
    The selected term is added to the glossary, linked to its summary.
    A definition is suggested from the summary, and the user can edit it before saving.

Done when: Selecting a term and choosing "Add to glossary" adds it, with a definition, to
Study → Glossary.
```

### Engineering acceptance (additional verification)

- [ ] After Q1 approval, select a term, edit proposed definition, persist glossary linkage; preserve item-level folder moves.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## STUDENT-P-1 — Explain the Preferences tab

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 14–14.

### Client requirement (source extract)

```text
Where: Study planner → Preferences · Source: Note 21

Now: Users don't know what this tab is for. It holds three settings with no introduction:

    Personal context: lets the assistant use your assignments, goals, upcoming calendar
    events and sessions in its guidance. This is never shared with providers.
    In-app reminders: when off, reminders are kept but no notifications are sent.
    Wellbeing tips: light study-balance tips, off by default and needing the user's
    consent. On staging it shows as disabled in this environment.

Required:

    Rename the tab to say what it controls, e.g. "Assistant & reminders".
    Add one line at the top explaining that these settings control how the planner and
    Talimi's assistant use your data and send reminders.
    Keep a short help line under each setting.
    Suggested: move these settings to Profile → Settings and link to them from the
    planner.

Done when: A user can tell what the tab and each setting do from the screen alone.
```

### Engineering acceptance (additional verification)

- [ ] Explain each preference, check saved settings actually control context/reminders/consent; no provider access.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## STUDENT-C-1 — Remove the Students tab

**Status:** `REPORTED_LOCAL_CHANGE_UNVERIFIED`. Route/controller/UI removal reported; /students 404 for all roles; privacy tests reported. Verify alternative discovery and authorized My Students/Admin access.  

**Source:** PDF page region 14–15.

### Client requirement (source extract)

```text
Where: Community → Students · Source: Note 22

Now: Any user can browse a card for every student, showing their name and, where they
filled it in, university, major, year of study and country. This exposes private information.

Required:

    Remove the tab.
    Remove the API endpoint that returns the student list, not only the tab, so the list
    can't be fetched or scraped.
    Students can be found only by username (M-3), or through their own posts and
    comments (M-4).

Done when: The Students tab is gone, the list endpoint is removed or refuses requests,
and no other screen lists students.
```

### Engineering acceptance (additional verification)

- [ ] Direct list request across roles denied/removed; no equivalent enumeration endpoint; authorized relationship-scoped My Students and Admin remain available.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## STUDENT-C-2 — Show saved posts

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 15–15.

### Client requirement (source extract)

```text
Where: Community → Forum · Source: Note 24

Now: Posts have a save (bookmark) button, but saved posts don't appear anywhere.

Required:

    A "Saved" filter in the Forum that lists the posts the user saved, most recently saved
    first.
    Posts can be unsaved from that list.
    Saving a post shows a short message with a link to the saved posts.

Done when: A saved post appears under Saved, and an unsaved post disappears from it.
```

### Engineering acceptance (additional verification)

- [ ] Save/unsave, newest saved first, link and reload; isolate saves per user.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## STUDENT-C-3 — Like and reply to comments and replies

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 15–16.

### Client requirement (source extract)

```text
Where: Community → Forum, comments on posts · Source: Note 25

Required: Works like Instagram comments:

    Every comment and every reply has Like (a heart with a count) and Reply.
    Replies are one level deep. A reply to a reply stays in the same comment's thread and
    starts with the name of the person being answered.
    Long threads fold behind "View N replies".
    The author gets a notification when their comment is liked or answered.

Done when: A user can like any comment or reply, reply to a reply, and see the counts and
notifications.
```

### Engineering acceptance (additional verification)

- [ ] Like comments and replies idempotently; nested replies remain one level; counts and notifications correct.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## STUDENT-C-4 — Anonymous posts and comments

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 16–16.

### Client requirement (source extract)

```text
Where: Community → Forum, new post and new comment · Source: Note 30

Required:

   A "Post anonymously" switch when writing a post or a comment.
   Anonymous items show "Anonymous student" with a neutral avatar.
   The author's name, username, avatar, university and year appear nowhere: not on
   screen and not in API responses.
   The server keeps the author's identity for moderation and reports only.
   The author can still edit and delete their anonymous items.
   Messaging the author of an anonymous item is covered in M-4. The chat stays
   anonymous unless the author agrees to reveal who they are.

Done when: An anonymous post and comment show no identifying detail in the interface
or in the network responses, and moderators can still act on reports.
```

### Engineering acceptance (additional verification)

- [ ] Inspect REST, search, websocket, notifications and shared objects for identity leakage; owner edit/delete and admin moderation work.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## STUDENT-C-5 — Share summaries in the Community, for subscribers only

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 16–16.

### Client requirement (source extract)

```text
Where: Community, and the Share action on the summary page · Source: Note 34

Required:

   A summary that belongs to a course, whose course belongs to a degree and
   institution (D-1), can be shared to the Community.
   Only subscribers can share summaries, and only subscribers can open shared ones. A
   subscriber is anyone on a paid plan.
   Everyone else sees the title, course and degree with a locked preview and an upgrade
   button.
   Shared summaries can be filtered by institution, degree and course.
   The owner can stop sharing at any time.

Done when: A free user can't share or open a shared summary and sees the upgrade
prompt, and a subscriber can share, filter and open shared summaries.
```

### Engineering acceptance (additional verification)

- [ ] Paid/free access matrix including expiry and revoked share, locked metadata only, institution/degree/course filters; backend gating.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## STUDENT-SP-1 — Show the top 100 highest-rated providers

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 16–17.

### Client requirement (source extract)

```text
Where: Service providers page, and Community → Service providers · Source: Note 23

Now: Both lists show every provider (6 on staging).

Required:

    The default list shows the 100 highest-rated providers, highest first.
    Ties are broken by the number of ratings.
    Whether a provider needs a minimum number of ratings to be included is open
    question 8.
    Suggested: when filters are applied, show every matching provider, still sorted by
    rating.

Done when: The default list holds at most 100 providers, ordered by rating.
```

### Engineering acceptance (additional verification)

- [ ] Use >100 fixtures and ties, stable ranking, filters; minimum ratings/unrated policy requires Q8.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## STUDENT-SP-2 — Full filter lists and a "No providers found" message

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 17–17.

### Client requirement (source extract)

```text
Where: Service providers page filters: majors, universities, degrees and languages ·
Source: Note 26

Required:

    Each filter offers the complete list. Majors, universities and degrees come from the
    reference data (D-1); the team will attach the full language list.
    Long lists can be searched by typing.
    An option is listed even when no provider matches it.
    When a filter combination finds nobody, show "No providers found for these filters"
    with a "Clear filters" button, in all three languages.

Done when: Choosing a university with no providers shows the message instead of an
empty page.
```

### Engineering acceptance (additional verification)

- [ ] Search catalog options even with no matches; translated empty state and clear filters; import-backed list.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## STUDENT-SP-3 — Availability does not match the provider's settings

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 17–18.

### Client requirement (source extract)

```text
Where: Provider profile and booking · Source: Note 27

Now: The availability students see doesn't match what the provider set in their account.

Required:

    Booking reads the provider's saved schedule: weekly hours, time off, booked sessions
    and time zone.
    A change the provider saves shows to students straight away.
    Booked slots disappear, and the server blocks double booking.

Done when: A provider changes their hours and a student sees the new hours on refresh,
and a slot can't be booked twice.
```

### Engineering acceptance (additional verification)

- [ ] Change schedule/time off and timezone, refresh student view; concurrent duplicate booking must fail.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## STUDENT-M-1 — Messaging a provider opens the wrong chat

**Status:** `REPORTED_LOCAL_CHANGE_UNVERIFIED`. Correct conversation routing reported fixed; multi-provider browser verification pending.  

**Source:** PDF page region 18–18.

### Client requirement (source extract)

```text
Where: "Open chat" on provider cards and profiles · Source: Note 29

Now: Whichever provider is chosen, the chat that opens is with Client Test Provider.

Required: Open the existing conversation with the chosen provider, or create one. Check
which provider id is passed to the Messages page.

Done when: For every provider, "Open chat" opens a chat whose header shows that
provider.
```

### Engineering acceptance (additional verification)

- [ ] Open existing/new chats with at least two providers from each card/profile, verify participant ID and reload.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## STUDENT-M-2 — Display name and unique username

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 18–19.

### Client requirement (source extract)

```text
Where: Sign-up, profile and settings · Source: Note 32

Required: Every account has two names, as on Instagram:

   Display name: free text and not unique, so several users can share it.
   Username: unique to one user, shown as @username.
   Suggested username rules: 3–30 characters; letters, numbers, periods and
   underscores; unique regardless of upper or lower case; reserved words such as
   admin, support and talimi are blocked. A live "available / taken" check runs while
   typing.
   The username can be changed in settings, and the old one becomes free. Suggested:
   limit how often it can change.
   Existing accounts are asked to choose a username at their next login, with a
   suggestion filled in.
   The username shows on the profile, posts and comments, but never on anonymous
   ones (C-4).

Done when: Two accounts can't hold the same username in any letter case, two accounts
can share a display name, and every existing account has a username.
```

### Engineering acceptance (additional verification)

- [ ] Case-insensitive uniqueness including concurrent writes, existing account migration, reserved names per approved policy, anonymous masking.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## STUDENT-M-3 — Find users by username

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 19–19.

### Client requirement (source extract)

```text
Where: Messages, and search · Source: Note 33

Required:

   A search for users by username. Results show the avatar, display name and
   @username. Whether search needs an exact match or also suggests similar
   usernames is open question 7.
   Opening a result shows that user's profile with their display name, @username and a
   Message button (M-4).
   Users who blocked the searcher don't appear.
   Search covers usernames only, never names, universities or majors, so it can't be used
   to browse students (see C-1).

Done when: Searching a username finds that user, and their profile shows the Message
button.
```

### Engineering acceptance (additional verification)

- [ ] Search only usernames; blocked users excluded; rate limit and prevent enumeration; exact vs suggestion pending Q7.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## STUDENT-M-4 — Student-to-student messages by request

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 19–20.

### Client requirement (source extract)

```text
Where: Messages, profiles, and Community posts and comments · Source: Notes 31 and
33

Required:

   A student can message another student from their profile (found by username, M-3),
   or from one of their posts or comments, including anonymous ones.
   The first message arrives as a message request, in a separate Requests section of
   Messages, not in the inbox.
   The recipient can Accept (the conversation moves to the inbox and both can write),
   Decline (the request is removed), or Block / Report.
   Anonymous authors: a request sent from an anonymous post or comment reaches its
   author without showing the sender who they are. If the author accepts, the chat stays
   anonymous and the sender sees "Anonymous student". The author's identity is
   revealed only if the author agrees to it. Suggested: a "Reveal my identity" option in the
   chat, shown only to the anonymous author.
   Suggested: until the request is accepted, the sender can't send more messages and
   sees "Pending"; the sender isn't told about a decline.
   Suggested: a privacy setting to stop receiving message requests.
   Chats with service providers keep working as today, without requests.

Done when: A student's first message to another student lands in the recipient's
Requests, and after it is accepted both can chat. After a decline or a block, the sender
can't keep writing. A chat started from an anonymous post stays anonymous after it is
accepted, until the author agrees to reveal who they are.

message request flow · 3 entry points, 3 outcomes

All three ways in lead to the same request, and only Accept opens a two-way chat.
```

### Engineering acceptance (additional verification)

- [ ] All three entry points, accept/decline/block, no pre-accept spam, anonymous identity remains hidden until explicit reveal, no provider flow regression.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## STUDENT-M-5 — Share study material with another user by username

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 20–21.

### Client requirement (source extract)

```text
Where: Share action on summaries, flashcard decks, quizzes, glossary and other study
material · Source: Note 34

Required:

    Share lets the user pick a recipient by @username.
    The recipient gets a notification, a card in the chat, and the item in a "Shared with me"
    area of Study.
    The recipient can open the item. Whether they get their own copy or view-only
    access, and whether this is for subscribers only, is open question 4.
    Sharing with someone who hasn't accepted a conversation follows the message-
    request rules (M-4).

Done when: A summary shared with @username reaches that user, who can open it from
the notification, the chat and "Shared with me".
```

### Engineering acceptance (additional verification)

- [ ] Authorized recipient via username, pending request gates, notification/chat/Shared with me, revoke/access tests after Q4 decision.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## STUDENT-I-1 — Google Calendar and Google Drive connections do not work

**Status:** `BLOCKED_EXTERNAL`. No completion evidence in latest report.  

**Source:** PDF page region 21–21.

### Client requirement (source extract)

```text
Where: Calendar page (Connect Google Calendar) and Google Drive page (Connect
Google Drive) · Source: Note 28

Now: Neither connection works. Both pages show the service as not connected. The note
doesn't say where it fails; QA to add the error or step where it stops.

Required:

    Google Calendar: connecting works, and sync runs both ways, as the page promises.
    Talimi sessions and planner items appear in Google Calendar, and Google events
    appear in Talimi's calendar.
    Google Drive: connecting gives read-only access, and the user's notes, slides and
    PDFs are listed next to their Talimi summaries.
    Both can be disconnected and connected again, and a failure shows the user a clear
    message.
    Things to check: the Google OAuth client allows the staging and production
    addresses as redirect URIs, the requested scopes match the consent screen, and
    access tokens are refreshed.

Done when: Both services connect, sync, disconnect and reconnect on staging and
production.
```

### Engineering acceptance (additional verification)

- [ ] Real OAuth consent, sync create/update/delete in both calendar directions with dedupe; Drive read-only browse/import; disconnect/reconnect and refresh/revoked error; production only after approval.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## STUDENT-D-1 — Import Israeli institutions, degrees and courses

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 21–23.

### Client requirement (source extract)

```text
Where: Profile (institution, major, degree), provider profiles and filters (SP-2), courses (F-
2), Community sharing (C-5) · Source: Review notes, Note 26

Required: One maintained dataset, used everywhere the app asks for or filters by
institution, major, degree, course or language.

 Level                 What it holds                          Where it comes from

 Institution           Every recognized higher-               The Council for Higher
                       education institution in Israel:       Education's All institutions list:
                       universities, academic colleges        about 63 institutions, filterable by
                       and colleges of education, with        type, area and degree level
                       names in Hebrew, English and
                       Arabic where available

 Field of study and    For each institution, every field of   Each institution's website and
 degree                study at each degree level             catalog
                       (bachelor's, master's, doctorate)

 Course                For each field and degree, its         Each institution's yearly course
                       courses, with the course number        catalog
                       where the institution publishes
                       one

 Language              The full list of languages for         To be attached by the team
                       profiles and provider filters

   The team will attach full lists of majors, universities, degrees and languages (note 26).
   Where a list exists, it is the starting point.
   Course catalogs change every academic year. Each record keeps its source and last-
   updated date, and the data can be updated by importing a file (CSV or Excel), without
   a code release.
   Suggested: if a student's course isn't listed, they can type it in, and it is flagged for
   review.

Suggested structure:

 Entity         Main fields

 Institution    id, name (he / en / ar), type, source, updated date

 Program        id, institution id, field of study (he / en / ar), degree
                level

 Course         id, program id, course number (optional), name (he
                / en / ar)

 Language       ISO 639-1 code, name in each interface language

Done when: The profile, provider filters, courses and Community sharing all use this one
dataset, and it can be updated by import.
```

### Engineering acceptance (additional verification)

- [ ] Import validated catalog with provenance, versions, localized names, uniqueness and references; all consuming screens share dataset; document missing institutions/catalogs without inventing them.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## Client open questions (source pages 23–24)

Q1 F-5: replace selected-text Move with Add to glossary?

Q2 C-4/M-4: resolved — anonymous chat remains anonymous until author agrees to reveal.

Q3 C-5: resolved — anyone on a paid plan.

Q4 M-5: copy or view-only, and subscriber restriction?

Q5 F-1: optional combined summary?

Q6 F-3: cascade delete derived study material?

Q7 M-3: exact username or suggestions?

Q8 SP-1: minimum ratings and unrated placement?

Q9 brand: resolved by provider section 0 — تعليمي. See decisions file for proposed safe handling of remaining open questions.
