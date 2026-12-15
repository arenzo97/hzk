<?php

namespace Tests\Feature\Integrations\ProfileLinkingTest;

use App\Filament\Pages\Auth\EditProfile;
use App\Models\Integration;
use App\Models\PortalSection;
use App\Models\SocialiteUser;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as OAuthUser;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\Support\Members;

/**
 * @param  array<string, mixed>  $attributes
 */
function roledUser(array $attributes = []): User
{
    return User::factory()->create($attributes)->assignRole(Role::findOrCreate('editor'));
}

const TENANT = '11111111-1111-1111-1111-111111111111';

beforeEach(function () {
    Filament::setCurrentPanel('admin');

    Integration::for('microsoft')->fill([
        'enabled' => true,
        'credentials' => ['client_id' => 'client-id', 'client_secret' => 'client-secret'],
        'settings' => [
            'tenants' => [TENANT],
            'domains' => ['example.org'],
            'auto_register' => false,
        ],
    ])->save();
});

function fakeMicrosoftUser(array $overrides = []): void
{
    Socialite::fake('microsoft', OAuthUser::fake(array_merge([
        'id' => 'oid-123',
        'name' => 'Jane Doe',
        'email' => 'jane@example.org',
        'tid' => TENANT,
    ], $overrides)));
}

function linkCallback(): TestResponse
{
    return test()->get('/integrations/microsoft/link/callback');
}

function linkFor(User $user, string $oid = 'oid-123'): SocialiteUser
{
    return SocialiteUser::create([
        'user_id' => $user->id,
        'provider' => 'microsoft',
        'provider_id' => $oid,
        'tenant_id' => TENANT,
    ]);
}

function profileAction(string $name): TestAction
{
    return TestAction::make($name)->schemaComponent(true, 'content');
}

it('saves the first and last name on the profile', function () {
    $user = roledUser(['first_name' => 'Old', 'last_name' => 'Name']);
    $this->actingAs($user);

    Livewire::test(EditProfile::class)
        ->fillForm(['first_name' => 'New', 'last_name' => 'Person'])
        ->call('save')
        ->assertHasNoFormErrors();

    $user->refresh();
    expect($user->first_name)->toBe('New')
        ->and($user->last_name)->toBe('Person');
});

it('lets an sso-only user set a password without a current one and stay logged in', function () {
    $user = roledUser(['password' => null]);
    $this->actingAs($user);

    Livewire::test(EditProfile::class)
        ->assertFormFieldHidden('currentPassword')
        ->fillForm(['password' => 'a-new-Password-123', 'passwordConfirmation' => 'a-new-Password-123'])
        ->assertFormFieldHidden('currentPassword')
        ->call('save')
        ->assertHasNoFormErrors();

    $user->refresh();
    expect($user->hasPassword())->toBeTrue()
        ->and(Hash::check('a-new-Password-123', $user->password))->toBeTrue();

    $this->get('/')->assertOk();
    $this->assertAuthenticatedAs($user);
});

it('links the current user on callback even if the email differs', function () {
    $user = roledUser(['email' => 'someone@elsewhere.test']);
    fakeMicrosoftUser();

    $this->actingAs($user);
    linkCallback()->assertRedirect(EditProfile::getUrl());

    $link = SocialiteUser::sole();
    expect($link->user_id)->toBe($user->id)
        ->and($link->provider_id)->toBe('oid-123')
        ->and($link->tenant_id)->toBe(TENANT);
    Notification::assertNotified('Microsoft account linked.');
    $this->assertAuthenticatedAs($user);
});

it('refuses on callback an account linked to another user', function () {
    $other = roledUser();
    $otherLink = linkFor($other);
    $user = roledUser();
    fakeMicrosoftUser();

    $this->actingAs($user);
    linkCallback()->assertRedirect(EditProfile::getUrl());

    expect(SocialiteUser::count())->toBe(1)
        ->and($otherLink->fresh()->user_id)->toBe($other->id);
    Notification::assertNotified('That Microsoft account is already linked to another user.');
    $this->assertAuthenticatedAs($user);
});

