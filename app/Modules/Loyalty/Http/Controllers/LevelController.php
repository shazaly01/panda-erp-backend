<?php

declare(strict_types=1);

namespace App\Modules\Loyalty\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Loyalty\Http\Requests\SaveLevelRequest;
use App\Modules\Loyalty\Http\Resources\LevelResource;
use App\Modules\Loyalty\Models\Level;
use App\Modules\Loyalty\Models\LoyaltySettings;
use App\Modules\Loyalty\Services\LevelService;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;

/**
 * المستويات جزء من إعدادات الولاء بصلاحيتها. كل تغيير فيها يراجع مستويات الأعضاء فوراً
 */
class LevelController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        protected LevelService $levels
    ) {}

    public function index(): AnonymousResourceCollection
    {
        $this->authorize('view', LoyaltySettings::class);

        return LevelResource::collection(Level::query()->withCount('members')->orderBy('threshold')->orderBy('id')->get());
    }

    public function store(SaveLevelRequest $request): JsonResponse
    {
        $this->authorize('update', LoyaltySettings::class);

        $level = DB::transaction(function () use ($request): Level {
            $level = Level::create($request->validated() + ['created_by' => $request->user()->id, 'updated_by' => $request->user()->id]);
            $this->levels->refreshAll();

            return $level;
        });

        return (new LevelResource($level->loadCount('members')))
            ->additional(['message' => 'تمت إضافة المستوى.'])
            ->response()
            ->setStatusCode(201);
    }

    public function update(SaveLevelRequest $request, Level $level): LevelResource
    {
        $this->authorize('update', LoyaltySettings::class);

        DB::transaction(function () use ($request, $level): void {
            $level->update($request->validated() + ['updated_by' => $request->user()->id]);
            $this->levels->refreshAll();
        });

        return (new LevelResource($level->loadCount('members')))->additional(['message' => 'تم تحديث المستوى.']);
    }

    public function destroy(Level $level): JsonResponse
    {
        $this->authorize('update', LoyaltySettings::class);

        DB::transaction(function () use ($level): void {
            $level->delete();
            $this->levels->refreshAll();
        });

        return response()->json(['message' => 'تم حذف المستوى، وانتقل أعضاؤه إلى المستوى المستحق لهم.']);
    }
}
