<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\AdminChatbotOptionResource;
use App\Models\ChatbotGreeting;
use App\Models\ChatbotOption;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Admin-only CRUD for the assistant's greetings and option tree. */
class AdminChatbotController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $roots = ChatbotOption::query()
            ->whereNull('parent_id')
            ->with('childrenRecursive')
            ->orderBy('role')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        return response()->json([
            'data' => [
                'options' => AdminChatbotOptionResource::tree($roots),
                'greetings' => ChatbotGreeting::orderBy('role')->get()
                    ->map(fn (ChatbotGreeting $g) => [
                        'role' => $g->role,
                        'title' => (object) ($g->title ?? []),
                        'body' => (object) ($g->body ?? []),
                    ])->values(),
                'locales' => ChatbotOption::LOCALES,
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);
        $data = $this->validated($request);

        if ($data['parent_id'] ?? null) {
            // A child always belongs to the same role tree as its parent.
            $data['role'] = ChatbotOption::findOrFail($data['parent_id'])->role;
        }

        $data['sort_order'] ??= $this->nextSortOrder($data['role'], $data['parent_id'] ?? null);

        $option = ChatbotOption::create($data);

        return response()->json(['data' => new AdminChatbotOptionResource($option)], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $this->authorizeAdmin($request);
        $option = ChatbotOption::findOrFail($id);
        $data = $this->validated($request);

        if (array_key_exists('parent_id', $data) && $data['parent_id']) {
            abort_if(
                (int) $data['parent_id'] === $option->id || $this->isDescendant($option, (int) $data['parent_id']),
                422,
                'An option cannot be nested inside itself.'
            );
            $data['role'] = ChatbotOption::findOrFail($data['parent_id'])->role;
        }

        $option->update($data);

        // Keep a moved subtree consistent with its new role.
        if ($option->wasChanged('role')) {
            $this->applyRoleToSubtree($option);
        }

        return response()->json(['data' => new AdminChatbotOptionResource($option->load('childrenRecursive'))]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $this->authorizeAdmin($request);
        ChatbotOption::findOrFail($id)->delete(); // children cascade

        return response()->json(['data' => ['deleted' => true]]);
    }

    /** Persist a new ordering for a set of siblings. */
    public function reorder(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);
        $data = $request->validate([
            'ids' => ['required', 'array'],
            'ids.*' => ['integer', 'exists:chatbot_options,id'],
        ]);

        foreach (array_values($data['ids']) as $index => $id) {
            ChatbotOption::whereKey($id)->update(['sort_order' => $index + 1]);
        }

        return response()->json(['data' => ['reordered' => count($data['ids'])]]);
    }

    public function updateGreeting(Request $request, string $role): JsonResponse
    {
        $this->authorizeAdmin($request);
        abort_unless(in_array($role, ['student', 'mentor', 'admin'], true), 404);

        $data = $request->validate([
            'title' => ['required', 'array'],
            'title.en' => ['required', 'string', 'max:160'],
            'title.*' => ['nullable', 'string', 'max:160'],
            'body' => ['nullable', 'array'],
            'body.*' => ['nullable', 'string', 'max:400'],
        ]);

        $greeting = ChatbotGreeting::updateOrCreate(['role' => $role], [
            'title' => $this->onlyKnownLocales($data['title']),
            'body' => $this->onlyKnownLocales($data['body'] ?? []),
        ]);

        return response()->json([
            'data' => [
                'role' => $greeting->role,
                'title' => (object) ($greeting->title ?? []),
                'body' => (object) ($greeting->body ?? []),
            ],
        ]);
    }

    /* -------------------------------- Helpers -------------------------------- */

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'role' => [Rule::requiredIf(fn () => ! $request->filled('parent_id')), Rule::in(['student', 'mentor', 'admin'])],
            'parent_id' => ['nullable', 'integer', 'exists:chatbot_options,id'],
            'label' => ['required', 'array'],
            'label.en' => ['required', 'string', 'max:160'],
            'label.*' => ['nullable', 'string', 'max:160'],
            'hint' => ['nullable', 'array'],
            'hint.*' => ['nullable', 'string', 'max:240'],
            'icon' => ['nullable', 'string', 'max:60'],
            'route' => ['nullable', 'string', 'max:200', 'regex:/^\//'],
            'sort_order' => ['nullable', 'integer', 'min:0'],
            'is_active' => ['nullable', 'boolean'],
        ], [
            'route.regex' => 'The route must be an app path starting with "/".',
        ]);

        $data['label'] = $this->onlyKnownLocales($data['label']);
        $data['hint'] = $this->onlyKnownLocales($data['hint'] ?? []);

        return $data;
    }

    /** Drop unknown locale keys and blank strings before storing. */
    private function onlyKnownLocales(array $translations): array
    {
        $clean = [];
        foreach (ChatbotOption::LOCALES as $locale) {
            $value = trim((string) ($translations[$locale] ?? ''));
            if ($value !== '') {
                $clean[$locale] = $value;
            }
        }

        return $clean;
    }

    private function nextSortOrder(string $role, ?int $parentId): int
    {
        return (int) ChatbotOption::where('role', $role)
            ->where('parent_id', $parentId)
            ->max('sort_order') + 1;
    }

    private function isDescendant(ChatbotOption $option, int $candidateParentId): bool
    {
        $cursor = ChatbotOption::find($candidateParentId);

        while ($cursor?->parent_id) {
            if ((int) $cursor->parent_id === $option->id) {
                return true;
            }
            $cursor = $cursor->parent;
        }

        return false;
    }

    private function applyRoleToSubtree(ChatbotOption $option): void
    {
        foreach ($option->children as $child) {
            $child->update(['role' => $option->role]);
            $this->applyRoleToSubtree($child);
        }
    }

    private function authorizeAdmin(Request $request): void
    {
        abort_unless($request->user()?->role === 'admin', 403, 'Admin access required.');
    }
}
