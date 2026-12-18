<?php

namespace App\Integrations\Providers;

use App\Integrations\DTOs\ErrorCategory;
use App\Integrations\DTOs\Field;
use App\Integrations\DTOs\HealthStatus;
use App\Integrations\DTOs\TestResult;
use App\Integrations\Security\Redactor;
use App\Integrations\Services\TestContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** WhatsApp through Green API. The API URL is infrastructure-managed; credentials and the switch are here. */
class GreenApiProvider extends AbstractProvider
{
    public const HOSTS = ['api.green-api.com', '*.green-api.com', 'api.greenapi.com'];

    protected ?string $enabledPath = 'services.whatsapp.enabled';

    public function key(): string
    {
        return 'whatsapp_green_api';
    }

    public function meta(): array
    {
        return [
            'name' => 'WhatsApp (Green API)',
            'description' => 'Receive approved WhatsApp group messages and build course summaries.',
            'category' => 'messaging',
            'icon' => 'message-circle',
            'order' => 100,
            'features' => ['whatsapp_groups', 'whatsapp_summaries'],
            'criticality' => 'optional',
            'supports_enable' => true,
            'supports_test' => true,
            'documentation' => 'https://green-api.com/en/docs/',
            'runtime_updates' => true,
            'external_setup' => 'In the Green API console: authorise the instance with the platform WhatsApp number, set webhookUrl to https://<api host>/api/v1/webhooks/whatsapp and webhookUrlToken to the webhook token saved here (Green API sends it as a Bearer token).',
            'schema_version' => 1,
            'status' => 'supported',
            'webhook_path' => '/api/v1/webhooks/whatsapp',
        ];
    }

    public function fields(): array
    {
        return [
            new Field('id_instance', 'Instance ID', 'text', 'Numeric instance id from the Green API console.', required: true, rules: ['regex:/^[0-9]{4,20}$/'], configPath: 'services.whatsapp.id_instance', envVar: 'GREEN_API_ID_INSTANCE', group: 'credentials'),
            new Field('api_token', 'API token', 'secret', '', required: true, configPath: 'services.whatsapp.api_token', envVar: 'GREEN_API_TOKEN', group: 'credentials'),
            new Field('webhook_secret', 'Webhook token', 'secret', 'Green API does not sign webhooks: it sends this static token as "Authorization: Bearer <token>" (its "webhookUrlToken" setting). Talimi rejects every webhook that does not carry it.', required: true, activation: 'external', setup: 'In the Green API console (or SetSettings) set webhookUrl to the URL shown on the WhatsApp admin page and webhookUrlToken to this same token.', configPath: 'services.whatsapp.webhook_secret', envVar: 'GREEN_API_WEBHOOK_SECRET', group: 'credentials'),
            new Field('timeout', 'Timeout (seconds)', 'number', '', min: 5, max: 120, configPath: 'services.whatsapp.timeout', envVar: 'GREEN_API_TIMEOUT', default: 30, group: 'limits'),
            new Field('api_url', 'API URL', 'readonly', 'Infrastructure-managed.', editable: false, envVar: 'GREEN_API_API_URL', group: 'infrastructure'),
        ];
    }

    public function test(TestContext $context): TestResult
    {
        $id = (string) $context->value('id_instance', '');
        $token = (string) $context->value('api_token', '');
        if ($id === '' || $token === '') {
            return TestResult::make(HealthStatus::NOT_CONFIGURED, [TestResult::check('configuration', 'failed', 'Instance id and API token are required.')], null, ErrorCategory::INVALID_CONFIGURATION, 'Missing instance id or token.');
        }
        $checks = [TestResult::check('configuration', 'ok', 'Instance id and token are present.')];
        $base = rtrim((string) config('services.whatsapp.api_url', 'https://api.green-api.com'), '/');
        $url = "{$base}/waInstance{$id}/getStateInstance/{$token}";

        $start = microtime(true);
        try {
            $response = $context->guard->client($url, self::HOSTS)->get($url);
        } catch (\Throwable $e) {
            return $this->fromException($e, $checks, $this->ms($start), $context->secretValues);
        }
        $ms = $this->ms($start);
        if (! $response->successful()) {
            return $this->fromResponse($response, $checks, $ms, array_merge($context->secretValues, [$token]));
        }
        $checks[] = TestResult::check('authentication', 'ok', 'Green API accepted the instance id and token.');

        $state = (string) $response->json('stateInstance', '');
        if ($state !== 'authorized') {
            $checks[] = TestResult::check('resource', 'failed', 'The WhatsApp instance state is "'.Redactor::clean($state ?: 'unknown', [], 40).'": scan the QR code in the Green API console.');

            return TestResult::make(HealthStatus::REAUTHORIZATION_REQUIRED, $checks, $ms, ErrorCategory::AUTHENTICATION_FAILED, 'The WhatsApp instance is not authorised.');
        }
        $checks[] = TestResult::check('resource', 'ok', 'The WhatsApp instance is authorised.');

        $lastMessage = Schema::hasTable('whatsapp_messages') ? DB::table('whatsapp_messages')->max('created_at') : null;
        $checks[] = TestResult::check('end_to_end', $lastMessage ? 'ok' : 'warning', $lastMessage ? 'Last message stored: '.$lastMessage : 'No message has been received yet (webhook not proven).');

        return TestResult::make($lastMessage ? HealthStatus::CONNECTED : HealthStatus::EXTERNAL_SETUP_REQUIRED, $checks, $ms, null, $lastMessage ? null : 'Instance is authorised; the webhook has not delivered a message yet.');
    }

