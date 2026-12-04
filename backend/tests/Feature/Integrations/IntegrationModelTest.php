<?php

namespace Tests\Feature\Integrations;

use App\Models\Integration;
use App\Models\SocialiteUser;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Laravel\Socialite\Two\User as OAuthUser;
use Tests\TestCase;

class IntegrationModelTest extends TestCase
{
    use RefreshDatabase;

    public function test_for_returns_unsaved_disabled_integration_when_missing(): void
    {
        $integration = Integration::for('microsoft');

        $this->assertFalse($integration->exists);
        $this->assertFalse($integration->enabled);
        $this->assertSame([], $integration->settings);
        $this->assertSame([], $integration->credentials);
        $this->assertSame(0, Integration::count());
    }

    public function test_credentials_are_encrypted_at_rest(): void
    {
        $integration = Integration::for('microsoft');
        $integration->credentials = ['client_secret' => 's3cret'];
        $integration->save();

        $raw = DB::table('integrations')->value('credentials');

        $this->assertStringNotContainsString('s3cret', $raw);
        $this->assertSame(
            ['client_secret' => 's3cret'],
            Integration::for('microsoft')->credentials,
        );
    }

    public function test_socialite_user_is_keyed_by_tenant_and_object_id(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();

        $link = SocialiteUser::createForProvider(
            'microsoft',
            OAuthUser::fake(['id' => 'oid-1', 'tid' => 'tenant-a']),
            $user,
        );

        $this->assertNull(SocialiteUser::findForProvider(
            'microsoft',
            OAuthUser::fake(['id' => 'oid-1', 'tid' => 'tenant-b']),
        ));

        $found = SocialiteUser::findForProvider(
            'microsoft',
            OAuthUser::fake(['id' => 'oid-1', 'tid' => 'tenant-a']),
        );
        $this->assertTrue($found->is($link));
        $this->assertTrue($found->getUser()->is($user));

        $this->expectException(QueryException::class);
        SocialiteUser::createForProvider(
            'microsoft',
            OAuthUser::fake(['id' => 'oid-1', 'tid' => 'tenant-a']),
            $other,
        );
    }

    public function test_user_without_password_cannot_log_in_with_a_password(): void
    {
        $user = User::factory()->create(['password' => null]);

        $this->assertFalse($user->hasPassword());
        $this->assertFalse(Auth::attempt(['email' => $user->email, 'password' => '']));
        $this->assertFalse(Auth::attempt(['email' => $user->email, 'password' => 'password']));
    }

    public function test_safe_credentials_survive_an_unreadable_payload(): void
    {
        $integration = Integration::for('microsoft');
        $integration->fill(['enabled' => true, 'credentials' => ['client_secret' => 's3cret']])->save();

        $this->assertSame(['client_secret' => 's3cret'], Integration::for('microsoft')->safeCredentials());
        $this->assertSame([], Integration::for('other')->safeCredentials());

        DB::table('integrations')->update(['credentials' => 'not-decryptable']);

        $this->assertSame([], Integration::for('microsoft')->safeCredentials());
    }
}
