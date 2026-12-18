<?php

namespace App\Settings;

use App\Models\AdminAuditLog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Reads and writes administrator-editable business settings.
 *
 * - Saved value wins; otherwise the recommended default from SettingsRegistry (no row needed, so nothing breaks before seeding).
 * - applyToConfig() pushes every effective value into config() at boot, so existing business code enforces it server-side.
 * - Every change is a versioned, append-only row (old/new value, admin, reason) and a general admin audit entry; rollback re-applies
 *   an older value as a NEW version, never rewriting history.
 * - High-impact (financial/privacy) changes need explicit confirmation and may be scheduled with an effective date.
 */
class PlatformSettings
{
    private const CACHE_KEY = 'platform_settings.effective.v1';

    /** @var array<string, mixed>|null */
    private static ?array $memo = null;

    public static function ready(): bool
    {
        try {
            return Schema::hasTable('platform_settings');
        } catch (\Throwable) {
            return false;
        }
    }

    /** Effective value of one setting. */
    public static function get(string $key): mixed
    {
        return self::effective()[$key] ?? SettingsRegistry::find($key)['default'] ?? null;
    }

    /** @return array<string, mixed> key => effective value (defaults filled in, scheduled values promoted when due). */
    public static function effective(): array
    {
        if (self::$memo !== null) {
            return self::$memo;
        }
        $defaults = array_map(fn ($d) => $d['default'], SettingsRegistry::all());
        if (! self::ready()) {
            return self::$memo = $defaults;
        }
        $this_ = new self();
        $this_->promoteDue();

        return self::$memo = Cache::remember(self::CACHE_KEY, 300, function () use ($defaults) {
            $out = $defaults;
            foreach (DB::table('platform_settings')->get(['key', 'value']) as $row) {
                if (isset($out[$row->key]) || array_key_exists($row->key, $out)) {
                    $out[$row->key] = json_decode((string) $row->value, true);
                }
            }

            return $out;
        });
    }

    public static function flush(): void
    {
        self::$memo = null;
        Cache::forget(self::CACHE_KEY);
    }

    /** Copy every effective value into config() for the registered config paths. */
    public static function applyToConfig(): void
    {
        foreach (SettingsRegistry::all() as $key => $def) {
            if (! $def['config']) {
                continue;
            }
            $value = self::get($key);
            config([$def['config'] => self::toConfig($def, $value)]);
        }
    }

    private static function toConfig(array $def, mixed $value): mixed
    {
        return match ($def['to_config']) {
            'percent_to_bps' => (int) round(((float) $value) * 100),
            default => $value,
        };
    }

    /** Settings grouped for the admin screen, with saved/default/version metadata. */
    public function describeAll(): array
    {
        $rows = self::ready() ? DB::table('platform_settings')->get()->keyBy('key') : collect();
        $names = self::ready() ? DB::table('users')->whereIn('id', $rows->pluck('updated_by')->filter())->pluck('name', 'id') : collect();
        $out = [];
        foreach (SettingsRegistry::all() as $key => $def) {
            $row = $rows[$key] ?? null;
            $out[] = [
                'key' => $key,
                'group' => $def['group'],
                'type' => $def['type'],
                'label' => $def['label'],
                'help' => $def['help'],
                'options' => $def['options'] ?? null,
                'min' => $def['min'] ?? null,
                'max' => $def['max'] ?? null,
                'impact' => $def['impact'],
                'provisional' => $def['provisional'],
                'default' => $def['default'],
                'value' => self::get($key),
                'saved' => $row !== null,
                'is_default' => self::get($key) == $def['default'],
                'version' => $row->version ?? 0,
                'updated_at' => $row->updated_at ?? null,
                'updated_by' => $row && $row->updated_by ? ($names[$row->updated_by] ?? null) : null,
                'scheduled_value' => $row && $row->scheduled_at ? json_decode((string) $row->scheduled_value, true) : null,
                'scheduled_at' => $row->scheduled_at ?? null,
            ];
        }

        return ['groups' => SettingsRegistry::GROUPS, 'settings' => $out];
    }

