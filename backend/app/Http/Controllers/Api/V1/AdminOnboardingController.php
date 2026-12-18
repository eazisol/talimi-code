<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AdminAuditLog;
use App\Models\OnboardingField;
use App\Models\ProviderProfession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Admin Panel > Onboarding forms and provider professions. Essential fields (locked) cannot be switched off or made optional, core fields
 * cannot be deleted, and nothing here ever deletes an existing user's data. Regulated professions stay disabled until an administrator
 * confirms credential verification is in place (explicit flag in the request).
 */
class AdminOnboardingController extends Controller
{
    public function fields(Request $request): JsonResponse
    {
        $audience = $request->query('audience') === 'provider' ? 'provider' : 'student';

        return response()->json(['data' => OnboardingField::for($audience)->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request, null);
        $data['key'] = $data['key'] ?? 'f_'.substr(md5(uniqid('', true)), 0, 10);
        $data['sort_order'] = (int) (OnboardingField::where('audience', $data['audience'])->max('sort_order') + 10);
        $f = OnboardingField::create($data + ['core' => false, 'locked' => false]);
        $this->audit($request, 'onboarding_field.create', $f);

        return response()->json(['data' => $f], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $f = OnboardingField::findOrFail($id);
        $data = $this->validated($request, $f);
        if ($f->locked && (($data['enabled'] ?? true) === false || ($data['required'] ?? true) === false)) {
            throw ValidationException::withMessages(['enabled' => 'This field is essential: it stays on and required.']);
        }
        $before = $f->only(['labels', 'required', 'enabled', 'sort_order']);
        $f->fill($data)->save();
        $this->audit($request, 'onboarding_field.update', $f, $before);

        return response()->json(['data' => $f->fresh()]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $f = OnboardingField::findOrFail($id);
        if ($f->core) {
            throw ValidationException::withMessages(['id' => 'Core fields cannot be deleted. Switch them off instead (essential ones cannot be switched off).']);
        }
        $this->audit($request, 'onboarding_field.delete', $f);
        $f->delete(); // saved answers are removed with the field definition only; user accounts are untouched

        return response()->json(['data' => ['deleted' => true]]);
    }

    public function reorder(Request $request): JsonResponse
    {
        $data = $request->validate(['audience' => ['required', 'in:student,provider'], 'ids' => ['required', 'array', 'min:1'], 'ids.*' => ['integer']]);
        foreach ($data['ids'] as $i => $id) {
            OnboardingField::where('audience', $data['audience'])->where('id', $id)->update(['sort_order' => ($i + 1) * 10]);
        }

        return response()->json(['data' => OnboardingField::for($data['audience'])->get()]);
    }

    /* ------------------------------- Professions ------------------------------ */

    public function professions(): JsonResponse
    {
        return response()->json(['data' => ProviderProfession::orderBy('sort_order')->orderBy('id')->get()]);
    }

    public function storeProfession(Request $request): JsonResponse
    {
        $d = $request->validate(['name_en' => ['required', 'string', 'max:80'], 'name_ar' => ['nullable', 'string', 'max:80'], 'name_he' => ['nullable', 'string', 'max:80'], 'regulated' => ['sometimes', 'boolean']]);
        $p = ProviderProfession::create($d + ['key' => \Illuminate\Support\Str::slug($d['name_en'], '_') ?: 'p_'.uniqid(), 'enabled' => false, 'sort_order' => (int) (ProviderProfession::max('sort_order') + 10)]);
        $this->audit($request, 'profession.create', $p);

        return response()->json(['data' => $p], 201);
    }

    public function updateProfession(Request $request, int $id): JsonResponse
    {
        $p = ProviderProfession::findOrFail($id);
        $d = $request->validate(['name_en' => ['sometimes', 'string', 'max:80'], 'name_ar' => ['sometimes', 'nullable', 'string', 'max:80'], 'name_he' => ['sometimes', 'nullable', 'string', 'max:80'], 'enabled' => ['sometimes', 'boolean'], 'regulated' => ['sometimes', 'boolean'], 'credential_verification_confirmed' => ['sometimes', 'boolean'], 'sort_order' => ['sometimes', 'integer', 'min:0']]);
        $regulated = $d['regulated'] ?? $p->regulated;
        if (($d['enabled'] ?? false) && $regulated && empty($d['credential_verification_confirmed'])) {
            throw ValidationException::withMessages(['enabled' => 'This profession is regulated. Confirm that credential verification is in place before enabling it.']);
        }
        unset($d['credential_verification_confirmed']);
        $before = $p->only(['enabled', 'name_en']);
        $p->fill($d)->save();
        $this->audit($request, 'profession.update', $p, $before);

        return response()->json(['data' => $p->fresh()]);
    }

    private function validated(Request $request, ?OnboardingField $f): array
    {
        $on = $f ? 'sometimes' : 'required';
        $d = $request->validate([
            'audience' => [$f ? 'prohibited' : 'required', 'in:student,provider'],
            'key' => ['prohibited'],
            'type' => [$f ? 'prohibited' : 'required', Rule::in(OnboardingField::TYPES)],
            'labels' => [$on, 'array'],
            'labels.en' => [$on, 'string', 'max:120'],
            'labels.ar' => ['nullable', 'string', 'max:120'],
            'labels.he' => ['nullable', 'string', 'max:120'],
            'help' => ['sometimes', 'nullable', 'array'],
            'help.*' => ['nullable', 'string', 'max:255'],
            'options' => ['sometimes', 'nullable', 'array', 'max:50'],
            'options.*.value' => ['required_with:options', 'string', 'max:60', 'regex:/^[A-Za-z0-9_\-]+$/'],
            'options.*.labels' => ['required_with:options', 'array'],
            'options.*.labels.en' => ['required_with:options', 'string', 'max:120'],
            'options.*.labels.ar' => ['nullable', 'string', 'max:120'],
            'options.*.labels.he' => ['nullable', 'string', 'max:120'],
            'required' => ['sometimes', 'boolean'],
            'enabled' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer', 'min:0'],
        ]);
        $type = $f?->type ?? $d['type'] ?? null;
        if (in_array($type, ['select', 'multiselect', 'radio'], true) && (array_key_exists('options', $d) ? empty($d['options']) : empty($f?->options))) {
            throw ValidationException::withMessages(['options' => 'Add at least one option for this question type.']);
        }

        return $d;
    }

    private function audit(Request $request, string $action, $model, ?array $before = null): void
    {
        AdminAuditLog::create(['admin_id' => $request->user()->id, 'action' => $action, 'subject_type' => class_basename($model), 'subject_id' => $model->id, 'before' => $before, 'after' => $model->only(['key', 'enabled', 'required'])]);
    }
}
