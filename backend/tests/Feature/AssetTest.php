<?php

namespace Tests\Feature\AssetTest;

use App\Filament\Resources\Assets\Pages\CreateAsset;
use App\Filament\Resources\Assets\Pages\ListAssets;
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
    foreach (['ViewAny', 'View', 'Create', 'Update', 'Delete'] as $action) {
        $role->givePermissionTo(Permission::create(['name' => "{$action}:Asset"]));
    }
    $this->admin->assignRole($role);
    $this->actingAs($this->admin);

    Filament::setCurrentPanel('admin');
});

function storeImage(string $name = 'photo.jpg'): string
{
    return UploadedFile::fake()->image($name, 20, 20)->store('assets', 'public');
}

function storeText(string $name = 'rota.txt'): string
{
    return UploadedFile::fake()->createWithContent($name, 'Sunday')->store('assets', 'public');
}

function grantPagePermissions(User $user): void
{
    foreach (['ViewAny', 'View', 'Update'] as $action) {
        $user->givePermissionTo(Permission::create(['name' => "{$action}:Page"]));
    }
}

it('allows uploads up to 25mb by default everywhere', function () {
    expect(config('assets.max_upload_mb'))->toBe(25)
        ->and(config('livewire.temporary_file_upload.rules'))->toContain('max:25600');
});

it('lets an admin upload an asset and link it to pages', function () {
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
    expect($asset->file_path)->toStartWith('assets/')
        ->and($asset->original_name)->toBe('building-front.jpg')
        ->and($asset->mime_type)->toBe('image/jpeg')
        ->and($asset->size)->toBeGreaterThan(0)
        ->and($asset->uploaded_by)->toBe($this->admin->id)
        ->and($page->assets()->whereKey($asset->id)->exists())->toBeTrue();
});

it('accepts files up to the limit and rejects files over it', function () {
    // Above Livewire's 12MB default, so this proves the limit was raised.
    Livewire::test(CreateAsset::class)
        ->fillForm([
            'file_path' => UploadedFile::fake()->create('big.pdf', 24 * 1024, 'application/pdf'),
            'title' => 'Big but fine',
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Asset::count())->toBe(1);

    Livewire::test(CreateAsset::class)
        ->fillForm([
            'file_path' => UploadedFile::fake()->create('huge.pdf', 26 * 1024, 'application/pdf'),
            'title' => 'Too big',
        ])
        ->call('create')
        ->assertHasFormErrors(['file_path']);

    expect(Asset::count())->toBe(1);
});

it('rejects svg and html uploads', function () {
    foreach (['logo.svg' => 'image/svg+xml', 'page.html' => 'text/html'] as $name => $mime) {
        Livewire::test(CreateAsset::class)
            ->fillForm([
                'file_path' => UploadedFile::fake()->createWithContent($name, '<svg><script>alert(1)</script></svg>')->mimeType($mime),
                'title' => $name,
            ])
            ->call('create')
            ->assertHasFormErrors(['file_path']);
    }

    expect(Asset::count())->toBe(0);
});

it('lists attached assets in the page api without internal fields', function () {
    $page = Page::create(['title' => 'Events', 'slug' => 'events', 'published' => true, 'user_id' => $this->admin->id]);
    $asset = Asset::create(['title' => 'Poster', 'file_path' => storeImage(), 'alt_text' => 'Poster']);
    $page->assets()->attach($asset);

    $json = $this->getJson('/api/pages/events')
        ->assertOk()
        ->assertJsonPath('assets.0.title', 'Poster')
        ->assertJsonPath('assets.0.kind', 'image')
        ->assertJsonPath('assets.0.mime_type', 'image/jpeg')
        ->assertJsonPath('assets.0.url', 'http://localhost/documents/'.basename($asset->file_path))
        ->json('assets.0');

    expect($json)->not->toHaveKeys(['file_path', 'disk', 'uploaded_by', 'pivot']);

    $this->getJson('/api/pages')->assertOk()->assertJsonPath('0.assets.0.title', 'Poster');
});

it('saves attachments chosen in the page form and lists them in order', function () {
    grantPagePermissions($this->admin);

    $page = Page::create(['title' => 'About', 'slug' => 'about', 'published' => true, 'user_id' => $this->admin->id]);
    $first = Asset::create(['title' => 'Rota', 'file_path' => storeText()]);
    $second = Asset::create(['title' => 'Photo', 'file_path' => storeImage()]);

    // Neither asset is attached anywhere yet: that's the case that used to fail validation.
    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->fillForm(['assets' => [$second->id, $first->id]])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($page->fresh()->assets->pluck('id')->all())->toEqualCanonicalizing([$first->id, $second->id]);

    $this->getJson('/api/pages/about')
        ->assertOk()
        ->assertJsonPath('assets.0.title', 'Photo')
        ->assertJsonPath('assets.1.title', 'Rota');
});

it('removes the old file when an asset is replaced or deleted', function () {
    $first = storeImage('a.jpg');
    $asset = Asset::create(['title' => 'Photo', 'file_path' => $first]);

    $second = storeImage('b.jpg');
    $asset->update(['file_path' => $second]);
    Storage::disk('public')->assertMissing($first);
    Storage::disk('public')->assertExists($second);

    $asset->delete();
    Storage::disk('public')->assertMissing($second);
});

it('renders the asset table and the page form', function () {
    grantPagePermissions($this->admin);

    $page = Page::create(['title' => 'Home', 'slug' => 'home', 'published' => true, 'user_id' => $this->admin->id]);
    $image = Asset::create(['title' => 'Photo', 'file_path' => storeImage()]);
    $doc = Asset::create(['title' => 'Rota', 'file_path' => storeText()]);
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
});

it('derives the kind from the mime type', function (?string $mime, string $kind) {
    expect(Asset::kindFor($mime))->toBe($kind);
})->with([
    ['image/png', 'image'],
    ['audio/mpeg', 'audio'],
    ['video/mp4', 'video'],
    ['application/pdf', 'document'],
    [null, 'file'],
]);

it('builds asset urls from the public documents url', function () {
    config(['assets.public_url' => 'https://example.test/documents']);

    $asset = Asset::create(['title' => 'Doc', 'file_path' => UploadedFile::fake()->create('abc.pdf', 5, 'application/pdf')->storeAs('assets', 'abc.pdf', 'public')]);

    expect($asset->url)->toBe('https://example.test/documents/abc.pdf');
});

it('keeps the disk url for assets on other disks', function () {
    Storage::fake('other');
    config(['assets.public_url' => 'https://example.test/documents']);

    $path = UploadedFile::fake()->image('p.png', 5, 5)->storeAs('assets', 'p.png', 'other');
    $asset = Asset::create(['title' => 'Other', 'disk' => 'other', 'file_path' => $path]);

    expect($asset->url)->toBe(Storage::disk('other')->url($path));
});

it('pins the documents url in the test environment', function () {
    expect(config('assets.public_url'))->toBe('http://localhost/documents');
});
