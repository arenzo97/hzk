<?php

namespace Tests\Feature\Integrations;

use App\Integrations\Microsoft\MicrosoftIntegration;
use App\Integrations\Microsoft\MicrosoftProvider;
use App\Models\Integration;
use Illuminate\Http\Request;
use Tests\TestCase;

class MicrosoftProviderTest extends TestCase
{
    private const TENANT_A = '11111111-1111-1111-1111-111111111111';

    private const TENANT_B = '22222222-2222-2222-2222-222222222222';

    /** A provider whose token exchange, Graph call and id_token validation are stubbed: no HTTP. */
    private function providerWithClaims(?\stdClass $claims): MicrosoftProvider
    {
        return new class($claims) extends MicrosoftProvider
        {
            public function __construct(private ?\stdClass $stubClaims)
            {
                parent::__construct(Request::create('/callback'), 'client-id', 'client-secret', 'https://app.test/callback');
            }

            protected function hasInvalidState()
            {
                return false;
            }

            public function getAccessTokenResponse($code)
            {
                return ['access_token' => 'access-token'];
            }

            protected function getUserByToken($token)
            {
                return [
                    'id' => 'oid-123',
                    'displayName' => 'Jane Doe',
                    'userPrincipalName' => 'jane@example.org',
                    'tid' => 'from-graph-must-be-ignored',
                ];
            }

            public function getClaims(): ?\stdClass
            {
                return $this->stubClaims;
            }
        };
    }

    public function test_user_takes_tid_from_validated_id_token_claims(): void
    {
        $user = $this->providerWithClaims((object) ['tid' => self::TENANT_A])->user();

        $this->assertSame(self::TENANT_A, $user->getRaw()['tid']);
        $this->assertSame('oid-123', $user->getId());
    }

    public function test_user_tid_is_null_without_claims(): void
    {
        $user = $this->providerWithClaims(null)->user();

        $this->assertArrayHasKey('tid', $user->getRaw());
        $this->assertNull($user->getRaw()['tid']);
    }

    public function test_socialite_config_uses_the_single_tenant_as_authority(): void
    {
        $integration = new Integration([
            'credentials' => ['client_id' => 'client-id', 'client_secret' => 'client-secret'],
            'settings' => ['tenants' => [self::TENANT_A]],
        ]);

        $this->assertSame([
            'client_id' => 'client-id',
            'client_secret' => 'client-secret',
            'redirect' => 'https://app.test/callback',
            'tenant' => self::TENANT_A,
        ], (new MicrosoftIntegration)->socialiteConfig($integration, 'https://app.test/callback'));
    }

    public function test_socialite_config_uses_organizations_for_several_tenants(): void
    {
        $integration = new Integration([
            'credentials' => ['client_id' => 'client-id', 'client_secret' => 'client-secret'],
            'settings' => ['tenants' => [self::TENANT_A, self::TENANT_B]],
        ]);

        $config = (new MicrosoftIntegration)->socialiteConfig($integration, 'https://app.test/callback');

        $this->assertSame('organizations', $config['tenant']);
        $this->assertSame('client-id', $config['client_id']);
        $this->assertSame('client-secret', $config['client_secret']);
        $this->assertSame('https://app.test/callback', $config['redirect']);
    }
}
