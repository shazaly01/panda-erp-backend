<?php

declare(strict_types=1);

namespace App\Modules\Shareholding\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Shareholding\Http\Resources\ShareCertificateResource;
use App\Modules\Shareholding\Models\Member;
use App\Modules\Shareholding\Models\ShareCertificate;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * الشهادات تصدر وتُلغى تلقائياً مع حركة الأسهم، وهنا للعرض والطباعة فقط
 */
class ShareCertificateController extends Controller
{
    use AuthorizesRequests;

    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', Member::class);

        $certificates = ShareCertificate::query()
            ->with('member')
            ->when($request->filled('member_id'), fn ($q) => $q->where('member_id', $request->integer('member_id')))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->input('status')))
            ->orderByDesc('id')
            ->paginate(min(max($request->integer('per_page', 15), 1), 100));

        return ShareCertificateResource::collection($certificates);
    }

    public function show(ShareCertificate $certificate): ShareCertificateResource
    {
        $this->authorize('viewAny', Member::class);

        return new ShareCertificateResource($certificate->load('member'));
    }
}
