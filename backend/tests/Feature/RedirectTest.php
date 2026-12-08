<?php

namespace Tests\Feature\RedirectTest;

use App\Filament\Resources\Redirects\Pages\CreateRedirect;
use App\Models\Page;
use App\Models\Redirect;
use App\Models\User;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    $this->admin = User::factory()->create();
    $role = Role::create(['name' => 'editor']);
    foreach (['ViewAny', 'View', 'Create', 'Update', 'Delete'] as $action) {
        $role->givePermissionTo(Permission::create(['name' => "{$action}:Redirect"]));
    }
    $this->admin->assignRole($role);
    $this->actingAs($this->admin);

    Filament::setCurrentPanel('admin');
});

it('normalises the source path and records the creator', function () {
    $redirect = Redirect::create([
        'source_path' => ' Connect/ ',
        'destination_url' => 'https://example.com',
    ]);

    expect($redirect->source_path)->toBe('/connect')
        ->and($redirect->created_by)->toBe($this->admin->id)
        ->and($redirect->fresh()->status_code)->toBe(302);
});

it('resolves an active redirect and counts the hit', function () {
    Redirect::create(['source_path' => '/connect', 'destination_url' => 'https://example.com', 'status_code' => 301]);

    $this->getJson('/api/redirects/resolve?path=/Connect/')
        ->assertOk()
        ->assertExactJson(['destination_url' => 'https://example.com', 'status_code' => 301]);

    expect(Redirect::first()->hits)->toBe(1)
        ->and(Redirect::first()->last_hit_at)->not->toBeNull();
});

it('does not resolve inactive or unknown paths', function () {
    Redirect::create(['source_path' => '/off', 'destination_url' => 'https://example.com', 'is_active' => false]);

    $this->getJson('/api/redirects/resolve?path=/off')->assertNotFound();
    $this->getJson('/api/redirects/resolve?path=/missing')->assertNotFound();
    $this->getJson('/api/redirects/resolve')->assertUnprocessable();
});

it('lets an admin create a redirect', function () {
    Livewire::test(CreateRedirect::class)
        ->fillForm([
            'source_path' => 'Youth/Signup',
            'destination_url' => 'https://example.com/form',
            'status_code' => 302,
            'is_active' => true,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $this->assertDatabaseHas('redirects', ['source_path' => '/youth/signup']);
});

it('rejects an invalid source path', function (string $path) {
    Redirect::create(['source_path' => '/taken', 'destination_url' => 'https://example.com']);
    Page::create(['title' => 'About', 'slug' => 'about', 'type' => 'basic', 'content' => '', 'user_id' => $this->admin->id]);

    Livewire::test(CreateRedirect::class)
        ->fillForm([
            'source_path' => $path,
            'destination_url' => 'https://example.com',
            'status_code' => 302,
        ])
        ->call('create')
        ->assertHasFormErrors(['source_path']);
})->with([
    'homepage' => ['/'],
    'reserved admin' => ['/admin/users'],
    'reserved api' => ['/api'],
    'reserved documents' => ['/documents/x'],
    'duplicate' => ['/Taken/'],
    'clashes with page' => ['/about'],
    'bad characters' => ['/hello world'],
]);

it('rejects an invalid destination', function (string $url) {
    Livewire::test(CreateRedirect::class)
        ->fillForm([
            'source_path' => '/connect',
            'destination_url' => $url,
            'status_code' => 302,
        ])
        ->call('create')
        ->assertHasFormErrors(['destination_url']);
})->with([
    'javascript scheme' => ['javascript:alert(1)'],
    'protocol relative' => ['//evil.example.com'],
    'bare word' => ['example'],
]);