    public function functionalTests(array $values = []): array
    {
        $groups = Schema::hasTable('whatsapp_groups')
            ? DB::table('whatsapp_groups')->where('admin_approved', true)->where('active', true)->orderBy('name')->limit(50)->get(['id', 'name'])->map(fn ($g) => ['value' => (string) $g->id, 'label' => (string) $g->name])->all()
            : [];

        return [
            [
                'id' => 'webhook_receipt', 'title' => 'Check the last webhook receipt', 'kind' => 'server', 'writes' => false, 'trigger' => 'func:wa-hook',
                'description' => 'Reads when the last message arrived through the webhook (so the token is right and Green API reaches Talimi) and how many arrived in the last 24 hours. Send a message in an approved group first.',
                'limit' => ['attempts' => 20, 'minutes' => 10], 'inputs' => [],
            ],
            [
                'id' => 'group_sync', 'title' => 'Check approved groups, course mapping and members', 'kind' => 'server', 'writes' => false, 'trigger' => 'func:wa-grp',
                'description' => 'Reads the approved groups, how many are mapped to a course and how many members are matched to a verified phone number. Nothing is changed and no message is sent.',
                'limit' => ['attempts' => 20, 'minutes' => 10], 'inputs' => [],
            ],
            [
                'id' => 'phone_match', 'title' => 'Check phone-number matching', 'kind' => 'server', 'writes' => false, 'trigger' => 'func:wa-phone',
                'description' => 'Tells whether a phone number belongs to a student with a VERIFIED phone and whether that student is a member of an approved group. No personal data is shown.',
                'limit' => ['attempts' => 15, 'minutes' => 10],
                'inputs' => [['name' => 'phone', 'label' => 'Phone number (international format)', 'type' => 'text', 'required' => true, 'max' => 20]],
            ],
            [
                'id' => 'summary_readiness', 'title' => 'Check message and summary readiness for a group', 'kind' => 'server', 'writes' => false, 'trigger' => 'func:wa-sum',
                'description' => 'For an approved group: stored messages and attachments in the date range, duplicates, and the status of the latest summaries (history). It does not call the AI provider.',
                'limit' => ['attempts' => 20, 'minutes' => 10],
                'inputs' => [
                    ['name' => 'group', 'label' => 'Approved group', 'type' => 'select', 'required' => true, 'options' => $groups],
                    ['name' => 'days', 'label' => 'Days back', 'type' => 'number', 'max' => 3, 'default' => 7],
                ],
            ],
            [
                'id' => 'summary_generation', 'title' => 'Generate a real AI summary from an authorized test group', 'kind' => 'server', 'writes' => false, 'proves_end_to_end' => true, 'trigger' => 'func:wa-ai',
                'targets' => ['active'], 'limit' => ['attempts' => 4, 'minutes' => 10],
                'description' => 'Builds the anonymised transcript of an APPROVED group (the same builder the real summaries use) and asks the active AI provider for a short summary. Summary readiness alone is not enough. It is a small billed request, sends no WhatsApp message and saves no lecture, summary or run.',
                'inputs' => [
                    ['name' => 'group', 'label' => 'Approved group', 'type' => 'select', 'required' => true, 'options' => $groups],
                    ['name' => 'days', 'label' => 'Days back', 'type' => 'number', 'max' => 2, 'default' => 7],
                ],
            ],
        ];
    }