    /** Validate a candidate value against the definition. Returns the normalised value. */
    public function validate(string $key, mixed $value): mixed
    {
        $def = SettingsRegistry::find($key) ?? throw ValidationException::withMessages(['key' => 'Unknown setting.']);
        $fail = fn (string $m) => throw ValidationException::withMessages(['value' => $m]);
        switch ($def['type']) {
            case 'bool':
                if (! is_bool($value)) {
                    $fail('Choose on or off.');
                }

                return $value;
            case 'int':
                if (! is_int($value) && ! (is_string($value) && preg_match('/^-?\d+$/', $value))) {
                    $fail('Enter a whole number.');
                }
                $value = (int) $value;
                break;
            case 'decimal':
                if (! is_numeric($value)) {
                    $fail('Enter a number.');
                }
                $value = round((float) $value, 4);
                break;
            case 'enum':
                if (! is_string($value) || ! array_key_exists($value, $def['options'])) {
                    $fail('Choose one of the listed options.');
                }

                return $value;
            case 'multi':
                if (! is_array($value) || $value === [] || array_diff($value, array_keys($def['options'])) !== []) {
                    $fail('Choose at least one of the listed options.');
                }

                return array_values(array_unique($value));
            default:
                $max = $def['type'] === 'text' ? 3000 : 500;
                if (! is_string($value) || mb_strlen($value) > $max) {
                    $fail('Enter text of at most '.$max.' characters.');
                }

                $value = trim($value);
                if (($def['format'] ?? null) === 'email' && $value !== '' && ! filter_var($value, FILTER_VALIDATE_EMAIL)) {
                    $fail('Enter a valid e-mail address, or leave it empty.');
                }

                return $value;
        }
        if (isset($def['min']) && $value < $def['min']) {
            $fail('The smallest allowed value is '.$def['min'].'.');
        }
        if (isset($def['max']) && $value > $def['max']) {
            $fail('The largest allowed value is '.$def['max'].'.');
        }

        return $value;
    }

    /**
     * Save a new value. `$confirm` is required for financial/privacy impact; `$effectiveAt` (future) schedules it instead.
     * Returns the new version number.
     */
    public function set(string $key, mixed $value, int $adminId, ?string $reason = null, bool $confirm = false, ?CarbonImmutable $effectiveAt = null, string $action = 'update'): int
    {
        $def = SettingsRegistry::find($key) ?? throw ValidationException::withMessages(['key' => 'Unknown setting.']);
        $value = $this->validate($key, $value);
        if ($def['impact'] !== 'normal' && ! $confirm) {
            throw ValidationException::withMessages(['confirm' => 'This change affects '.($def['impact'] === 'financial' ? 'prices, payments or subscriptions' : 'privacy').'. Please confirm it.']);
        }

        $version = DB::transaction(function () use ($key, $def, $value, $adminId, $reason, $effectiveAt, $action) {
            $row = DB::table('platform_settings')->where('key', $key)->lockForUpdate()->first();
            $old = $row ? json_decode((string) $row->value, true) : $def['default'];
            $next = ($row->version ?? 0) + 1;
            $now = now();
            $future = $effectiveAt && $effectiveAt->isFuture();

            if ($row === null) {
                DB::table('platform_settings')->insert(['key' => $key, 'group' => $def['group'], 'value' => json_encode($future ? $old : $value), 'scheduled_value' => $future ? json_encode($value) : null, 'scheduled_at' => $future ? $effectiveAt : null, 'version' => $next, 'updated_by' => $adminId, 'created_at' => $now, 'updated_at' => $now]);
            } else {
                DB::table('platform_settings')->where('key', $key)->update($future
                    ? ['scheduled_value' => json_encode($value), 'scheduled_at' => $effectiveAt, 'version' => $next, 'updated_by' => $adminId, 'updated_at' => $now]
                    : ['value' => json_encode($value), 'scheduled_value' => null, 'scheduled_at' => null, 'version' => $next, 'updated_by' => $adminId, 'updated_at' => $now]);
            }
            DB::table('platform_setting_versions')->insert(['key' => $key, 'version' => $next, 'old_value' => json_encode($old), 'new_value' => json_encode($value), 'action' => $future ? 'schedule' : $action, 'reason' => $reason ? mb_substr($reason, 0, 500) : null, 'effective_at' => $future ? $effectiveAt : $now, 'changed_by' => $adminId, 'created_at' => $now]);
            AdminAuditLog::create(['admin_id' => $adminId, 'action' => 'platform_setting.'.($future ? 'schedule' : $action), 'subject_type' => 'platform_setting', 'subject_id' => 0, 'before' => ['key' => $key, 'value' => $old], 'after' => ['key' => $key, 'value' => $value, 'effective_at' => $future ? $effectiveAt->toIso8601String() : null]]);

            return $next;
        });

        self::flush();
        self::applyToConfig();

        return $version;
    }

