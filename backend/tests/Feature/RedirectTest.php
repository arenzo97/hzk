<?php

namespace Tests\Feature;

use App\Filament\Resources\Redirects\Pages\CreateRedirect;
use App\Models\Page;
use App\Models\Redirect;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class RedirectTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create();
        $role = Role::create(['name' => 'editor']);
        foreach (['ViewAny', 'View', 'Create', 'Update', 'Delete'] as $action) {
            $role->givePermissionTo(Permission::create(['name' => "{$action}:Redirect"]));
        }
        $this->admin->assignRole($role);
        $this->actingAs($this->admin);

        Filament::setCurrentPanel('admin');
    }

    public function test_source_path_is_normalised_and_creator_recorded(): void
    {
        $redirect = Redirect::create([
            'source_path' => ' Connect/ ',
            'destination_url' => 'https://example.com',
        ]);

        $this->assertSame('/connect', $redirect->source_path);
        $this->assertSame($this->admin->id, $redirect->created_by);
        $this->assertSame(302, $redirect->fresh()->status_code);
    }

    public function test_resolve_returns_active_redirect_and_counts_hit(): void
    {
        Redirect::create(['source_path' => '/connect', 'destination_url' => 'https://example.com', 'status_code' => 301]);

        $this->getJson('/api/redirects/resolve?path=/Connect/')
            ->assertOk()
            ->assertExactJson(['destination_url' => 'https://example.com', 'status_code' => 301]);

        $this->assertSame(1, Redirect::first()->hits);
        $this->assertNotNull(Redirect::first()->last_hit_at);
    }

    public function test_resolve_ignores_inactive_and_unknown_paths(): void
    {
        Redirect::create(['source_path' => '/off', 'destination_url' => 'https://example.com', 'is_active' => false]);

        $this->getJson('/api/redirects/resolve?path=/off')->assertNotFound();
        $this->getJson('/api/redirects/resolve?path=/missing')->assertNotFound();
        $this->getJson('/api/redirects/resolve')->assertUnprocessable();
    }

    public function test_admin_can_create_redirect(): void
    {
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
    }

    #[DataProvider('invalidSourcePaths')]
    public function test_form_rejects_invalid_source_paths(string $path): void
    {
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
    }

    public static function invalidSourcePaths(): array
    {
        return [
            'homepage' => ['/'],
            'reserved admin' => ['/admin/users'],
            'reserved api' => ['/api'],
            'reserved documents' => ['/documents/x'],
            'duplicate' => ['/Taken/'],
            'clashes with page' => ['/about'],
            'bad characters' => ['/hello world'],
        ];
    }

    #[DataProvider('invalidDestinations')]
    public function test_form_rejects_invalid_destinations(string $url): void
    {
        Livewire::test(CreateRedirect::class)
            ->fillForm([
                'source_path' => '/connect',
                'destination_url' => $url,
                'status_code' => 302,
            ])
            ->call('create')
            ->assertHasFormErrors(['destination_url']);
    }

    public static function invalidDestinations(): array
    {
        return [
            'javascript scheme' => ['javascript:alert(1)'],
            'protocol relative' => ['//evil.example.com'],
            'bare word' => ['example'],
        ];
    }
}
