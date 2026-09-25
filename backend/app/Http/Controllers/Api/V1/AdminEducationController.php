<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\CollegeResource;
use App\Http\Resources\MajorResource;
use App\Models\College;
use App\Models\Major;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Admin CRUD for the education reference data (colleges + majors). */
class AdminEducationController extends Controller
{
    /* -------------------------------- Colleges ------------------------------- */

    public function colleges(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        return response()->json([
            'data' => CollegeResource::collection(College::with('majors')->orderBy('name')->get()),
        ]);
    }

    public function storeCollege(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);
        $data = $this->validateCollege($request);

        $college = College::create([
            'name' => $data['name'],
            'country' => $data['country'] ?? null,
        ]);
        $college->majors()->sync($data['major_ids'] ?? []);

        return response()->json(['data' => new CollegeResource($college->load('majors'))], 201);
    }

    public function updateCollege(Request $request, int $id): JsonResponse
    {
        $this->authorizeAdmin($request);
        $college = College::findOrFail($id);
        $data = $this->validateCollege($request, $id);

        $college->fill([
            'name' => $data['name'],
            'country' => $data['country'] ?? null,
        ])->save();

        if (array_key_exists('major_ids', $data)) {
            $college->majors()->sync($data['major_ids'] ?? []);
        }

        return response()->json(['data' => new CollegeResource($college->load('majors'))]);
    }

    public function destroyCollege(Request $request, int $id): JsonResponse
    {
        $this->authorizeAdmin($request);
        $college = College::findOrFail($id);
        $college->majors()->detach();
        $college->delete();

        return response()->json(['data' => ['deleted' => true]]);
    }

    /* --------------------------------- Majors -------------------------------- */

    public function majors(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        return response()->json([
            'data' => MajorResource::collection(Major::orderBy('name')->get()),
        ]);
    }

    public function storeMajor(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);
        $data = $request->validate(['name' => ['required', 'string', 'max:120', 'unique:majors,name']]);

        return response()->json(['data' => new MajorResource(Major::create($data))], 201);
    }

    public function updateMajor(Request $request, int $id): JsonResponse
    {
        $this->authorizeAdmin($request);
        $major = Major::findOrFail($id);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120', 'unique:majors,name,'.$major->id],
        ]);
        $major->update($data);

        return response()->json(['data' => new MajorResource($major)]);
    }

    public function destroyMajor(Request $request, int $id): JsonResponse
    {
        $this->authorizeAdmin($request);
        $major = Major::findOrFail($id);
        $major->colleges()->detach();
        $major->delete();

        return response()->json(['data' => ['deleted' => true]]);
    }

    /* -------------------------------- Helpers -------------------------------- */

    private function validateCollege(Request $request, ?int $ignoreId = null): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:160', 'unique:colleges,name'.($ignoreId ? ','.$ignoreId : '')],
            'country' => ['nullable', 'string', 'max:120'],
            'major_ids' => ['sometimes', 'array'],
            'major_ids.*' => ['integer', 'exists:majors,id'],
        ]);
    }

    private function authorizeAdmin(Request $request): void
    {
        abort_unless($request->user()?->role === 'admin', 403, 'Admin access required.');
    }
}