it('refuses on callback a wrong tenant', function () {
    $user = roledUser();
    fakeMicrosoftUser(['tid' => '99999999-9999-9999-9999-999999999999']);

    $this->actingAs($user);
    linkCallback()->assertRedirect(EditProfile::getUrl());

    expect(SocialiteUser::count())->toBe(0);
    Notification::assertNotified('That Microsoft account can’t be linked here.');
    $this->assertAuthenticatedAs($user);
});

it('does not duplicate the link on callback for the user\'s own account', function () {
    $user = roledUser();
    linkFor($user);
    fakeMicrosoftUser();

    $this->actingAs($user);
    linkCallback()->assertRedirect(EditProfile::getUrl());

    expect(SocialiteUser::count())->toBe(1);
    Notification::assertNotified('That Microsoft account is already linked to you.');
});

it('redirects a signed-in user to the provider to link', function () {
    fakeMicrosoftUser();
    $this->actingAs(roledUser());

    $this->get('/integrations/microsoft/link')->assertRedirect('https://socialite.fake/microsoft/authorize');
});

it('returns to the profile when the callback fails', function (string $query) {
    $user = roledUser();
    $this->actingAs($user);

    $this->get('/integrations/microsoft/link/callback?'.$query)
        ->assertRedirect(EditProfile::getUrl());

    expect(SocialiteUser::count())->toBe(0);
    Notification::assertNotified('Couldn’t link that Microsoft account. Please try again.');
    $this->assertAuthenticatedAs($user);
})->with([
    'no state' => ['code=forged-code'],
    'user cancelled' => ['error=access_denied&error_description=cancelled'],
]);

it('404s the link routes when disabled', function () {
    fakeMicrosoftUser();
    Integration::for('microsoft')->fill(['enabled' => false])->save();

    $this->actingAs(roledUser());

    $this->get('/integrations/microsoft/link')->assertNotFound();
    linkCallback()->assertNotFound();
    $this->get('/integrations/unknown/link')->assertNotFound();
    expect(SocialiteUser::count())->toBe(0);
});

it('requires login for the link routes', function () {
    fakeMicrosoftUser();

    $this->get('/integrations/microsoft/link')->assertRedirect('/login');
    linkCallback()->assertRedirect('/login');
    expect(SocialiteUser::count())->toBe(0);
    $this->assertGuest();
});

it('hides unlink for a user without a password', function () {
    $user = roledUser(['password' => null]);
    linkFor($user);
    $this->actingAs($user);

    Livewire::test(EditProfile::class)
        ->assertSee('Set a password before you can unlink it.')
        ->assertActionDoesNotExist(profileAction('unlink_microsoft'))
        ->assertActionDoesNotExist(profileAction('link_microsoft'));

    expect(SocialiteUser::count())->toBe(1);
});

it('removes only the user\'s own link on unlink', function () {
    $user = roledUser();
    linkFor($user);
    $other = roledUser();
    linkFor($other, 'oid-other');
    $this->actingAs($user);

    Livewire::test(EditProfile::class)
        ->assertActionVisible(profileAction('unlink_microsoft'))
        ->callAction(profileAction('unlink_microsoft'))
        ->assertActionVisible(profileAction('link_microsoft'));

    expect($user->socialiteUsers()->count())->toBe(0)
        ->and($other->socialiteUsers()->count())->toBe(1);
});

describe('portal profile', function () {
    it('renders for a member without the link action, while admin shows it', function () {
        $member = User::factory()->create();
        Members::add(PortalSection::factory()->create(), $member);

        Filament::setCurrentPanel('portal');
        Livewire::actingAs($member)->test(EditProfile::class)
            ->assertOk()
            ->assertDontSee('Linked accounts')
            ->assertDontSee('Microsoft');

        $this->actingAs($member)->get('http://portal.hzk.test/profile')->assertOk();

        Filament::setCurrentPanel('admin');
        Livewire::actingAs(roledUser())->test(EditProfile::class)->assertSee('Microsoft');
    });
});
