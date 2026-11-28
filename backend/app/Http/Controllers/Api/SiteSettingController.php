<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\SiteSettingResource;
use App\Models\SiteSetting;

class SiteSettingController extends Controller
{
    public function show(): SiteSettingResource
    {
        // Read-only: fall back to empty defaults rather than creating the row on a GET.
        $settings = SiteSetting::query()->oldest('id')->first() ?? new SiteSetting;

        return new SiteSettingResource($settings->load(['logo', 'banner', 'favicon']));
    }
}
