<?php

declare(strict_types=1);

namespace App\Modules\Studies\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Studies\Http\Requests\StoreBroadcastRequest;
use App\Modules\Studies\Http\Resources\BroadcastResource;
use App\Modules\Studies\Models\Broadcast;
use App\Modules\Studies\Services\StudiesPushService;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class BroadcastController extends Controller
{
    use AuthorizesRequests;

    public function index(StudiesPushService $push): AnonymousResourceCollection
    {
        $this->authorize('notify', Broadcast::class);

        return BroadcastResource::collection(Broadcast::query()->with(['study', 'region'])->latest('id')->paginate(20))
            ->additional(['is_configured' => $push->isConfigured()]);
    }

    public function store(StoreBroadcastRequest $request): JsonResponse
    {
        $this->authorize('notify', Broadcast::class);

        $broadcast = Broadcast::create($request->validated() + ['created_by' => $request->user()->id])->refresh();

        return (new BroadcastResource($broadcast->load(['study', 'region'])))
            ->additional(['message' => 'الإشعار في الانتظار، ويبدأ إرساله خلال دقيقة.'])
            ->response()
            ->setStatusCode(201);
    }
}
