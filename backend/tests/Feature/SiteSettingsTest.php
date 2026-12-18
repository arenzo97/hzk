<?php

namespace Tests\Feature\SiteSettingsTest;

use App\Filament\Pages\SiteSettings;
use App\Models\Asset;
use App\Models\SiteSetting;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    Storage::fake('public');

    $this->admin = User::factory()->create();
    $role = Role::create(['name' => 'editor']);
    $role->givePermissionTo(Permission::create(['name' => 'View:SiteSettings']));
    $this->admin->assignRole($role);

    Filament::setCurrentPanel('admin');
});

function image(string $title, string $name = 'photo.jpg'): Asset
{
    return Asset::create([
        'title' => $title,
        'file_path' => UploadedFile::fake()->image($name, 20, 20)->store('assets', 'public'),
    ]);
}

it('returns empty settings from the api by default', function () {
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
});

it('returns saved settings with images from the api', function () {
    $banner = image('Building front');
    $favicon = image('Icon', 'icon.png');
    $logo = image('Logo', 'logo.png');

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
});

it('only ever has one settings row', function () {
    expect(SiteSetting::current()->is(SiteSetting::current()))->toBeTrue()
        ->and(SiteSetting::count())->toBe(1);
});

it('lets an admin save the settings', function () {
    $banner = image('Building front');
    $favicon = image('Icon', 'icon.png');
    $logo = image('Logo', 'logo.png');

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
    expect($settings->site_name)->toBe('Example Org')
        ->and($settings->logo->is($logo))->toBeTrue()
        ->and($settings->subtitle)->toBe('Serving our community')
        ->and(array_column($settings->highlights, 'title'))->toBe(['Opening hours', 'Youth group'])
        ->and($settings->footer_text)->toBe('Example Ltd. Registered in England.')
        ->and($settings->accent_color)->toBe('#336699')
        ->and($settings->accent_color_dark)->toBe('#112233')
        ->and($settings->banner->is($banner))->toBeTrue()
        ->and($settings->banner_on_all_pages)->toBeTrue()
        ->and($settings->favicon->is($favicon))->toBeTrue();
});

it('loads existing settings into the form', function () {
    SiteSetting::current()->update(['subtitle' => 'Existing tagline']);

    $this->actingAs($this->admin);

    Livewire::test(SiteSettings::class)
        ->assertSchemaStateSet(['subtitle' => 'Existing tagline']);
});

it('requires a highlight title and caps the number of highlights', function () {
    $this->actingAs($this->admin);

    Livewire::test(SiteSettings::class)
        ->fillForm(['highlights' => [['title' => '', 'description' => 'x']]])
        ->call('save')
        ->assertHasFormErrors(['highlights.0.title' => 'required']);

    Livewire::test(SiteSettings::class)
        ->fillForm(['highlights' => array_fill(0, SiteSetting::MAX_HIGHLIGHTS + 1, ['title' => 'Too many'])])
        ->call('save')
        ->assertHasFormErrors(['highlights']);
});

it('requires permission to open the page', function () {
    $this->actingAs(User::factory()->create());

    $this->get(SiteSettings::getUrl())->assertForbidden();

    $this->actingAs($this->admin);

    $this->get(SiteSettings::getUrl())->assertOk();
});

it('requires accent colours to be hex', function () {
    $this->actingAs($this->admin);

    Livewire::test(SiteSettings::class)
        ->fillForm(['accent_color' => 'purple', 'accent_color_dark' => 'rgb(0, 0, 0)'])
        ->call('save')
        ->assertHasFormErrors(['accent_color' => 'regex', 'accent_color_dark' => 'regex']);

    Livewire::test(SiteSettings::class)
        ->fillForm(['accent_color' => '#ABCDEF', 'accent_color_dark' => null])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(SiteSetting::sole()->accent_color)->toBe('#ABCDEF');
});

