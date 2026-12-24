<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsurePatientAppEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('clinic.patient_app.enabled')) {
            return response()->json([
                'message' => 'تطبيق المرضى غير مفعّل حالياً.',
                'code'    => 'patient_app_disabled',
            ], 404);
        }

        return $next($request);
    }
}
