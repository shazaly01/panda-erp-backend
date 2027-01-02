<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\BrandingResource;

class BrandingController extends Controller
{
    /**
     * Get the system branding configuration.
     *
     * @return BrandingResource
     */
    public function index(): BrandingResource
    {
        $brandingData = [
            'app_name' => config('branding.app_name'),
            'logo_full_url' => asset(config('branding.logo_full')),
            'logo_mini_url' => asset(config('branding.logo_mini')),
            'favicon_url' => asset(config('branding.favicon')),
            'hidden_modules' => array_values(array_unique([
                ...config('branding.hidden_modules', []),
                // الموديولات الاختيارية تختفي من الواجهة ما لم تُفعَّل عند العميل
                ...array_filter(['shareholding', 'projects', 'kitchen', 'loyalty', 'studies'], fn (string $module): bool => ! config("{$module}.enabled")),
            ])),
        ];

        return BrandingResource::make($brandingData);
    }
}
