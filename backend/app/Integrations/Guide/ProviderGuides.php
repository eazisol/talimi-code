<?php

namespace App\Integrations\Guide;

/**
 * Setup guidance per integration (QA/owner request 2026-12-01). Pure data: no secrets, no URLs typed in by environment.
 * Environment-specific values are written as {tokens} (see UrlContext) and resolved from trusted configuration.
 *
 * Shape of one guide:
 *   purpose        string
 *   where          field => where to obtain that credential
 *   scopes         string[]  permissions / OAuth scopes / API switches the provider needs
 *   internal       string[]  what to do inside Talimi (Admin > Integrations)
 *   external       list of blocks: id, title, console_url, console_label?, docs_url, navigation[],
 *                  permissions[], steps[], values[] {name, value | secret_field, note?}, verify[]
 *   verify         string[]  end-to-end verification
 *   generate       field[]   secrets Talimi can generate securely (shared with the provider console)
 *   shared_secret  field[]   secrets that must be pasted into an external console; reveal needs re-authentication
 *
 * Add a new integration's guide by adding one entry here (or by overriding AbstractProvider::guide()).
 */
final class ProviderGuides
{
    /** @return array<string, mixed> */
    public static function for(string $key): array
    {
        return self::all()[$key] ?? [];
    }

    /** @return array<string, array<string, mixed>> */
    public static function all(): array
    {
        return [
            'ai_settings' => [
                'purpose' => 'Picks which AI answers summaries, Ask AI, quizzes and transcription, and which one is the backup.',
                'where' => [],
                'scopes' => [],
                'internal' => [
                    'Configure and test Gemini and/or OpenAI first (their own tabs): a provider can only be selected when it has a key.',
                    'Open this tab and pick the active provider; optionally pick another provider for a single feature.',
                    'Save as pending, run the connection test, then activate.',
                    'Remember: a second paid provider is only a fallback when you have configured its key and billing yourself; Talimi never activates one for you.',
                ],
                'external' => [],
                'verify' => ['Upload a short lecture or use Ask AI and confirm the answer comes from the chosen provider (the lecture/summary page shows the provider used).'],
            ],
            'gemini' => [
                'purpose' => 'Google Gemini writes lecture summaries, quizzes and flashcards.',
                'where' => ['api_key' => 'Google AI Studio > Get API key. The key belongs to a Google Cloud project; billing is attached to that project.'],
                'scopes' => ['Generative Language API enabled on the key\'s Google Cloud project', 'Billing enabled on the project for production traffic'],
                'internal' => [
                    'Paste the API key into "API key" and choose the model (default is fine).',
                    'Save as pending, press Test connection, then Activate.',
                ],
                'external' => [[
                    'id' => 'ai_studio', 'title' => 'Create the API key', 'console_url' => 'https://aistudio.google.com/app/apikey', 'console_label' => 'Get Gemini API Key', 'docs_url' => 'https://ai.google.dev/gemini-api/docs/api-key',
                    'navigation' => ['Open Google AI Studio and sign in with the Google account that owns the project.', 'Click "Create API key" and choose (or create) a Google Cloud project.', 'Copy the key once; paste it into Talimi.'],
                    'permissions' => ['Generative Language API must be enabled on the project (AI Studio does this for new keys).'],
                    'steps' => [], 'values' => [], 'verify' => ['The connection test in Talimi lists the models for this key.'],
                ], [
                    'id' => 'billing', 'title' => 'Billing and quota', 'console_url' => 'https://console.cloud.google.com/billing', 'console_label' => 'Manage Gemini Billing', 'docs_url' => 'https://ai.google.dev/gemini-api/docs/rate-limits',
                    'navigation' => ['Cloud Console > Billing > link a billing account to the project that owns the key.', 'AI Studio > Usage and billing shows the tier and the per-minute/per-day limits.'],
                    'permissions' => ['Billing account administrator (or billing user) on the project.'],
                    'steps' => ['Without billing the free tier limits apply and requests fail with a quota error under load.'], 'values' => [], 'verify' => ['After enabling billing, run Test connection again and upload a real lecture.'],
                ]],
                'verify' => ['Test connection proves the key and model exist. It does NOT run a generation (that would bill the account): upload a short lecture to prove summaries end to end.'],
            ],
            'openai' => [
                'purpose' => 'OpenAI is the backup AI for answers and transcription.',
                'where' => ['api_key' => 'OpenAI Platform > API keys > Create new secret key (inside the project that should be billed).'],
                'scopes' => ['A project API key with access to the models you select', 'Billing/credits on the OpenAI organization'],
                'internal' => ['Paste the API key and organization/project fields if shown, choose the model.', 'Save as pending, Test connection, Activate.', 'Only select OpenAI as active/fallback in AI Settings when you accept its cost.'],
                'external' => [[
                    'id' => 'key', 'title' => 'Create the API key', 'console_url' => 'https://platform.openai.com/api-keys', 'console_label' => 'Get OpenAI API Key', 'docs_url' => 'https://platform.openai.com/docs/quickstart',
                    'navigation' => ['Open the OpenAI Platform > select the correct Project (top-left).', 'API keys > Create new secret key > permissions "All" or restricted to the models endpoint and chat/transcription.', 'Copy the key once.'],
                    'permissions' => ['Owner or project member allowed to create keys.'], 'steps' => [], 'values' => [], 'verify' => [],
                ], [
                    'id' => 'billing', 'title' => 'Project and billing', 'console_url' => 'https://platform.openai.com/settings/organization/billing/overview', 'console_label' => 'Manage OpenAI Billing', 'docs_url' => 'https://platform.openai.com/docs/guides/rate-limits',
                    'navigation' => ['Settings > Billing: add a payment method or prepaid credits.', 'Settings > Limits: set a monthly budget so usage cannot run away.'],
                    'permissions' => ['Organization owner.'], 'steps' => [], 'values' => [], 'verify' => ['Run Test connection; then use one OpenAI-backed feature.'],
                ]],
                'verify' => ['Test connection checks the key and model. It does not run a billed completion.'],
            ],
            'google_oauth' => [
                'purpose' => 'Lets people sign in with Google. Also required for Calendar and Drive.',
                'where' => ['client_id' => 'Google Cloud Console > APIs & Services > Credentials > your OAuth 2.0 Client ID.', 'client_secret' => 'Same page: the client secret (shown in the client\'s details).'],
                'scopes' => ['openid', 'email', 'profile'],
                'internal' => ['Paste Client ID and Client Secret, save as pending, test, activate.', 'Confirm the redirect URI shown below equals the one registered in Google.'],
                'external' => [[
                    'id' => 'client', 'title' => 'OAuth client (Web application)', 'console_url' => 'https://console.cloud.google.com/apis/credentials', 'console_label' => 'Configure Google Login', 'docs_url' => 'https://developers.google.com/identity/protocols/oauth2/web-server',
                    'navigation' => ['Cloud Console > APIs & Services > Credentials > Create credentials > OAuth client ID.', 'Application type: Web application.', 'Add the values below under "Authorized JavaScript origins" and "Authorized redirect URIs".', 'Create, then copy Client ID and Client secret into Talimi.'],
                    'permissions' => ['Owner or Editor on the Google Cloud project.'], 'steps' => [],
                    'values' => [
                        ['name' => 'Authorized JavaScript origin', 'value' => '{frontend_url}'],
                        ['name' => 'Authorized redirect URI', 'value' => '{google_callback}'],
                    ],
                    'verify' => ['Use "Continue with Google" on the sign-in page with a test user.'],
                ], [
                    'id' => 'consent', 'title' => 'OAuth consent screen', 'console_url' => 'https://console.cloud.google.com/apis/credentials/consent', 'console_label' => 'Set up Google Consent Screen', 'docs_url' => 'https://support.google.com/cloud/answer/10311615',
                    'navigation' => ['APIs & Services > OAuth consent screen (or Google Auth Platform > Branding/Audience).', 'User type External; fill app name, support email, authorized domains (your public domain), privacy and terms links.', 'Add the scopes openid, email, profile.', 'While the app is in Testing, add every tester under "Test users"; publish to Production for the public.'],
                    'permissions' => ['Owner or Editor on the project.'], 'steps' => [], 'values' => [
                        ['name' => 'Authorized domain', 'value' => '{frontend_url}', 'note' => 'Use the registrable domain of this host.'],
                    ],
                    'verify' => ['A test user can complete Google sign-in without an "app not verified"/"access blocked" screen.'],
                ]],
                'verify' => ['Sign in with Google as a test user and confirm you land on the dashboard with the right account.'],
            ],
            'google_calendar' => [
                'purpose' => 'Keeps Talimi sessions in sync with Google Calendar.',
                'where' => [],
                'scopes' => ['https://www.googleapis.com/auth/calendar.events'],
                'internal' => ['Configure Google OAuth first (this integration depends on it).', 'Enable Calendar here, save as pending, test, activate.', 'Each person connects their own calendar from Settings > Connect Google Calendar.'],
                'external' => [[
                    'id' => 'api', 'title' => 'Enable the Calendar API', 'console_url' => 'https://console.cloud.google.com/apis/library/calendar-json.googleapis.com', 'console_label' => 'Enable Calendar API', 'docs_url' => 'https://developers.google.com/calendar/api/guides/overview',
                    'navigation' => ['Open the API Library page for "Google Calendar API" in the same project as the OAuth client.', 'Click Enable.', 'OAuth consent screen > Scopes > add calendar.events.'],
                    'permissions' => ['Google Calendar API enabled', 'Scope calendar.events on the consent screen'],
                    'steps' => [], 'values' => [
                        ['name' => 'Authorized redirect URI', 'value' => '{google_callback}'],
                        ['name' => 'OAuth scope', 'value' => 'https://www.googleapis.com/auth/calendar.events'],
                    ],
                    'verify' => ['Connect a test account in Settings and create a Talimi session: the event appears in Google Calendar.'],
                ]],
                'verify' => ['Book/accept a session while a test account is connected and confirm the event in Google Calendar; edit it there and confirm the change returns.'],
            ],
            'google_drive' => [
                'purpose' => 'Lets people import lecture files from Google Drive.',
                'where' => [],
                'scopes' => ['https://www.googleapis.com/auth/drive.readonly'],
                'internal' => ['Configure Google OAuth first.', 'Enable Drive here, save as pending, test, activate.', 'People connect Drive from the Drive page.'],
                'external' => [[
                    'id' => 'api', 'title' => 'Enable the Drive API', 'console_url' => 'https://console.cloud.google.com/apis/library/drive.googleapis.com', 'console_label' => 'Enable Drive API', 'docs_url' => 'https://developers.google.com/drive/api/guides/about-sdk',
                    'navigation' => ['Open the API Library page for "Google Drive API" in the OAuth client\'s project.', 'Click Enable.', 'OAuth consent screen > Scopes > add drive.readonly (a restricted scope: Google verification is required before public launch).'],
                    'permissions' => ['Google Drive API enabled', 'Scope drive.readonly on the consent screen'],
                    'steps' => [], 'values' => [
                        ['name' => 'Authorized redirect URI', 'value' => '{google_callback}'],
                        ['name' => 'OAuth scope', 'value' => 'https://www.googleapis.com/auth/drive.readonly'],
                    ],
                    'verify' => ['Connect a test account and import one audio or PDF file from Drive.'],
                ]],
                'verify' => ['Import a real file from Drive and confirm it becomes a lecture.'],
            ],
            'smtp' => [
                'purpose' => 'Sends password-reset and notification e-mail from your own mailbox.',
                'where' => ['host' => 'Your mail provider\'s SMTP settings page.', 'username' => 'The mailbox or API user created at the provider.', 'password' => 'The mailbox password or an app/API password (never your personal login).'],
                'scopes' => ['A mailbox allowed to send as the sender address', 'Outbound SMTP port open from the server (587 STARTTLS or 465 TLS)'],
                'internal' => ['Set Mailer = smtp, Host, Port, Encryption, Username, Password, Sender address and name.', 'Save as pending, run Test connection with "send a test e-mail" to your own address, then Activate.'],
                'external' => [[
                    'id' => 'mailbox', 'title' => 'Mailbox and DNS', 'console_url' => '', 'docs_url' => 'https://laravel.com/docs/mail#smtp-driver',
                    'navigation' => ['At your mail provider create (or choose) the sending mailbox and note host, port and encryption.', 'In your DNS add SPF, DKIM and DMARC records for the sender domain (the provider shows the exact records).'],
                    'permissions' => ['Permission to send as the sender address', 'DNS administrator access for the domain'],
                    'steps' => ['SPF: one TXT record on the domain listing your provider (e.g. "v=spf1 include:<provider> ~all").', 'DKIM: publish the provider\'s public key as the TXT/CNAME record it gives you.', 'DMARC: TXT record on _dmarc.<domain>, start with "v=DMARC1; p=none; rua=mailto:<your address>", tighten later.'],
                    'values' => [], 'verify' => ['Send the test e-mail and confirm it reaches the inbox (not spam) and that headers show SPF/DKIM = pass.'],
                ]],
                'verify' => ['Test connection with "send a test e-mail": the message must arrive in the admin\'s inbox. Authentication alone does not prove delivery.'],
            ],
            'webxceed' => [
                'purpose' => 'Sends Talimi e-mails (welcome, reset, session notices) through WebXceed CRM.',
                'where' => ['api_key' => 'WebXceed CRM account > API / developer settings > API key.', 'from' => 'A sender address/name approved in your WebXceed account.'],
                'scopes' => ['API key allowed to call the send-email endpoint', 'Sender approved in the account'],
                'internal' => ['Paste the API key, set the sender, save as pending, run Test connection (send a test e-mail), then Activate.'],
                'external' => [[
                    'id' => 'account', 'title' => 'WebXceed account settings', 'console_url' => 'https://crm.webxceed.com', 'console_label' => 'Open WebXceed Settings', 'docs_url' => '',
                    'navigation' => ['Sign in to the WebXceed CRM with the account that owns the Talimi mailbox.', 'Open the API/developer settings and create or copy the API key.', 'Make sure the sender address used in Talimi is approved for sending.'],
                    'permissions' => ['API key with e-mail send access'], 'steps' => [], 'values' => [], 'verify' => ['The test e-mail arrives in the requesting admin\'s inbox.'],
                ]],
                'verify' => ['Run Test connection with a test e-mail and check the inbox. A 2xx response means the CRM accepted the message, not that it was delivered.'],
            ],
            'reverb' => [
                'purpose' => 'Powers live chat and instant notifications.',
                'where' => ['app_id' => 'Your own value: any id, same on the Reverb server and in Talimi.', 'app_key' => 'Your own value: public key, also placed in the web build.', 'app_secret' => 'Your own value: generate a long random string; server-side only.'],
                'scopes' => ['Reverb process running on the server', 'TLS terminated in front of it (wss://)', 'Reverse-proxy rules for /app and /apps'],
                'internal' => ['Enter App ID, App key and App secret (same values as on the Reverb server).', 'Save as pending, run Test connection, activate, then restart the Reverb process (changes need a restart).'],
                'external' => [[
                    'id' => 'server', 'title' => 'Reverb server and proxy', 'console_url' => '', 'docs_url' => 'https://laravel.com/docs/reverb',
                    'navigation' => ['On the server set REVERB_APP_ID, REVERB_APP_KEY, REVERB_APP_SECRET to the same values as here.', 'Run the Reverb process and keep it alive (supervisor/systemd).', 'In the web server/reverse proxy forward /app (WebSocket upgrade) and /apps to the Reverb port with TLS.'],
                    'permissions' => ['Server access to restart services', 'A TLS certificate for the WebSocket host'],
                    'steps' => [], 'values' => [
                        ['name' => 'WebSocket host (public)', 'value' => '{ws_host}'],
                        ['name' => 'WebSocket URL', 'value' => '{ws_url}'],
                    ],
                    'verify' => ['Open the app in two browsers as two users and send a message: it appears instantly in the other browser.'],
                ], [
                    'id' => 'frontend', 'title' => 'Web build (Vercel)', 'console_url' => 'https://vercel.com/dashboard', 'console_label' => 'Open Vercel Settings', 'docs_url' => 'https://vercel.com/docs/projects/environment-variables',
                    'navigation' => ['Vercel > project > Settings > Environment Variables.', 'Set VITE_REVERB_APP_KEY, VITE_REVERB_HOST, VITE_REVERB_PORT and VITE_REVERB_SCHEME for the matching environment (Production vs Preview).', 'Redeploy: VITE_* values are baked in at build time.'],
                    'permissions' => ['Vercel project member with environment-variable access'],
                    'steps' => [], 'values' => [
                        ['name' => 'VITE_REVERB_HOST', 'value' => '{ws_host}'],
                        ['name' => 'VITE_REVERB_SCHEME', 'value' => 'https'],
                    ],
                    'verify' => ['After the redeploy the browser console shows a connected WebSocket to the host above.'],
                ]],
                'verify' => ['Authenticated delivery: send a chat message between two signed-in users and confirm it arrives without a page refresh. A successful publish alone does not prove a browser can connect.'],
            ],
            'whatsapp_green_api' => [
                'purpose' => 'Receives messages from approved WhatsApp groups through Green API and turns them into course summaries.',
                'where' => [
                    'id_instance' => 'Green API console > your instance > "idInstance".',
                    'api_token' => 'Green API console > your instance > "apiTokenInstance".',
                    'webhook_secret' => 'Created by Talimi (Generate secure token). You paste the same value into Green API as webhookUrlToken.',
                ],
                'scopes' => ['An active Green API instance linked to the platform WhatsApp number (state: authorized)', 'Incoming message webhooks enabled', 'The platform number is a member of each approved group'],
                'internal' => [
                    'Enter Instance ID and API token (from the Green API console).',
                    'Press "Generate secure webhook token", then save as pending: the token is stored encrypted.',
                    'Run Test connection: it checks the instance state (must be authorized).',
                    'Complete the external settings below, send a message in an approved group, then run the test again: the end-to-end check turns green when a message arrived.',
                    'Activate only after the test passes. Nothing activates automatically.',
                ],
                'external' => [[
                    'id' => 'console', 'title' => 'Green API console', 'console_url' => 'https://console.green-api.com', 'console_label' => 'Open Green API Settings', 'docs_url' => 'https://green-api.com/en/docs/api/receiving/technology-webhook-endpoint/',
                    'navigation' => ['Sign in to the Green API console > Instances > open your instance.', 'If the state is not "authorized": scan the QR code with the platform WhatsApp number (WhatsApp > Linked devices).', 'Open the instance Settings (Change settings) and set the webhook fields below. Save and wait about a minute for Green API to restart the instance.'],
                    'permissions' => ['Owner of the Green API instance', 'Incoming webhook switch ON', 'Authorization header (webhookUrlToken) set'],
                    'steps' => [
                        'Use the SAME webhook token in Talimi and in Green API; if you regenerate it, update both.',
                        'Only "incomingMessageReceived" is consumed; other webhook types are ignored safely.',
                    ],
                    'values' => [
                        ['name' => 'webhookUrl', 'value' => '{webhook_whatsapp}'],
                        ['name' => 'webhookUrlToken', 'secret_field' => 'webhook_secret', 'note' => 'Green API sends it as "Authorization: Bearer <token>".'],
                        ['name' => 'incomingWebhook', 'value' => 'yes'],
                        ['name' => 'outgoingWebhook', 'value' => 'no', 'note' => 'Not needed.'],
                        ['name' => 'stateWebhook', 'value' => 'no', 'note' => 'Optional.'],
                    ],
                    'verify' => ['Send a test message in an approved group; it appears under Admin > WhatsApp within seconds.'],
                ], [
                    'id' => 'groups', 'title' => 'Groups and phone matching', 'console_url' => '', 'docs_url' => '',
                    'navigation' => ['Add the platform number to each class group in WhatsApp.', 'In Talimi Admin > WhatsApp approve only the groups that may be synchronized.', 'Students are matched by their VERIFIED phone number: the number on their profile (international format, e.g. +9725…) must equal their WhatsApp number.'],
                    'permissions' => ['Group admin rights to add the platform number', 'Student phone verified in Talimi'],
                    'steps' => [], 'values' => [], 'verify' => ['A verified student sees the approved group; an unverified or unmatched number does not.'],
                ]],
                'verify' => [
                    'Instance authorization: Test connection shows "instance authorized".',
                    'Webhook authentication: a webhook without the token is rejected (401); with the token it is accepted.',
                    'Group synchronization: approve a group, send a message, see it stored.',
                    'Attachments: send an image/file and confirm it is stored.',
                    'Summary: generate a summary for the group; confirm it is saved in the summary history and duplicates are not created on a second run.',
                ],
                'generate' => ['webhook_secret'],
                'shared_secret' => ['webhook_secret'],
            ],
            'aws_storage' => [
                'purpose' => 'Stores uploaded files in Amazon S3.',
                'where' => ['access_key_id' => 'AWS Console > IAM > Users > your user > Security credentials > Create access key.', 'secret_access_key' => 'Shown once when the access key is created.'],
                'scopes' => ['s3:ListBucket on the bucket', 's3:GetObject, s3:PutObject, s3:DeleteObject on bucket/*'],
                'internal' => ['Enter region, bucket and the access keys (or leave keys empty when the server has an IAM role).', 'Save as pending, run Test connection, activate.'],
                'external' => [[
                    'id' => 'iam', 'title' => 'Bucket, IAM policy and CORS', 'console_url' => 'https://console.aws.amazon.com/s3/', 'console_label' => 'Manage AWS Storage', 'docs_url' => 'https://docs.aws.amazon.com/AmazonS3/latest/userguide/example-policies-s3.html',
                    'navigation' => ['S3 > Create bucket (block all public access ON) in the chosen region.', 'IAM > Policies > Create policy with the permissions listed, restricted to this bucket; attach it to a dedicated IAM user.', 'Only if the browser uploads/downloads directly: S3 > bucket > Permissions > CORS and allow your web origin.'],
                    'permissions' => ['s3:ListBucket', 's3:GetObject', 's3:PutObject', 's3:DeleteObject'],
                    'steps' => [], 'values' => [['name' => 'CORS AllowedOrigins (only for direct browser access)', 'value' => '{frontend_url}']],
                    'verify' => ['Test connection lists the bucket; then upload and download one file through the app.'],
                ]],
                'verify' => ['The connection test does not write an object. Upload and open one file after the application is configured to use S3 to prove storage end to end.'],
            ],
            'zoom' => [
                'purpose' => 'Creates real Zoom meetings from the Student/Provider chat and receives Zoom events (started, ended, recording ready).',
                'where' => [
                    'account_id' => 'Zoom App Marketplace > Manage > your Server-to-Server OAuth app > App Credentials > "Account ID".',
                    'client_id' => 'Zoom App Marketplace > your app > App Credentials > "Client ID".',
                    'client_secret' => 'Zoom App Marketplace > your app > App Credentials > "Client Secret".',
                    'webhook_secret_token' => 'Created by Talimi (Generate secure token). You paste the same value into the Zoom app as the event subscription "Secret Token".',
                    'host_emails' => 'The e-mail addresses of the licensed Zoom users who will host the meetings (Zoom web portal > User Management > Users).',
                ],
                'scopes' => [
                    'meeting:write:meeting:admin', 'meeting:read:meeting:admin', 'meeting:delete:meeting:admin', 'user:read:user:admin',
                    'cloud_recording:read:list_user_recordings:admin', 'cloud_recording:read:recording:admin',
                    'Licensed (Pro or higher) Zoom users as hosts; cloud recording enabled in the Zoom account settings',
                ],
                'internal' => [
                    'Enter Account ID, Client ID and Client secret from the Zoom app, and the e-mail addresses of the licensed Zoom hosts.',
                    'Press "Generate secure webhook token", then save as pending: the token is stored encrypted.',
                    'Run Test connection: it requests an access token, checks the scopes and reads the first host.',
                    'Complete the Zoom settings below, run the meeting test and start and end a real meeting, then run the webhook test.',
                    'Activate only after the tests pass. Nothing activates automatically and no paid Zoom service is bought by Talimi.',
                ],
                'external' => [[
                    'id' => 'console', 'title' => 'Zoom App Marketplace', 'console_url' => 'https://marketplace.zoom.us/develop/create', 'console_label' => 'Open Zoom App Marketplace', 'docs_url' => 'https://developers.zoom.us/docs/internal-apps/s2s-oauth/',
                    'navigation' => ['Sign in to the Zoom App Marketplace with an account administrator > Develop > Build App > Server-to-Server OAuth App.', 'Name the app "Talimi", then copy the Account ID, Client ID and Client Secret into Talimi.', 'Open Scopes > Add Scopes and add every scope listed above, then Continue to Activation.'],
                    'permissions' => ['Zoom account owner or administrator with the "Server-to-Server OAuth" role', 'Meeting and cloud recording scopes added', 'The app is activated'],
                    'steps' => ['Open Feature > Event Subscriptions > Add Event Subscription, set the Event notification endpoint URL below and paste the webhook secret token.', 'Click Validate: Zoom sends a challenge that Talimi answers only when the secret token matches.', 'Subscribe to the meeting started, meeting ended, participant joined, participant left, recording completed and recording deleted events.'],
                    'values' => [
                        ['name' => 'Event notification endpoint URL', 'value' => '{webhook_zoom}'],
                        ['name' => 'Secret Token', 'secret_field' => 'webhook_secret_token', 'note' => 'Talimi verifies the x-zm-signature header of every webhook with it.'],
                        ['name' => 'OAuth redirect URL (only for connected provider accounts)', 'value' => '{zoom_oauth_callback}', 'note' => 'Not used by Server-to-Server OAuth.'],
                    ],
                    'verify' => ['Zoom shows the endpoint as validated.', 'After a test meeting starts and ends, the webhook test shows a received event.'],
                ], [
                    'id' => 'hosts', 'title' => 'Zoom hosts and licences', 'console_url' => 'https://zoom.us/account/user', 'console_label' => 'Open Zoom user management', 'docs_url' => 'https://support.zoom.com/hc/en/article?id=zm_kb&sysparm_article=KB0063509',
                    'navigation' => ['Zoom web portal > User Management > Users: make each host a licensed (Pro or higher) user.', 'Account Management > Account Settings > Recording: enable Cloud recording.'],
                    'permissions' => ['Zoom account administrator'],
                    'steps' => ['A host can run one meeting at a time: add more hosts for more concurrent meetings.', 'Basic users are limited to 40-minute meetings and cannot record to the cloud.'],
                    'values' => [], 'verify' => ['Test connection shows the host as licensed.'],
                ]],
                'verify' => [
                    'Authentication: Test connection issues an access token and shows the meeting scopes.',
                    'Meeting creation: the meeting test creates and deletes an isolated test meeting.',
                    'Webhooks: a webhook with a wrong signature is rejected; start and end a meeting and the webhook test shows the event.',
                    'Recordings: the recording test lists recordings for the first host.',
                    'Chat: a provider presses the video button in a chat and the student sees the meeting card with a Join button.',
                ],
                'generate' => ['webhook_secret_token'],
                'shared_secret' => ['webhook_secret_token'],
            ],
            'stripe' => [
                'purpose' => 'Takes card payments through Stripe Checkout for student subscriptions (monthly or annual) and provider sessions, handles refunds, and receives Stripe events through a signed webhook. Test mode first; live payments stay disabled.',
                'where' => [
                    'test_secret_key' => 'Stripe Dashboard (TEST mode toggle on) > Developers > API keys > "Secret key" (sk_test_…). A restricted key (rk_test_…) also works if it may write Checkout Sessions, Customers, Refunds, Subscriptions and read Balance.',
                    'publishable_key' => 'Stripe Dashboard > Developers > API keys > "Publishable key" (pk_test_…). Optional.',
                    'test_webhook_secret' => 'Stripe Dashboard > Developers > Webhooks > your endpoint > "Signing secret" > Reveal (whsec_…). Issued by Stripe, so Talimi cannot generate or show it again.',
                    'live_secret_key' => 'Stripe Dashboard (live mode) > Developers > API keys > "Secret key" (sk_live_…). Only after the owner approved live payments.',
                    'live_publishable_key' => 'Stripe Dashboard (live mode) > Developers > API keys > "Publishable key" (pk_live_…). Optional.',
                    'live_webhook_secret' => 'Stripe Dashboard (live mode) > Developers > Webhooks > your live endpoint > "Signing secret" > Reveal (whsec_…). Issued by Stripe, so Talimi cannot generate or show it again.',
                    'statement_descriptor' => 'Your choice (max 22 characters), shown on the card statement for session payments.',
                ],
                'scopes' => ['A Stripe account in test mode (no business verification needed for test mode)', 'Secret key allowed to create Checkout Sessions, Customers, Refunds, Subscriptions and Products', 'Webhook endpoint subscribed to the events listed in the external step'],
                'internal' => [
                    'Enter the TEST secret key (and the publishable key) and save as pending.',
                    'Create the webhook endpoint in Stripe (external step), copy its signing secret here and save.',
                    'Run Test connection, then the Checkout and signature tests, then pay one test checkout with card 4242 4242 4242 4242 and run the webhook test.',
                    'Activate only after the tests pass. Live keys are refused while "Allow LIVE Stripe payments" is off in Platform Settings.',
                    'Live mode is configured separately with the live keys and its own webhook; it stays unused until the owner approves live payments and the live connection and webhook are verified.',
                ],
                'external' => [[
                    'id' => 'console', 'title' => 'Stripe Dashboard (test mode)', 'console_url' => 'https://dashboard.stripe.com/test/webhooks', 'console_label' => 'Open Stripe webhooks (test mode)', 'docs_url' => 'https://docs.stripe.com/webhooks',
                    'navigation' => ['Sign in to the Stripe Dashboard and switch to "Test mode".', 'Developers > API keys: copy the test secret key.', 'Developers > Webhooks > Add endpoint: paste the endpoint URL below and select the events listed below.'],
                    'permissions' => ['Stripe account administrator'],
                    'steps' => ['Select exactly these events: checkout.session.completed, checkout.session.expired, checkout.session.async_payment_succeeded, checkout.session.async_payment_failed, payment_intent.payment_failed, invoice.paid, invoice.payment_failed, customer.subscription.updated, customer.subscription.deleted, charge.refunded, refund.updated, charge.dispute.created, account.updated.', 'After saving the endpoint, reveal its signing secret and paste it into Talimi.'],
                    'values' => [['name' => 'Endpoint URL', 'value' => '{webhook_stripe}'], ['name' => 'Signing secret', 'secret_field' => 'test_webhook_secret', 'note' => 'Talimi verifies the Stripe-Signature header of every webhook with it.']],
                    'verify' => ['Stripe shows the endpoint as enabled; "Send test webhook" is answered 200 by Talimi.', 'After a test payment the webhook test shows a received event.'],
                ], [
                    'id' => 'live', 'title' => 'Before live payments (NOT part of this setup)', 'console_url' => 'https://dashboard.stripe.com/account/onboarding', 'console_label' => 'Stripe account activation', 'docs_url' => 'https://stripe.com/global',
                    'navigation' => ['Business verification and a settlement bank account are completed in Stripe by the legal owner.', 'Confirm with Stripe that the business country, ILS charging/settlement and (for provider payouts) Stripe Connect are available.'],
                    'permissions' => ['Business owner'], 'steps' => ['Live keys stay refused until the owner switches on "Allow LIVE Stripe payments" in Platform Settings.', 'Create the live webhook endpoint with the same URL and events, save its signing secret as the live signing secret, run the live connection check and the live webhook check, then (owner) switch on "Allow LIVE Stripe payments" and select Live mode.'], 'values' => [['name' => 'Endpoint URL', 'value' => '{webhook_stripe}'], ['name' => 'Signing secret', 'secret_field' => 'live_webhook_secret', 'note' => 'Talimi verifies the Stripe-Signature header of every webhook with it.']], 'verify' => ['Not applicable until the owner approves live payments.'],
                ]],
                'verify' => [
                    'Authentication: Test connection reads the Stripe balance with the key.',
                    'Checkout: the Checkout test creates and expires an isolated test page.',
                    'Webhooks: the signature self-test rejects a wrong secret, a changed body and an old timestamp; a real test payment makes the webhook test show an event.',
                    'Money flow: pay a test subscription as a student, see it paid in Admin > Orders, refund it and see the refund.',
                ],
            ],
            'payments' => [
                'purpose' => 'Placeholder for a future payment provider. Nothing is active yet.',
                'where' => [],
                'scopes' => ['A merchant account approved by the owner', 'API credentials for BOTH sandbox and production (kept separate)', 'Webhook signing secret'],
                'internal' => ['Not available yet: payments stay disabled until the owner approves a gateway and its scope.'],
                'external' => [[
                    'id' => 'framework', 'title' => 'What a payment provider will need (not active)', 'console_url' => '', 'docs_url' => '',
                    'navigation' => ['Merchant account approved and verified with the provider.', 'Create sandbox keys first; production keys only after sandbox is verified.', 'Register the webhook endpoint below in the provider dashboard and subscribe to payment succeeded, failed, refunded and dispute events.'],
                    'permissions' => ['Merchant administrator'], 'steps' => ['Sandbox and production credentials live in separate configuration versions; never mix them.', 'Verify with a sandbox payment and a signed test webhook before any real charge.'],
                    'values' => [['name' => 'Webhook endpoint (future)', 'value' => '{webhook_payments}']],
                    'verify' => ['Not applicable until a gateway is approved.'],
                ]],
                'verify' => ['Not applicable: payments are disabled and out of the approved scope.'],
            ],
        ];
    }
}
