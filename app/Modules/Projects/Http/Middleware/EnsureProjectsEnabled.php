<?php

declare(strict_types=1);

namespace App\Modules\Projects\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureProjectsEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('projects.enabled')) {
            return response()->json([
                'message' => 'موديول المشاريع غير مفعّل.',
                'code'    => 'projects_disabled',
            ], 404);
        }

        return $next($request);
    }
}
