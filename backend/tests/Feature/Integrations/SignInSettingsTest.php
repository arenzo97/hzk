<?php

namespace Tests\Feature\Integrations;

use App\Integrations\SignIn\SignInSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SignInSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_default_role_is_never_the_super_admin(): void
    {
        $super = Role::create(['name' => config('filament-shield.super_admin.name'), 'guard_name' => 'web']);
        $viewer = Role::create(['name' => 'viewer', 'guard_name' => 'web']);

        $this->assertNull((new SignInSettings([], true, $super->id))->defaultRole());
        $this->assertTrue((new SignInSettings([], true, $viewer->id))->defaultRole()->is($viewer));
    }
}
