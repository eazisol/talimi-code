# Admin Integrations — Minimal Professional UX (2026-12-02)

Owner-approved for local release commit (group 21). Not pushed, not deployed, not live-verified by the agent.

## Layout (all 12 providers)

1. Compact header: name, icon, one-line purpose, status (+ next action only when needed), enable switch when supported.
2. Essential configuration form (schema-driven, two-column on desktop). No duplicate field description lists.
3. Copyable provider values (redirect/webhook/callback) when the guide supplies them.
4. Smart actions: Save / Test connection / Test saved changes / Activate — shown by state only.
5. Compact functional testing block (provider-declared tests only).
6. Three collapsed accordions: Need help setting up? · Advanced settings · Activity & history.

## Status accuracy

- Admin-disabled ≠ out of scope (StatusResolver).
- Pending-configuration without a pending version surfaces as “Configured, not tested” in the UI.
- Payments: short disabled/pending-approval note; no empty form or irrelevant actions.
- SMTP/WebXceed: spam-folder note; never auto-claims inbox placement.

## Focused checks

| Check | Result |
| --- | --- |
| `tsc --noEmit` (frontend) | clean |
| PHPUnit `IntegrationGuideTest\|IntegrationTranslationTest\|IntegrationFunctionalTest` | 28/28 |
| Playwright `dec1-new-ui` | 7/7 |
| Playwright `admin-integrations` | 9/9 |
| Screenshots `after/*.png` (12 tabs, Advanced expanded) | 12/12 |

## Visual review notes (local screenshots)

- Payments: short approval note; no form; no “out of scope” next-action spam for the disabled badge alone.
- SMTP/WhatsApp when admin-disabled: “Turn this integration on…” (not out of scope).
- Gemini/OpenAI: API key + essential models; fallbacks/timeouts under Advanced.
- Google Calendar/Drive: OAuth dependency badge; no repeated OAuth client fields.
- Copyable redirect/webhook values present for OAuth, WhatsApp, Reverb, AWS CORS.

## Screenshots

Directory: `audit/remediation/integrations-ux-2026-12-02/after/`

Tabs: ai_settings, gemini, openai, google_oauth, google_calendar, google_drive, smtp, webxceed, reverb, whatsapp_green_api, aws_storage, payments.
