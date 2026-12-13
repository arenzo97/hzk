<?php

namespace Tests\Feature\Portal\AcceptInviteTest;

use App\Enums\PortalRole;
use App\Filament\Portal\Pages\Auth\AcceptInvite;
use App\Models\PortalSection;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Livewire\Livewire;

const EXPIRED = 'This invite link has expired. Ask the person who invited you to send a new one.';

beforeEach(function () {
    Filament::setCurrentPanel('portal');
    $this->user = User::factory()->create(['email' => 'new@example.com', 'password' => null]);
    PortalSection::factory()->create()->members()->attach($this->user, ['role' => PortalRole::Member->value]);
    $this->token = Password::broker('invites')->createToken($this->user);
    $this->url = 'http://portal.hzk.test/invite/'.$this->token.'?email=new@example.com';
});

it('sets the password, signs in and goes to the portal home', function () {
    $this->get($this->url)->assertOk()->assertSee('Confirm password');

    Livewire::withQueryParams(['email' => 'new@example.com'])
        ->test(AcceptInvite::class, ['token' => $this->token])
        ->fillForm(['password' => 'Str0ng-Passw0rd!x', 'passwordConfirmation' => 'Str0ng-Passw0rd!x'])
        ->call('acceptInvite')
        ->assertHasNoFormErrors()
        ->assertRedirect('http://portal.hzk.test');

    expect(Hash::check('Str0ng-Passw0rd!x', $this->user->fresh()->password))->toBeTrue();
    $this->assertAuthenticatedAs($this->user);
});

it('rejects a weak or mismatched password', function () {
    Livewire::withQueryParams(['email' => 'new@example.com'])
        ->test(AcceptInvite::class, ['token' => $this->token])
        ->fillForm(['password' => 'short', 'passwordConfirmation' => 'other'])
        ->call('acceptInvite')
        ->assertHasFormErrors(['password']);

    $this->assertGuest();
    expect($this->user->fresh()->hasPassword())->toBeFalse();
});

it('is single-use', function () {
    Livewire::withQueryParams(['email' => 'new@example.com'])
        ->test(AcceptInvite::class, ['token' => $this->token])
        ->fillForm(['password' => 'Str0ng-Passw0rd!x', 'passwordConfirmation' => 'Str0ng-Passw0rd!x'])
        ->call('acceptInvite');
    auth()->logout();

    $this->get($this->url)->assertOk()->assertSee(EXPIRED)->assertDontSee('Confirm password');
});

it('expires after 7 days', function () {
    $this->get($this->url)->assertOk()->assertDontSee(EXPIRED);

    $this->travelTo(now()->addDays(7)->addMinute());

    $this->get($this->url)->assertOk()->assertSee(EXPIRED)->assertDontSee('Confirm password');
});

it('shows the expired message for a wrong token, a wrong email or no email', function () {
    $this->get('http://portal.hzk.test/invite/nope?email=new@example.com')->assertOk()->assertSee(EXPIRED);
    $this->get('http://portal.hzk.test/invite/'.$this->token.'?email=other@example.com')->assertOk()->assertSee(EXPIRED);
    $this->get('http://portal.hzk.test/invite/'.$this->token)->assertOk()->assertSee(EXPIRED);
});

it('shows the expired message once the person has no portal access left', function () {
    $this->user->portalSections()->detach();

    $this->get($this->url)->assertOk()->assertSee(EXPIRED);
});

it('rejects an ordinary password-reset token for a user who has a password', function () {
    $user = User::factory()->create(['email' => 'has@example.com', 'password' => 'Old-Passw0rd!x']);
    PortalSection::factory()->create()->members()->attach($user, ['role' => PortalRole::Member->value]);
    $token = Password::broker()->createToken($user);

    $this->get('http://portal.hzk.test/invite/'.$token.'?email=has@example.com')->assertOk()->assertSee(EXPIRED)->assertDontSee('Confirm password');

    expect(Hash::check('Old-Passw0rd!x', $user->fresh()->password))->toBeTrue();
});

it('rejects a valid invite token once the user has a password', function () {
    $this->user->forceFill(['password' => 'Old-Passw0rd!x'])->save();

    $this->get($this->url)->assertOk()->assertSee(EXPIRED)->assertDontSee('Confirm password');
});

it('rejects the submit when the user is no longer pending', function () {
    $component = Livewire::withQueryParams(['email' => 'new@example.com'])
        ->test(AcceptInvite::class, ['token' => $this->token]);
    $this->user->forceFill(['password' => 'Old-Passw0rd!x'])->save();

    $component->fillForm(['password' => 'Str0ng-Passw0rd!x', 'passwordConfirmation' => 'Str0ng-Passw0rd!x'])->call('acceptInvite');

    $this->assertGuest();
    expect(Hash::check('Old-Passw0rd!x', $this->user->fresh()->password))->toBeTrue();
});
