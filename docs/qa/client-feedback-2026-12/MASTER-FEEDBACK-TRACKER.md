# Master feedback tracker — 17 Dec 2026

106 original source IDs (43 student + 63 provider); not 106 unique defects. Updated 2026-12-17 after the execution pass: rows below now carry real local evidence; nothing is staging- or live-verified. Preserve all IDs even when sharing implementation. Latest Claude report is a reported local baseline, not evidence of final acceptance. Update this index and repository trackers after each slice.

| ID | Requirement | Baseline | Local QA | Staging | Evidence / blocker |
|---|---|---|---|---|---|
| STUDENT-L-1 | Tabs and select boxes display left-to-right in Hebrew and Arabic | REPORTED_LOCAL_CHANGE_UNVERIFIED | Pending evidence | Pending | — |
| STUDENT-L-2 | Switch knob sits outside the switch | REPORTED_LOCAL_CHANGE_UNVERIFIED | Pending evidence | Pending | — |
| STUDENT-L-3 | Progress bars fill from the wrong side | REPORTED_LOCAL_CHANGE_UNVERIFIED | Pending evidence | Pending | — |
| STUDENT-L-4 | "View profile & book" button text is cut off | LOCAL_QA_PASS | Providers page: CTA not clipped at 390/768/1440 EN/HE/AR (feedback-pass4.spec.ts, screenshot p4-providers-390-ar.png inspected). Community > Service providers tab NOT checked separately | Not deployed | — |
| STUDENT-L-5 | Language menu text is left-aligned | REPORTED_LOCAL_CHANGE_UNVERIFIED | Pending evidence | Pending | — |
| STUDENT-L-6 | "Up to 150MB" text is out of order | IMPLEMENTED_LOCAL | record.tsx: <bdi dir=ltr> around format list and "150 MB" (space added); no browser check | Not deployed | — |
| STUDENT-L-7 | Untranslated interface text | REPORTED_LOCAL_CHANGE_UNVERIFIED | Pending evidence | Pending | — |
| STUDENT-L-8 | Downloaded files in Hebrew or Arabic come out scrambled | LOCAL_QA_PASS (backend) | Backend tests pass | Awaiting deployment | mPDF + DejaVu; real PdfService output for AR/HE/EN viewed as images (shaping, bidi, table, list); PdfRtlExportTest 3/3, PdfFooterDomain/SummaryRichText pass |
| STUDENT-L-9 | Generated questions follow the summary's language | OPEN (backend part done) | Quiz generation now takes the summary's language by default and an optional `language` (en/he/ar/fr/es) per request, with an explicit language rule in the Gemini and OpenAI prompts; QuizLanguageTest 2/2 | Frontend language switch on the create-quiz dialog and per-question translation NOT built; real-provider output unverified | — |
| STUDENT-AI-1 | Keep the AI actions visible while scrolling | LOCAL_QA_PASS | Desktop: Ask Talimi card inside viewport mid-scroll (1440 EN/HE/AR). 390/768: pinned bar (summary-mobile-actions) in viewport mid-scroll and not overlapping tab bar. Screenshots p4-summary-*.png (390 ar inspected) | Not deployed | — |
| STUDENT-AI-2 | Chat shows raw formatting symbols | IMPLEMENTED_LOCAL | components/ui/safe-markdown.tsx (React elements only, no HTML injection, http/https/mailto links); used in AskAiPanel and AI history; math/KaTeX not added; no unit test yet | Not deployed | — |
| STUDENT-AI-3 | Rename "Ask AI" to "Ask Talimi" | IMPLEMENTED_LOCAL | Verified on the summary page only (no "Ask AI" text, EN/HE/AR labels). Full sweep of other pages (Assistant, emails, notifications, docs) NOT done | Not deployed | — |
| STUDENT-AI-4 | Chat says a change was made, but nothing changes | IMPLEMENTED_LOCAL | Typed title edit saved server-side before success is reported, undo, stale/conflict 409, honest refusal for body edits; AskTalimiEditsTest, feedback-pass8.spec (AI mocked, save real) | Local QA only; body edits from chat deliberately refused (use Change this) | — |
| STUDENT-AI-5 | Select text to ask, edit or create a visual | IMPLEMENTED_LOCAL | Ask / Change this (+Simplify, Shorten, Translate, Fix) / Create a visual open the panel with the selection; apply replaces only the first matching passage, saves, reverts on failure; feedback-pass8.spec | PARTIAL: actions live in the existing bottom selection toolbar (edit mode), not a floating menu next to the selection; touch long-press not browser-tested | — |
| STUDENT-AI-6 | Choose the answer source: my material or general AI | IMPLEMENTED_LOCAL | Source switch (default material, remembered), strict material prompt with NOT_IN_MATERIAL, own-course material only, per-answer label, explicit Answer generally; AskTalimiEditsTest, feedback-pass8.spec | Model compliance with the strict prompt is not verified with a real provider | — |
| STUDENT-ST-1 | Generate questions in the background and notify when ready | OPEN | Pending evidence | Pending | — |
| STUDENT-ST-2 | Practice inside a summary uses the interactive quiz | OPEN | Pending evidence | Pending | — |
| STUDENT-ST-3 | Review answers after a quiz | OPEN | Pending evidence | Pending | — |
| STUDENT-ST-4 | Merge Flashcards and Review | OPEN | Pending evidence | Pending | — |
| STUDENT-ST-5 | Multiple-choice and open questions, with stored answers | OPEN | Pending evidence | Pending | — |
| STUDENT-ST-6 | Name and rename quizzes | OPEN | Pending evidence | Pending | — |
| STUDENT-ST-7 | Explain the glossary and how to create one | OPEN | Pending evidence | Pending | — |
| STUDENT-F-1 | Upload several files at once | OPEN | Pending evidence | Pending | — |
| STUDENT-F-2 | Merge Courses with Study | OPEN | Pending evidence | Pending | — |
| STUDENT-F-3 | Delete any file or study item | OPEN | Pending evidence | Pending | — |
| STUDENT-F-4 | "Move to folder" does not work properly | OPEN | Pending evidence | Pending | — |
| STUDENT-F-5 | Glossary instead of folders | BLOCKED_DECISION | Pending evidence | Pending | — |
| STUDENT-P-1 | Explain the Preferences tab | OPEN | Pending evidence | Pending | — |
| STUDENT-C-1 | Remove the Students tab | LOCAL_QA_PASS (backend) | Backend tests pass | Awaiting deployment | route+controller+UI removed; B11 test_no_endpoint_lists_students_to_anyone (404 for all roles) |
| STUDENT-C-2 | Show saved posts | LOCAL_QA_PASS (backend) | Backend tests pass | Awaiting deployment | GET /forum/threads?saved=1 + Saved filter; ForumSavedPostsTest (order, isolation, unsave) |
| STUDENT-C-3 | Like and reply to comments and replies | OPEN | Pending evidence | Pending | — |
| STUDENT-C-4 | Anonymous posts and comments | OPEN | Pending evidence | Pending | — |
| STUDENT-C-5 | Share summaries in the Community, for subscribers only | OPEN | Pending evidence | Pending | — |
| STUDENT-SP-1 | Show the top 100 highest-rated providers | OPEN | Pending evidence | Pending | — |
| STUDENT-SP-2 | Full filter lists and a "No providers found" message | OPEN | Pending evidence | Pending | — |
| STUDENT-SP-3 | Availability does not match the provider's settings | OPEN | Pending evidence | Pending | — |
| STUDENT-M-1 | Messaging a provider opens the wrong chat | IMPLEMENTED_LOCAL | No browser/visual QA yet | Awaiting deployment | mentors.index openChat starts conversation then opens ?c=; no browser QA yet |
| STUDENT-M-2 | Display name and unique username | IMPLEMENTED_LOCAL | Settings page browser-verified (390/768/1440 EN/HE/AR, persistence). Login prompt browser-verified (feedback-pass4 M-2 test). NOT done: @username on community posts/comments | Not deployed | — |
| STUDENT-M-3 | Find users by username | IMPLEMENTED_LOCAL | Exact-username search UI in Messages > Students (PeerMessages.tsx); blocked-user exclusion tested (PeerMessagingTest); browser flow feedback-pass5 passes 3/3. Q7 exact-only assumption | Not deployed | — |
| STUDENT-M-4 | Student-to-student messages by request | IMPLEMENTED_LOCAL | peer_conversations/messages/blocks/reports tables, PeerMessageController (request, accept, decline, block, report, reveal, silent decline/block, no pre-accept sends, anonymous masking incl. notifications), PeerMessagingTest 6/6, browser: request -> accept -> two-way chat + EN/HE/AR layout at 3 sizes. NOT done: entry from posts/comments in the UI, anonymous posts (C-4) so anonymous path is API-tested only, privacy toggle UI for accept_message_requests, report review in Admin | Not deployed | — |
| STUDENT-M-5 | Share study material with another user by username | IMPLEMENTED_LOCAL | material_shares, MaterialShareController (summary only, VIEW-ONLY per assumption on Q4, pending until request accepted, revoke), MaterialShareTest 3/3, /shared page + ShareByUsername card on summary page. Browser: /shared layout only; share card not exercised in a browser; flashcards/quizzes/glossary not shareable yet | Not deployed | — |
| STUDENT-I-1 | Google Calendar and Google Drive connections do not work | BLOCKED_EXTERNAL | Pending evidence | Pending | — |
| STUDENT-D-1 | Import Israeli institutions, degrees and courses | OPEN | Pending evidence | Pending | — |
| PROVIDER-G-1 | Tabs display left-to-right in Hebrew and Arabic | REPORTED_LOCAL_CHANGE_UNVERIFIED | Pending evidence | Pending | — |
| PROVIDER-G-2 | Switch knob sits outside the switch in RTL | REPORTED_LOCAL_CHANGE_UNVERIFIED | Pending evidence | Pending | — |
| PROVIDER-G-3 | Language menu is left-aligned in Hebrew and Arabic | REPORTED_LOCAL_CHANGE_UNVERIFIED | Pending evidence | Pending | — |
| PROVIDER-G-4 | User-written text needs its own direction | IMPLEMENTED_LOCAL (partial) | No browser/visual QA yet | Awaiting deployment | dir=auto on forum, messages, reviews, session cards; full sweep pending |
| PROVIDER-G-5 | Use the agreed terms and brand name | REPORTED_LOCAL_CHANGE_UNVERIFIED | Pending evidence | Pending | — |
| PROVIDER-G-6 | One date format per language | REPORTED_LOCAL_CHANGE_UNVERIFIED | Pending evidence | Pending | — |
| PROVIDER-G-7 | Header search text doesn't fit providers | IMPLEMENTED_LOCAL | No browser/visual QA yet | Awaiting deployment | role-specific placeholder in GlobalSearch (providers); search at tablet width now lg+ |
| PROVIDER-G-8 | Count words must follow plural rules | REPORTED_LOCAL_CHANGE_UNVERIFIED | Pending evidence | Pending | — |
| PROVIDER-A-1 | Show-password button on login | IMPLEMENTED_LOCAL | No browser/visual QA yet | Awaiting deployment | PasswordInput on login/signup/reset; tsc+eslint only |
| PROVIDER-A-2 | Switch between provider and student account | OPEN | Pending evidence | Pending | — |
| PROVIDER-D-1 | Grammar of the welcome line and counters | REPORTED_LOCAL_CHANGE_UNVERIFIED | Pending evidence | Pending | — |
| PROVIDER-D-2 | Rating banner: it rates the student | IMPLEMENTED_LOCAL | No browser/visual QA yet | Awaiting deployment | student-rating banner text EN/AR/HE |
| PROVIDER-D-3 | Translation fixes | OPEN | Pending evidence | Pending | — |
| PROVIDER-D-4 | "Unread messages" card doesn't update by itself | IMPLEMENTED_LOCAL | No browser/visual QA yet | Awaiting deployment | dashboard card shares the live unread query (30s poll + notification-driven + focus + thread open) |
| PROVIDER-D-5 | Who counts as an "Active student" | LOCAL_QA_PASS (backend) | Backend tests pass | Awaiting deployment | confirmed_count active-student rule; ProviderFeedbackPrivacyTest |
| PROVIDER-S-1 | Action buttons squeeze the student's name | IMPLEMENTED_LOCAL | No browser/visual QA yet | Awaiting deployment | actions on their own row; name/title wrap + dir=auto |
| PROVIDER-S-2 | Hebrew wording | OPEN | Pending evidence | Pending | — |
| PROVIDER-S-3 | "Private feedback" goes to Talimi admins only | IMPLEMENTED_LOCAL | No browser/visual QA yet | Awaiting deployment | label+hint "Private feedback to Talimi" EN/AR/HE |
| PROVIDER-S-4 | Paid chat sessions listed here, with filters and sorting | OPEN | Pending evidence | Pending | — |
| PROVIDER-S-5 | Rate the student in a pop-up after a session | OPEN | Pending evidence | Pending | — |
| PROVIDER-ST-1 | Move "My Students" into Community | OPEN | Pending evidence | Pending | — |
| PROVIDER-ST-2 | "Last" shows future dates | LOCAL_QA_PASS (backend) | Backend tests pass | Awaiting deployment | last/next fixed server-side; ProviderFeedbackPrivacyTest |
| PROVIDER-ST-3 | Let students and providers choose to show their email | LOCAL_QA_PASS (backend) | Backend tests pass | Awaiting deployment | show_email default private; ProviderFeedbackPrivacyTest 4/4 |
| PROVIDER-M-1 | Untranslated labels | OPEN | Pending evidence | Pending | — |
| PROVIDER-M-2 | Unread-message count in the sidebar | IMPLEMENTED_LOCAL | No browser/visual QA yet | Awaiting deployment | useMessageUnread badge on sidebar and mobile bar |
| PROVIDER-M-3 | Booking: choosing the time after an offer is approved | OPEN | Pending evidence | Pending | — |
| PROVIDER-M-4 | Paid chat runs in its own conversation | OPEN | Pending evidence | Pending | — |
| PROVIDER-C-1 | "3rd Year" is not translated | IMPLEMENTED_LOCAL | No browser/visual QA yet | Awaiting deployment | study_year in API; year label from viewer language |
| PROVIDER-C-2 | Arabic count of discussions | OPEN | Pending evidence | Pending | — |
| PROVIDER-C-3 | Saved posts don't appear anywhere | LOCAL_QA_PASS (backend) | Backend tests pass | Awaiting deployment | same as STUDENT-C-2; provider can save and list (ForumSavedPostsTest) |
| PROVIDER-C-4 | Reported posts and comments must reach the admin | OPEN | Pending evidence | Pending | — |
| PROVIDER-N-1 | Google notification is only in English | IMPLEMENTED_LOCAL | No browser/visual QA yet | Awaiting deployment | translated google_disconnected title/bodies in notification-text.ts |
| PROVIDER-N-2 | Remove the "Live" button | IMPLEMENTED_LOCAL | No browser/visual QA yet | Awaiting deployment | Live badge removed |
| PROVIDER-N-3 | Push notifications don't arrive | OPEN | Pending evidence | Pending | — |
| PROVIDER-R-1 | No second report after the admin re-publishes a review | LOCAL_QA_PASS (backend) | Backend tests pass | Awaiting deployment | admin_reviewed_at (migration 2026_12_17_110000); provider re-report -> 422; ForumSavedPostsTest |
| PROVIDER-E-1 | Monthly earnings chart is empty | REPORTED_LOCAL_CHANGE_UNVERIFIED | Pending evidence | Pending | — |
| PROVIDER-E-2 | Ledger contradicts the totals | IMPLEMENTED_LOCAL | No browser/visual QA yet | Awaiting deployment | ledger card relabelled "Online payment ledger" + explanatory empty text; deeper earnings logic deferred by client |
| PROVIDER-E-3 | Service column not translated | OPEN | Pending evidence | Pending | — |
| PROVIDER-E-4 | Hebrew wording | OPEN | Pending evidence | Pending | — |
| PROVIDER-P-1 | Review count grammar | OPEN | Pending evidence | Pending | — |
| PROVIDER-P-2 | "View in marketplace" doesn't work for the provider | IMPLEMENTED_LOCAL | No browser/visual QA yet | Awaiting deployment | link to /mentors/$id; providers can open the providers list in their own shell; label EN/AR/HE |
| PROVIDER-P-3 | Profile photo and cover photo | OPEN | Pending evidence | Pending | — |
| PROVIDER-SE-1 | Time zone shown as "Asia/Jerusalem" | IMPLEMENTED_LOCAL | No browser/visual QA yet | Awaiting deployment | zoneLabel "Jerusalem (GMT+2)" in selector, IANA shown after |
| PROVIDER-SE-2 | "Can't find your subject?" requests don't reach the admin | LOCAL_QA_PASS (backend) | Backend tests pass | Awaiting deployment | admins notified on request; SubjectCatalogTest asserts subject.request_new |
| PROVIDER-SE-3 | Days off: a range or several days at once | LOCAL_QA_PASS (backend) | Backend tests pass | Awaiting deployment | end_date range (max 92 days, idempotent); ForumSavedPostsTest range test; UI "To" field |
| PROVIDER-SE-4 | Several certificate files | OPEN | Pending evidence | Pending | — |
| PROVIDER-SE-5 | The provider can open their own uploaded files | OPEN | Pending evidence | Pending | — |
| PROVIDER-SE-6 | Admin keeps every uploaded file | OPEN | Pending evidence | Pending | — |
| PROVIDER-SE-7 | Approval per field of work | OPEN | Pending evidence | Pending | — |
| PROVIDER-AS-1 | Greet the user by name | REPORTED_LOCAL_CHANGE_UNVERIFIED | Pending evidence | Pending | — |
| PROVIDER-AS-2 | Report form in Hebrew and Arabic | IMPLEMENTED_LOCAL | No browser/visual QA yet | Awaiting deployment | translated file button; page path dir=ltr |
| PROVIDER-X-1 | A past session still shows as upcoming | LOCAL_QA_PASS (backend) | Backend tests pass | Awaiting deployment | awaiting-completion on Sessions/Dashboard/Earnings; backend status test via SessionB4Test run; no browser QA |
| PROVIDER-X-2 | "This month" earnings include sessions that haven't happened | LOCAL_QA_PASS (backend) | Backend tests pass | Awaiting deployment | MTD completed-only + expected; SessionB4Test 24/24 (old assertion changed: it encoded the bug) |
| PROVIDER-X-3 | Gross on one page, net on another | LOCAL_QA_PASS (backend) | Backend tests pass | Awaiting deployment | My Students earned_net = net after commission; ProviderFeedbackPrivacyTest |
| PROVIDER-X-4 | Notification points to a page providers don't have | IMPLEMENTED_LOCAL | No browser/visual QA yet | Awaiting deployment | provider body+link -> /mentor/sessions (GoogleService); translation entries |
| PROVIDER-X-5 | The same service has a different name on every page | REPORTED_LOCAL_CHANGE_UNVERIFIED | Pending evidence | Pending | — |
| PROVIDER-X-6 | Availability missing from the public profile | IMPLEMENTED_LOCAL | No browser/visual QA yet | Awaiting deployment | AvailabilitySummaryCard on own public-profile preview (same data as Settings) |
| PROVIDER-MB-1 | Names cut to 3–4 letters in session cards | OPEN | Pending evidence | Pending | — |
| PROVIDER-MB-2 | Floating assistant button covers content | IMPLEMENTED_LOCAL | No browser/visual QA yet | Awaiting deployment | launcher fades while scrolling on phones |
| PROVIDER-MB-3 | Bottom bar | IMPLEMENTED_LOCAL | No browser/visual QA yet | Awaiting deployment | home tab no longer lights on sub-pages; labels wrap |
| PROVIDER-MB-4 | "View public profile" becomes a lone eye icon | IMPLEMENTED_LOCAL | No browser/visual QA yet | Awaiting deployment | labelled button on dashboard/profile |
| PROVIDER-MB-5 | Tablet header is too crowded | IMPLEMENTED_LOCAL | No browser/visual QA yet | Awaiting deployment | header search shown from lg; title gets the room at 768px |
| PROVIDER-MB-6 | Mobile menu close button read as "Close" in English | IMPLEMENTED_LOCAL | No browser/visual QA yet | Awaiting deployment | Dialog/Sheet close aria-label translated; logical end-4 |

## Release summary (2026-12-18)
FULL 46, PARTIAL 18, NOT STARTED 40, BLOCKED external 1 (I-1), BLOCKED decision 1 (F-5), total 106; live verified 0. Per-item bucket: FEEDBACK-106-STATUS-2026-12-18.csv. PARTIAL includes the 15 REPORTED_LOCAL_CHANGE_UNVERIFIED rows, STUDENT-AI-5, PROVIDER-G-4 and STUDENT-L-9.
