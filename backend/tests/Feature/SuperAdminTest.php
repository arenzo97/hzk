<?php

namespace Tests\Feature\SuperAdminTest;

use App\Filament\Pages\SiteSettings;
use App\Filament\Resources\Assets\AssetResource;
use App\Filament\Resources\PageResource;
use App\Filament\Resources\Redirects\RedirectResource;
use App\Filament\Resources\Users\UserResource;
use App\Models\User;
use BezhanSalleh\FilamentShield\Resources\Roles\RoleResource;
use Filament\Facades\Filament;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    Filament::setCurrentPanel('admin');
});

/**
 * super_admin is granted everything through Shield's Gate::before hook, so it works on a
 * fresh database where `shield:generate` has never created any permission rows.
 */
it('lets the super admin open every admin screen without any permissions', function () {
    $user = User::factory()->create();
    $user->assignRole(Role::create(['name' => config('filament-shield.super_admin.name')]));
    $this->actingAs($user);

    expect($user->getAllPermissions())->toHaveCount(0);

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
});

it('refuses users without a role at the admin panel itself', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    expect($user->canAccessPanel(Filament::getPanel('admin')))->toBeFalse();
    $this->get(RedirectResource::getUrl())->assertForbidden();
    $this->get(SiteSettings::getUrl())->assertForbidden();
});
