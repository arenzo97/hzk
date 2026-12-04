<?php

namespace Tests\Feature\Integrations;

use App\Filament\Pages\Auth\EditProfile;
use App\Models\Integration;
use App\Models\SocialiteUser;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as OAuthUser;
use Livewire\Livewire;
use Tests\TestCase;

class ProfileLinkingTest extends TestCase
{
    use RefreshDatabase;

    private const TENANT = '11111111-1111-1111-1111-111111111111';

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel('admin');

        Integration::for('microsoft')->fill([
            'enabled' => true,
            'credentials' => ['client_id' => 'client-id', 'client_secret' => 'client-secret'],
            'settings' => [
                'tenants' => [self::TENANT],
                'domains' => ['example.org'],
                'auto_register' => false,
            ],
        ])->save();
    }

    private function fakeMicrosoftUser(array $overrides = []): void
    {
        Socialite::fake('microsoft', OAuthUser::fake(array_merge([
            'id' => 'oid-123',
            'name' => 'Jane Doe',
            'email' => 'jane@example.org',
            'tid' => self::TENANT,
        ], $overrides)));
    }

    private function linkCallback(): \Illuminate\Testing\TestResponse
    {
        return $this->get('/admin/integrations/microsoft/link/callback');
    }

    private function linkFor(User $user, string $oid = 'oid-123'): SocialiteUser
    {
        return SocialiteUser::create([
            'user_id' => $user->id,
            'provider' => 'microsoft',
            'provider_id' => $oid,
            'tenant_id' => self::TENANT,
        ]);
    }

    public function test_profile_saves_first_and_last_name(): void
    {
        $user = User::factory()->create(['first_name' => 'Old', 'last_name' => 'Name']);
        $this->actingAs($user);

        Livewire::test(EditProfile::class)
            ->fillForm(['first_name' => 'New', 'last_name' => 'Person'])
            ->call('save')
            ->assertHasNoFormErrors();

        $user->refresh();
        $this->assertSame('New', $user->first_name);
        $this->assertSame('Person', $user->last_name);
    }

    public function test_sso_only_user_sets_password_without_current_password_and_stays_logged_in(): void
    {
        $user = User::factory()->create(['password' => null]);
        $this->actingAs($user);

        Livewire::test(EditProfile::class)
            ->assertFormFieldHidden('currentPassword')
            ->fillForm(['password' => 'a-new-Password-123', 'passwordConfirmation' => 'a-new-Password-123'])
            ->assertFormFieldHidden('currentPassword')
            ->call('save')
            ->assertHasNoFormErrors();

        $user->refresh();
        $this->assertTrue($user->hasPassword());
        $this->assertTrue(Hash::check('a-new-Password-123', $user->password));

        $this->get('/admin')->assertOk();
        $this->assertAuthenticatedAs($user);
    }

    public function test_link_callback_links_current_user_even_if_email_differs(): void
    {
        $user = User::factory()->create(['email' => 'someone@elsewhere.test']);
        $this->fakeMicrosoftUser();

        $this->actingAs($user);
        $this->linkCallback()->assertRedirect(EditProfile::getUrl());

        $link = SocialiteUser::sole();
        $this->assertSame($user->id, $link->user_id);
        $this->assertSame('oid-123', $link->provider_id);
        $this->assertSame(self::TENANT, $link->tenant_id);
        Notification::assertNotified('Microsoft account linked.');
        $this->assertAuthenticatedAs($user);
    }

    public function test_link_callback_refuses_account_linked_to_another_user(): void
    {
        $other = User::factory()->create();
        $otherLink = $this->linkFor($other);
        $user = User::factory()->create();
        $this->fakeMicrosoftUser();

        $this->actingAs($user);
        $this->linkCallback()->assertRedirect(EditProfile::getUrl());

        $this->assertSame(1, SocialiteUser::count());
        $this->assertSame($other->id, $otherLink->fresh()->user_id);
        Notification::assertNotified('That Microsoft account is already linked to another user.');
        $this->assertAuthenticatedAs($user);
    }

    public function test_link_callback_refuses_wrong_tenant(): void
    {
        $user = User::factory()->create();
        $this->fakeMicrosoftUser(['tid' => '99999999-9999-9999-9999-999999999999']);

        $this->actingAs($user);
        $this->linkCallback()->assertRedirect(EditProfile::getUrl());

        $this->assertSame(0, SocialiteUser::count());
        Notification::assertNotified('That Microsoft account can’t be linked here.');
        $this->assertAuthenticatedAs($user);
    }

    public function test_link_callback_for_own_account_does_not_duplicate(): void
    {
        $user = User::factory()->create();
        $this->linkFor($user);
        $this->fakeMicrosoftUser();

        $this->actingAs($user);
        $this->linkCallback()->assertRedirect(EditProfile::getUrl());

        $this->assertSame(1, SocialiteUser::count());
        Notification::assertNotified('That Microsoft account is already linked to you.');
    }

    public function test_link_redirects_signed_in_user_to_provider(): void
    {
        $this->fakeMicrosoftUser();
        $this->actingAs(User::factory()->create());

        $this->get('/admin/integrations/microsoft/link')->assertRedirect('https://socialite.fake/microsoft/authorize');
    }

    public function test_link_callback_without_state_returns_to_profile(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $this->get('/admin/integrations/microsoft/link/callback?code=forged-code')
            ->assertRedirect(EditProfile::getUrl());

        $this->assertSame(0, SocialiteUser::count());
        Notification::assertNotified('Couldn’t link that Microsoft account. Please try again.');
        $this->assertAuthenticatedAs($user);
    }

    public function test_link_callback_when_user_cancels_returns_to_profile(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $this->get('/admin/integrations/microsoft/link/callback?error=access_denied&error_description=cancelled')
            ->assertRedirect(EditProfile::getUrl());

        $this->assertSame(0, SocialiteUser::count());
        Notification::assertNotified('Couldn’t link that Microsoft account. Please try again.');
        $this->assertAuthenticatedAs($user);
    }

    public function test_link_routes_404_when_disabled(): void
    {
        $this->fakeMicrosoftUser();
        Integration::for('microsoft')->fill(['enabled' => false])->save();

        $this->actingAs(User::factory()->create());

        $this->get('/admin/integrations/microsoft/link')->assertNotFound();
        $this->linkCallback()->assertNotFound();
        $this->get('/admin/integrations/unknown/link')->assertNotFound();
        $this->assertSame(0, SocialiteUser::count());
    }

    public function test_link_routes_require_login(): void
    {
        $this->fakeMicrosoftUser();

        $this->get('/admin/integrations/microsoft/link')->assertRedirect('/admin/login');
        $this->linkCallback()->assertRedirect('/admin/login');
        $this->assertSame(0, SocialiteUser::count());
        $this->assertGuest();
    }

    public function test_unlink_hidden_for_user_without_password(): void
    {
        $user = User::factory()->create(['password' => null]);
        $this->linkFor($user);
        $this->actingAs($user);

        Livewire::test(EditProfile::class)
            ->assertSee('Set a password before you can unlink it.')
            ->assertActionDoesNotExist(TestAction::make('unlink_microsoft')->schemaComponent(true, 'content'))
            ->assertActionDoesNotExist(TestAction::make('link_microsoft')->schemaComponent(true, 'content'));

        $this->assertSame(1, SocialiteUser::count());
    }

    public function test_unlink_removes_link(): void
    {
        $user = User::factory()->create();
        $this->linkFor($user);
        $other = User::factory()->create();
        $this->linkFor($other, 'oid-other');
        $this->actingAs($user);

        Livewire::test(EditProfile::class)
            ->assertActionVisible(TestAction::make('unlink_microsoft')->schemaComponent(true, 'content'))
            ->callAction(TestAction::make('unlink_microsoft')->schemaComponent(true, 'content'))
            ->assertActionVisible(TestAction::make('link_microsoft')->schemaComponent(true, 'content'));

        $this->assertSame(0, $user->socialiteUsers()->count());
        $this->assertSame(1, $other->socialiteUsers()->count());
    }
}
