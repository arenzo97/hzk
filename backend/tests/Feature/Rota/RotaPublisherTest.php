<?php

namespace Tests\Feature\Rota\RotaPublisherTest;

use App\Enums\PortalRole;
use App\Enums\RotaStatus;
use App\Models\PortalSection;
use App\Models\PublicShare;
use App\Models\Rota;
use App\Models\RotaAssignment;
use App\Models\RotaDate;
use App\Models\RotaRole;
use App\Models\User;
use App\Notifications\RotaAvailabilityRequestNotification;
use App\Notifications\RotaChangedNotification;
use App\Notifications\RotaPublishedNotification;
use App\Notifications\RotaWithdrawnNotification;
use App\Portal\Rotas\RotaBuilder;
use App\Portal\Rotas\RotaPublisher;
use App\Portal\Shares\PublicShares;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;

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
    $user->portalSections()->attach($section, ['role' => PortalRole::Member->value]);

    return $user;
}

function pfixture(): array
{
    $section = PortalSection::factory()->create();
    $rota = Rota::factory()->for($section, 'section')->create();
    $future = RotaDate::factory()->for($rota)->create(['date' => '2026-02-15', 'label' => 'Morning']);
    $past = RotaDate::factory()->for($rota)->create(['date' => '2026-02-01']);

    return [$section, $rota, $future, $past];
}

function put(RotaDate $date, User $user, ?RotaRole $role = null): void
{
    RotaAssignment::query()->create(['rota_date_id' => $date->id, 'user_id' => $user->id, 'rota_role_id' => $role?->id]);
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
    $row = $rota->publishedAssignments()->where('user_id', $ann->id)->where('rota_role_id', $keys->id)->whereDate('date', '2026-02-15')->first();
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
    $other = RotaDate::factory()->for($rota)->create(['date' => '2026-02-22']);
    put($future, $ann, $keys);
    put($future, $bob, $keys);
    put($other, $cat, $keys);
    put($past, $cat, $keys);
    $publisher = app(RotaPublisher::class);
    $publisher->publish($rota);

    expect($publisher->pendingChanges($rota)->isEmpty())->toBeTrue();

    $dan = pmember($section, 'Dan');
    put($future, $dan, $vox);
    RotaAssignment::query()->where('user_id', $ann->id)->update(['rota_role_id' => $vox->id]);
    $other->delete();
    RotaAssignment::query()->where('user_id', $cat->id)->whereHas('date', fn ($q) => $q->where('date', '<', '2026-02-10'))->delete();

    $changes = $publisher->pendingChanges($rota->fresh());
    $pairs = fn ($list) => collect($list)->map(fn ($c) => $c['user']->first_name.':'.$c['role_name'])->sort()->values()->all();
    expect($pairs($changes->added))->toBe(['Ann:Vocals', 'Dan:Vocals'])
        ->and($pairs($changes->removed))->toBe(['Ann:Keys', 'Cat:Keys'])
        ->and($changes->isEmpty())->toBeFalse();
    expect($changes->added[0])->toHaveKeys(['user', 'date', 'label', 'role_name']);
});

it('flags details-only changes', function () {
    [$section, $rota, $future] = pfixture();
    $ann = pmember($section, 'Ann');
    put($future, $ann);
    $publisher = app(RotaPublisher::class);
    $publisher->publish($rota);

    Notification::fake();
    $future->update(['label' => 'Evening']);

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

    RotaAssignment::query()->where('user_id', $bob->id)->delete();
    put($future, $cat);

    $publisher->publishChanges($rota->fresh());

    Notification::assertSentToTimes($bob, RotaChangedNotification::class, 1);
    Notification::assertSentToTimes($cat, RotaChangedNotification::class, 1);
    Notification::assertNothingSentTo($ann);
    expect($rota->fresh()->changes_published_at)->not->toBeNull()
        ->and($publisher->pendingChanges($rota->fresh())->isEmpty())->toBeTrue()
        ->and($rota->publishedAssignments()->where('user_id', $cat->id)->exists())->toBeTrue();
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
    $first = app(RotaBuilder::class)->assign($future, $ann, null);

    expect(app(RotaBuilder::class)->assign($future, $ann, null)->id)->toBe($first->id);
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
