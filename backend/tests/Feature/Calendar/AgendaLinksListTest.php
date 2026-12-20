<?php

namespace Tests\Feature\Calendar\AgendaLinksListTest;

use App\Enums\PortalRole;
use App\Livewire\Portal\SectionCalendar;
use App\Models\PortalSection;
use App\Models\PublicShare;
use App\Models\User;
use App\Portal\Calendar\AgendaShares;
use App\Portal\Shares\PublicShares;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Livewire\Livewire;
use Tests\Support\Members;

beforeEach(function () {
    Filament::setCurrentPanel('portal');
    config(['portal.timezone' => 'Europe/London']);
    $this->travelTo(CarbonImmutable::parse('2027-01-05 10:00', 'Europe/London'));
    $this->music = PortalSection::factory()->create(['name' => 'Music']);
});

function linkUser(PortalSection $section, string $name, PortalRole $role = PortalRole::Member): User
{
    $user = User::factory()->create(['first_name' => strtok($name, ' '), 'last_name' => strtok('') ?: 'Tester']);
    Members::add($section, $user, $role);

    return $user->refresh();
}

function linkFor(User $by, PortalSection $section, string $from = '2027-01-03', string $to = '2027-01-24'): PublicShare
{
    return app(AgendaShares::class)->create($by, $section, CarbonImmutable::parse($from), CarbonImmutable::parse($to));
}

function linksCalendar(User $user, PortalSection $section)
{
    return Livewire::actingAs($user)->test(SectionCalendar::class, ['sectionSlug' => $section->slug]);
}

it('lists own links for members and all for admins', function () {
    $ann = linkUser($this->music, 'Ann Member');
    $bob = linkUser($this->music, 'Bob Member');
    $admin = linkUser($this->music, 'Amy Admin', PortalRole::Admin);
    linkFor($ann, $this->music);
    linkFor($bob, $this->music, '2027-02-01', '2027-02-14');

    linksCalendar($ann, $this->music)->mountAction('agendaLinks')
        ->assertMountedActionModalSeeHtml(['03/01/27 – 24/01/27 · by Ann Member', 'Copy link', 'Revoke'])
        ->assertMountedActionModalDontSeeHtml('Bob Member');

    linksCalendar($admin, $this->music)->mountAction('agendaLinks')
        ->assertMountedActionModalSeeHtml(['by Ann Member', '01/02/27 – 14/02/27 · by Bob Member']);
});

it('shows an empty state', function () {
    linksCalendar(linkUser($this->music, 'Ann'), $this->music)->mountAction('agendaLinks')
        ->assertMountedActionModalSeeHtml('No shared agenda links yet.');
});

it('revokes by role', function () {
    $ann = linkUser($this->music, 'Ann Member');
    $bob = linkUser($this->music, 'Bob Member');
    $admin = linkUser($this->music, 'Amy Admin', PortalRole::Admin);
    $annShare = linkFor($ann, $this->music);
    $bobShare = linkFor($bob, $this->music, '2027-02-01', '2027-02-14');
    $adminShare = linkFor($admin, $this->music, '2027-03-01', '2027-03-14');

    linksCalendar($ann, $this->music)->call('revokeAgendaLink', $annShare->id);
    expect(app(AgendaShares::class)->live($annShare->token))->toBeNull()
        ->and(app(AgendaShares::class)->listFor($ann, $this->music))->toHaveCount(0);

    linksCalendar($ann, $this->music)->call('revokeAgendaLink', $bobShare->id);
    expect(app(AgendaShares::class)->live($bobShare->token))->not->toBeNull();

    linksCalendar($ann, $this->music)->call('revokeAgendaLink', $adminShare->id);
    expect(app(AgendaShares::class)->live($adminShare->token))->not->toBeNull();

    linksCalendar($admin, $this->music)->call('revokeAgendaLink', $bobShare->id);
    expect(app(AgendaShares::class)->live($bobShare->token))->toBeNull();
});

it('ignores tampered ids', function () {
    $media = PortalSection::factory()->create(['name' => 'Media']);
    $ann = linkUser($this->music, 'Ann');
    $mediaAdmin = linkUser($media, 'Mia', PortalRole::Admin);
    Members::add($media, $ann);
    $mediaShare = linkFor($mediaAdmin, $media);
    $rotaShare = PublicShare::query()->create([
        'shareable_type' => $this->music->getMorphClass(),
        'shareable_id' => $this->music->getKey(),
        'kind' => PublicShares::PUBLIC_ROTA,
        'token' => str_repeat('r', 64),
        'created_by' => $ann->getKey(),
    ]);

    expect(fn () => linksCalendar($ann, $this->music)->call('revokeAgendaLink', $mediaShare->id))->toThrow(ModelNotFoundException::class)
        ->and(fn () => linksCalendar($ann, $this->music)->call('revokeAgendaLink', $rotaShare->id))->toThrow(ModelNotFoundException::class);

    expect($mediaShare->refresh()->revoked_at)->toBeNull()->and($rotaShare->refresh()->revoked_at)->toBeNull();
});
