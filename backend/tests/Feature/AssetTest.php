<?php

namespace Tests\Feature;

use App\Filament\Resources\Assets\Pages\CreateAsset;
use App\Filament\Resources\Assets\Pages\ListAssets;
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

class AssetTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');

        $this->admin = User::factory()->create();
        $role = Role::create(['name' => 'editor']);
        foreach (['ViewAny', 'View', 'Create', 'Update', 'Delete'] as $action) {
            $role->givePermissionTo(Permission::create(['name' => "{$action}:Asset"]));
        }
        $this->admin->assignRole($role);
        $this->actingAs($this->admin);

        Filament::setCurrentPanel('admin');
    }

    protected function storeImage(string $name = 'photo.jpg'): string
    {
        return UploadedFile::fake()->image($name, 20, 20)->store('assets', 'public');
    }

    public function test_default_max_upload_is_25mb_everywhere(): void
    {
        $this->assertSame(25, config('assets.max_upload_mb'));
        $this->assertContains('max:25600', config('livewire.temporary_file_upload.rules'));
    }

    public function test_admin_can_upload_and_link_an_asset_to_pages(): void
    {
        $page = Page::create(['title' => 'About', 'slug' => 'about', 'published' => true, 'user_id' => $this->admin->id]);

        Livewire::test(CreateAsset::class)
            ->fillForm([
                'file_path' => UploadedFile::fake()->image('building-front.jpg', 40, 40),
                'title' => 'Building front',
                'alt_text' => 'The front of the building',
                'pages' => [$page->id],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $asset = Asset::sole();
        Storage::disk('public')->assertExists($asset->file_path);
        $this->assertStringStartsWith('assets/', $asset->file_path);
        $this->assertSame('building-front.jpg', $asset->original_name);
        $this->assertSame('image/jpeg', $asset->mime_type);
        $this->assertGreaterThan(0, $asset->size);
        $this->assertSame($this->admin->id, $asset->uploaded_by);
        $this->assertTrue($page->assets()->whereKey($asset->id)->exists());
    }

    public function test_files_up_to_the_limit_are_accepted_and_over_it_rejected(): void
    {
        // Above Livewire's 12MB default, so this proves the limit was raised.
        Livewire::test(CreateAsset::class)
            ->fillForm([
                'file_path' => UploadedFile::fake()->create('big.pdf', 24 * 1024, 'application/pdf'),
                'title' => 'Big but fine',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame(1, Asset::count());

        Livewire::test(CreateAsset::class)
            ->fillForm([
                'file_path' => UploadedFile::fake()->create('huge.pdf', 26 * 1024, 'application/pdf'),
                'title' => 'Too big',
            ])
            ->call('create')
            ->assertHasFormErrors(['file_path']);

        $this->assertSame(1, Asset::count());
    }

    public function test_svg_and_html_uploads_are_rejected(): void
    {
        foreach (['logo.svg' => 'image/svg+xml', 'page.html' => 'text/html'] as $name => $mime) {
            Livewire::test(CreateAsset::class)
                ->fillForm([
                    'file_path' => UploadedFile::fake()->createWithContent($name, '<svg><script>alert(1)</script></svg>')->mimeType($mime),
                    'title' => $name,
                ])
                ->call('create')
                ->assertHasFormErrors(['file_path']);
        }

        $this->assertSame(0, Asset::count());
    }

    public function test_page_api_lists_attached_assets_without_internal_fields(): void
    {
        $page = Page::create(['title' => 'Events', 'slug' => 'events', 'published' => true, 'user_id' => $this->admin->id]);
        $asset = Asset::create(['title' => 'Poster', 'file_path' => $this->storeImage(), 'alt_text' => 'Poster']);
        $page->assets()->attach($asset);

        $json = $this->getJson('/api/pages/events')
            ->assertOk()
            ->assertJsonPath('assets.0.title', 'Poster')
            ->assertJsonPath('assets.0.kind', 'image')
            ->assertJsonPath('assets.0.mime_type', 'image/jpeg')
            ->assertJsonPath('assets.0.url', 'http://localhost/documents/'.basename($asset->file_path))
            ->json('assets.0');

        $this->assertArrayNotHasKey('file_path', $json);
        $this->assertArrayNotHasKey('disk', $json);
        $this->assertArrayNotHasKey('uploaded_by', $json);
        $this->assertArrayNotHasKey('pivot', $json);

        $this->getJson('/api/pages')->assertOk()->assertJsonPath('0.assets.0.title', 'Poster');
    }

    public function test_attachments_chosen_in_the_page_form_are_saved_and_listed_in_order(): void
    {
        foreach (['ViewAny', 'View', 'Update'] as $action) {
            $this->admin->givePermissionTo(Permission::create(['name' => "{$action}:Page"]));
        }

        $page = Page::create(['title' => 'About', 'slug' => 'about', 'published' => true, 'user_id' => $this->admin->id]);
        $first = Asset::create(['title' => 'Rota', 'file_path' => UploadedFile::fake()->createWithContent('rota.txt', 'Sunday')->store('assets', 'public')]);
        $second = Asset::create(['title' => 'Photo', 'file_path' => $this->storeImage()]);

        // Neither asset is attached anywhere yet: that's the case that used to fail validation.
        Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
            ->fillForm(['assets' => [$second->id, $first->id]])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertEqualsCanonicalizing([$first->id, $second->id], $page->fresh()->assets->pluck('id')->all());

        $this->getJson('/api/pages/about')
            ->assertOk()
            ->assertJsonPath('assets.0.title', 'Photo')
            ->assertJsonPath('assets.1.title', 'Rota');
    }

    public function test_deleting_or_replacing_an_asset_removes_the_old_file(): void
    {
        $first = $this->storeImage('a.jpg');
        $asset = Asset::create(['title' => 'Photo', 'file_path' => $first]);

        $second = $this->storeImage('b.jpg');
        $asset->update(['file_path' => $second]);
        Storage::disk('public')->assertMissing($first);
        Storage::disk('public')->assertExists($second);

        $asset->delete();
        Storage::disk('public')->assertMissing($second);
    }

    public function test_asset_table_and_page_form_render(): void
    {
        foreach (['ViewAny', 'View', 'Update'] as $action) {
            $this->admin->givePermissionTo(Permission::create(['name' => "{$action}:Page"]));
        }

        $page = Page::create(['title' => 'Home', 'slug' => 'home', 'published' => true, 'user_id' => $this->admin->id]);
        $image = Asset::create(['title' => 'Photo', 'file_path' => $this->storeImage()]);
        $doc = Asset::create(['title' => 'Rota', 'file_path' => UploadedFile::fake()->createWithContent('rota.txt', 'Sunday')->store('assets', 'public')]);
        $page->assets()->attach([$image->id, $doc->id]);

        Livewire::test(ListAssets::class)
            ->assertOk()
            ->assertCanSeeTableRecords([$image, $doc])
            ->filterTable('kind', 'image')
            ->assertCanSeeTableRecords([$image])
            ->assertCanNotSeeTableRecords([$doc]);

        Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
            ->assertOk()
            ->assertFormSet(['assets' => [$image->id, $doc->id]]);
    }

    public function test_kind_is_derived_from_mime_type(): void
    {
        $this->assertSame('image', Asset::kindFor('image/png'));
        $this->assertSame('audio', Asset::kindFor('audio/mpeg'));
        $this->assertSame('video', Asset::kindFor('video/mp4'));
        $this->assertSame('document', Asset::kindFor('application/pdf'));
        $this->assertSame('file', Asset::kindFor(null));
    }

    public function test_asset_url_uses_public_documents_url(): void
    {
        config(['assets.public_url' => 'https://example.test/documents']);

        $asset = Asset::create(['title' => 'Doc', 'file_path' => UploadedFile::fake()->create('abc.pdf', 5, 'application/pdf')->storeAs('assets', 'abc.pdf', 'public')]);

        $this->assertSame('https://example.test/documents/abc.pdf', $asset->url);
    }

    public function test_asset_url_keeps_disk_url_for_other_disks(): void
    {
        Storage::fake('other');
        config(['assets.public_url' => 'https://example.test/documents']);

        $path = UploadedFile::fake()->image('p.png', 5, 5)->storeAs('assets', 'p.png', 'other');
        $asset = Asset::create(['title' => 'Other', 'disk' => 'other', 'file_path' => $path]);

        $this->assertSame(Storage::disk('other')->url($path), $asset->url);
    }

    public function test_pinned_test_env_uses_documents_url(): void
    {
        $this->assertSame('http://localhost/documents', config('assets.public_url'));
    }
}
