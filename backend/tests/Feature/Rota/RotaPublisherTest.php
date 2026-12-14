<?php

namespace Tests\Feature\Rota\RotaPublisherTest;

use App\Enums\RotaStatus;
use App\Mail\RotaAnnouncementMail;
use App\Mail\RotaAvailabilityRequestMail;
use App\Mail\RotaChangedMail;
use App\Mail\RotaPublishedMail;
use App\Mail\RotaWithdrawnMail;
use App\Models\PortalSection;
use App\Models\PublicShare;
use App\Models\Rota;
use App\Models\RotaAssignment;
use App\Models\RotaDate;
use App\Models\RotaRole;
use App\Models\User;
use App\Notifications\RotaAnnouncementNotification;
use App\Notifications\RotaAvailabilityRequestNotification;
use App\Notifications\RotaChangedNotification;
use App\Notifications\RotaPublishedNotification;
use App\Notifications\RotaWithdrawnNotification;
use App\Portal\Rotas\RotaBuilder;
use App\Portal\Rotas\RotaPublisher;
use App\Portal\Shares\PublicShares;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Tests\Support\Members;

beforeEach(function () {
    config(['portal.timezone' => 'Europe/London']);
    Carbon::setTestNow(CarbonImmutable::parse('2026-02-10 12:00', 'Europe/London'));
    Notification::fake();
});

afterEach(fn () => Carbon::setTestNow());

function pmember(PortalSection $section, string $name, ?string $email = 'auto'): User
{
    $user = User::factory()->create(['first_name' => $name, 'last_name' => 'Test']);
    if ($email !== 'auto') {
        $user->forceFill(['email' => $email])->save();
    }
    Members::add($section, $user);

    return $user;
}

function pfixture(): array
{
    $section = PortalSection::factory()->create();
    $rota = Rota::factory()->for($section, 'section')->create();
    $future = RotaDate::factory()->for($rota)->on('2026-02-15', 'Morning')->create();
    $past = RotaDate::factory()->for($rota)->on('2026-02-01')->create();

    return [$section, $rota, $future, $past];
}

function put(RotaDate $date, User $user, ?RotaRole $role = null): void
{
    RotaAssignment::query()->create(['rota_date_id' => $date->id, 'person_id' => $user->person_id, 'rota_role_id' => $role?->id]);
}

it('publishes, snapshots past and future with denormalised data and emails each user once', function () {
    [$section, $rota, $future, $past] = pfixture();
    $keys = RotaRole::factory()->for($rota)->create(['name' => 'Keys', 'sort' => 1]);
    $vox = RotaRole::factory()->for($rota)->create(['name' => 'Vocals', 'sort' => 2]);
    $ann = pmember($section, 'Ann');
    $bob = pmember($section, 'Bob');
    put($future, $ann, $keys);
    put($future, $ann, $vox);
    put($past, $ann, $keys);
    put($future, $bob);

    app(RotaPublisher::class)->publish($rota);

    $rota->refresh();
    expect($rota->status)->toBe(RotaStatus::Published)->and($rota->published_at)->not->toBeNull()->and($rota->changes_published_at)->toBeNull();
    expect($rota->publishedAssignments()->count())->toBe(4);
    $row = $rota->publishedAssignments()->where('person_id', $ann->person_id)->where('rota_role_id', $keys->id)->whereDate('date', '2026-02-15')->first();
    expect($row->label)->toBe('Morning')->and($row->role_name)->toBe('Keys')->and($row->role_sort)->toBe(1);

    Notification::assertSentToTimes($ann, RotaPublishedNotification::class, 1);
    Notification::assertSentToTimes($bob, RotaPublishedNotification::class, 1);
    Notification::assertSentTo($ann, RotaPublishedNotification::class, function ($n) use ($ann) {
        $html = $n->toMail($ann)->render();

        return str_contains($html, 'Keys') && str_contains($html, 'Vocals') && ! str_contains($html, '1 Feb');
    });
});

it('skips users without an email and allows publishing with no assignments', function () {
    [$section, $rota, $future] = pfixture();
    $nomail = pmember($section, 'Nomail', '');
    put($future, $nomail);

    app(RotaPublisher::class)->publish($rota);
    Notification::assertNothingSent();

    $empty = Rota::factory()->for($section, 'section')->create();
    app(RotaPublisher::class)->publish($empty);
    expect($empty->fresh()->status)->toBe(RotaStatus::Published);
});

