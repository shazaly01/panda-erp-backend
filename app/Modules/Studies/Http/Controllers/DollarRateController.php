<?php

declare(strict_types=1);

namespace App\Modules\Studies\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Studies\Http\Requests\StoreDollarRateRequest;
use App\Modules\Studies\Models\DollarRate;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;

class DollarRateController extends Controller
{
    use AuthorizesRequests;

    public function index(): JsonResponse
    {
        $this->authorize('viewAny', DollarRate::class);

        $rates = DollarRate::query()->orderByDesc('rate_date')->orderByDesc('id')->limit(100)->get();

        return response()->json(['data' => $rates->map(fn (DollarRate $rate): array => $this->row($rate))]);
    }

    public function store(StoreDollarRateRequest $request): JsonResponse
    {
        $this->authorize('create', DollarRate::class);

        $rate = DollarRate::create($request->validated() + ['created_by' => $request->user()->id]);

        return response()->json(['data' => $this->row($rate), 'message' => 'تم تسجيل سعر الدولار، وتحدثت الأسعار التي تتبعه.'], 201);
    }

    public function destroy(DollarRate $dollarRate): JsonResponse
    {
        $this->authorize('delete', $dollarRate);
        $dollarRate->delete();

        return response()->json(['message' => 'تم حذف سعر الدولار.']);
    }

    private function row(DollarRate $rate): array
    {
        return ['id' => $rate->id, 'rate' => (float) $rate->rate, 'rate_date' => $rate->rate_date->toDateString(), 'source' => $rate->source];
    }
}