    public function runFunctional(string $id, TestContext $context, array $input, \App\Models\User $admin): TestResult
    {
        if (! Schema::hasTable('whatsapp_messages')) {
            return TestResult::make(HealthStatus::NOT_CONFIGURED, [TestResult::check('configuration', 'failed', 'The WhatsApp tables are missing.')], null, ErrorCategory::INVALID_CONFIGURATION, 'The test could not be completed.');
        }

        return match ($id) {
            'webhook_receipt' => $this->webhookReceipt(),
            'group_sync' => $this->groupSync(),
            'phone_match' => $this->phoneMatch((string) $input['phone']),
            'summary_readiness' => $this->summaryReadiness((int) $input['group'], max(1, min(30, (int) ($input['days'] ?? 7)))),
            'summary_generation' => $this->summaryGeneration((int) $input['group'], max(1, min(14, (int) ($input['days'] ?? 7)))),
            default => parent::runFunctional($id, $context, $input, $admin),
        };
    }

    private function webhookReceipt(): TestResult
    {
        $last = DB::table('whatsapp_messages')->max('created_at');
        $day = DB::table('whatsapp_messages')->where('created_at', '>=', now()->subDay())->count();
        if (! $last) {
            return TestResult::make(HealthStatus::EXTERNAL_SETUP_REQUIRED, [TestResult::check('webhook', 'warning', 'No message has been received yet (webhook not proven).')], null, null, 'The webhook has not delivered a message yet.');
        }

        return TestResult::make(HealthStatus::CONNECTED, [TestResult::check('webhook', 'ok', 'Last message stored: '.$last.' ('.$day.' in the last 24 hours).')]);
    }

    private function groupSync(): TestResult
    {
        $approved = DB::table('whatsapp_groups')->where('admin_approved', true)->where('active', true)->count();
        if ($approved === 0) {
            return TestResult::make(HealthStatus::EXTERNAL_SETUP_REQUIRED, [TestResult::check('groups', 'warning', 'No group is approved yet. Approve a test group under Admin > WhatsApp.')], null, null, 'No approved group.');
        }
        $participants = Schema::hasTable('whatsapp_group_participants') ? DB::table('whatsapp_group_participants')->count() : 0;
        $matched = Schema::hasTable('whatsapp_group_participants')
            ? DB::table('whatsapp_group_participants as p')->join('users as u', 'u.phone_normalized', '=', 'p.phone')->whereNotNull('u.phone_verified_at')->count()
            : 0;
        $grants = Schema::hasTable('whatsapp_group_members') ? DB::table('whatsapp_group_members')->where('status', 'active')->count() : 0;

        return TestResult::make(HealthStatus::CONNECTED, [
            TestResult::check('groups', 'ok', $approved.' approved group(s); '.$grants.' student access grant(s).'),
            TestResult::check('phone_matching', $matched > 0 ? 'ok' : 'warning', $matched.' of '.$participants.' synchronized participant(s) match a student with a verified phone number.'),
        ]);
    }

    private function phoneMatch(string $phone): TestResult
    {
        $digits = \App\Support\PhoneNumber::normalize($phone) ?? '';
        if (strlen($digits) < 8 || strlen($digits) > 15) {
            return TestResult::make(HealthStatus::NOT_CONFIGURED, [TestResult::check('phone_matching', 'failed', 'Enter the number in international format (8 to 15 digits).')], null, ErrorCategory::INVALID_CONFIGURATION, 'The phone number is not valid.');
        }
        $user = \App\Models\User::whereNotNull('phone_verified_at')->where('phone_normalized', $digits)->first();
        if (! $user) {
            return TestResult::make(HealthStatus::EXTERNAL_SETUP_REQUIRED, [TestResult::check('phone_matching', 'warning', 'No student with this VERIFIED phone number exists: the number is not matched.')], null, null, 'No match.');
        }
        $member = Schema::hasTable('whatsapp_group_members') && DB::table('whatsapp_group_members')->where('user_id', $user->id)->where('status', 'active')->exists();

        return TestResult::make(HealthStatus::CONNECTED, [TestResult::check('phone_matching', 'ok', 'A student with this verified number exists'.($member ? ' and is a member of an approved group.' : ' but is not a member of any approved group yet.'))]);
    }

