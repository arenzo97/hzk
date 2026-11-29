<?php

namespace Tests\Feature;

use App\Filament\Resources\Users\Pages\CreateUser;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Filament\Resources\Users\UserResource;
use App\Models\User;
use Filament\Actions\DeleteBulkAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class UserManagementTest extends TestCase
{
    use RefreshDatabase;

    protected Role $superAdminRole;

    protected Role $editorRole;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel('admin');

        $this->superAdminRole = Role::create(['name' => config('filament-shield.super_admin.name')]);
        $this->editorRole = Role::create(['name' => 'editor']);
    }

    protected function userManager(): User
    {
        $user = User::factory()->create();
        $role = Role::create(['name' => 'user-manager']);
        foreach (['ViewAny', 'View', 'Create', 'Update', 'Delete', 'DeleteAny'] as $action) {
            $role->givePermissionTo(Permission::create(['name' => "{$action}:User"]));
        }
        $user->assignRole($role);

        return $user;
    }

    protected function superAdmin(): User
    {
        return User::factory()->create()->assignRole($this->superAdminRole);
    }

    public function test_users_without_user_permissions_cannot_manage_users(): void
    {
        $someone = User::factory()->create();
        $this->actingAs(User::factory()->create()->assignRole($this->editorRole));

        $this->get(UserResource::getUrl())->assertForbidden();
        $this->get(UserResource::getUrl('create'))->assertForbidden();
        $this->get(UserResource::getUrl('edit', ['record' => $someone]))->assertForbidden();
    }

    public function test_user_manager_can_list_create_and_edit_ordinary_users(): void
    {
        $someone = User::factory()->create();
        $this->actingAs($this->userManager());

        $this->get(UserResource::getUrl())->assertOk();
        $this->get(UserResource::getUrl('create'))->assertOk();
        $this->get(UserResource::getUrl('edit', ['record' => $someone]))->assertOk();
    }

    public function test_user_manager_cannot_edit_or_delete_a_super_admin(): void
    {
        $boss = $this->superAdmin();
        $this->actingAs($this->userManager());

        $this->get(UserResource::getUrl('edit', ['record' => $boss]))->assertForbidden();
        $this->assertFalse(auth()->user()->can('delete', $boss));
    }

    public function test_user_manager_cannot_grant_the_super_admin_role(): void
    {
        $this->actingAs($this->userManager());

        Livewire::test(CreateUser::class)
            ->fillForm([
                'first_name' => 'Sneaky',
                'last_name' => 'Editor',
                'email' => 'sneaky@example.com',
                'password' => 'password-123',
                'roles' => [$this->superAdminRole->id],
            ])
            ->call('create');

        $created = User::where('email', 'sneaky@example.com')->first();
        $this->assertFalse($created?->hasRole($this->superAdminRole) ?? false);
    }

    public function test_user_manager_can_still_grant_other_roles(): void
    {
        $this->actingAs($this->userManager());

        Livewire::test(CreateUser::class)
            ->fillForm([
                'first_name' => 'New',
                'last_name' => 'Editor',
                'email' => 'new@example.com',
                'password' => 'password-123',
                'roles' => [$this->editorRole->id],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertTrue(User::where('email', 'new@example.com')->first()->hasRole($this->editorRole));
    }

    public function test_super_admin_can_grant_the_super_admin_role_and_edit_super_admins(): void
    {
        $other = $this->superAdmin();
        $this->actingAs($this->superAdmin());

        $this->get(UserResource::getUrl('edit', ['record' => $other]))->assertOk();

        Livewire::test(CreateUser::class)
            ->fillForm([
                'first_name' => 'Second',
                'last_name' => 'Admin',
                'email' => 'second@example.com',
                'password' => 'password-123',
                'roles' => [$this->superAdminRole->id],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertTrue(User::where('email', 'second@example.com')->first()->hasRole($this->superAdminRole));
    }

    public function test_bulk_delete_by_user_manager_skips_super_admins(): void
    {
        $boss = $this->superAdmin();
        $ordinary = User::factory()->create();
        $this->actingAs($this->userManager());

        Livewire::test(ListUsers::class)
            ->callTableBulkAction(DeleteBulkAction::class, [$boss, $ordinary]);

        $this->assertModelExists($boss);
        $this->assertModelMissing($ordinary);
    }
}