it('computes pending changes: added, removed, role change, deleted date, details and ignores past', function () {
    [$section, $rota, $future, $past] = pfixture();
    $keys = RotaRole::factory()->for($rota)->create(['name' => 'Keys']);
    $vox = RotaRole::factory()->for($rota)->create(['name' => 'Vocals']);
    $ann = pmember($section, 'Ann');
    $bob = pmember($section, 'Bob');
    $cat = pmember($section, 'Cat');
    $other = RotaDate::factory()->for($rota)->on('2026-02-22')->create();
    put($future, $ann, $keys);
    put($future, $bob, $keys);
    put($other, $cat, $keys);
    put($past, $cat, $keys);
    $publisher = app(RotaPublisher::class);
    $publisher->publish($rota);

    expect($publisher->pendingChanges($rota)->isEmpty())->toBeTrue();

    $dan = pmember($section, 'Dan');
    put($future, $dan, $vox);
    RotaAssignment::query()->where('person_id', $ann->person_id)->update(['rota_role_id' => $vox->id]);
    $other->delete();
    RotaAssignment::query()->where('person_id', $cat->person_id)->whereHas('date', fn ($q) => $q->before('2026-02-10'))->delete();

    $changes = $publisher->pendingChanges($rota->fresh());
    $pairs = fn ($list) => collect($list)->map(fn ($c) => $c['person']->first_name.':'.$c['role_name'])->sort()->values()->all();
    expect($pairs($changes->added))->toBe(['Ann:Vocals', 'Dan:Vocals'])
        ->and($pairs($changes->removed))->toBe(['Ann:Keys', 'Cat:Keys'])
        ->and($changes->isEmpty())->toBeFalse();
    expect($changes->added[0])->toHaveKeys(['person', 'date', 'label', 'role_name']);
});

it('flags details-only changes', function () {
    [$section, $rota, $future] = pfixture();
    $keys = RotaRole::factory()->for($rota)->create(['name' => 'Keys']);
    $ann = pmember($section, 'Ann');
    put($future, $ann, $keys);
    $publisher = app(RotaPublisher::class);
    $publisher->publish($rota);

    Notification::fake();
    $keys->update(['name' => 'Piano']);

    $changes = $publisher->pendingChanges($rota->fresh());
    expect($changes->added)->toBeEmpty()->and($changes->removed)->toBeEmpty()->and($changes->detailsChanged)->toBeTrue()->and($changes->isEmpty())->toBeFalse();

    $publisher->publishChanges($rota->fresh());
    Notification::assertNothingSentTo($ann);
    expect($publisher->pendingChanges($rota->fresh())->isEmpty())->toBeTrue();
});

it('publishes changes emailing only affected users, then reports none pending', function () {
    [$section, $rota, $future] = pfixture();
    $ann = pmember($section, 'Ann');
    $bob = pmember($section, 'Bob');
    $cat = pmember($section, 'Cat');
    put($future, $ann);
    put($future, $bob);
    $publisher = app(RotaPublisher::class);
    $publisher->publish($rota);
    Notification::fake();

    RotaAssignment::query()->where('person_id', $bob->person_id)->delete();
    put($future, $cat);

    $publisher->publishChanges($rota->fresh());

    Notification::assertSentToTimes($bob, RotaChangedNotification::class, 1);
    Notification::assertSentToTimes($cat, RotaChangedNotification::class, 1);
    Notification::assertNothingSentTo($ann);
    expect($rota->fresh()->changes_published_at)->not->toBeNull()
        ->and($publisher->pendingChanges($rota->fresh())->isEmpty())->toBeTrue()
        ->and($rota->publishedAssignments()->where('person_id', $cat->person_id)->exists())->toBeTrue();
});

