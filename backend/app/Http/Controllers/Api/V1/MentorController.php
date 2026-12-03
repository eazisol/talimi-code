<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\MentorResource;
use App\Models\MentorProfile;
use App\Services\MentorSlotService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MentorController extends Controller
{
    public function __construct(private readonly MentorSlotService $slots) {}

    /** Public: approved, listed mentors whose provider plan is active. */
    public function index(Request $request): JsonResponse
    {
        $query = MentorProfile::query()
            ->with('user')
            ->publiclyVisible();

        if ($q = trim((string) $request->query('q'))) {
            $query->where(function ($sub) use ($q) {
                $sub->where('field', 'like', "%{$q}%")
                    ->orWhere('profession', 'like', "%{$q}%")
                    ->orWhere('tags', 'like', "%{$q}%")
                    ->orWhereHas('user', fn ($u) => $u->where('name', 'like', "%{$q}%"));
            });
        }

        foreach (['field', 'university', 'degree'] as $filter) {
            if ($value = $request->query($filter)) {
                $query->where($filter, $value);
            }
        }

        // Structured subject filters (database-driven catalog): a subject slug and/or a whole category slug.
        if ($subject = trim((string) $request->query('subject'))) {
            $query->whereHas('subjects', fn ($q) => $q->where('subjects.slug', $subject));
        }
        if ($category = trim((string) $request->query('subject_category'))) {
            $query->whereHas('subjects.category', fn ($q) => $q->where('subject_categories.slug', $category));
        }

        // Language is stored in a JSON array; match the exact quoted element.
        if ($language = trim((string) $request->query('language'))) {
            $encoded = substr(json_encode($language, JSON_UNESCAPED_UNICODE), 1, -1);
            $query->where(function ($sub) use ($language, $encoded) {
                $sub->where('languages', 'like', '%"'.$encoded.'"%')
                    ->orWhere('languages', 'like', '%"'.trim(json_encode($language), '"').'"%');
            });
        }

        // Only mentors that have published weekly availability.
        if ($request->boolean('available')) {
            $query->whereHas('availability');
        }

        if ($max = $request->query('max_price')) {
            $cents = (int) round(((float) $max) * 100);
            $query->where(function ($sub) use ($cents) {
                $sub->where('chat_price_cents', '<=', $cents)
                    ->orWhere('zoom_price_cents', '<=', $cents);
            });
        }

        if ($minRating = $request->query('min_rating')) {
            $query->where('rating_avg', '>=', (float) $minRating);
        }

        $sort = $request->query('sort', 'rating');
        match ($sort) {
            'price' => $query->orderBy('zoom_price_cents'),
            'newest' => $query->latest(),
            default => $query->orderByDesc('rating_avg')->orderByDesc('rating_count'),
        };

        $mentors = $query->paginate(min(50, max(1, (int) $request->query('per_page', 24))));

        return response()->json([
            'data' => MentorResource::collection($mentors->items()),
            'current_page' => $mentors->currentPage(),
            'last_page' => $mentors->lastPage(),
            'total' => $mentors->total(),
        ]);
    }

    /** Distinct filter options built from the listed mentors. */
    public function filters(): JsonResponse
    {
        $base = MentorProfile::query()->publiclyVisible();

        return response()->json([
            'data' => [
                'fields' => (clone $base)->whereNotNull('field')->distinct()->orderBy('field')->pluck('field'),
                'universities' => (clone $base)->whereNotNull('university')->distinct()->orderBy('university')->pluck('university'),
                'degrees' => (clone $base)->whereNotNull('degree')->distinct()->orderBy('degree')->pluck('degree'),
                'languages' => (clone $base)->whereNotNull('languages')->pluck('languages')
                    ->flatten()->filter()->unique()->sort()->values(),
            ],
        ]);
    }

    public function show(string $slug): JsonResponse
    {
        $mentor = $this->findListed($slug);

        return response()->json([
            'data' => new MentorResource($mentor->load(['user', 'availability'])),
        ]);
    }

    public function slots(Request $request, string $slug): JsonResponse
    {
        $mentor = $this->findListed($slug);
        $days = min(60, max(1, (int) $request->query('days', 14)));

        return response()->json([
            'data' => $this->slots->upcoming($mentor, $days),
            'timezone' => $this->slots->zoneFor($mentor),
        ]);
    }

    private function findListed(string $slug): MentorProfile
    {
        return MentorProfile::query()
            ->where('slug', $slug)
            ->publiclyVisible()
            ->firstOrFail();
    }
}
