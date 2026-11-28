<?php

namespace Tests\Feature;

use App\Filament\Pages\SiteSettings;
use App\Models\Asset;
use App\Models\SiteSetting;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SiteSettingsTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');

        $this->admin = User::factory()->create();
        $role = Role::create(['name' => 'editor']);
        $role->givePermissionTo(Permission::create(['name' => 'View:SiteSettings']));
        $this->admin->assignRole($role);

        Filament::setCurrentPanel('admin');
    }

    protected function image(string $title, string $name = 'photo.jpg'): Asset
    {
        return Asset::create([
            'title' => $title,
            'file_path' => UploadedFile::fake()->image($name, 20, 20)->store('assets', 'public'),
        ]);
    }

    public function test_api_returns_empty_settings_by_default(): void
    {
        $this->getJson('/api/settings')
            ->assertOk()
            ->assertExactJson([
                'subtitle' => null,
                'highlights' => [],
                'banner' => null,
                'favicon' => null,
            ]);
    }

    public function test_api_returns_saved_settings_with_images(): void
    {
        $banner = $this->image('Church front');
        $favicon = $this->image('Logo', 'logo.png');

        SiteSetting::current()->update([
            'subtitle' => 'A welcoming church',
            'highlights' => [
                ['title' => 'Sunday service', 'description' => '10:30am every week'],
                ['title' => '', 'description' => 'dropped: no title'],
            ],
            'banner_asset_id' => $banner->id,
            'favicon_asset_id' => $favicon->id,
        ]);

        $this->getJson('/api/settings')
            ->assertOk()
            ->assertJsonPath('subtitle', 'A welcoming church')
            ->assertJsonPath('highlights', [['title' => 'Sunday service', 'description' => '10:30am every week']])
            ->assertJsonPath('banner.id', $banner->id)
            ->assertJsonPath('banner.kind', 'image')
            ->assertJsonPath('banner.url', $banner->url)
            ->assertJsonPath('favicon.mime_type', 'image/png');
    }

    public function test_there_is_only_ever_one_settings_row(): void
    {
        $this->assertTrue(SiteSetting::current()->is(SiteSetting::current()));
        $this->assertSame(1, SiteSetting::count());
    }

    public function test_admin_can_save_settings(): void
    {
        $banner = $this->image('Church front');
        $favicon = $this->image('Logo', 'logo.png');

        $this->actingAs($this->admin);

        Livewire::test(SiteSettings::class)
            ->fillForm([
                'subtitle' => 'A welcoming church',
                'highlights' => [
                    ['title' => 'Sunday service', 'description' => '10:30am'],
                    ['title' => 'Youth group', 'description' => null],
                ],
                'banner_asset_id' => $banner->id,
                'favicon_asset_id' => $favicon->id,
            ])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotified('Settings saved');

        $settings = SiteSetting::sole();
        $this->assertSame('A welcoming church', $settings->subtitle);
        $this->assertSame(['Sunday service', 'Youth group'], array_column($settings->highlights, 'title'));
        $this->assertTrue($settings->banner->is($banner));
        $this->assertTrue($settings->favicon->is($favicon));
    }

    public function test_form_loads_existing_settings(): void
    {
        SiteSetting::current()->update(['subtitle' => 'Existing tagline']);

        $this->actingAs($this->admin);

        Livewire::test(SiteSettings::class)
            ->assertSchemaStateSet(['subtitle' => 'Existing tagline']);
    }

    public function test_highlights_need_a_title_and_are_capped(): void
    {
        $this->actingAs($this->admin);

        Livewire::test(SiteSettings::class)
            ->fillForm(['highlights' => [['title' => '', 'description' => 'x']]])
            ->call('save')
            ->assertHasFormErrors(['highlights.0.title' => 'required']);

        Livewire::test(SiteSettings::class)
            ->fillForm(['highlights' => array_fill(0, SiteSetting::MAX_HIGHLIGHTS + 1, ['title' => 'Too many'])])
            ->call('save')
            ->assertHasFormErrors(['highlights']);
    }

    public function test_page_requires_permission(): void
    {
        $this->actingAs(User::factory()->create());

        $this->get(SiteSettings::getUrl())->assertForbidden();

        $this->actingAs($this->admin);

        $this->get(SiteSettings::getUrl())->assertOk();
    }

    public function test_deleting_the_banner_asset_clears_the_setting(): void
    {
        $banner = $this->image('Church front');
        SiteSetting::current()->update(['banner_asset_id' => $banner->id]);

        $banner->delete();

        $this->assertNull(SiteSetting::current()->banner_asset_id);
        $this->getJson('/api/settings')->assertJsonPath('banner', null);
    }
}
