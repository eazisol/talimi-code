<?php

namespace App\Integrations\DTOs;

/**
 * One declared configuration field of a provider. The schema is the ONLY source of truth for what an admin
 * may set: submitted names that are not declared are rejected, and the browser never decides a field's
 * type, validation or sensitivity.
 *
 * Types: text, secret, password, email, url, number, boolean, select, multiselect, radio, csv, model,
 *        readonly. "secret" and "password" are always sensitive (encrypted, masked, write-only).
 *
 * activation: how a change takes effect
 *   runtime  - applied by the resolver on the next request / job, no deployment needed
 *   restart  - a server process must be restarted (e.g. the Reverb server) before it is active
 *   rebuild  - the public web build must be rebuilt (e.g. Vercel VITE_* values)
 *   external - something must be changed outside Talimi (provider console, DNS, webhook URL)
 */
final class Field
{
    public const SENSITIVE_TYPES = ['secret', 'password'];

    /**
     * @param  array<int, string|array<string,mixed>>  $rules  Laravel validation rules
     * @param  array<int, array{value: string, label: string}>  $options
     * @param  array{field: string, equals?: mixed, notEmpty?: bool}|null  $visibleWhen
     */
    public function __construct(
        public readonly string $name,
        public readonly string $label,
        public readonly string $type = 'text',
        public readonly string $description = '',
        public readonly string $placeholder = '',
        public readonly bool $required = false,
        public readonly array $rules = [],
        public readonly int|float|null $min = null,
        public readonly int|float|null $max = null,
        public readonly array $options = [],
        public readonly bool $editable = true,
        public readonly ?array $visibleWhen = null,
        public readonly string $activation = 'runtime',
        public readonly string $help = '',
        public readonly string $setup = '',
        public readonly ?string $configPath = null,
        public readonly ?string $envVar = null,
        public readonly mixed $default = null,
        public readonly string $group = 'main',
    ) {
    }

    public function isSensitive(): bool
    {
        return in_array($this->type, self::SENSITIVE_TYPES, true);
    }

    /** Safe description for the browser. Contains no values. */
    public function toPublicArray(): array
    {
        return [
            'name' => $this->name,
            'label' => $this->label,
            'type' => $this->type,
            'description' => $this->description,
            'placeholder' => $this->placeholder,
            'required' => $this->required,
            'min' => $this->min,
            'max' => $this->max,
            'options' => $this->options,
            'sensitive' => $this->isSensitive(),
            'editable' => $this->editable && $this->type !== 'readonly',
            'visible_when' => $this->visibleWhen,
            'activation' => $this->activation,
            'help' => $this->help,
            'setup' => $this->setup,
            'group' => $this->group,
            'env_var' => $this->envVar,
        ];
    }
}
