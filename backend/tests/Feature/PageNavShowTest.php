<?php

namespace Tests\Feature\PageNavShowTest;

use App\Filament\Resources\PageResource\Pages\EditPage;
use App\Models\Page;
use App\Models\User;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    $this->admin = User::factory()->create();
    $role = Role::create(['name' => 'editor']);
    foreach (['ViewAny', 'View', 'Create', 'Update'] as $action) {
        $role->givePermissionTo(Permission::create(['name' => "{$action}:Page"]));
    }
    $this->admin->assignRole($role);

    Filament::setCurrentPanel('admin');
});

it('shows new pages in the menu by default', function () {
    $page = Page::factory()->create(['slug' => 'about']);

    expect($page->fresh()->nav_show)->toBeTrue();
    $this->getJson('/api/pages/about')->assertJsonPath('nav_show', true);
});

it('still serves a page hidden from the menu by its link', function () {
    Page::factory()->create(['slug' => 'secret', 'nav_show' => false]);

    $this->getJson('/api/pages/secret')->assertOk()->assertJsonPath('nav_show', false);
});

it('keeps hidden pages in the page list with their flag', function () {
    Page::factory()->create(['slug' => 'secret', 'nav_show' => false]);

    $this->getJson('/api/pages')->assertOk()
        ->assertJsonPath('0.slug', 'secret')
        ->assertJsonPath('0.nav_show', false);
});

it('does not serve a hidden draft page', function () {
    Page::factory()->draft()->create(['slug' => 'secret', 'nav_show' => false]);

    $this->getJson('/api/pages/secret')->assertNotFound();
});

it('lets an admin hide a page from the menu', function () {
    $page = Page::factory()->create();

    $this->actingAs($this->admin);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertFormSet(['nav_show' => true])
        ->fillForm(['nav_show' => 0]) // Yes/No buttons submit 0/1, as the browser does
        ->call('save')
        ->assertHasNoFormErrors();

    expect($page->refresh()->nav_show)->toBeFalse();
});
