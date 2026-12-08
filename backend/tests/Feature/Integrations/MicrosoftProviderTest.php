<?php

namespace Tests\Feature\Integrations\MicrosoftProviderTest;

use App\Integrations\Microsoft\MicrosoftIntegration;
use App\Integrations\Microsoft\MicrosoftProvider;
use App\Models\Integration;
use Illuminate\Http\Request;
use stdClass;

const TENANT_A = '11111111-1111-1111-1111-111111111111';

const TENANT_B = '22222222-2222-2222-2222-222222222222';

/** A provider whose token exchange, Graph call and id_token validation are stubbed: no HTTP. */
function providerWithClaims(?stdClass $claims): MicrosoftProvider
{
    return new class($claims) extends MicrosoftProvider
    {
        public function __construct(private ?stdClass $stubClaims)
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

        public function getClaims(): ?stdClass
        {
            return $this->stubClaims;
        }
    };
}

it('takes the user\'s tid from the validated id_token claims', function () {
    $user = providerWithClaims((object) ['tid' => TENANT_A])->user();

    expect($user->getRaw()['tid'])->toBe(TENANT_A)
        ->and($user->getId())->toBe('oid-123');
});

it('leaves the user\'s tid null without claims', function () {
    $user = providerWithClaims(null)->user();

    expect($user->getRaw())->toHaveKey('tid', null);
});

it('uses the single tenant as the socialite authority', function () {
    $integration = new Integration([
        'credentials' => ['client_id' => 'client-id', 'client_secret' => 'client-secret'],
        'settings' => ['tenants' => [TENANT_A]],
    ]);

    expect((new MicrosoftIntegration)->socialiteConfig($integration, 'https://app.test/callback'))->toBe([
        'client_id' => 'client-id',
        'client_secret' => 'client-secret',
        'redirect' => 'https://app.test/callback',
        'tenant' => TENANT_A,
    ]);
});

it('uses organizations as the socialite authority for several tenants', function () {
    $integration = new Integration([
        'credentials' => ['client_id' => 'client-id', 'client_secret' => 'client-secret'],
        'settings' => ['tenants' => [TENANT_A, TENANT_B]],
    ]);

    expect((new MicrosoftIntegration)->socialiteConfig($integration, 'https://app.test/callback'))
        ->tenant->toBe('organizations')
        ->client_id->toBe('client-id')
        ->client_secret->toBe('client-secret')
        ->redirect->toBe('https://app.test/callback');
});
