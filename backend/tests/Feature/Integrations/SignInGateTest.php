<?php

namespace Tests\Feature\Integrations;

use App\Integrations\SignIn\SignInDecision;
use App\Integrations\SignIn\SignInGate;
use App\Models\Integration;
use App\Models\User;
use App\Support\RoleCapabilities;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Laravel\Socialite\Two\User as OAuthUser;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SignInGateTest extends TestCase
{
    use RefreshDatabase;

    private const TENANT = '11111111-1111-1111-1111-111111111111';

    protected function setUp(): void
    {
        parent::setUp();

        Integration::for('microsoft')->fill([
            'enabled' => true,
            'credentials' => ['client_id' => 'id', 'client_secret' => 'secret'],
            'settings' => ['tenants' => [self::TENANT], 'domains' => ['example.org']],
        ])->save();
    }

    private function oauthUser(array $overrides = []): OAuthUser
    {
        return OAuthUser::fake(array_merge([
            'id' => 'oid-123',
            'email' => 'jane@example.org',
            'tid' => self::TENANT,
            'token' => 'super-secret-token',
        ], $overrides));
    }

    private function check(OAuthUser $user, string $key = 'microsoft'): SignInDecision
    {
        return app(SignInGate::class)->check($key, $user);
    }

    public function test_allows_user_from_allowed_tenant_and_domain(): void
    {
        $this->assertSame(SignInDecision::Allowed, $this->check($this->oauthUser()));
    }

    public function test_rejects_wrong_tenant_even_when_email_matches_existing_admin(): void
    {
        User::factory()->create(['email' => 'admin@example.org']);

        $decision = $this->check($this->oauthUser([
            'email' => 'admin@example.org',
            'tid' => '99999999-9999-9999-9999-999999999999',
        ]));

        $this->assertSame(SignInDecision::IdentityRejected, $decision);
    }

    public function test_rejects_missing_tid(): void
    {
        $this->assertSame(SignInDecision::IdentityRejected, $this->check($this->oauthUser(['tid' => null])));
    }

    public function test_rejects_consumer_tenant(): void
    {
        $decision = $this->check($this->oauthUser(['tid' => '9188040d-6c67-4c5b-b112-36a304b66dad']));

        $this->assertSame(SignInDecision::IdentityRejected, $decision);
    }

    public function test_rejects_consumer_tenant_even_when_allow_listed(): void
    {
        $consumer = '9188040d-6c67-4c5b-b112-36a304b66dad';
        $integration = Integration::for('microsoft');
        $integration->settings = ['tenants' => [self::TENANT, $consumer], 'domains' => ['example.org']];
        $integration->save();

        $this->assertSame(SignInDecision::IdentityRejected, $this->check($this->oauthUser(['tid' => strtoupper($consumer)])));
    }

    public function test_rejects_non_string_tid(): void
    {
        $this->assertSame(SignInDecision::IdentityRejected, $this->check($this->oauthUser(['tid' => [self::TENANT]])));
    }

    public function test_rejects_wrong_domain(): void
    {
        $decision = $this->check($this->oauthUser(['email' => 'jane@other.com']));

        $this->assertSame(SignInDecision::DomainRejected, $decision);
    }

    public function test_domain_match_is_case_insensitive(): void
    {
        $integration = Integration::for('microsoft');
        $integration->settings = ['tenants' => [self::TENANT], 'domains' => ['Example.org']];
        $integration->save();

        $this->assertSame(SignInDecision::Allowed, $this->check($this->oauthUser(['email' => 'Jane@Example.ORG'])));
    }

    public function test_disabled_or_unknown_integration_is_refused(): void
    {
        $this->assertSame(SignInDecision::Disabled, $this->check($this->oauthUser(), 'unknown'));

        $integration = Integration::for('microsoft');
        $integration->enabled = false;
        $integration->save();

        $this->assertSame(SignInDecision::Disabled, $this->check($this->oauthUser()));
    }

    public function test_refusal_is_logged_without_token(): void
    {
        Log::spy();

        $this->check($this->oauthUser(['tid' => null]));

        Log::shouldHaveReceived('warning')
            ->withArgs(fn ($message, $context) => $message === 'sign-in refused' && ! array_key_exists('token', $context))
            ->once();
    }

    public function test_role_can_edit(): void
    {
        $editor = Role::create(['name' => 'editor', 'guard_name' => 'web']);
        $editor->givePermissionTo(Permission::create(['name' => 'Update:Page', 'guard_name' => 'web']));

        $viewer = Role::create(['name' => 'viewer', 'guard_name' => 'web']);
        $viewer->givePermissionTo(
            Permission::create(['name' => 'View:Page', 'guard_name' => 'web']),
            Permission::create(['name' => 'ViewAny:Page', 'guard_name' => 'web']),
        );

        $creator = Role::create(['name' => 'creator', 'guard_name' => 'web']);
        $creator->givePermissionTo(Permission::create(['name' => 'Create:Page', 'guard_name' => 'web']));

        $deleter = Role::create(['name' => 'deleter', 'guard_name' => 'web']);
        $deleter->givePermissionTo(Permission::create(['name' => 'Delete:Page', 'guard_name' => 'web']));

        $this->assertTrue(RoleCapabilities::canEdit($editor));
        $this->assertTrue(RoleCapabilities::canEdit($creator));
        $this->assertTrue(RoleCapabilities::canEdit($deleter));
        $this->assertFalse(RoleCapabilities::canEdit($viewer));
        $this->assertFalse(RoleCapabilities::canEdit(null));
    }
}
