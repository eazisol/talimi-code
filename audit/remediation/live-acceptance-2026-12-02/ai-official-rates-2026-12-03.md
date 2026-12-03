# Official AI rates read on 2026-12-03 (nothing here is entered in any database)

Read from the providers' own pricing pages (full page text, not search snippets). Enter the CSV rows in Admin > Expenses > Official price rates;
each row is effective from its date and never re-prices earlier usage.

## NOT priced on purpose (no official price found) - these stay "Unknown"
- `gemini-3.7-flash`: absent from the Gemini pricing page.
- `gemini-3.5-flash`: absent from the Gemini pricing page (a search result describes it as deprecated and routed to 3.6 Flash; not confirmed on the page).
  Both are still in the configured fallback lists (`GEMINI_SUMMARY_FALLBACK_MODELS`); owner decision: keep, or replace with models that have a published price.
  The page also lists gemini-3.8-flash and gemini-3.5-flash-lite, which are not configured.

## Caveats the owner must know
- Gemini prices are Paid-tier Standard. If the API key is on the Free tier the real cost is $0 (status `free_tier`); which tier the production key uses is not visible from the code, so every row is entered as `calculated` (paid-tier equivalent).
- The Gemini page printed no "last updated" date; gemini-3.6-flash input/output prices DOUBLE on 2027-01-01 (rows provided for both dates).
- gemini-3.5-transcribe has two published bases (per token, per minute); per-token is used because usage metadata reports tokens. Page footnote estimates ~$0.005/min blended.
- OpenAI prices are printed as "$" without a currency code (USD by convention); no last-updated date on the page. gpt-transcribe is per minute only; audio_second rate = 0.0045 / 60 per second = 75 USD per million seconds.
- Gemini request audio length is recorded from the lecture duration; OpenAI transcription cost uses that value.
- Sources: https://aistudio.google.com/docs/pricing (redirect target of https://ai.google.dev/gemini-api/docs/pricing), https://developers.openai.com/api/docs/pricing
