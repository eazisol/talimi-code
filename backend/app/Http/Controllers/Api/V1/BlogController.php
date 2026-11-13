<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\BlogPostResource;
use App\Models\BlogPost;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class BlogController extends Controller
{
    /** Public: published posts, optionally filtered by category. */
    public function index(Request $request): JsonResponse
    {
        $query = BlogPost::query()->where('status', 'published');

        if ($category = $request->query('category')) {
            if ($category !== 'All') {
                $query->where('category', $category);
            }
        }
        if ($q = trim((string) $request->query('q'))) {
            $query->where(fn ($b) => $b->where('title', 'like', "%{$q}%")->orWhere('excerpt', 'like', "%{$q}%"));
        }

        $posts = $query->orderByDesc('published_at')->orderByDesc('id')->get();

        return response()->json([
            'data' => BlogPostResource::collection($posts),
            'categories' => BlogPost::where('status', 'published')
                ->distinct()->orderBy('category')->pluck('category'),
        ]);
    }

    public function show(string $slug): JsonResponse
    {
        $post = BlogPost::where('slug', $slug)->where('status', 'published')->firstOrFail();

        return response()->json(['data' => new BlogPostResource($post)]);
    }

    /* ----------------------------- Admin CRUD ----------------------------- */

    public function adminIndex(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $posts = BlogPost::query()->latest('id')->get();

        return response()->json(['data' => BlogPostResource::collection($posts)]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $data = $this->validated($request);
        $data['slug'] = ! empty($data['slug'])
            ? $data['slug']
            : Str::slug($data['title']).'-'.Str::lower(Str::random(4));
        if ($data['slug'] === '') {
            $data['slug'] = 'post-'.Str::lower(Str::random(6));
        }
        $this->assertSlugFree($data['slug']);
        $data['author_id'] = $request->user()->id;
        $data['author_name'] = $data['author_name'] ?? $request->user()->name;
        if (($data['status'] ?? 'draft') === 'published' && empty($data['published_at'])) {
            $data['published_at'] = now();
        }

        $post = BlogPost::create($data);

        return response()->json(['data' => new BlogPostResource($post)], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $this->authorizeAdmin($request);

        $post = BlogPost::findOrFail($id);
        $data = $this->validated($request, false);
        if (array_key_exists('slug', $data)) {
            if (empty($data['slug'])) {
                unset($data['slug']);
            } else {
                $this->assertSlugFree($data['slug'], $post->id);
            }
        }
        if (($data['status'] ?? null) === 'published' && ! $post->published_at) {
            $data['published_at'] = now();
        }
        $post->update($data);

        return response()->json(['data' => new BlogPostResource($post->fresh())]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $this->authorizeAdmin($request);

        BlogPost::findOrFail($id)->delete();

        return response()->json(['data' => ['deleted' => true]]);
    }

    private function validated(Request $request, bool $required = true): array
    {
        $rule = $required ? 'required' : 'sometimes';

        $data = $request->validate([
            'title' => [$rule, 'string', 'max:200'],
            'slug' => ['sometimes', 'nullable', 'string', 'max:200'],
            'excerpt' => ['sometimes', 'nullable', 'string', 'max:500'],
            'body' => ['sometimes', 'nullable', 'string'],
            'category' => ['sometimes', 'string', 'max:80'],
            'cover_url' => ['sometimes', 'nullable', 'string', 'max:500'],
            'author_name' => ['sometimes', 'nullable', 'string', 'max:120'],
            'read_minutes' => ['sometimes', 'integer', 'min:1', 'max:120'],
            'featured' => ['sometimes', 'boolean'],
            'status' => ['sometimes', 'in:draft,published,archived'],
        ]);

        return $this->sanitize($data);
    }

    /**
     * Posts are rendered as plain text by the site, but the API is also consumed by other
     * clients, so markup is stripped on write (stored-XSS defence in depth). Script/style
     * element contents are dropped too, not just their tags.
     */
    private function sanitize(array $data): array
    {
        foreach (['title', 'excerpt', 'body', 'category', 'author_name'] as $field) {
            if (isset($data[$field]) && is_string($data[$field])) {
                $clean = preg_replace('#<(script|style)\b[^>]*>.*?</\1\s*>#is', '', $data[$field]) ?? '';
                $data[$field] = trim(strip_tags($clean));
            }
        }
        if (isset($data['slug']) && is_string($data['slug'])) {
            $data['slug'] = Str::slug($data['slug']);
        }
        // Cover images: http(s) or a site-relative path only (no javascript:/data: URLs).
        if (! empty($data['cover_url']) && ! preg_match('#^(https?://|/)(?!/)#i', $data['cover_url'])) {
            throw ValidationException::withMessages(['cover_url' => 'The cover URL must be an http(s) address.']);
        }

        return $data;
    }

    private function assertSlugFree(string $slug, ?int $ignoreId = null): void
    {
        $taken = BlogPost::where('slug', $slug)
            ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->exists();
        if ($taken) {
            throw ValidationException::withMessages(['slug' => 'This slug is already used by another post.']);
        }
    }

    private function authorizeAdmin(Request $request): void
    {
        abort_unless($request->user()?->role === 'admin', 403, 'Admin access required.');
    }
}
