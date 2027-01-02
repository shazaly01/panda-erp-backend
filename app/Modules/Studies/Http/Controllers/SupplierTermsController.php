<?php

declare(strict_types=1);

namespace App\Modules\Studies\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Studies\Http\Requests\SaveSupplierTermsRequest;
use App\Modules\Studies\Http\Resources\SupplierTermsResource;
use App\Modules\Studies\Models\SupplierTerms;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class SupplierTermsController extends Controller
{
    use AuthorizesRequests;

    public function index(): AnonymousResourceCollection
    {
        $this->authorize('viewAny', SupplierTerms::class);

        return SupplierTermsResource::collection(SupplierTerms::query()->with('supplier')->orderBy('id')->get());
    }

    /** اتفاق واحد لكل مورد، وحفظه من جديد يعدّله. الطلبات السابقة تبقى بعمولتها */
    public function store(SaveSupplierTermsRequest $request): SupplierTermsResource
    {
        $this->authorize('update', SupplierTerms::class);

        $terms = SupplierTerms::updateOrCreate(
            ['supplier_id' => $request->validated('supplier_id')],
            $request->safe()->except('supplier_id') + ['updated_by' => $request->user()->id]
        );

        return (new SupplierTermsResource($terms->load('supplier')))->additional(['message' => 'تم حفظ اتفاق العمولة.']);
    }

    public function destroy(SupplierTerms $supplierTerms): JsonResponse
    {
        $this->authorize('update', $supplierTerms);
        $supplierTerms->delete();

        return response()->json(['message' => 'تم حذف اتفاق العمولة.']);
    }
}
