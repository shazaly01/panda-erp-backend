<?php

declare(strict_types=1);

namespace App\Modules\Loyalty\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Loyalty\Http\Requests\SaveSegmentRequest;
use App\Modules\Loyalty\Http\Resources\SegmentResource;
use App\Modules\Loyalty\Models\LoyaltyInvoice;
use App\Modules\Loyalty\Models\Segment;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\ValidationException;

class SegmentController extends Controller
{
    use AuthorizesRequests;

    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', Segment::class);

        return SegmentResource::collection(
            Segment::query()
                ->withCount('members')
                ->when($request->boolean('only_active'), fn ($q) => $q->where('is_active', true))
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get()
        );
    }

    public function store(SaveSegmentRequest $request): JsonResponse
    {
        $this->authorize('create', Segment::class);

        $segment = Segment::create($request->validated() + ['created_by' => $request->user()->id, 'updated_by' => $request->user()->id]);

        return (new SegmentResource($segment->loadCount('members')))
            ->additional(['message' => 'تمت إضافة الشريحة.'])
            ->response()
            ->setStatusCode(201);
    }

    public function update(SaveSegmentRequest $request, Segment $segment): SegmentResource
    {
        $this->authorize('update', $segment);

        $segment->update($request->validated() + ['updated_by' => $request->user()->id]);

        return (new SegmentResource($segment->loadCount('members')))->additional(['message' => 'تم تحديث الشريحة.']);
    }

    public function destroy(Segment $segment): JsonResponse
    {
        $this->authorize('delete', $segment);

        if ($segment->members()->exists() || $segment->offers()->exists() || LoyaltyInvoice::query()->where('segment_id', $segment->id)->exists()) {
            throw ValidationException::withMessages(['segment' => ['الشريحة مرتبطة بأعضاء أو عروض أو فواتير. أوقفها بدلاً من حذفها.']]);
        }

        $segment->delete();

        return response()->json(['message' => 'تم حذف الشريحة.']);
    }
}