it('emails one changed email per user listing all their changes', function () {
    [$section, $rota, $future] = pfixture();
    $keys = RotaRole::factory()->for($rota)->create(['name' => 'Keys']);
    $vox = RotaRole::factory()->for($rota)->create(['name' => 'Vocals']);
    $ann = pmember($section, 'Ann');
    put($future, $ann, $keys);
    $publisher = app(RotaPublisher::class);
    $publisher->publish($rota);
    Notification::fake();

    RotaAssignment::query()->update(['rota_role_id' => $vox->id]);
    $publisher->publishChanges($rota->fresh());

    Notification::assertSentToTimes($ann, RotaChangedNotification::class, 1);
    Notification::assertSentTo($ann, RotaChangedNotification::class, fn ($n) => str_contains($html = $n->toMail($ann)->render(), 'Keys') && str_contains($html, 'Vocals'));
});

it('emails withdrawn on unpublish and delete for future snapshot users only', function () {
    [$section, $rota, $future, $past] = pfixture();
    $ann = pmember($section, 'Ann');
    $old = pmember($section, 'Old');
    put($future, $ann);
    put($past, $old);
    $publisher = app(RotaPublisher::class);
    $publisher->publish($rota);
    Notification::fake();

    $publisher->unpublish($rota->fresh());

    expect($rota->fresh()->status)->toBe(RotaStatus::Draft);
    Notification::assertSentToTimes($ann, RotaWithdrawnNotification::class, 1);
    Notification::assertNothingSentTo($old);

    $publisher->publish($rota->fresh());
    Notification::assertSentToTimes($ann, RotaPublishedNotification::class, 1);

    Notification::fake();
    $publisher->delete($rota->fresh());
    Notification::assertSentToTimes($ann, RotaWithdrawnNotification::class, 1);
    expect(Rota::query()->find($rota->id))->toBeNull();
});

it('sends nothing when deleting a draft', function () {
    [$section, $rota, $future] = pfixture();
    put($future, pmember($section, 'Ann'));

    app(RotaPublisher::class)->delete($rota);

    Notification::assertNothingSent();
    expect(Rota::query()->find($rota->id))->toBeNull();
});

it('requests availability once, emailing members with an email', function () {
    [$section, $rota] = pfixture();
    $ann = pmember($section, 'Ann');
    $nomail = pmember($section, 'Nomail', '');
    $publisher = app(RotaPublisher::class);

    $publisher->requestAvailability($rota);

    expect($rota->fresh()->availability_open)->toBeTrue()->and($rota->fresh()->availability_requested_at)->not->toBeNull();
    Notification::assertSentToTimes($ann, RotaAvailabilityRequestNotification::class, 1);
    Notification::assertNotSentTo($nomail, RotaAvailabilityRequestNotification::class);

    $publisher->closeAvailability($rota->fresh());
    expect($rota->fresh()->availability_open)->toBeFalse();

    $publisher->requestAvailability($rota->fresh());
    expect($rota->fresh()->availability_open)->toBeTrue();
    Notification::assertSentToTimes($ann, RotaAvailabilityRequestNotification::class, 1);
});

it('refuses a second null-role assignment for the same date and user at the database', function () {
    [$section, $rota, $future] = pfixture();
    $ann = pmember($section, 'Ann');
    put($future, $ann);

    expect(fn () => put($future, $ann))->toThrow(UniqueConstraintViolationException::class);
});

it('still returns the existing row from assign for a null role', function () {
    [$section, $rota, $future] = pfixture();
    $ann = pmember($section, 'Ann');
    $first = app(RotaBuilder::class)->assign($future, $ann->person, null);

    expect(app(RotaBuilder::class)->assign($future, $ann->person, null)->id)->toBe($first->id);
});

it('queues a withdrawn email that survives the rota being deleted', function () {
    [$section, $rota, $future] = pfixture();
    $ann = pmember($section, 'Ann');
    put($future, $ann);
    $publisher = app(RotaPublisher::class);
    $publisher->publish($rota);
    Notification::fake();

    $publisher->delete($rota->fresh());

    $sent = Notification::sent($ann, RotaWithdrawnNotification::class)->first();
    $copy = unserialize(serialize($sent));
    expect($copy->toMail($ann)->render())->toContain($rota->name);
});

