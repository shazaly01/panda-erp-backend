<?php

declare(strict_types=1);

namespace App\Modules\Loyalty\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Loyalty\Http\Requests\QuoteRequest;
use App\Modules\Loyalty\Http\Requests\SupervisorRequest;
use App\Modules\Loyalty\Models\LoyaltySettings;
use App\Modules\Loyalty\Models\Member;
use App\Modules\Loyalty\Services\QuoteService;
use App\Modules\Loyalty\Services\RedemptionService;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * ما يستخدمه الكاشير وقت البيع: حساب السلة، وموافقة المشرف على الدفع بالنقاط
 */
class CashierController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        protected RedemptionService $redemption
    ) {}

    public function quote(QuoteRequest $request, QuoteService $quotes): JsonResponse
    {
        $this->authorize('serve', Member::class);

        return response()->json(['data' => $quotes->quote($request->validated())]);
    }

    public function approvers(Request $request): JsonResponse
    {
        $this->authorize('serve', Member::class);

        return response()->json(['data' => $this->redemption->approvers($request->user()->id)]);
    }

    public function approve(SupervisorRequest $request): JsonResponse
    {
        $this->authorize('serve', Member::class);

        $approval = $this->redemption->approve(
            User::query()->findOrFail($request->integer('supervisor_id')),
            $request->validated('pin'),
            Member::query()->findOrFail($request->integer('member_id')),
            (float) $request->validated('amount'),
            $request->user()->id
        );

        return response()->json(['message' => 'تمت الموافقة.', 'data' => [
            'approval_token' => $approval->token,
            'amount'         => (float) $approval->amount,
            'expires_at'     => $approval->expires_at->toIso8601String(),
        ]], 201);
    }

    public function setPin(SupervisorRequest $request): JsonResponse
    {
        $this->authorize('approveRedemption', LoyaltySettings::class);

        $this->redemption->setPin($request->user(), $request->validated('pin'), $request->validated('password'));

        return response()->json(['message' => 'تم حفظ رمزك السري.']);
    }
}
