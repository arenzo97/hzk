<?php

namespace Tests\Feature;

use App\Models\Redirect;
use Database\Seeders\OldSiteRedirectsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OldSiteRedirectsSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_imports_old_short_links_without_the_homepage_redirect(): void
    {
        $this->seed(OldSiteRedirectsSeeder::class);

        $this->assertSame(4, Redirect::count());
        $this->assertNull(Redirect::where('source_path', '/')->first());
        $this->assertSame(
            'https://lovegiving.co.uk/jlwc',
            Redirect::where('source_path', '/qr/donation')->value('destination_url'),
        );
    }

    public function test_is_safe_to_run_twice_and_keeps_hit_counts(): void
    {
        $this->seed(OldSiteRedirectsSeeder::class);
        Redirect::where('source_path', '/qr')->first()->recordHit();

        $this->seed(OldSiteRedirectsSeeder::class);

        $this->assertSame(4, Redirect::count());
        $this->assertSame(1, Redirect::where('source_path', '/qr')->value('hits'));
    }

    public function test_seeded_redirects_resolve_through_the_api(): void
    {
        $this->seed(OldSiteRedirectsSeeder::class);

        $this->getJson('/api/redirects/resolve?path=/QR/EG/')
            ->assertOk()
            ->assertJson([
                'destination_url' => 'https://jlwcuk-connect.my.canva.site/eg-connect',
                'status_code' => 302,
            ]);
    }
}