it('links to the share view in published and changed emails only when a share is active', function () {
    [$section, $rota, $future] = pfixture();
    $ann = pmember($section, 'Ann');
    put($future, $ann);
    $shares = app(PublicShares::class);
    $publisher = app(RotaPublisher::class);
    $render = fn (string $class) => Notification::sent($ann, $class)->last()->toMail($ann)->render();

    $publisher->publish($rota);
    expect($render(RotaPublishedNotification::class))->not->toContain('/share/');

    $share = $shares->create($rota, $ann);
    Notification::fake();
    $publisher->unpublish($rota->fresh());
    $publisher->publish($rota->fresh());
    expect($render(RotaPublishedNotification::class))->toContain('/share/'.$share->token);

    Notification::fake();
    $bob = pmember($section, 'Bob');
    put($future, $bob);
    $publisher->publishChanges($rota->fresh());
    expect(Notification::sent($bob, RotaChangedNotification::class)->last()->toMail($bob)->render())->toContain('/share/'.$share->token);

    $shares->revoke($share);
    Notification::fake();
    $publisher->unpublish($rota->fresh());
    $publisher->publish($rota->fresh());
    expect($render(RotaPublishedNotification::class))->not->toContain('/share/');
});

it('does nothing when publishing a published rota or unpublishing a draft', function () {
    [$section, $rota, $future] = pfixture();
    put($future, pmember($section, 'Ann'));
    $publisher = app(RotaPublisher::class);

    $publisher->unpublish($rota);
    Notification::assertNothingSent();

    $publisher->publish($rota);
    Notification::fake();
    $publisher->publish($rota->fresh());
    Notification::assertNothingSent();
});

it('uses the section name in the published subject', function () {
    [$section, $rota, $future] = pfixture();
    $ann = pmember($section, 'Ann');
    put($future, $ann);

    app(RotaPublisher::class)->publish($rota);

    Notification::assertSentTo($ann, RotaPublishedNotification::class, fn ($n) => $n->toMail($ann)->build()->hasSubject("You're on the {$rota->name} rota for {$section->name}"));
});

it('deletes the share rows with the rota', function () {
    [$section, $rota] = pfixture();
    $share = app(PublicShares::class)->create($rota, pmember($section, 'Ann'));

    app(RotaPublisher::class)->delete($rota);

    expect(PublicShare::query()->find($share->id))->toBeNull();
});

it('counts an announcement change as a pending change', function () {
    [$section, $rota, $future] = pfixture();
    put($future, pmember($section, 'Ann'));
    app(RotaPublisher::class)->publish($rota);
    expect(app(RotaPublisher::class)->pendingChanges($rota->fresh())->isEmpty())->toBeTrue();

    app(RotaPublisher::class)->setAnnouncement($rota, 'Soundcheck at 9');

    $changes = app(RotaPublisher::class)->pendingChanges($rota->fresh());
    expect($changes->isEmpty())->toBeFalse()->and($changes->announcementChanged)->toBeTrue();
});

it('snapshots the announcement and notifies future snapshot users once', function () {
    [$section, $rota, $future, $past] = pfixture();
    $ann = pmember($section, 'Ann');
    $noEmail = pmember($section, 'Nomail', '');
    $onlyPast = pmember($section, 'Past');
    put($future, $ann);
    put($future, $noEmail);
    put($past, $onlyPast);
    app(RotaPublisher::class)->publish($rota);

    app(RotaPublisher::class)->setAnnouncement($rota, "Bring <b>charts</b>\nThanks");
    app(RotaPublisher::class)->publishChanges($rota->fresh());

    expect($rota->fresh()->published_announcement)->toBe("Bring <b>charts</b>\nThanks");
    Notification::assertSentToTimes($ann, RotaAnnouncementNotification::class, 1);
    Notification::assertNotSentTo($onlyPast, RotaAnnouncementNotification::class);
    Notification::assertSentTo($noEmail, RotaAnnouncementNotification::class, fn ($n) => $n->via($noEmail) === ['database']);
    Notification::assertSentTo($ann, RotaAnnouncementNotification::class, fn ($n) => $n->via($ann) === ['mail', 'database']);
});

