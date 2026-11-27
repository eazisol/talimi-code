# Green API Setup Guide — WhatsApp Integration (Batch 9 / CM-B9)

**Status: BLOCKED — credentials not yet provisioned.**  
Live integration cannot be activated until every step below is complete.

---

## Prerequisites

| Requirement | Notes |
|---|---|
| Green API account | Register at [green-api.com](https://green-api.com) |
| WhatsApp number | A dedicated SIM / virtual number for the Talimi instance |
| Talimi staging environment | Publicly reachable HTTPS URL for webhook registration |
| `GEMINI_API_KEY` | Required only for AI summary generation (optional at first) |

---

## Capability Constraints (do not over-promise to users)

- **`getChatHistory` is capped at 1 000 messages per call.** Older messages are not retrievable via the API. The platform must never claim unlimited history retrieval.
- **Media download URLs are time-limited.** Download immediately after receipt; do not store the Green API URL as a permanent reference.
- **Only approved groups are ingested.** An admin must explicitly approve each group via the Admin → WhatsApp UI before any messages are stored or surfaced.

---

## Step 1 — Create a Green API instance

1. Log in to [app.green-api.com](https://app.green-api.com).
2. Click **Create instance** → choose the **Developer** or **Business** plan.
3. Note your **idInstance** (a numeric string, e.g. `1101234567`).
4. Click **Show API token** and note the **apiToken**.

---

## Step 2 — Authorise the WhatsApp number

1. In the Green API dashboard, open your instance → **QR code**.
2. Open WhatsApp on the phone that will be the bot number → **Linked devices** → **Link a device**.
3. Scan the QR code. Wait for status to become **Online**.

---

## Step 3 — Register the webhook

1. In the Green API instance settings → **Webhooks**.
2. Set **Webhook URL** to:
   ```
   https://<your-domain>/api/v1/webhooks/whatsapp
   ```
3. Enable: **Incoming messages** (others are ignored).
4. Set **Webhook Token** (`webhookUrlToken`) to the same value you save as the webhook token in
   Admin > Integrations > WhatsApp (Green API). **Verified against the Green API documentation (2026-11-27):**
   Green API does not sign webhook bodies; it sends this static token as `Authorization: Bearer <token>`.
   Talimi rejects every webhook without it (HTTP 401). There is no HMAC and no `X-Talimi-Signature` here.

---

## Step 4 — Configure environment variables

Add the following to `backend/.env` (**never** to `.env.example` with real values):

```dotenv
WHATSAPP_INTEGRATION_ENABLED=true

GREEN_API_ID_INSTANCE=1101234567        # From your Green API dashboard
GREEN_API_TOKEN=your_api_token_here     # Keep secret — full API access
GREEN_API_API_URL=https://api.green-api.com
GREEN_API_WEBHOOK_SECRET=choose_a_long_random_secret_here
# Generate: php -r "echo bin2hex(random_bytes(32));"
GREEN_API_TIMEOUT=30
```

The **webhook secret** must be the same value you configure in Green API → Settings → Security header (if Green API supports it), **or** you must implement IP-allow-listing as a secondary guard.

---

## Step 5 — Approve groups in the Admin UI

1. Navigate to **Admin → WhatsApp → Groups**.
2. Click **Sync from Green API** to import the list of groups the number belongs to.
3. For each group you want to enable, click **Approve**.
4. Link the group to a Talimi course via **Link to course**.

> **Important:** Only approved groups receive messages. Unknown group webhooks are rejected immediately (HTTP 200 with `reason: group_not_approved`) to prevent Green API retries.

---

## Step 6 — Verify the integration

```bash
# Check instance state (replace with your credentials)
curl "https://api.green-api.com/waInstance1101234567/getStateInstance/YOUR_TOKEN"
# Expected: { "stateInstance": "authorized" }

# Send a test message to the group from another device, then:
php artisan tinker
>>> App\Models\WhatsAppMessage::latest()->first()
# Should show the ingested message
```

---

## Step 7 — Enable AI summaries (optional)

1. Set `GEMINI_API_KEY` in `backend/.env`.
2. The student endpoint `/api/v1/student/whatsapp/summary` will then dispatch `GenerateWhatsAppSummaryJob`.
3. `GenerateWhatsAppSummaryJob::handle()` currently contains a **stub** — the actual `GeminiService::generateText()` call must be wired before summaries are generated. See `backend/app/Jobs/GenerateWhatsAppSummaryJob.php` → `// TODO`.

---

## Architecture overview

```
Green API (cloud)
    │  POST /api/v1/webhooks/whatsapp
    │  Header: Authorization: Bearer <webhookUrlToken>
    ▼
WhatsAppWebhookController::receive()
    ├── verify the bearer token (constant-time)
    ├── reject unknown/unapproved groups → HTTP 200 + reason
    ├── deduplicate via (group_id, green_api_message_id)
    ├── persist WhatsAppMessage
    └── dispatch SyncWhatsAppMessagesJob

SyncWhatsAppMessagesJob
    ├── GreenApiClient::getChatHistory()   ← max 1 000 msgs, no archive before this date
    └── deduplicate + persist + queue attachments

GenerateWhatsAppSummaryJob  (requires GEMINI_API_KEY)
    ├── collect messages in date range
    ├── build prompt
    └── STUB: call GeminiService::generateText() [not yet wired]

Admin endpoints (/api/v1/admin/whatsapp/*)
    ├── listGroups, syncGroups, approveGroup
    └── createApproval, revokeApproval, auditLog

Student endpoints (/api/v1/student/whatsapp/*)
    ├── listMemberships  — returns coming_soon:true when feature flag off
    └── getSummary       — dispatches job or returns ai_not_configured
```

---

## Blockers summary

| Blocker | Owner | Notes |
|---|---|---|
| `GREEN_API_ID_INSTANCE` credential | Client | Must provision a Green API account + SIM |
| `GREEN_API_TOKEN` credential | Client | From Green API dashboard |
| `GREEN_API_WEBHOOK_SECRET` | Dev + Client | Dev generates; both configure |
| Public HTTPS webhook URL | DevOps | Staging deploy required |
| `GEMINI_API_KEY` (for summaries) | Client | Optional at MVP |
| `GenerateWhatsAppSummaryJob` GeminiService wiring | Dev | Stub in place; activate after credentials |

Until these are resolved, `WHATSAPP_INTEGRATION_ENABLED` must remain `false`.

---

*Created: 2026-11-26 | Batch 9 / CM-B9 | Never mark Complete (live) until all blockers above are resolved and staging observations are recorded.*