    public function reset(string $key, int $adminId, bool $confirm = false): int
    {
        $def = SettingsRegistry::find($key) ?? throw ValidationException::withMessages(['key' => 'Unknown setting.']);

        return $this->set($key, $def['default'], $adminId, 'Reset to the recommended default', $confirm, null, 'reset');
    }

    /** Re-apply the value of an older version as a new version. */
    public function rollback(string $key, int $toVersion, int $adminId, bool $confirm = false): int
    {
        $v = DB::table('platform_setting_versions')->where('key', $key)->where('version', $toVersion)->first();
        if (! $v) {
            throw ValidationException::withMessages(['version' => 'That version does not exist.']);
        }

        return $this->set($key, json_decode((string) $v->new_value, true), $adminId, 'Rollback to version '.$toVersion, $confirm, null, 'rollback');
    }

    public function history(string $key, int $limit = 50): array
    {
        $rows = DB::table('platform_setting_versions as v')->leftJoin('users as u', 'u.id', '=', 'v.changed_by')
            ->where('v.key', $key)->orderByDesc('v.version')->limit($limit)->get(['v.version', 'v.old_value', 'v.new_value', 'v.action', 'v.reason', 'v.effective_at', 'v.created_at', 'u.name as changed_by']);

        return $rows->map(fn ($r) => ['version' => $r->version, 'old' => json_decode((string) $r->old_value, true), 'new' => json_decode((string) $r->new_value, true), 'action' => $r->action, 'reason' => $r->reason, 'effective_at' => $r->effective_at, 'created_at' => $r->created_at, 'changed_by' => $r->changed_by])->all();
    }

    /** Promote scheduled values whose effective date has passed (new version row, history preserved). */
    public function promoteDue(): void
    {
        $due = DB::table('platform_settings')->whereNotNull('scheduled_at')->where('scheduled_at', '<=', now())->get();
        foreach ($due as $row) {
            DB::transaction(function () use ($row) {
                $fresh = DB::table('platform_settings')->where('key', $row->key)->lockForUpdate()->first();
                if (! $fresh || $fresh->scheduled_at === null || $fresh->scheduled_at > now()) {
                    return;
                }
                $next = $fresh->version + 1;
                DB::table('platform_setting_versions')->insert(['key' => $row->key, 'version' => $next, 'old_value' => $fresh->value, 'new_value' => $fresh->scheduled_value, 'action' => 'scheduled_applied', 'reason' => 'Effective date reached', 'effective_at' => now(), 'changed_by' => $fresh->updated_by, 'created_at' => now()]);
                DB::table('platform_settings')->where('key', $row->key)->update(['value' => $fresh->scheduled_value, 'scheduled_value' => null, 'scheduled_at' => null, 'version' => $next, 'updated_at' => now()]);
            });
            Cache::forget(self::CACHE_KEY);
        }
    }

    /** Idempotent: create missing rows holding the recommended default. Never overwrites a saved value. */
    public function seedDefaults(): int
    {
        $n = 0;
        foreach (SettingsRegistry::all() as $key => $def) {
            $created = DB::table('platform_settings')->insertOrIgnore(['key' => $key, 'group' => $def['group'], 'value' => json_encode($def['default']), 'version' => 0, 'created_at' => now(), 'updated_at' => now()]);
            $n += $created;
        }
        self::flush();

        return $n;
    }
}
