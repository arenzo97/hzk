<?php

namespace Tests\Feature\People\PersonModelTest;

use App\Enums\PortalRole;
use App\Models\Person;
use App\Models\PortalSection;
use App\Models\User;
use App\Portal\People\People;
use Tests\Support\Members;

it('forUser creates and links a person once', function () {
    $user = User::factory()->create(['first_name' => 'Ana', 'last_name' => 'Silva', 'email' => 'ana@example.com']);

    $first = app(People::class)->forUser($user);
    $second = app(People::class)->forUser($user->fresh());

    expect($second->id)->toBe($first->id)
        ->and($user->fresh()->person_id)->toBe($first->id)
        ->and($first->name)->toBe('Ana Silva')
        ->and($first->email)->toBe('ana@example.com')
        ->and($first->hasAccount())->toBeTrue()
        ->and(Person::count())->toBe(1);
});

it('forUser links an existing person with the same email instead of duplicating', function () {
    $person = Person::factory()->create(['email' => 'ana@example.com']);
    $user = User::factory()->create(['email' => 'Ana@Example.com']);

    expect(app(People::class)->forUser($user)->id)->toBe($person->id)
        ->and($user->fresh()->person_id)->toBe($person->id)
        ->and(Person::count())->toBe(1);
});

it('finds a person by email, ignoring case', function () {
    $person = Person::factory()->create(['email' => 'ana@example.com']);

    expect(app(People::class)->findByEmail(' ANA@example.com ')?->id)->toBe($person->id)
        ->and(app(People::class)->findByEmail('nobody@example.com'))->toBeNull();
});

it("a user's portalSections go through their person", function () {
    $section = PortalSection::factory()->create();
    PortalSection::factory()->create();
    $user = User::factory()->create();

    Members::add($section, $user);

    expect($user->fresh()->portalSections()->pluck('portal_sections.id')->all())->toBe([$section->id])
        ->and($section->members()->pluck('people.id')->all())->toBe([$user->fresh()->person_id]);
});

it("portalRoleIn reads the person's membership role", function () {
    $section = PortalSection::factory()->create();
    $admin = User::factory()->create();
    $member = User::factory()->create();

    Members::add($section, $admin, PortalRole::Admin);
    Members::add($section, $member);

    expect($admin->fresh()->portalRoleIn($section))->toBe(PortalRole::Admin)
        ->and($member->fresh()->portalRoleIn($section))->toBe(PortalRole::Member)
        ->and(User::factory()->create()->portalRoleIn($section))->toBeNull();
});

it('a person without an account has no user', function () {
    $person = Person::factory()->create();

    expect($person->hasAccount())->toBeFalse()
        ->and($person->user)->toBeNull();
});

it('a person routes mail to their email, and to nothing without one', function () {
    expect(Person::factory()->create(['email' => 'ana@example.com'])->routeNotificationForMail())->toBe('ana@example.com')
        ->and(Person::factory()->create(['email' => null])->routeNotificationForMail())->toBeNull();
});

it('keeps tags and role on the membership', function () {
    $section = PortalSection::factory()->create();
    $person = Person::factory()->create();

    Members::add($section, $person, PortalRole::Member, ['keys']);

    $membership = $person->sections()->first()->pivot;

    expect($membership->role)->toBe(PortalRole::Member)
        ->and($membership->tags)->toBe(['keys']);
});