it('does not renotify an unchanged announcement and sends none when cleared', function () {
    [$section, $rota, $future] = pfixture();
    $ann = pmember($section, 'Ann');
    put($future, $ann);
    app(RotaPublisher::class)->publish($rota);
    app(RotaPublisher::class)->setAnnouncement($rota, 'Hello');
    app(RotaPublisher::class)->publishChanges($rota->fresh());
    Notification::assertSentToTimes($ann, RotaAnnouncementNotification::class, 1);

    app(RotaPublisher::class)->publishChanges($rota->fresh());
    Notification::assertSentToTimes($ann, RotaAnnouncementNotification::class, 1);

    app(RotaPublisher::class)->setAnnouncement($rota, '  ');
    expect($rota->fresh()->announcement)->toBeNull();
    app(RotaPublisher::class)->publishChanges($rota->fresh());
    expect($rota->fresh()->published_announcement)->toBeNull();
    Notification::assertSentToTimes($ann, RotaAnnouncementNotification::class, 1);
});

it('announces on first publish too', function () {
    [$section, $rota, $future] = pfixture();
    $ann = pmember($section, 'Ann');
    put($future, $ann);
    app(RotaPublisher::class)->setAnnouncement($rota, 'Welcome');
    app(RotaPublisher::class)->publish($rota->fresh());

    expect($rota->fresh()->published_announcement)->toBe('Welcome');
    Notification::assertSentToTimes($ann, RotaAnnouncementNotification::class, 1);
    Notification::assertSentToTimes($ann, RotaPublishedNotification::class, 1);
    Notification::assertSentTo($ann, RotaAnnouncementNotification::class, fn ($n) => $n->via($ann) === ['database']);
    Notification::assertSentTo($ann, RotaPublishedNotification::class, fn ($n) => str_contains((string) $n->toMail($ann)->render(), 'Welcome'));
});

it('escapes the announcement in the mail and stores a Filament database notification', function () {
    Notification::swap(new ChannelManager(app()));
    [$section, $rota, $future] = pfixture();
    $ann = pmember($section, 'Ann');
    put($future, $ann);
    app(RotaPublisher::class)->publish($rota);
    app(RotaPublisher::class)->setAnnouncement($rota, '<script>x</script>');
    app(RotaPublisher::class)->publishChanges($rota->fresh());

    $row = $ann->notifications()->where('type', RotaAnnouncementNotification::class)->first();
    expect($row)->not->toBeNull()
        ->and($row->data['format'])->toBe('filament')
        ->and($row->data['body'])->toContain('&lt;script&gt;x&lt;/script&gt;')->not->toContain('<script>')
        ->and($row->data['actions'][0]['url'])->toContain('/rotas/'.$rota->id);

    $mail = (new RotaAnnouncementMail($ann, $rota->fresh(), '<script>x</script>'))->render();
    expect($mail)->toContain('&lt;script&gt;x&lt;/script&gt;')->not->toContain('<script>x</script>');
});

it('stores an escaped, line-broken body so links and tags never render in the bell', function () {
    [$section, $rota, $future] = pfixture();
    $ann = pmember($section, 'Ann');
    put($future, $ann);
    app(RotaPublisher::class)->publish($rota);
    app(RotaPublisher::class)->setAnnouncement($rota, "<a href=\"https://x\">x</a>\nline two");
    Notification::swap(new ChannelManager(app()));
    app(RotaPublisher::class)->publishChanges($rota->fresh());

    $body = $ann->notifications()->first()->data['body'];
    expect($body)->not->toContain('<a ')->toContain('&lt;a href')->toContain('<br />');
});

it('escapes the announcement in the first-publish email and keeps line breaks', function () {
    [$section, $rota, $future] = pfixture();
    $ann = pmember($section, 'Ann');
    put($future, $ann);
    app(RotaPublisher::class)->setAnnouncement($rota, "<script>x</script>\nline");
    app(RotaPublisher::class)->publish($rota->fresh());

    Notification::assertSentTo($ann, RotaPublishedNotification::class, function ($n) use ($ann) {
        $html = (string) $n->toMail($ann)->render();
        expect($html)->toContain('&lt;script&gt;x&lt;/script&gt;')->toContain('<br')->not->toContain('<script>');

        return true;
    });
});

it('leaves no empty announcement block in the first-publish email without an announcement', function () {
    [$section, $rota, $future] = pfixture();
    $ann = pmember($section, 'Ann');
    put($future, $ann);
    app(RotaPublisher::class)->publish($rota);

    Notification::assertSentTo($ann, RotaPublishedNotification::class, function ($n) use ($ann) {
        expect((string) $n->toMail($ann)->render())->not->toContain('<p></p>');

        return true;
    });
});

