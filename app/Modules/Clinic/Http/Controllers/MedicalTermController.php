<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Clinic\Http\Requests\SpecialtyCard\StoreMedicalTermRequest;
use App\Modules\Clinic\Http\Requests\SpecialtyCard\UpdateMedicalTermRequest;
use App\Modules\Clinic\Http\Resources\MedicalTermResource;
use App\Modules\Clinic\Models\MedicalTerm;
use App\Modules\Clinic\Services\SpecialtyCardService;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;

class MedicalTermController extends Controller
{
    use AuthorizesRequests;

    public function store(StoreMedicalTermRequest $request, SpecialtyCardService $cardService): JsonResponse
    {
        $this->authorize('create', MedicalTerm::class);

        $term = $cardService->addTerm($request->validated(), $request->user());

        return (new MedicalTermResource($term))
            ->additional(['message' => 'تمت إضافة الخيار إلى القائمة.'])
            ->response()
            ->setStatusCode(201);
    }

    public function update(UpdateMedicalTermRequest $request, MedicalTerm $term): MedicalTermResource
    {
        $this->authorize('update', $term);

        $term->update($request->validated());

        return (new MedicalTermResource($term))
            ->additional(['message' => 'تم تعديل الخيار.']);
    }

    public function destroy(MedicalTerm $term): JsonResponse
    {
        $this->authorize('delete', $term);

        $term->delete();

        return response()->json(['message' => 'حُذف الخيار من القائمة، ولم تتغير الزيارات السابقة.']);
    }
}
