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
                'site_name' => null,
                'logo' => null,
                'subtitle' => null,
                'highlights' => [],
                'footer_text' => null,
                'accent_color' => null,
                'accent_color_dark' => null,
                'banner' => null,
                'banner_on_all_pages' => false,
                'favicon' => null,
            ]);
    }

    public function test_api_returns_saved_settings_with_images(): void
    {
        $banner = $this->image('Building front');
        $favicon = $this->image('Icon', 'icon.png');
        $logo = $this->image('Logo', 'logo.png');

        SiteSetting::current()->update([
            'site_name' => 'Example Org',
            'logo_asset_id' => $logo->id,
            'subtitle' => 'Serving our community',
            'highlights' => [
                ['title' => 'Opening hours', 'description' => '9am to 5pm, Monday to Friday'],
                ['title' => '', 'description' => 'dropped: no title'],
            ],
            'footer_text' => 'Example Ltd. Registered in England.',
            'accent_color' => '#4b1d3f',
            'accent_color_dark' => '#2e1128',
            'banner_asset_id' => $banner->id,
            'banner_on_all_pages' => true,
            'favicon_asset_id' => $favicon->id,
        ]);

        $this->getJson('/api/settings')
            ->assertOk()
            ->assertJsonPath('site_name', 'Example Org')
            ->assertJsonPath('logo.id', $logo->id)
            ->assertJsonPath('subtitle', 'Serving our community')
            ->assertJsonPath('highlights', [['title' => 'Opening hours', 'description' => '9am to 5pm, Monday to Friday']])
            ->assertJsonPath('footer_text', 'Example Ltd. Registered in England.')
            ->assertJsonPath('accent_color', '#4b1d3f')
            ->assertJsonPath('accent_color_dark', '#2e1128')
            ->assertJsonPath('banner.id', $banner->id)
            ->assertJsonPath('banner.kind', 'image')
            ->assertJsonPath('banner.url', $banner->url)
            ->assertJsonPath('banner_on_all_pages', true)
            ->assertJsonPath('favicon.mime_type', 'image/png');
    }

    public function test_there_is_only_ever_one_settings_row(): void
    {
        $this->assertTrue(SiteSetting::current()->is(SiteSetting::current()));
        $this->assertSame(1, SiteSetting::count());
    }

    public function test_admin_can_save_settings(): void
    {
        $banner = $this->image('Building front');
        $favicon = $this->image('Icon', 'icon.png');
        $logo = $this->image('Logo', 'logo.png');

        $this->actingAs($this->admin);

        Livewire::test(SiteSettings::class)
            ->fillForm([
                'site_name' => 'Example Org',
                'logo_asset_id' => $logo->id,
                'subtitle' => 'Serving our community',
                'highlights' => [
                    ['title' => 'Opening hours', 'description' => '9am to 5pm'],
                    ['title' => 'Youth group', 'description' => null],
                ],
                'footer_text' => 'Example Ltd. Registered in England.',
                'accent_color' => '#336699',
                'accent_color_dark' => '#112233',
                'banner_asset_id' => $banner->id,
                'banner_on_all_pages' => true,
                'favicon_asset_id' => $favicon->id,
            ])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotified('Settings saved');

        $settings = SiteSetting::sole();
        $this->assertSame('Example Org', $settings->site_name);
        $this->assertTrue($settings->logo->is($logo));
        $this->assertSame('Serving our community', $settings->subtitle);
        $this->assertSame(['Opening hours', 'Youth group'], array_column($settings->highlights, 'title'));
        $this->assertSame('Example Ltd. Registered in England.', $settings->footer_text);
        $this->assertSame('#336699', $settings->accent_color);
        $this->assertSame('#112233', $settings->accent_color_dark);
        $this->assertTrue($settings->banner->is($banner));
        $this->assertTrue($settings->banner_on_all_pages);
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

    public function test_accent_colours_must_be_hex(): void
    {
        $this->actingAs($this->admin);

        Livewire::test(SiteSettings::class)
            ->fillForm(['accent_color' => 'purple', 'accent_color_dark' => 'rgb(0, 0, 0)'])
            ->call('save')
            ->assertHasFormErrors(['accent_color' => 'regex', 'accent_color_dark' => 'regex']);

        Livewire::test(SiteSettings::class)
            ->fillForm(['accent_color' => '#ABCDEF', 'accent_color_dark' => null])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('#ABCDEF', SiteSetting::sole()->accent_color);
    }

    public function test_match_box_copies_the_light_accent_into_dark_mode_and_locks_it(): void
    {
        SiteSetting::current()->update(['accent_color' => '#4b1d3f', 'accent_color_dark' => '#2e1128']);

        $this->actingAs($this->admin);

        Livewire::test(SiteSettings::class)
            ->assertSchemaStateSet(['accent_colors_match' => false])
            ->assertFormFieldEnabled('accent_color_dark')
            ->fillForm(['accent_colors_match' => true])
            ->assertSchemaStateSet(['accent_color_dark' => '#4b1d3f'])
            ->assertFormFieldDisabled('accent_color_dark')
            ->fillForm(['accent_color' => '#336699'])
            ->assertSchemaStateSet(['accent_color_dark' => '#336699'])
            ->call('save')
            ->assertHasNoFormErrors();

        $settings = SiteSetting::sole();
        $this->assertSame('#336699', $settings->accent_color);
        $this->assertSame('#336699', $settings->accent_color_dark);
        $this->assertArrayNotHasKey('accent_colors_match', $settings->getAttributes(), 'The box is not stored.');

        // Reopening the page with matching colours starts with the box ticked.
        Livewire::test(SiteSettings::class)
            ->assertSchemaStateSet(['accent_colors_match' => true])
            ->assertFormFieldDisabled('accent_color_dark')
            ->fillForm(['accent_colors_match' => false])
            ->assertFormFieldEnabled('accent_color_dark')
            ->fillForm(['accent_color_dark' => '#112233'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('#112233', SiteSetting::sole()->accent_color_dark);
    }

    public function test_match_box_uses_the_default_accent_when_no_light_colour_is_set(): void
    {
        $this->actingAs($this->admin);

        Livewire::test(SiteSettings::class)
            ->fillForm(['accent_colors_match' => true])
            ->assertSchemaStateSet(['accent_color_dark' => SiteSetting::DEFAULT_ACCENT_COLOR])
            ->call('save')
            ->assertHasNoFormErrors();

        $settings = SiteSetting::sole();
        $this->assertNull($settings->accent_color);
        $this->assertSame(SiteSetting::DEFAULT_ACCENT_COLOR, $settings->accent_color_dark);

        Livewire::test(SiteSettings::class)
            ->assertSchemaStateSet(['accent_colors_match' => true])
            ->assertFormFieldDisabled('accent_color_dark');
    }

    public function test_admin_panel_is_branded_with_the_site_name(): void
    {
        $this->actingAs($this->admin);

        $this->get(SiteSettings::getUrl())->assertSee(config('app.name'));

        SiteSetting::current()->update(['site_name' => 'Example Org']);

        $this->get(SiteSettings::getUrl())->assertSee('Example Org');
    }

    public function test_admin_panel_uses_the_site_favicon(): void
    {
        $this->actingAs($this->admin);

        $this->get(SiteSettings::getUrl())->assertDontSee('rel="icon"', false);

        $favicon = $this->image('Icon', 'icon.png');
        SiteSetting::current()->update(['favicon_asset_id' => $favicon->id]);

        // A badged copy, so the admin tab looks different from the website's.
        $this->get(SiteSettings::getUrl())->assertSee('/storage/favicons/admin-'.$favicon->id.'-', false);

        $files = Storage::disk('public')->files('favicons');
        $this->assertCount(1, $files);
        $this->assertSame([64, 64], array_slice(getimagesizefromstring(Storage::disk('public')->get($files[0])), 0, 2));
    }

    public function test_admin_panel_falls_back_to_the_plain_favicon_when_it_cannot_be_badged(): void
    {
        $favicon = Asset::create([
            'title' => 'Icon',
            'file_path' => UploadedFile::fake()->create('icon.ico', 1, 'image/x-icon')->store('assets', 'public'),
        ]);
        SiteSetting::current()->update(['favicon_asset_id' => $favicon->id]);

        $this->actingAs($this->admin);

        $this->get(SiteSettings::getUrl())->assertSee($favicon->url, false);
        $this->assertSame([], Storage::disk('public')->files('favicons'));
    }

    public function test_deleting_the_banner_asset_clears_the_setting(): void
    {
        $banner = $this->image('Building front');
        SiteSetting::current()->update(['banner_asset_id' => $banner->id]);

        $banner->delete();

        $this->assertNull(SiteSetting::current()->banner_asset_id);
        $this->getJson('/api/settings')->assertJsonPath('banner', null);
    }

    public function test_settings_api_returns_documents_urls_for_logo_banner_favicon(): void
    {
        $banner = $this->image('Banner', 'banner.png');
        $logo = $this->image('Logo', 'logo.png');
        $favicon = $this->image('Icon', 'icon.png');
        SiteSetting::current()->update([
            'banner_asset_id' => $banner->id,
            'logo_asset_id' => $logo->id,
            'favicon_asset_id' => $favicon->id,
        ]);

        $response = $this->getJson('/api/settings')->assertOk();

        foreach (['banner' => $banner, 'logo' => $logo, 'favicon' => $favicon] as $key => $asset) {
            $response->assertJsonPath("$key.url", 'http://localhost/documents/'.basename($asset->file_path));
        }
    }
}
