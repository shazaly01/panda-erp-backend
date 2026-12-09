<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Clinic\Http\Requests\Specialty\StoreSpecialtyRequest;
use App\Modules\Clinic\Http\Requests\Specialty\UpdateSpecialtyRequest;
use App\Modules\Clinic\Http\Resources\SpecialtyResource;
use App\Modules\Clinic\Models\PatientAccount;
use App\Modules\Clinic\Models\Specialty;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class SpecialtyController extends Controller
{
    use AuthorizesRequests;

    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', Specialty::class);

        $actor = $request->user();
        $isPatient = $actor instanceof PatientAccount;

        $query = Specialty::query()
            ->withCount([
                'doctors' => fn ($q) => $isPatient ? $q->where('is_active', true) : $q,
            ])
            ->ordered();

        if ($isPatient) {
            $query->where('is_active', true);
        } elseif ($request->filled('is_active')) {
            $query->where('is_active', $request->boolean('is_active'));
        }

        if ($request->filled('search')) {
            $term = trim((string) $request->input('search'));
            $query->where(function ($q) use ($term): void {
                $q->where('name', 'like', "%{$term}%")
                    ->orWhere('english_name', 'like', "%{$term}%")
                    ->orWhere('code', 'like', "%{$term}%");
            });
        }

        if ($request->boolean('all')) {
            return SpecialtyResource::collection($query->get());
        }

        $perPage = min(max($request->integer('per_page', 15), 1), 100);

        return SpecialtyResource::collection($query->paginate($perPage));
    }

    public function store(StoreSpecialtyRequest $request): JsonResponse
    {
        $this->authorize('create', Specialty::class);

        $specialty = Specialty::create($request->validated());

        return (new SpecialtyResource($specialty))
            ->additional(['message' => 'تم إضافة التخصص الطبي بنجاح.'])
            ->response()
            ->setStatusCode(201);
    }

    public function show(Request $request, Specialty $specialty): SpecialtyResource
    {
        $this->authorize('view', $specialty);

        if ($request->user() instanceof PatientAccount) {
            $specialty->loadCount([
                'doctors' => fn ($q) => $q->where('is_active', true),
            ])->load([
                'doctors' => fn ($q) => $q->where('is_active', true)->with('user'),
            ]);
        } else {
            $specialty->loadCount('doctors')->load(['doctors.user']);
        }

        return new SpecialtyResource($specialty);
    }

    public function update(UpdateSpecialtyRequest $request, Specialty $specialty): SpecialtyResource
    {
        $this->authorize('update', $specialty);

        $specialty->update($request->validated());

        return (new SpecialtyResource($specialty->fresh()))
            ->additional(['message' => 'تم تحديث بيانات التخصص الطبي بنجاح.']);
    }

    public function destroy(Specialty $specialty): JsonResponse
    {
        $this->authorize('delete', $specialty);

        if ($specialty->doctors()->exists()) {
            return response()->json([
                'message' => 'لا يمكن حذف التخصص الطبي لوجود أطباء مرتبطين به.',
            ], 422);
        }

        $specialty->delete();

        return response()->json([
            'message' => 'تم حذف التخصص الطبي بنجاح.',
        ]);
    }
}