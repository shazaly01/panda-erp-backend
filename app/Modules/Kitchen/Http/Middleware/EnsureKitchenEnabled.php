<?php

declare(strict_types=1);

namespace App\Modules\Kitchen\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureKitchenEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('kitchen.enabled')) {
            return response()->json([
                'message' => 'موديول الإنتاج غير مفعّل.',
                'code'    => 'kitchen_disabled',
            ], 404);
        }

        return $next($request);
    }
}
