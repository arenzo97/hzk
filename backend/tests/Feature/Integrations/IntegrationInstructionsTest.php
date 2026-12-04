<?php

namespace Tests\Feature\Integrations;

use App\Filament\Pages\IntegrationView;
use App\Integrations\IntegrationRegistry;
use App\Integrations\Microsoft\MicrosoftIntegration;
use App\Models\Integration;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class IntegrationInstructionsTest extends TestCase
{
    use RefreshDatabase;

    private const TENANT = '11111111-2222-3333-4444-555555555555';

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel('admin');

        $role = Role::create(['name' => config('filament-shield.super_admin.name')]);
        $user = User::factory()->create();
        $user->assignRole($role);
        $this->actingAs($user);
    }

    /**
     * @param  array<string, string>  $instructions
     * @param  array<string, string>  $hints
     */
    private function fakeDefinition(array $instructions, array $hints = [], ?string $summary = null): void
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

        $this->app->instance(IntegrationRegistry::class, $registry);
    }

    private function storeSetUp(): void
    {
        Integration::for('microsoft')->fill([
            'enabled' => true,
            'credentials' => ['client_id' => 'client-123', 'client_secret' => 'super-secret', 'secret_expires_at' => '2027-06-01'],
            'settings' => ['tenants' => [self::TENANT, '66666666-7777-8888-9999-000000000000'], 'domains' => ['example.com'], 'auto_register' => false],
        ])->save();
    }

    private function setupHtml(): string
    {
        return $this->get('/integrations/microsoft/setup')->assertOk()->getContent();
    }

    public function test_microsoft_provides_instructions_and_hints(): void
    {
        $definition = new MicrosoftIntegration;
        $instructions = $definition->instructions();

        foreach (['register', 'connection', 'access'] as $key) {
            $this->assertArrayHasKey($key, $instructions);
            $this->assertNotSame('', $instructions[$key]);
        }
        $this->assertArrayNotHasKey('new_users', $instructions);
        $this->assertStringContainsString('App registrations → New registration', $instructions['register']);

        $paths = ['credentials.client_id', 'credentials.client_secret', 'credentials.secret_expires_at', 'settings.tenants', 'settings.domains'];
        $this->assertEqualsCanonicalizing($paths, array_keys($definition->fieldHints()));
    }

    public function test_microsoft_access_summary(): void
    {
        $definition = new MicrosoftIntegration;

        $one = (new Integration)->forceFill(['settings' => ['tenants' => [self::TENANT], 'domains' => []]]);
        $this->assertSame('1 tenant · domains: any', $definition->accessSummary($one));

        $two = (new Integration)->forceFill(['settings' => ['tenants' => [self::TENANT, '66666666-7777-8888-9999-000000000000'], 'domains' => ['a.org', 'b.org']]]);
        $this->assertSame('2 tenants · domains: a.org, b.org', $definition->accessSummary($two));
    }

    public function test_wizard_step_one_uses_integration_instructions(): void
    {
        $this->get('/integrations/microsoft/setup')->assertOk()->assertSee('App registrations → New registration');

        $this->fakeDefinition(['register' => 'REGISTER-MARKER-XYZ']);

        $html = $this->setupHtml();
        $this->assertStringContainsString('REGISTER-MARKER-XYZ', $html);
        $this->assertStringNotContainsString('Entra', $html);
    }

    public function test_wizard_step_one_does_not_mention_client_secret_but_credentials_step_does(): void
    {
        $html = $this->setupHtml();

        $start = strpos($html, 'App registrations');
        $end = strpos($html, 'Open your app registration');
        $this->assertNotFalse($start);
        $this->assertNotFalse($end);
        $this->assertGreaterThan($start, $end);

        $stepOne = substr($html, $start, $end - $start);
        $this->assertStringNotContainsStringIgnoringCase('client secret', $stepOne);
        $this->assertStringNotContainsString('Certificates', $stepOne);

        $this->assertStringContainsString('Certificates &amp; secrets', substr($html, $end));
    }

    public function test_wizard_steps_show_where_to_find_this_when_defined(): void
    {
        $this->fakeDefinition([
            'register' => 'R', 'connection' => 'CONN-MARKER', 'access' => 'ACCESS-MARKER',
        ]);

        $html = $this->setupHtml();

        $this->assertStringContainsString('CONN-MARKER', $html);
        $this->assertStringContainsString('ACCESS-MARKER', $html);
        $this->assertSame(2, substr_count($html, 'Where to find this'));

        $this->fakeDefinition(['register' => 'R', 'new_users' => 'NEW-USERS-MARKER']);
        $html = $this->setupHtml();
        $this->assertStringContainsString('NEW-USERS-MARKER', $html);
        $this->assertSame(1, substr_count($html, 'Where to find this'));
    }

    public function test_edit_modals_show_instructions(): void
    {
        $this->storeSetUp();
        $this->fakeDefinition(['connection' => 'CONN-MARKER', 'access' => 'ACCESS-MARKER']);

        $edit = fn (string $section) => TestAction::make('edit')->schemaComponent($section, 'content');

        $page = fn (string $section) => Livewire::test(IntegrationView::class, ['integration' => 'microsoft'])
            ->mountAction($edit($section));

        $page('connection')->assertSchemaComponentExists('instructions', 'mountedActionSchema0');
        $page('access')->assertSchemaComponentExists('instructions', 'mountedActionSchema0');
        $page('newUsers')->assertSchemaComponentDoesNotExist('instructions', 'mountedActionSchema0');
    }

    public function test_field_hints_render_as_helper_text(): void
    {
        $html = $this->setupHtml();

        foreach ([
            'Overview → Application (client) ID',
            'Certificates &amp; secrets → the secret&#039;s Value (shown once)',
            'Certificates &amp; secrets → Expires',
            'Overview → Directory (tenant) ID',
            'Verified domains, e.g. example.org',
        ] as $hint) {
            $this->assertStringContainsString($hint, $html);
        }

        $this->assertStringContainsString('Not set.', $html);
        $this->assertStringContainsString('Directory (tenant) IDs whose accounts may sign in.', $html);
        $this->assertStringContainsString('Only these email domains may sign in.', $html);
    }

    public function test_instructions_markdown_escapes_html(): void
    {
        $this->fakeDefinition(['register' => '**bold** <script>alert(1)</script>']);

        $html = $this->setupHtml();

        $this->assertStringContainsString('<strong>bold</strong>', $html);
        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
    }

    public function test_view_access_summary_comes_from_integration(): void
    {
        $this->storeSetUp();
        $this->fakeDefinition([], [], 'SUMMARY-FROM-DEFINITION');

        Livewire::test(IntegrationView::class, ['integration' => 'microsoft'])
            ->assertSee('SUMMARY-FROM-DEFINITION');
    }
}
