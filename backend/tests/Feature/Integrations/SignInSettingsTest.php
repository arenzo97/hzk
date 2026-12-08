<?php

namespace Tests\Feature\Integrations\SignInSettingsTest;

use App\Integrations\SignIn\SignInSettings;
use Spatie\Permission\Models\Role;

it('never uses the super admin as the default role', function () {
    $super = Role::create(['name' => config('filament-shield.super_admin.name'), 'guard_name' => 'web']);
    $viewer = Role::create(['name' => 'viewer', 'guard_name' => 'web']);

    expect((new SignInSettings([], true, $super->id))->defaultRole())->toBeNull()
        ->and((new SignInSettings([], true, $viewer->id))->defaultRole()->is($viewer))->toBeTrue();
});
