<?php

namespace Tests\Feature\Integrations;

use App\Integrations\Guide\GuideBuilder;
use App\Integrations\Guide\MessageCatalog;
use App\Integrations\Registry\IntegrationRegistry;

/** Owner rule 2026-12-01: no English-only integration setup instructions. Every human sentence has Arabic and Hebrew. */
class IntegrationTranslationTest extends IntegrationTestCase
{
    /** @return array<int, string> */
    private function humanStrings(object $provider): array
    {
        $guide = (new GuideBuilder())->build($provider);
        $out = [$guide['purpose']];
        foreach ($guide['credentials'] as $c) {
            $out[] = $c['where'];
        }
        $out = array_merge($out, $guide['scopes'], $guide['internal_steps'], $guide['verification']);
        foreach ($guide['external'] as $b) {
            $out[] = $b['title'];
            $out[] = $b['console_label'] ?? null;
            $out = array_merge($out, $b['navigation'], $b['permissions'], $b['steps'], $b['verify']);
            foreach ($b['values'] as $v) {
                $out[] = $v['name'];
                $out[] = $v['note'];
            }
        }
        $meta = $provider->meta();
        foreach (['external_setup', 'restart_note', 'limitations', 'impact_warning'] as $k) {
            $out[] = $meta[$k] ?? null;
        }
        foreach ($provider->fields() as $f) {
            array_push($out, $f->description, $f->help, $f->setup);
        }

        return array_values(array_filter($out, fn ($s) => is_string($s) && $s !== ''));
    }

    public function test_every_setup_sentence_of_every_integration_is_translated_to_arabic_and_hebrew(): void
    {
        $missing = [];
        foreach (app(IntegrationRegistry::class)->all() as $key => $provider) {
            foreach ($this->humanStrings($provider) as $text) {
                // Identifiers, scopes, env names, URLs and bare values (no spaces) are never translated.
                if (! preg_match('/\s/', $text) || preg_match('#^https?://#', $text)) {
                    continue;
                }
                foreach (['ar', 'he'] as $lang) {
                    if (MessageCatalog::translate($text, $lang) === $text) {
                        $missing[] = "$key [$lang]: $text";
                    }
                }
            }
        }
        $this->assertSame([], $missing, "Untranslated:\n".implode("\n", array_slice($missing, 0, 30)));
    }

    public function test_status_and_error_messages_are_translated(): void
    {
        foreach (['ar', 'he'] as $lang) {
            foreach ([
                'Run "Test connection".', 'No action needed.', 'Nothing is configured yet.', 'Restart the server process, then test again.',
                'Replace the credential with a valid one, test it, then activate it.', 'The SMTP server rejected the credentials.',
                'Enter: API key, Model.', 'Saved version 3 is not active. Run "Test connection", then Activate.',
                'The provider answered with HTTP 429.', 'Connection verified; the real flow has not been proven yet.',
            ] as $text) {
                $this->assertNotSame($text, MessageCatalog::translate($text, $lang), "$lang: $text");
            }
        }
        $this->assertStringContainsString('3', MessageCatalog::translate('Saved version 3 is not active. Run "Test connection", then Activate.', 'ar'));
    }

    public function test_the_api_answers_in_the_requested_language_and_keeps_secrets_and_urls_intact(): void
    {
        config(['app.url' => 'https://api.example.test']);
        $this->signIn($this->admin());
        $res = $this->withHeaders(['X-Talimi-Lang' => 'he'])->getJson('/api/v1/admin/integrations/whatsapp_green_api')->assertOk();
        $guide = $res->json('data.guide');
        $this->assertStringContainsString('Green API', $guide['purpose']);
        $this->assertNotSame('Receives messages from approved WhatsApp groups through Green API and turns them into course summaries.', $guide['purpose']);
        $values = collect($guide['external'])->flatMap(fn ($b) => $b['values'])->keyBy('name');
        $this->assertSame('https://api.example.test/api/v1/webhooks/whatsapp', $values['webhookUrl']['value']);
        $this->assertSame('webhook_secret', $values['webhookUrlToken']['secret_field']);
        // English stays the default
        $en = $this->withHeaders(['X-Talimi-Lang' => 'en'])->getJson('/api/v1/admin/integrations/whatsapp_green_api')->json('data.guide.purpose');
        $this->assertStringStartsWith('Receives messages', $en);
    }

    public function test_functional_test_titles_descriptions_inputs_and_result_messages_are_translated(): void
    {
        $missing = [];
        foreach (app(IntegrationRegistry::class)->all() as $key => $provider) {
            foreach ($provider->functionalTests(['summary_model' => 'm1']) as $d) {
                $strings = [$d['title'], $d['description']];
                foreach ($d['inputs'] as $input) {
                    $strings[] = $input['label'];
                    if (is_string($input['default'] ?? null) && str_contains($input['default'], ' ')) {
                        $strings[] = $input['default'];
                    }
                }
                foreach ($strings as $text) {
                    foreach (['ar', 'he'] as $lang) {
                        if (MessageCatalog::translate($text, $lang) === $text) {
                            $missing[] = "$key.{$d['id']} [$lang]: $text";
                        }
                    }
                }
            }
        }
        $this->assertSame([], $missing, implode("
", $missing));

        foreach (['ar', 'he'] as $lang) {
            foreach ([
                'The object could not be read (HTTP 403): the keys need s3:GetObject.', 'Last message stored: 2026-12-01 10:00:00 (4 in the last 24 hours).',
                '3 approved group(s); 5 student access grant(s).', 'Model gemini-x answered in 840 ms using 12 tokens: hello',
                'Primary model: Model gemini-x answered in 840 ms: hello', 'The event was delivered through an authenticated WebSocket in 120 ms.',
                'Too many tests. Try again in 4 minute(s).', 'The field "Recipient" is required.', 'Inbox delivery was confirmed by a@example.org (a person, not the mail server).',
            ] as $text) {
                $this->assertNotSame($text, MessageCatalog::translate($text, $lang), "$lang: $text");
            }
        }
    }
}
