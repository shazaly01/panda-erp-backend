<?php

declare(strict_types=1);

namespace App\Modules\Loyalty\Http\Middleware;

use App\Modules\Loyalty\Services\SaleLoyaltyService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureLoyaltyEnabled
{
    /** يمر الطلب والموديول مغلق إذا كان لتعديل فاتورة بيعت بالولاء قبل إغلاقه */
    public const OR_SOLD_INVOICE = 'sold-invoice';

    public function __construct(
        protected SaleLoyaltyService $sales
    ) {}

    public function handle(Request $request, Closure $next, ?string $exception = null): Response
    {
        $isAllowed = config('loyalty.enabled')
            || ($exception === self::OR_SOLD_INVOICE && $this->sales->wasSoldWithLoyalty($request->integer('invoice_id')));

        if (! $isAllowed) {
            return response()->json([
                'message' => 'موديول ولاء العملاء غير مفعّل.',
                'code'    => 'loyalty_disabled',
            ], 404);
        }

        return $next($request);
    }
}
