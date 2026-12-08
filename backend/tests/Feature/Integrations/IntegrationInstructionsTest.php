<?php

namespace Tests\Feature\Integrations\IntegrationInstructionsTest;

use App\Filament\Pages\IntegrationView;
use App\Integrations\IntegrationRegistry;
use App\Integrations\Microsoft\MicrosoftIntegration;
use App\Models\Integration;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

const TENANT = '11111111-2222-3333-4444-555555555555';

const OTHER_TENANT = '66666666-7777-8888-9999-000000000000';

beforeEach(function () {
    Filament::setCurrentPanel('admin');

    $role = Role::create(['name' => config('filament-shield.super_admin.name')]);
    $user = User::factory()->create();
    $user->assignRole($role);
    $this->actingAs($user);
});

/**
 * @param  array<string, string>  $instructions
 * @param  array<string, string>  $hints
 */
function fakeDefinition(array $instructions, array $hints = [], ?string $summary = null): void
{
    $definition = new class($instructions, $hints, $summary) extends MicrosoftIntegration
    {
        public function __construct(private array $texts, private array $hintMap, private ?string $summary) {}

        public function instructions(): array
        {
            return $this->texts;
        }

        public function fieldHints(): array
        {
            return $this->hintMap;
        }

        public function accessSummary(Integration $integration): string
        {
            return $this->summary ?? parent::accessSummary($integration);
        }
    };

    $registry = new class($definition) extends IntegrationRegistry
    {
        public function __construct(private MicrosoftIntegration $fake) {}

        public function signIn(): array
        {
            return ['microsoft' => $this->fake];
        }
    };

    app()->instance(IntegrationRegistry::class, $registry);
}

function storeSetUp(): void
{
    Integration::for('microsoft')->fill([
        'enabled' => true,
        'credentials' => ['client_id' => 'client-123', 'client_secret' => 'super-secret', 'secret_expires_at' => '2027-06-01'],
        'settings' => ['tenants' => [TENANT, OTHER_TENANT], 'domains' => ['example.com'], 'auto_register' => false],
    ])->save();
}

function setupHtml(): string
{
    return test()->get('/integrations/microsoft/setup')->assertOk()->getContent();
}

it('gives microsoft instructions and field hints', function () {
    $definition = new MicrosoftIntegration;
    $instructions = $definition->instructions();

    foreach (['register', 'connection', 'access'] as $key) {
        expect($instructions)->toHaveKey($key)
            ->and($instructions[$key])->not->toBe('');
    }
    expect($instructions)->not->toHaveKey('new_users')
        ->and($instructions['register'])->toContain('App registrations → New registration')
        ->and(array_keys($definition->fieldHints()))->toEqualCanonicalizing([
            'credentials.client_id',
            'credentials.client_secret',
            'credentials.secret_expires_at',
            'settings.tenants',
            'settings.domains',
        ]);
});

it('summarises microsoft access', function () {
    $definition = new MicrosoftIntegration;

    $one = (new Integration)->forceFill(['settings' => ['tenants' => [TENANT], 'domains' => []]]);
    $two = (new Integration)->forceFill(['settings' => ['tenants' => [TENANT, OTHER_TENANT], 'domains' => ['a.org', 'b.org']]]);

    expect($definition->accessSummary($one))->toBe('1 tenant · domains: any')
        ->and($definition->accessSummary($two))->toBe('2 tenants · domains: a.org, b.org');
});

describe('setup wizard', function () {
    it('uses the integration\'s instructions in step one', function () {
        $this->get('/integrations/microsoft/setup')->assertOk()->assertSee('App registrations → New registration');

        fakeDefinition(['register' => 'REGISTER-MARKER-XYZ']);

        expect(setupHtml())->toContain('REGISTER-MARKER-XYZ')
            ->not->toContain('Entra');
    });

    it('leaves the client secret out of step one but mentions it in the credentials step', function () {
        $html = setupHtml();

        $start = strpos($html, 'App registrations');
        $end = strpos($html, 'Open your app registration');
        expect($start)->not->toBeFalse()
            ->and($end)->not->toBeFalse()
            ->toBeGreaterThan($start);

        $stepOne = substr($html, $start, $end - $start);
        expect(mb_strtolower($stepOne))->not->toContain('client secret')
            ->and($stepOne)->not->toContain('Certificates')
            ->and(substr($html, $end))->toContain('Certificates &amp; secrets');
    });

    it('shows "where to find this" on steps that define it', function () {
        fakeDefinition(['register' => 'R', 'connection' => 'CONN-MARKER', 'access' => 'ACCESS-MARKER']);

        $html = setupHtml();

        expect($html)->toContain('CONN-MARKER')
            ->toContain('ACCESS-MARKER')
            ->and(substr_count($html, 'Where to find this'))->toBe(2);

        fakeDefinition(['register' => 'R', 'new_users' => 'NEW-USERS-MARKER']);
        $html = setupHtml();

        expect($html)->toContain('NEW-USERS-MARKER')
            ->and(substr_count($html, 'Where to find this'))->toBe(1);
    });

    it('renders field hints as helper text', function () {
        $html = setupHtml();

        expect($html)
            ->toContain('Overview → Application (client) ID')
            ->toContain('Certificates &amp; secrets → the secret&#039;s Value (shown once)')
            ->toContain('Certificates &amp; secrets → Expires')
            ->toContain('Overview → Directory (tenant) ID')
            ->toContain('Verified domains, e.g. example.org')
            ->toContain('Not set.')
            ->toContain('Directory (tenant) IDs whose accounts may sign in.')
            ->toContain('Only these email domains may sign in.');
    });

    it('escapes html in instruction markdown', function () {
        fakeDefinition(['register' => '**bold** <script>alert(1)</script>']);

        expect(setupHtml())->toContain('<strong>bold</strong>')
            ->not->toContain('<script>alert(1)</script>')
            ->toContain('&lt;script&gt;alert(1)&lt;/script&gt;');
    });
});

it('shows instructions in the edit modals', function () {
    storeSetUp();
    fakeDefinition(['connection' => 'CONN-MARKER', 'access' => 'ACCESS-MARKER']);

    $page = fn (string $section) => Livewire::test(IntegrationView::class, ['integration' => 'microsoft'])
        ->mountAction(TestAction::make('edit')->schemaComponent($section, 'content'));

    $page('connection')->assertSchemaComponentExists('instructions', 'mountedActionSchema0');
    $page('access')->assertSchemaComponentExists('instructions', 'mountedActionSchema0');
    $page('newUsers')->assertSchemaComponentDoesNotExist('instructions', 'mountedActionSchema0');
});

it('takes the access summary on the view page from the integration', function () {
    storeSetUp();
    fakeDefinition([], [], 'SUMMARY-FROM-DEFINITION');

    Livewire::test(IntegrationView::class, ['integration' => 'microsoft'])
        ->assertSee('SUMMARY-FROM-DEFINITION');
});
