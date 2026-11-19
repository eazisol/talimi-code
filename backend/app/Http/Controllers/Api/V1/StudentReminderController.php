<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\StudentAssignment;
use App\Models\StudentGoal;
use App\Models\StudentReminder;
use App\Support\ListCap;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class StudentReminderController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = StudentReminder::where('user_id', $request->user()->id)
            ->orderBy('remind_at');

        if ($request->boolean('pending_only')) {
            $query->whereNull('sent_at');
        }

        $rows = ListCap::apply($query, $request)->get();

        return response()->json(['data' => $rows->map(fn (StudentReminder $r) => $this->row($r))]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);
        $reminder = StudentReminder::create([
            ...$data,
            'user_id' => $request->user()->id,
            'channel' => StudentReminder::CHANNEL_IN_APP,
        ]);

        return response()->json(['reminder' => $this->row($reminder)], 201);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        return response()->json(['reminder' => $this->row($this->scoped($request, $id))]);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $reminder = $this->scoped($request, $id);
        $data = $this->validated($request, partial: true);
        // Channel stays in-app for this phase; never open email/push here.
        unset($data['channel']);
        $reminder->update($data);

        return response()->json(['reminder' => $this->row($reminder->fresh())]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $this->scoped($request, $id)->delete();

        return response()->json(['message' => 'Reminder deleted']);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, bool $partial = false): array
    {
        $required = $partial ? 'sometimes' : 'required';

        $data = $request->validate([
            'title' => [$required, 'string', 'max:200'],
            'remind_at' => [$required, 'date'],
            'related_type' => ['nullable', Rule::in(['assignment', 'goal'])],
            'related_id' => ['nullable', 'integer', 'required_with:related_type'],
        ]);

        if (! empty($data['related_type']) && ! empty($data['related_id'])) {
            $ownerId = $request->user()->id;
            $ok = match ($data['related_type']) {
                'assignment' => StudentAssignment::where('user_id', $ownerId)->whereKey($data['related_id'])->exists(),
                'goal' => StudentGoal::where('user_id', $ownerId)->whereKey($data['related_id'])->exists(),
                default => false,
            };
            if (! $ok) {
                abort(404, 'Related item not found.');
            }
            $data['related_type'] = match ($data['related_type']) {
                'assignment' => StudentAssignment::class,
                'goal' => StudentGoal::class,
            };
        } elseif ($partial && ! $request->hasAny(['related_type', 'related_id'])) {
            // A partial update that does not mention the relation (for example a rename) must keep it.
            unset($data['related_type'], $data['related_id']);
        } else {
            $data['related_type'] = null;
            $data['related_id'] = null;
        }

        return $data;
    }

    private function scoped(Request $request, int $id): StudentReminder
    {
        return StudentReminder::where('user_id', $request->user()->id)->findOrFail($id);
    }

    /** @return array<string, mixed> */
    private function row(StudentReminder $reminder): array
    {
        $relatedKind = match ($reminder->related_type) {
            StudentAssignment::class => 'assignment',
            StudentGoal::class => 'goal',
            default => null,
        };

        return [
            'id' => $reminder->id,
            'title' => $reminder->title,
            'remind_at' => $reminder->remind_at?->toIso8601String(),
            'channel' => $reminder->channel,
            'related_type' => $relatedKind,
            'related_id' => $reminder->related_id,
            'sent_at' => $reminder->sent_at?->toIso8601String(),
            'created_at' => $reminder->created_at?->toIso8601String(),
            'updated_at' => $reminder->updated_at?->toIso8601String(),
        ];
    }
}
