<?php

namespace Database\Seeders;

use App\Models\Redirect;
use Illuminate\Database\Seeder;

/**
 * Short links carried over from the old Wagtail site (docs/aws/old-site/redirects.csv),
 * so printed QR codes and shared links keep working after the move.
 *
 * The old "/" redirect (to the old EC2 host on :8000) is deliberately left out.
 * 302 rather than the old 301, so destinations can be changed in Filament later
 * without browsers holding on to a cached permanent redirect.
 *
 * Safe to re-run: php artisan db:seed --class=OldSiteRedirectsSeeder --force
 */
class OldSiteRedirectsSeeder extends Seeder
{
    public const REDIRECTS = [
        '/newgen' => 'https://jesuslivingwaterchurch.churchsuite.com/events/vgkaghtx',
        '/qr' => 'https://jlwcuk-connect.my.canva.site/qr',
        '/qr/donation' => 'https://lovegiving.co.uk/jlwc',
        '/qr/eg' => 'https://jlwcuk-connect.my.canva.site/eg-connect',
    ];

    public function run(): void
    {
        foreach (self::REDIRECTS as $path => $url) {
            Redirect::updateOrCreate(
                ['source_path' => Redirect::normalisePath($path)],
                [
                    'destination_url' => $url,
                    'status_code' => 302,
                    'label' => 'Imported from the old Wagtail site',
                    'is_active' => true,
                ],
            );
        }
    }
}
