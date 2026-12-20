<?php

namespace Tests\Feature\Calendar\AgendaSharesTest;

use App\Enums\PortalRole;
use App\Models\PortalSection;
use App\Models\Rota;
use App\Models\User;
use App\Portal\Calendar\AgendaShares;
use App\Portal\Sections\SectionMembers;
use App\Portal\Shares\PublicShares;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use InvalidArgumentException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Support\Members;

beforeEach(function () {
    config(['portal.timezone' => 'Europe/London']);
    $this->travelTo(CarbonImmutable::parse('2027-01-05 10:00', 'Europe/London'));
    $this->music = PortalSection::factory()->create(['name' => 'Music']);
    $this->media = PortalSection::factory()->create(['name' => 'Media']);
    $this->agenda = app(AgendaShares::class);
});

function agendaMember(PortalSection $section, PortalRole $role = PortalRole::Member): User
{
    $user = User::factory()->create();
    Members::add($section, $user, $role);

    return $user;
}

function agendaSuperAdmin(): User
{
    $user = User::factory()->create();
    $user->assignRole(Role::findOrCreate(config('filament-shield.super_admin.name'), 'web'));

    return $user;
}

function agendaDay(string $date): CarbonImmutable
{
    return CarbonImmutable::parse($date, 'Europe/London')->startOfDay();
}

it('lets members, portal admins and super admins share', function () {
    $viewer = User::factory()->create();
    $viewer->givePermissionTo(Permission::findOrCreate('ViewAll:PortalSection', 'web'));

    expect($this->agenda->canShare(agendaMember($this->music), $this->music))->toBeTrue()
        ->and($this->agenda->canShare(agendaMember($this->music, PortalRole::Admin), $this->music))->toBeTrue()
        ->and($this->agenda->canShare(agendaSuperAdmin(), $this->music))->toBeTrue()
        ->and($this->agenda->canShare(agendaMember($this->media), $this->music))->toBeFalse()
        ->and($this->agenda->canShare($viewer, $this->music))->toBeFalse();

    $member = agendaMember($this->music);
    $this->music->update(['is_active' => false]);

    expect($this->agenda->canShare($member, $this->music->fresh()))->toBeFalse()
        ->and($this->agenda->canShare(agendaSuperAdmin(), $this->music->fresh()))->toBeFalse();
});

it('creates a new link each time', function () {
    $user = agendaMember($this->music);

    $a = $this->agenda->create($user, $this->music, agendaDay('2027-01-10'), agendaDay('2027-01-24'));
    $b = $this->agenda->create($user, $this->music, agendaDay('2027-01-10'), agendaDay('2027-01-24'));

    expect($a->token)->not->toBe($b->token)->and(strlen($a->token))->toBe(64)->and(strlen($b->token))->toBe(64)
        ->and($a->kind)->toBe(PublicShares::AGENDA)
        ->and($a->starts_on->toDateString())->toBe('2027-01-10')->and($a->ends_on->toDateString())->toBe('2027-01-24')
        ->and($a->created_by)->toBe($user->id)
        ->and($this->agenda->live($a->token))->not->toBeNull()->and($this->agenda->live($b->token))->not->toBeNull();
});

it('refuses outsiders and bad ranges', function () {
    expect(fn () => $this->agenda->create(agendaMember($this->media), $this->music, agendaDay('2027-01-10'), agendaDay('2027-01-12')))
        ->toThrow(AuthorizationException::class);

    $user = agendaMember($this->music);

    expect(fn () => $this->agenda->create($user, $this->music, agendaDay('2027-01-10'), agendaDay('2027-01-09')))
        ->toThrow(InvalidArgumentException::class, 'The end date must be on or after the start date.')
        ->and(fn () => $this->agenda->create($user, $this->music, agendaDay('2027-01-01'), agendaDay('2027-04-02')))
        ->toThrow(InvalidArgumentException::class, 'Share at most 3 months at a time.')
        ->and($this->agenda->create($user, $this->music, agendaDay('2027-01-01'), agendaDay('2027-04-01'))->exists)->toBeTrue();
});

