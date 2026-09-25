<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\ChatbotOptionResource;
use App\Models\ChatbotGreeting;
use App\Models\ChatbotOption;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Serves the Talimi Assistant option tree for the signed-in user. */
class ChatbotController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $role = $this->resolveRole($request);
        $locale = $this->resolveLocale($request);

        $options = ChatbotOption::query()
            ->where('role', $role)
            ->whereNull('parent_id')
            ->where('is_active', true)
            ->with('activeChildrenRecursive')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $greeting = ChatbotGreeting::where('role', $role)->first();

        return response()->json([
            'data' => [
                'role' => $role,
                'locale' => $locale,
                'greeting' => [
                    'title' => ChatbotOption::translate($greeting?->title, $locale),
                    'body' => ChatbotOption::translate($greeting?->body, $locale),
                ],
                'options' => ChatbotOptionResource::tree($options, $locale),
            ],
        ]);
    }

    /**
     * A user only ever sees their own role's tree. Admins may preview another
     * role with ?role= so they can check their edits from the dashboard.
     */
    private function resolveRole(Request $request): string
    {
        $user = $request->user();
        $requested = (string) $request->query('role', '');

        if ($user?->role === 'admin' && in_array($requested, ['student', 'mentor', 'admin'], true)) {
            return $requested;
        }

        return in_array($user?->role, ['student', 'mentor', 'admin'], true) ? $user->role : 'student';
    }

    private function resolveLocale(Request $request): string
    {
        foreach ([(string) $request->query('locale', ''), (string) ($request->user()?->locale ?? '')] as $candidate) {
            if (in_array($candidate, ChatbotOption::LOCALES, true)) {
                return $candidate;
            }
        }

        return 'en';
    }
}
