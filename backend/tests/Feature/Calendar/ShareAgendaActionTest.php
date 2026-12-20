<?php

namespace Tests\Feature\Calendar\ShareAgendaActionTest;

use App\Enums\PortalRole;
use App\Livewire\Portal\SectionCalendar;
use App\Models\CalendarEntry;
use App\Models\PortalSection;
use App\Models\PublicShare;
use App\Models\User;
use App\Portal\Calendar\AgendaShares;
use App\Portal\Shares\PublicShares;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Support\Members;

beforeEach(function () {
    Filament::setCurrentPanel('portal');
    config(['portal.timezone' => 'Europe/London']);
    $this->travelTo(CarbonImmutable::parse('2027-01-05 10:00', 'Europe/London'));
    $this->music = PortalSection::factory()->create(['name' => 'Music']);
});

function shareMember(PortalSection $section): User
{
    $user = User::factory()->create();
    Members::add($section, $user, PortalRole::Member);

    return $user->refresh();
}

function shareCalendar(User $user, PortalSection $section)
{
    return Livewire::actingAs($user)->test(SectionCalendar::class, ['sectionSlug' => $section->slug]);
}

it('shares the next 4 weeks by default', function () {
    shareCalendar(shareMember($this->music), $this->music)
        ->callAction('shareAgenda')
        ->assertActionMounted('agendaLink')
        ->assertMountedActionModalSeeHtml(['/agenda/']);

    $share = PublicShare::query()->sole();
    expect($share->starts_on->toDateString())->toBe('2027-01-05')
        ->and($share->ends_on->toDateString())->toBe('2027-02-01');
});

it('shares this week and a custom range', function () {
    $member = shareMember($this->music);
    shareCalendar($member, $this->music)->callAction('shareAgenda', ['range' => 'week']);
    shareCalendar($member, $this->music)->callAction('shareAgenda', ['range' => 'custom', 'from' => '2027-01-03', 'to' => '2027-01-24']);

    expect(PublicShare::query()->orderBy('id')->get()->map(fn ($s) => $s->starts_on->toDateString().' '.$s->ends_on->toDateString())->all())
        ->toBe(['2027-01-05 2027-01-10', '2027-01-03 2027-01-24']);
});

it('rejects bad custom ranges', function () {
    $member = shareMember($this->music);

    shareCalendar($member, $this->music)->callAction('shareAgenda', ['range' => 'custom', 'from' => '2027-01-10', 'to' => '2027-01-03'])
        ->assertHasActionErrors(['to']);
    shareCalendar($member, $this->music)->callAction('shareAgenda', ['range' => 'custom', 'from' => '2027-01-03', 'to' => '2027-06-03'])
        ->assertHasActionErrors(['to']);

    expect(PublicShare::query()->count())->toBe(0);
});

it('shares a single day from an entry', function () {
    $entry = CalendarEntry::factory()->create(['date' => '2027-01-17']);
    $entry->sections()->attach($this->music->id);

    shareCalendar(shareMember($this->music), $this->music)
        ->call('openEntry', $entry->id)
        ->assertSeeHtml('aria-label="Share this day"')
        ->assertDontSeeHtml('>Share this day<')
        ->callAction('shareDay', arguments: ['entry' => $entry->id])
        ->assertActionMounted('agendaLink');

    $share = PublicShare::query()->sole();
    expect($share->starts_on->toDateString())->toBe('2027-01-17')->and($share->ends_on->toDateString())->toBe('2027-01-17');
});

it('offers sharing to members and super admins only', function () {
    shareCalendar(shareMember($this->music), $this->music)
        ->assertSee('Share agenda')
        ->assertDontSee('Calendar settings');

    $super = User::factory()->create();
    $super->assignRole(Role::findOrCreate(config('filament-shield.super_admin.name'), 'web'));
    shareCalendar($super, $this->music)->callAction('shareAgenda')->assertActionMounted('agendaLink');
    expect(PublicShare::query()->count())->toBe(1);

    $viewer = User::factory()->create();
    $viewer->givePermissionTo(Permission::findOrCreate('ViewAll:PortalSection', 'web'));
    shareCalendar($viewer->refresh(), $this->music)
        ->assertDontSee('Share agenda')
        ->assertActionHidden('shareAgenda')
        ->call('mountAction', 'shareAgenda');
    expect(PublicShare::query()->count())->toBe(1);
});

it('sends nothing', function () {
    Notification::fake();
    Mail::fake();

    shareCalendar(shareMember($this->music), $this->music)->callAction('shareAgenda');

    Notification::assertNothingSent();
    Mail::assertNothingSent();
});

it('shows copy text in the link modal', function () {
    $calendar = shareCalendar(shareMember($this->music), $this->music)->callAction('shareAgenda');
    $share = PublicShare::query()->sole();

    $url = route('filament.portal.public-agenda', ['token' => $share->token]);

    $calendar->assertMountedActionModalSeeHtml(['[See it live]('.$url.')', 'aria-label="Copy link"', 'aria-label="Edit text"', 'aria-label="Copy text"', 'Preview'])
        ->assertMountedActionModalDontSeeHtml(['>Open<', 'Copy as text']);
});

it('refuses to share a day for an entry that is not on this calendar', function () {
    $media = PortalSection::factory()->create(['name' => 'Media']);
    $entry = CalendarEntry::factory()->create(['date' => '2027-01-17']);
    $entry->sections()->attach($media->id);

    shareCalendar(shareMember($this->music), $this->music)
        ->call('mountAction', 'shareDay', ['entry' => $entry->id])
        ->call('callMountedAction')
        ->assertNotFound();
    expect(PublicShare::query()->count())->toBe(0);
});

it('does not let a view-all user share a day', function () {
    $entry = CalendarEntry::factory()->create(['date' => '2027-01-17']);
    $entry->sections()->attach($this->music->id);
    $viewer = User::factory()->create();
    $viewer->givePermissionTo(Permission::findOrCreate('ViewAll:PortalSection', 'web'));

    shareCalendar($viewer->refresh(), $this->music)->call('mountAction', 'shareDay', ['entry' => $entry->id]);

    expect(PublicShare::query()->count())->toBe(0);
});

it('only opens the link pop-up for the member\'s own agenda links', function () {
    $ann = shareMember($this->music);
    $bob = shareMember($this->music);
    $bobShare = app(AgendaShares::class)->create($bob, $this->music, CarbonImmutable::parse('2027-01-05'), CarbonImmutable::parse('2027-01-10'));
    $rota = PublicShare::query()->create([
        'shareable_type' => $this->music->getMorphClass(),
        'shareable_id' => $this->music->getKey(),
        'kind' => PublicShares::PUBLIC_ROTA,
        'token' => str_repeat('r', 64),
        'created_by' => $ann->getKey(),
    ]);

    expect(fn () => shareCalendar($ann, $this->music)->call('mountAction', 'agendaLink', ['share' => $bobShare->id]))->toThrow(ModelNotFoundException::class)
        ->and(fn () => shareCalendar($ann, $this->music)->call('mountAction', 'agendaLink', ['share' => $rota->id]))->toThrow(ModelNotFoundException::class);
});