    private function summaryReadiness(int $groupId, int $days): TestResult
    {
        $group = DB::table('whatsapp_groups')->where('id', $groupId)->where('admin_approved', true)->where('active', true)->first();
        if (! $group) {
            return TestResult::make(HealthStatus::NOT_CONFIGURED, [TestResult::check('groups', 'failed', 'Choose an approved group.')], null, ErrorCategory::INVALID_CONFIGURATION, 'The group is not approved.');
        }
        $from = now()->subDays($days);
        $messages = DB::table('whatsapp_messages')->where('whatsapp_group_id', $groupId)->where('created_at', '>=', $from)->count();
        $attachments = Schema::hasTable('whatsapp_attachments')
            ? DB::table('whatsapp_attachments as a')->join('whatsapp_messages as m', 'm.id', '=', 'a.whatsapp_message_id')->where('m.whatsapp_group_id', $groupId)->where('m.created_at', '>=', $from)->count()
            : 0;
        $duplicates = DB::table('whatsapp_messages')->where('whatsapp_group_id', $groupId)->where('created_at', '>=', $from)->select('green_api_message_id')->groupBy('green_api_message_id')->havingRaw('COUNT(*) > 1')->get()->count();
        $ready = Schema::hasTable('whatsapp_summary_runs') ? DB::table('whatsapp_summary_runs')->where('whatsapp_group_id', $groupId)->where('status', 'ready')->count() : 0;
        $failed = Schema::hasTable('whatsapp_summary_runs') ? DB::table('whatsapp_summary_runs')->where('whatsapp_group_id', $groupId)->where('status', 'failed')->count() : 0;

        $checks = [
            TestResult::check('messages', $messages > 0 ? 'ok' : 'warning', $messages.' message(s) and '.$attachments.' attachment(s) stored in the last '.$days.' day(s).'),
            TestResult::check('duplicates', $duplicates === 0 ? 'ok' : 'failed', $duplicates === 0 ? 'No duplicate messages.' : $duplicates.' duplicated message id(s) found.'),
            TestResult::check('summary_history', $ready > 0 ? 'ok' : 'warning', $ready.' summary run(s) ready, '.$failed.' failed. The AI summary itself is generated by students and was not called here.'),
        ];

        return TestResult::make($duplicates === 0 && $messages > 0 ? HealthStatus::CONNECTED : HealthStatus::EXTERNAL_SETUP_REQUIRED, $checks, null, null, $messages > 0 ? null : 'No messages in the range.');
    }

    private function summaryGeneration(int $groupId, int $days): TestResult
    {
        $group = \App\Models\WhatsAppGroup::where('id', $groupId)->where('admin_approved', true)->where('active', true)->first();
        if (! $group) {
            return TestResult::make(HealthStatus::NOT_CONFIGURED, [TestResult::check('groups', 'failed', 'Choose an approved group.')], null, ErrorCategory::INVALID_CONFIGURATION, 'The group is not approved.');
        }
        $built = app(\App\Services\WhatsAppSummaryService::class)->buildTranscript($group, now()->subDays($days)->startOfDay(), now()->endOfDay());
        if ($built === null) {
            return TestResult::make(HealthStatus::EXTERNAL_SETUP_REQUIRED, [TestResult::check('messages', 'warning', 'No messages in the range.')], null, null, 'No messages in the range.');
        }
        $checks = [TestResult::check('messages', 'ok', $built['count'].' message(s) were turned into an anonymised transcript (members become "Member 1..n").')];
        // Only the last part is sent: this is a diagnostic, not a real digest, and it must stay a very small billed request.
        $text = mb_substr($built['text'], -6000);
        $t = microtime(true);
        try {
            $answer = app(\App\Services\AiService::class)->answerQuestion($text, 'Summarise this discussion in at most three short bullet points.');
        } catch (\Throwable $e) {
            $checks[] = TestResult::check('summary_generation', 'failed', 'The AI provider could not produce a summary: '.\App\Integrations\Security\Redactor::clean($e->getMessage(), [], 140));

            return TestResult::make(HealthStatus::DEGRADED, $checks, (int) round((microtime(true) - $t) * 1000), ErrorCategory::PROVIDER_UNAVAILABLE, 'The AI summary failed.');
        }
        if (mb_strlen(trim($answer)) < 20) {
            $checks[] = TestResult::check('summary_generation', 'failed', 'The AI provider answered with almost no text.');

            return TestResult::make(HealthStatus::DEGRADED, $checks, (int) round((microtime(true) - $t) * 1000), ErrorCategory::UNKNOWN_ERROR, 'The AI summary was empty.');
        }
        $checks[] = TestResult::check('summary_generation', 'ok', 'The AI provider produced a summary ('.mb_strlen(trim($answer)).' characters). Nothing was saved: no lecture, summary or run was created.');

        return TestResult::make(HealthStatus::CONNECTED, $checks, (int) round((microtime(true) - $t) * 1000));
    }
}
