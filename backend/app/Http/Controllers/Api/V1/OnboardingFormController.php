<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\OnboardingField;
use App\Models\ProviderProfession;
use App\Services\OnboardingForm;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** What the sign-up / profile screens render: the administrator-managed fields and professions, and the signed-in user's own custom answers. */
class OnboardingFormController extends Controller
{
    public function fields(Request $request): JsonResponse
    {
        $audience = $request->query('audience') === 'provider' ? 'provider' : 'student';
        $fields = OnboardingForm::ready() ? OnboardingField::for($audience)->where('enabled', true)->get() : collect();

        return response()->json(['data' => $fields->map(fn ($f) => [
            'key' => $f->key, 'type' => $f->type, 'core' => $f->core, 'labels' => $f->labels, 'help' => $f->help, 'options' => $f->options,
            'required' => $f->locked ? true : $f->required,
        ])->values()]);
    }

    public function answers(Request $request, OnboardingForm $form): JsonResponse
    {
        $audience = $request->user()->role === 'student' ? 'student' : 'provider';

        return response()->json(['data' => ['answers' => $form->answers($request->user(), $audience), 'missing' => $form->missing($request->user(), $audience)]]);
    }

    public function saveAnswers(Request $request, OnboardingForm $form): JsonResponse
    {
        $request->validate(['custom' => ['required', 'array']]);
        $audience = $request->user()->role === 'student' ? 'student' : 'provider';
        $form->saveAnswers($request->user(), $audience, (array) $request->input('custom'), false);

        return response()->json(['data' => ['answers' => $form->answers($request->user(), $audience), 'missing' => $form->missing($request->user(), $audience)]]);
    }

    /** Professions a provider may choose (enabled only). */
    public function professions(): JsonResponse
    {
        return response()->json(['data' => ProviderProfession::where('enabled', true)->orderBy('sort_order')->orderBy('id')->get(['key', 'name_en', 'name_ar', 'name_he'])]);
    }

    /** Public values the sign-up screen needs (never secrets). */
    public function publicSettings(): JsonResponse
    {
        return response()->json(['data' => ['minimum_age' => (int) config('platform.minimum_age', 18), 'support_email' => (string) config('platform.communication.support_email', ''),
            'rate_chat_meetings' => (bool) config('platform.rate_chat_meetings', false),
            'localization' => config('platform.localization'),
            'content' => config('platform.content'),
        ]]);
    }
}
