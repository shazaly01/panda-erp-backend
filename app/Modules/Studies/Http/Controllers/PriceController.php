<?php

declare(strict_types=1);

namespace App\Modules\Studies\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Studies\Http\Requests\StorePricesRequest;
use App\Modules\Studies\Http\Resources\PriceResource;
use App\Modules\Studies\Models\Item;
use App\Modules\Studies\Models\Price;
use App\Modules\Studies\Services\PriceService;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class PriceController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        protected PriceService $service
    ) {}

    /**
     * شاشة التحديث السريع: السعر الساري لكل بند، وما تنتظره الدراسات ولم يُسجّل
     */
    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Price::class);

        $rows = $this->service->board($request->filled('region_id') ? $request->integer('region_id') : null);

        return response()->json([
            'data'    => array_map(fn (array $row): array => (new PriceResource($row['price']))->resolve($request) + ['today' => $row['today']], $rows),
            'missing' => $this->service->missing(),
        ]);
    }

    public function history(Item $item): AnonymousResourceCollection
    {
        $this->authorize('viewAny', Price::class);

        return PriceResource::collection(
            $item->prices()->with(['item', 'region', 'supplier'])->orderByDesc('price_date')->orderByDesc('id')->paginate(50)
        );
    }

    public function store(StorePricesRequest $request): JsonResponse
    {
        $this->authorize('create', Price::class);

        $prices = $this->service->record($request->validated('prices'));

        return response()->json(['data' => PriceResource::collection($prices), 'message' => 'تم تسجيل الأسعار.'], 201);
    }

    public function confirm(Price $price): JsonResponse
    {
        $this->authorize('create', Price::class);

        return response()->json(['data' => new PriceResource($this->service->confirmUnchanged($price)), 'message' => 'تم تأكيد السعر بتاريخ اليوم.'], 201);
    }

    /** لسعر كُتب خطأً، فيعود السابق له سارياً */
    public function destroy(Price $price): JsonResponse
    {
        $this->authorize('delete', $price);
        $price->delete();

        return response()->json(['message' => 'تم حذف السعر، والسعر السابق له هو الساري.']);
    }
}
