<?php

namespace Tests\Feature\PageBannerTest;

use App\Filament\Resources\PageResource\Pages\EditPage;
use App\Models\Asset;
use App\Models\Page;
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
    foreach (['ViewAny', 'View', 'Update'] as $action) {
        $role->givePermissionTo(Permission::create(['name' => "{$action}:Page"]));
    }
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

it('gives pages no banner by default', function () {
    Page::factory()->create(['slug' => 'about']);

    $this->getJson('/api/pages/about')->assertOk()->assertJsonPath('banner', null);
});

it('returns the page banner from the api without internal fields', function () {
    $banner = image('Mountains');
    Page::factory()->create(['slug' => 'about', 'banner_asset_id' => $banner->id]);

    $json = $this->getJson('/api/pages/about')
        ->assertOk()
        ->assertJsonPath('banner.id', $banner->id)
        ->assertJsonPath('banner.kind', 'image')
        ->assertJsonPath('banner.url', $banner->url)
        ->json('banner');

    expect($json)->not->toHaveKeys(['file_path', 'uploaded_by']);

    $this->getJson('/api/pages')->assertOk()->assertJsonPath('0.banner.id', $banner->id);
});

it('lets an admin set and clear a page banner', function () {
    $banner = image('Mountains');
    $page = Page::factory()->create(['user_id' => $this->admin->id]);

    $this->actingAs($this->admin);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->fillForm(['banner_asset_id' => $banner->id])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($page->refresh()->banner->is($banner))->toBeTrue();

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertFormSet(['banner_asset_id' => $banner->id])
        ->fillForm(['banner_asset_id' => null])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($page->refresh()->banner_asset_id)->toBeNull();
});

it('only offers images in the banner picker', function () {
    $image = image('Mountains');
    $document = Asset::create([
        'title' => 'Minutes',
        'file_path' => UploadedFile::fake()->create('minutes.pdf', 10, 'application/pdf')->store('assets', 'public'),
    ]);
    $page = Page::factory()->create(['user_id' => $this->admin->id]);

    $this->actingAs($this->admin);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertFormFieldExists('banner_asset_id', function ($field) use ($image, $document): bool {
            $options = $field->getOptions();

            return array_key_exists($image->id, $options) && ! array_key_exists($document->id, $options);
        });
});

it('clears the banner from the page when its asset is deleted', function () {
    $banner = image('Mountains');
    $page = Page::factory()->create(['banner_asset_id' => $banner->id]);

    $banner->delete();

    expect($page->refresh()->banner_asset_id)->toBeNull();
});