it('renders plain-text subjects for a rota with an ampersand in its name, while bodies stay escaped', function () {
    [$section, $rota] = pfixture();
    $rota->update(['name' => 'Tea & Coffee']);
    $rota = $rota->fresh();
    $ann = pmember($section, 'Ann');

    $mails = [
        new RotaChangedMail($ann, $rota, ['a'], []),
        new RotaWithdrawnMail($ann, $rota->name),
        new RotaAnnouncementMail($ann, $rota, 'Hi'),
        new RotaAvailabilityRequestMail($ann, $rota),
        new RotaPublishedMail($ann, $rota, ['a']),
    ];

    foreach ($mails as $mail) {
        $mail->build();
        expect($mail->subject)->toContain('Tea & Coffee')->not->toContain('&amp;');
        expect($mail->render())->toContain('Tea &amp; Coffee');
    }
});

it('deletes queued notifications whose rota has gone', function () {
    [, $rota] = pfixture();

    foreach ([new RotaPublishedNotification($rota, []), new RotaChangedNotification($rota, [], []), new RotaAvailabilityRequestNotification($rota)] as $n) {
        expect($n->deleteWhenMissingModels)->toBeTrue();
    }
});

it('keeps past snapshot rows when changes are published after a role is removed', function () {
    [$section, $rota, $future, $past] = pfixture();
    $role = RotaRole::factory()->for($rota)->create(['name' => 'Keys']);
    $ann = pmember($section, 'Ann');
    put($future, $ann, $role);
    put($past, $ann, $role);
    $publisher = app(RotaPublisher::class);
    $publisher->publish($rota);

    app(RotaBuilder::class)->removeRole($role);
    $publisher->publishChanges($rota->fresh());

    expect($rota->publishedAssignments()->where('person_id', $ann->person_id)->whereDate('date', '2026-02-01')->count())->toBe(1)
        ->and($rota->publishedAssignments()->whereDate('date', '2026-02-15')->count())->toBe(0);
});

it('sends a person affected by both assignment and announcement changes one email carrying the announcement', function () {
    [$section, $rota, $future] = pfixture();
    $ann = pmember($section, 'Ann');
    $bob = pmember($section, 'Bob');
    $cat = pmember($section, 'Cat');
    put($future, $ann);
    put($future, $bob);
    $publisher = app(RotaPublisher::class);
    $publisher->publish($rota);
    Notification::fake();

    RotaAssignment::query()->where('person_id', $bob->person_id)->delete();
    put($future, $cat);
    $publisher->setAnnouncement($rota, "Bring <b>charts</b>\nThanks");
    $publisher->publishChanges($rota->fresh());

    Notification::assertSentToTimes($bob, RotaChangedNotification::class, 1);
    Notification::assertSentToTimes($cat, RotaChangedNotification::class, 1);
    Notification::assertSentTo($cat, RotaChangedNotification::class, function ($n) use ($cat) {
        $html = (string) $n->toMail($cat)->render();
        expect($html)->toContain('Bring &lt;b&gt;charts&lt;/b&gt;')->toContain('<br')->not->toContain('<b>charts');

        return true;
    });
    Notification::assertSentTo($ann, RotaAnnouncementNotification::class, fn ($n) => $n->via($ann) === ['mail', 'database']);
    Notification::assertSentTo($cat, RotaAnnouncementNotification::class, fn ($n) => $n->via($cat) === ['database']);
    Notification::assertNotSentTo($bob, RotaAnnouncementNotification::class);
    Notification::assertNotSentTo($ann, RotaChangedNotification::class);
});

it('escapes the rota name in the bell title', function () {
    [$section, $rota] = pfixture();
    $rota->update(['name' => '<i>Tea</i> & Co']);
    $ann = pmember($section, 'Ann');
    $data = (new RotaAnnouncementNotification($rota->fresh(), 'Hi', 'https://x.test'))->toDatabase($ann);

    expect($data['title'])->not->toContain('<i>')->toContain('&lt;i&gt;Tea');
});