it('copies the light accent into dark mode and locks it when the match box is ticked', function () {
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
    expect($settings->accent_color)->toBe('#336699')
        ->and($settings->accent_color_dark)->toBe('#336699')
        // The box is not stored.
        ->and($settings->getAttributes())->not->toHaveKey('accent_colors_match');

    // Reopening the page with matching colours starts with the box ticked.
    Livewire::test(SiteSettings::class)
        ->assertSchemaStateSet(['accent_colors_match' => true])
        ->assertFormFieldDisabled('accent_color_dark')
        ->fillForm(['accent_colors_match' => false])
        ->assertFormFieldEnabled('accent_color_dark')
        ->fillForm(['accent_color_dark' => '#112233'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(SiteSetting::sole()->accent_color_dark)->toBe('#112233');
});

it('uses the default accent for the match box when no light colour is set', function () {
    $this->actingAs($this->admin);

    Livewire::test(SiteSettings::class)
        ->fillForm(['accent_colors_match' => true])
        ->assertSchemaStateSet(['accent_color_dark' => SiteSetting::DEFAULT_ACCENT_COLOR])
        ->call('save')
        ->assertHasNoFormErrors();

    $settings = SiteSetting::sole();
    expect($settings->accent_color)->toBeNull()
        ->and($settings->accent_color_dark)->toBe(SiteSetting::DEFAULT_ACCENT_COLOR);

    Livewire::test(SiteSettings::class)
        ->assertSchemaStateSet(['accent_colors_match' => true])
        ->assertFormFieldDisabled('accent_color_dark');
});

it('brands the admin panel with the site name', function () {
    $this->actingAs($this->admin);

    $this->get(SiteSettings::getUrl())->assertSee(config('app.name'));

    SiteSetting::current()->update(['site_name' => 'Example Org']);

    $this->get(SiteSettings::getUrl())->assertSee('Example Org');
});

it('uses a badged copy of the site favicon in the admin panel', function () {
    $this->actingAs($this->admin);

    $this->get(SiteSettings::getUrl())->assertDontSee('rel="icon"', false);

    $favicon = image('Icon', 'icon.png');
    SiteSetting::current()->update(['favicon_asset_id' => $favicon->id]);

    // A badged copy, so the admin tab looks different from the website's.
    $this->get(SiteSettings::getUrl())->assertSee('/storage/favicons/admin-'.$favicon->id.'-', false);

    $files = Storage::disk('public')->files('favicons');
    expect($files)->toHaveCount(1)
        ->and(array_slice(getimagesizefromstring(Storage::disk('public')->get($files[0])), 0, 2))->toBe([64, 64]);
});

it('falls back to the plain favicon when it cannot be badged', function () {
    $favicon = Asset::create([
        'title' => 'Icon',
        'file_path' => UploadedFile::fake()->create('icon.ico', 1, 'image/x-icon')->store('assets', 'public'),
    ]);
    SiteSetting::current()->update(['favicon_asset_id' => $favicon->id]);

    $this->actingAs($this->admin);

    $this->get(SiteSettings::getUrl())->assertSee($favicon->url, false);
    expect(Storage::disk('public')->files('favicons'))->toBe([]);
});

it('clears the banner setting when its asset is deleted', function () {
    $banner = image('Building front');
    SiteSetting::current()->update(['banner_asset_id' => $banner->id]);

    $banner->delete();

    expect(SiteSetting::current()->banner_asset_id)->toBeNull();
    $this->getJson('/api/settings')->assertJsonPath('banner', null);
});

it('returns documents urls for the logo, banner and favicon', function () {
    $banner = image('Banner', 'banner.png');
    $logo = image('Logo', 'logo.png');
    $favicon = image('Icon', 'icon.png');
    SiteSetting::current()->update([
        'banner_asset_id' => $banner->id,
        'logo_asset_id' => $logo->id,
        'favicon_asset_id' => $favicon->id,
    ]);

    $response = $this->getJson('/api/settings')->assertOk();

    foreach (['banner' => $banner, 'logo' => $logo, 'favicon' => $favicon] as $key => $asset) {
        $response->assertJsonPath("$key.url", 'http://localhost/documents/'.basename($asset->file_path));
    }
});

it('states the members\' portal text-on-accent contrast for the chosen accent colour', function () {
    $this->actingAs($this->admin);

    Livewire::test(SiteSettings::class)
        ->fillForm(['accent_color' => '#4b1d3f'])
        ->assertSee('White text on this colour in the members\' portal: 6.1:1 (needs 4.5:1).');

    Livewire::test(SiteSettings::class)
        ->fillForm(['accent_color' => 'purple'])
        ->assertOk()
        ->assertDontSee('White text on this colour');
});
