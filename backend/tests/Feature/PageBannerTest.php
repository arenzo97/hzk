<?php

namespace Tests\Feature;

use App\Filament\Resources\PageResource\Pages\EditPage;
use App\Models\Asset;
use App\Models\Page;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PageBannerTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');

        $this->admin = User::factory()->create();
        $role = Role::create(['name' => 'editor']);
        foreach (['ViewAny', 'View', 'Update'] as $action) {
            $role->givePermissionTo(Permission::create(['name' => "{$action}:Page"]));
        }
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

    public function test_pages_have_no_banner_by_default(): void
    {
        Page::factory()->create(['slug' => 'about']);

        $this->getJson('/api/pages/about')->assertOk()->assertJsonPath('banner', null);
    }

    public function test_api_returns_the_page_banner_without_internal_fields(): void
    {
        $banner = $this->image('Mountains');
        Page::factory()->create(['slug' => 'about', 'banner_asset_id' => $banner->id]);

        $json = $this->getJson('/api/pages/about')
            ->assertOk()
            ->assertJsonPath('banner.id', $banner->id)
            ->assertJsonPath('banner.kind', 'image')
            ->assertJsonPath('banner.url', $banner->url)
            ->json('banner');

        $this->assertArrayNotHasKey('file_path', $json);
        $this->assertArrayNotHasKey('uploaded_by', $json);

        $this->getJson('/api/pages')->assertOk()->assertJsonPath('0.banner.id', $banner->id);
    }

    public function test_admin_can_set_and_clear_a_page_banner(): void
    {
        $banner = $this->image('Mountains');
        $page = Page::factory()->create(['user_id' => $this->admin->id]);

        $this->actingAs($this->admin);

        Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
            ->fillForm(['banner_asset_id' => $banner->id])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertTrue($page->refresh()->banner->is($banner));

        Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
            ->assertFormSet(['banner_asset_id' => $banner->id])
            ->fillForm(['banner_asset_id' => null])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertNull($page->refresh()->banner_asset_id);
    }

    public function test_banner_picker_only_offers_images(): void
    {
        $image = $this->image('Mountains');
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
    }

    public function test_deleting_the_banner_asset_clears_it_from_the_page(): void
    {
        $banner = $this->image('Mountains');
        $page = Page::factory()->create(['banner_asset_id' => $banner->id]);

        $banner->delete();

        $this->assertNull($page->refresh()->banner_asset_id);
    }
}
