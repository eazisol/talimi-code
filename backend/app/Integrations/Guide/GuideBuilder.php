<?php

namespace App\Integrations\Guide;

use App\Integrations\Contracts\IntegrationProvider;

/**
 * Turns a provider's static guide into what the Admin page shows: every environment token resolved from trusted
 * configuration, the credential list derived from the provider's real field schema (so names can never drift from
 * the code), and secret values referenced by field name only (never included).
 */
final class GuideBuilder
{
    /** @return array<string, mixed> */
    public function build(IntegrationProvider $provider): array
    {
        $guide = method_exists($provider, 'guide') ? (array) $provider->guide() : ProviderGuides::for($provider->key());
        $where = (array) ($guide['where'] ?? []);

        $credentials = [];
        foreach ($provider->fields() as $field) {
            if (! $field->editable || $field->type === 'readonly') {
                continue;
            }
            $credentials[] = [
                'field' => $field->name,
                'label' => $field->label,
                'env_var' => $field->envVar,
                'required' => $field->required,
                'sensitive' => $field->isSensitive(),
                'type' => $field->type,
                'where' => $where[$field->name] ?? ($field->setup ?: ($field->description ?: null)),
                'activation' => $field->activation,
            ];
        }

        $external = [];
        foreach ((array) ($guide['external'] ?? []) as $block) {
            $block['values'] = array_map(function (array $v) {
                if (isset($v['secret_field'])) {
                    return ['name' => $v['name'], 'secret_field' => $v['secret_field'], 'note' => $v['note'] ?? null, 'value' => null, 'copy' => false];
                }

                return ['name' => $v['name'], 'value' => UrlContext::resolve($v['value'] ?? ''), 'note' => $v['note'] ?? null, 'copy' => ($v['value'] ?? '') !== ''];
            }, (array) ($block['values'] ?? []));
            $external[] = UrlContext::resolve(array_diff_key($block, ['values' => 1])) + ['values' => $block['values']];
        }

        return [
            'purpose' => $guide['purpose'] ?? ($provider->meta()['description'] ?? ''),
            'credentials' => $credentials,
            'scopes' => array_values((array) ($guide['scopes'] ?? [])),
            'internal_steps' => UrlContext::resolve(array_values((array) ($guide['internal'] ?? []))),
            'external' => $external,
            'verification' => UrlContext::resolve(array_values((array) ($guide['verify'] ?? []))),
            'generate' => array_values((array) ($guide['generate'] ?? [])),
            'shared_secret' => array_values((array) ($guide['shared_secret'] ?? [])),
            'environment_urls' => ['api_url' => UrlContext::tokens()['api_url'], 'frontend_url' => UrlContext::tokens()['frontend_url']],
        ];
    }
}
