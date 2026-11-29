<?php

namespace Tests\Feature;

use App\Filament\Pages\SiteSettings;
use App\Filament\Resources\Assets\AssetResource;
use App\Filament\Resources\PageResource;
use App\Filament\Resources\Redirects\RedirectResource;
use App\Filament\Resources\Users\UserResource;
use App\Models\User;
use BezhanSalleh\FilamentShield\Resources\Roles\RoleResource;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SuperAdminTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel('admin');
    }

    /**
     * super_admin is granted everything through Shield's Gate::before hook, so it works on a
     * fresh database where `shield:generate` has never created any permission rows.
     */
    public function test_super_admin_can_open_every_admin_screen_without_any_permissions(): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::create(['name' => config('filament-shield.super_admin.name')]));
        $this->actingAs($user);

        $this->assertSame(0, $user->getAllPermissions()->count());

        foreach ([
            PageResource::getUrl(),
            AssetResource::getUrl(),
            RedirectResource::getUrl(),
            UserResource::getUrl(),
            RoleResource::getUrl(),
            SiteSettings::getUrl(),
        ] as $url) {
            $this->get($url)->assertOk();
        }
    }

    public function test_users_without_a_role_are_still_denied(): void
    {
        $this->actingAs(User::factory()->create());

        $this->get(RedirectResource::getUrl())->assertForbidden();
        $this->get(SiteSettings::getUrl())->assertForbidden();
    }
}
