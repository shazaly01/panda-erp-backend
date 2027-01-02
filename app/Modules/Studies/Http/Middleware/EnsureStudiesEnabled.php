<?php

declare(strict_types=1);

namespace App\Modules\Studies\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureStudiesEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('studies.enabled')) {
            return response()->json([
                'message' => 'موديول دراسات الجدوى غير مفعّل.',
                'code'    => 'studies_disabled',
            ], 404);
        }

        return $next($request);
    }
}
