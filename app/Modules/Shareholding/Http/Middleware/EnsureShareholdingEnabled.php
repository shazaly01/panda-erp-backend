<?php

declare(strict_types=1);

namespace App\Modules\Shareholding\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureShareholdingEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('shareholding.enabled')) {
            return response()->json([
                'message' => 'موديول المساهمين غير مفعّل.',
                'code'    => 'shareholding_disabled',
            ], 404);
        }

        return $next($request);
    }
}
