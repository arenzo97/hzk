<?php

namespace App\Http\Resources;

use App\Models\SiteSetting;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Public shape of the organisation settings.
 *
 * @mixin SiteSetting
 */
class SiteSettingResource extends JsonResource
{
    public static $wrap = null;

    public function toArray(Request $request): array
    {
        return [
            'site_name' => $this->site_name,
            'logo' => $this->logo,
            'subtitle' => $this->subtitle,
            'highlights' => collect($this->highlights ?? [])
                ->map(fn (array $item) => [
                    'title' => $item['title'] ?? '',
                    'description' => $item['description'] ?? null,
                ])
                ->filter(fn (array $item) => filled($item['title']))
                ->values(),
            'footer_text' => $this->footer_text,
            'accent_color' => $this->accent_color,
            'accent_color_dark' => $this->accent_color_dark,
            'banner' => $this->banner,
            'banner_on_all_pages' => (bool) $this->banner_on_all_pages,
            'favicon' => $this->favicon,
        ];
    }
}
