# Adding a new integration

**Rule (also in `AGENTS.md`):** every new third-party integration MUST be registered in the Integration Registry and
managed through Admin > Integrations. Never create another credential store, never hard-code a key, never add a
provider-specific Admin settings page.

## Checklist

1. **Provider class** in `app/Integrations/Providers/<Name>Provider.php` (start from
   `docs/integrations/templates/ExampleProvider.php.txt`): unique immutable `key()`, `meta()`, `fields()`,
   `test()`, optional `requiredActions()`, `dependencies()`, `extraValidation()`, `enabledPath`.
2. **Register** it in `IntegrationServiceProvider::PROVIDERS` (the only registration point).
3. **Map fields to config**: give each field a `configPath` (e.g. `services.acme.api_key`) and put that path in
   `config/services.php` with its `env()` default. Business code reads `config('services.acme.*')` ONLY; it never
   calls `env()` and never stores its own credential. This is how the central resolver supplies runtime values.
4. **Classify sensitivity**: `secret` / `password` types are encrypted, masked and write-only; everything else is
   plain. Mark anything that can be abused as secret. Do not map protected infrastructure variables (APP_KEY,
   DB_*, REDIS_*, ...): the registry refuses them.
5. **Connection test**: implement `test(TestContext)` using ONLY `$context->guard->client($url, [allowed hosts])`
   for HTTP (SSRF guard), the candidate `$context->values`, and standard checks (configuration, network,
   authentication, permissions, resource, end_to_end). Never use a billed call or a state-changing call; never treat
   HTTP 200 as proof of functionality: say what was *not* verified with a `skipped` check.
6. **Health/errors**: tests map to `HealthStatus` automatically; at runtime record failures with
   `app(IntegrationErrors::class)->record('acme', 'operation', ErrorCategory::..., $message)` (it redacts).
7. **Translations**: add `providers.<key>` and `fields["<key>.<field>"]` for EN/AR/HE in
   `frontend/src/lib/i18n/integrations.ts` (the page works without them using the English registry text).
8. **Tests**: copy `IntegrationProvidersTest` patterns with `Http::fake` (mocked, never live); the architecture
   test (`IntegrationExtensibilityTest`) fails if application code reads a `services.*` block that no provider covers.
9. **Docs**: external setup steps in `meta()['external_setup']`, restart/rebuild needs through
   `Field::activation` and `requiredActions()`, and a row in the integration tracker.
10. **Configuration guide (mandatory, 2026-12-01)**: add the provider's entry to `app/Integrations/Guide/ProviderGuides.php` (or a `guide()` method): purpose,
    `where` per credential, `scopes`, `internal` steps, `external` blocks (console_url, docs_url, navigation, permissions, `values` with `{tokens}` such as
    `{api_url}`, `{frontend_url}`, `{google_callback}`, `{webhook_whatsapp}`; a `secret_field` value is never included), `verify` steps, and `generate` /
    `shared_secret` for tokens that must be pasted into the provider console. Add EN/AR/HE chrome only if you need new labels (the page already has them).
    Statuses come from `IntegrationStatusResolver`: give `test()` a real `end_to_end` check or the integration stays at "end-to-end pending".
11. **Not Complete until** management UI, business functionality and live verification are all done.

## Minimal provider

```php
class AcmeProvider extends AbstractProvider
{
    public function key(): string { return 'acme'; }

    public function meta(): array
    {
        return [
            'name' => 'Acme', 'description' => 'What Talimi uses Acme for.', 'category' => 'analytics', 'icon' => 'plug',
            'order' => 130, 'features' => ['acme_sync'], 'criticality' => 'optional', 'supports_enable' => true,
            'supports_test' => true, 'documentation' => 'https://acme.example/docs', 'runtime_updates' => true,
            'external_setup' => 'Create an API key in the Acme console.', 'schema_version' => 1, 'status' => 'supported',
        ];
    }

    public function fields(): array
    {
        return [
            new Field('api_key', 'API key', 'secret', required: true, configPath: 'services.acme.api_key', envVar: 'ACME_API_KEY', group: 'credentials'),
            new Field('timeout', 'Timeout (seconds)', 'number', min: 3, max: 60, configPath: 'services.acme.timeout', envVar: 'ACME_TIMEOUT', default: 15),
        ];
    }

    public function test(TestContext $context): TestResult
    {
        $url = 'https://api.acme.example/v1/me';
        $response = $context->guard->client($url, ['api.acme.example'])->withToken((string) $context->value('api_key'))->get($url);

        return $response->successful()
            ? TestResult::make(HealthStatus::CONNECTED, [TestResult::check('authentication', 'ok', 'Acme accepted the key.')])
            : $this->fromResponse($response, [], 0, $context->secretValues);
    }
}
```

Business code then simply uses `config('services.acme.api_key')`; the resolver keeps it current (including queue
workers). After deployment the **Acme tab appears automatically**, with the form, masked credential, test,
versions, audit and health, and with no front-end change.
