<?php

namespace Tests\Feature\ReservedPageSlugTest;

use App\Filament\Resources\PageResource\Pages\CreatePage;
use App\Models\User;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    $user = User::factory()->create();
    $role = Role::create(['name' => 'editor']);
    foreach (['ViewAny', 'View', 'Create'] as $action) {
        $role->givePermissionTo(Permission::create(['name' => "{$action}:Page"]));
    }
    $user->assignRole($role);
    $this->actingAs($user);

    Filament::setCurrentPanel('admin');
});

it('rejects a top-level slug reserved for files', function (string $slug) {
    Livewire::test(CreatePage::class)
        ->fillForm(['title' => 'Files', 'slug' => $slug])
        ->call('create')
        ->assertHasFormErrors(['slug']);
})->with(['documents', 'Documents']);

it('accepts other slugs', function () {
    Livewire::test(CreatePage::class)
        ->fillForm(['title' => 'About', 'slug' => 'about'])
        ->call('create')
        ->assertHasNoFormErrors(['slug']);
});
