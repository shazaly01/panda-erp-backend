<?php

declare(strict_types=1);

namespace App\Modules\Studies\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Studies\Http\Requests\SaveItemRequest;
use App\Modules\Studies\Models\Item;
use App\Modules\Studies\Models\Study;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class ItemController extends Controller
{
    use AuthorizesRequests;

    private const FIELDS = ['id', 'name', 'unit', 'follows_dollar', 'valid_days', 'notes'];

    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Item::class);

        $items = Item::query()
            ->when($request->filled('search'), fn ($q) => $q->where('name', 'like', '%' . trim((string) $request->input('search')) . '%'))
            ->orderBy('name')
            ->get(self::FIELDS);

        return response()->json(['data' => $items]);
    }

    public function store(SaveItemRequest $request): JsonResponse
    {
        $this->authorize('create', Item::class);

        return response()->json(['data' => Item::create($request->validated())->refresh()->only(self::FIELDS), 'message' => 'تمت إضافة البند.'], 201);
    }

    public function update(SaveItemRequest $request, Item $item): JsonResponse
    {
        $this->authorize('update', $item);
        $item->update($request->validated());

        return response()->json(['data' => $item->only(self::FIELDS), 'message' => 'تم حفظ البند.']);
    }

    public function destroy(Item $item): JsonResponse
    {
        $this->authorize('delete', $item);

        $study = Study::query()->whereHas('items', fn ($q) => $q->where('item_id', $item->id))->value('name');
        if ($study !== null) {
            throw ValidationException::withMessages(['item' => ["البند مستخدم في دراسة ({$study})."]]);
        }
        $item->delete();

        return response()->json(['message' => 'تم حذف البند.']);
    }
}