it('expires 30 days after the last date', function () {
    $share = $this->agenda->create(agendaMember($this->music), $this->music, agendaDay('2027-01-10'), agendaDay('2027-01-24'));

    $this->travelTo(CarbonImmutable::parse('2027-02-23 12:00', 'Europe/London'));
    expect($this->agenda->live($share->token))->not->toBeNull();

    $this->travelTo(CarbonImmutable::parse('2027-02-24 00:30', 'Europe/London'));
    expect($this->agenda->live($share->token))->toBeNull();
});

it('dies with its team or its creator', function () {
    $admin = agendaMember($this->music, PortalRole::Admin);
    $creator = agendaMember($this->music);
    $onTeam = $this->agenda->create($creator, $this->music, agendaDay('2027-01-10'), agendaDay('2027-01-24'));
    $onCreator = $this->agenda->create($creator, $this->music, agendaDay('2027-01-10'), agendaDay('2027-01-24'));
    $super = agendaSuperAdmin();
    $superShare = $this->agenda->create($super, $this->music, agendaDay('2027-01-10'), agendaDay('2027-01-24'));

    expect($this->agenda->live($onTeam->token)->shareable->is($this->music))->toBeTrue()
        ->and($this->agenda->live($onTeam->token)->creator->is($creator))->toBeTrue();

    app(SectionMembers::class)->remove($this->music, $creator->person, $admin);
    expect($this->agenda->live($onTeam->token))->toBeNull()->and($this->agenda->live($superShare->token))->not->toBeNull();

    $other = PortalSection::factory()->create();
    $gone = agendaMember($other);
    $goneShare = $this->agenda->create($gone, $other, agendaDay('2027-01-10'), agendaDay('2027-01-24'));
    $gone->delete();
    expect($this->agenda->live($goneShare->token))->toBeNull();

    $kept = agendaMember($this->media);
    $keptShare = $this->agenda->create($kept, $this->media, agendaDay('2027-01-10'), agendaDay('2027-01-24'));
    $this->media->update(['is_active' => false]);
    expect($this->agenda->live($keptShare->token))->toBeNull();
});

it('ignores other kinds of token', function () {
    $share = app(PublicShares::class)->create(Rota::factory()->create(), User::factory()->create());

    expect($this->agenda->live($share->token))->toBeNull()->and($this->agenda->live('nope'))->toBeNull();
});

it('lists and revokes by role', function () {
    $a = agendaMember($this->music);
    $b = agendaMember($this->music);
    $admin = agendaMember($this->music, PortalRole::Admin);
    $super = agendaSuperAdmin();
    $mine = $this->agenda->create($a, $this->music, agendaDay('2027-01-20'), agendaDay('2027-01-24'));
    $theirs = $this->agenda->create($b, $this->music, agendaDay('2027-01-10'), agendaDay('2027-01-12'));

    expect($this->agenda->listFor($a, $this->music)->pluck('id')->all())->toBe([$mine->id])
        ->and($this->agenda->listFor($admin, $this->music)->pluck('id')->all())->toBe([$theirs->id, $mine->id])
        ->and($this->agenda->listFor($super, $this->music)->pluck('id')->all())->toBe([$theirs->id, $mine->id])
        ->and($this->agenda->listFor($a, $this->music)->first()->relationLoaded('creator'))->toBeTrue()
        ->and($this->agenda->canRevoke($b, $mine))->toBeFalse()
        ->and($this->agenda->canRevoke($admin, $mine))->toBeTrue()
        ->and($this->agenda->canRevoke($super, $mine))->toBeTrue()
        ->and($this->agenda->canRevoke($a, $mine))->toBeTrue()
        ->and(fn () => $this->agenda->revoke($b, $mine))->toThrow(AuthorizationException::class);

    $this->agenda->revoke($admin, $mine);

    expect($this->agenda->listFor($admin, $this->music)->pluck('id')->all())->toBe([$theirs->id])
        ->and($this->agenda->live($mine->token))->toBeNull();
});
