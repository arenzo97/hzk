<?php

namespace Tests\Feature\PageEmbedTest;

use App\Filament\Resources\Embeds\Pages\CreateEmbed;
use App\Filament\Resources\PageResource\Pages\EditPage;
use App\Models\Embed;
use App\Models\Page;
use App\Models\User;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

const CODE = '<iframe src="https://www.youtube.com/embed/abc123" title="Livestream" allowfullscreen></iframe>';

beforeEach(function () {
    $this->admin = User::factory()->create();
    $role = Role::create(['name' => 'editor']);
    foreach (['ViewAny:Page', 'View:Page', 'Update:Page', 'Embed:Page', 'ViewAny:Embed', 'Create:Embed'] as $permission) {
        $role->givePermissionTo(Permission::create(['name' => $permission]));
    }
    $this->admin->assignRole($role);

    Filament::setCurrentPanel('admin');
});

function embed(string $title = 'Livestream'): Embed
{
    return Embed::create(['title' => $title, 'code' => CODE]);
}

it('gives pages no embed by default', function () {
    Page::factory()->create(['slug' => 'about']);

    $this->getJson('/api/pages/about')->assertOk()->assertJsonPath('embed', null);
});

it('returns the embed code from the api unchanged', function () {
    $embed = embed();
    Page::factory()->create(['slug' => 'about', 'embed_id' => $embed->id]);

    $json = $this->getJson('/api/pages/about')
        ->assertOk()
        ->assertJsonPath('embed.id', $embed->id)
        ->assertJsonPath('embed.title', 'Livestream')
        ->assertJsonPath('embed.code', CODE)
        ->json('embed');

    expect($json)->not->toHaveKey('created_at');

    $this->getJson('/api/pages')->assertOk()->assertJsonPath('0.embed.id', $embed->id);
});

it('lets one embed be used on several pages', function () {
    $embed = embed();
    Page::factory()->create(['slug' => 'about', 'embed_id' => $embed->id]);
    Page::factory()->create(['slug' => 'visit', 'embed_id' => $embed->id]);

    $this->getJson('/api/pages/about')->assertJsonPath('embed.id', $embed->id);
    $this->getJson('/api/pages/visit')->assertJsonPath('embed.id', $embed->id);
    expect($embed->pages()->count())->toBe(2);
});

it('lets an admin set, change and clear a page embed', function () {
    $first = embed('Livestream');
    $second = embed('Map');
    $page = Page::factory()->create(['user_id' => $this->admin->id]);

    $this->actingAs($this->admin);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->fillForm(['embed_id' => $first->id])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($page->refresh()->embed->is($first))->toBeTrue();

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertFormSet(['embed_id' => $first->id])
        ->fillForm(['embed_id' => $second->id])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($page->refresh()->embed->is($second))->toBeTrue();

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->fillForm(['embed_id' => null])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($page->refresh()->embed_id)->toBeNull();
});

it('stops a page editor without embed permission from seeing or changing the embed', function () {
    $embed = embed();
    $page = Page::factory()->create(['user_id' => $this->admin->id, 'embed_id' => $embed->id]);

    $role = Role::create(['name' => 'writer']);
    $role->givePermissionTo(['ViewAny:Page', 'View:Page', 'Update:Page']);
    $writer = User::factory()->create();
    $writer->assignRole($role);

    expect($writer->can('embed', Page::class))->toBeFalse()
        ->and($this->admin->can('embed', Page::class))->toBeTrue();

    $this->actingAs($writer);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertFormFieldHidden('embed_id')
        ->fillForm(['title' => 'Renamed', 'embed_id' => null])
        ->call('save')
        ->assertHasNoFormErrors();

    $page->refresh();
    expect($page->title)->toBe('Renamed')
        ->and($page->embed_id)->toBe($embed->id);
});

it('lets an admin create an embed', function () {
    $this->actingAs($this->admin);

    Livewire::test(CreateEmbed::class)
        ->fillForm(['title' => 'Livestream', 'code' => CODE])
        ->call('create')
        ->assertHasNoFormErrors();

    $this->assertDatabaseHas('embeds', ['title' => 'Livestream', 'code' => CODE]);
});

it('requires an embed title and code', function () {
    $this->actingAs($this->admin);

    Livewire::test(CreateEmbed::class)
        ->fillForm(['title' => '', 'code' => ''])
        ->call('create')
        ->assertHasFormErrors(['title' => 'required', 'code' => 'required']);
});

it('clears a deleted embed from its pages', function () {
    $embed = embed();
    $about = Page::factory()->create(['embed_id' => $embed->id]);
    $visit = Page::factory()->create(['embed_id' => $embed->id]);

    $embed->delete();

    expect($about->refresh()->embed_id)->toBeNull()
        ->and($visit->refresh()->embed_id)->toBeNull();
});
