<?php

declare(strict_types=1);

namespace App\Portal\Rotas;

use App\Enums\RotaStatus;
use App\Mail\RotaMailLines;
use App\Models\Person;
use App\Models\PublicShare;
use App\Models\Rota;
use App\Models\RotaAssignment;
use App\Models\RotaPublishedAssignment;
use App\Notifications\RotaAnnouncementNotification;
use App\Notifications\RotaAvailabilityRequestNotification;
use App\Notifications\RotaChangedNotification;
use App\Notifications\RotaPublishedNotification;
use App\Notifications\RotaWithdrawnNotification;
use App\Portal\PortalHosts;
use App\Portal\PortalTime;
use App\Portal\Shares\PublicShares;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Publishing a rota's snapshot, telling people about it, and withdrawing it. Past dates are snapshotted but never emailed or diffed. */
class RotaPublisher
{
    /** $notify false publishes silently: same snapshot and status, no mail, bell or announcement. */
    public function publish(Rota $rota, bool $notify = true): void
    {
        if ($rota->isPublished()) {
            return;
        }

        DB::transaction(function () use ($rota): void {
            $this->snapshot($rota);
            $rota->update(['status' => RotaStatus::Published, 'published_at' => now(), 'changes_published_at' => null, 'published_announcement' => $this->clean($rota->announcement)]);
        });

        if (! $notify) {
            return;
        }

        $this->futureSnapshot($rota)->groupBy('person_id')->each(function (Collection $rows) use ($rota): void {
            $this->notifyPerson($rows->first()->person, new RotaPublishedNotification($rota, $rows->map(fn ($r) => $this->line($r->date, $r->label, $r->role_name, $r->note))->all(), $this->shareUrl($rota), $this->clean($rota->published_announcement)));
        });

        $this->announce($rota, changed: true, withMail: false);
    }

    /** Saves the draft announcement; blank clears it. Nothing reaches members until publish. */
    public function setAnnouncement(Rota $rota, ?string $text): void
    {
        $rota->update(['announcement' => $this->clean($text)]);
    }

    public function pendingChanges(Rota $rota): RotaChanges
    {
        $today = PortalTime::today()->format('Y-m-d');

        $current = RotaAssignment::query()
            ->whereHas('date', fn ($q) => $q->where('rota_id', $rota->getKey())->from($today))
            ->with(['date', 'role', 'person.user'])
            ->get()
            ->keyBy(fn (RotaAssignment $a): string => $this->key($a->rota_date_id, $a->person_id, $a->rota_role_id));

        // A row whose person has been deleted is history only: never a removal to tell anyone about.
        $snapshot = $this->futureSnapshot($rota)
            ->whereNotNull('person_id')
            ->keyBy(fn (RotaPublishedAssignment $s): string => $this->snapshotKey($s));

        // The entry moved or was retitled: for that person it is a removal of the old line and an addition of the new.
        $moved = $current->intersectByKeys($snapshot)->filter(function (RotaAssignment $a, string $key) use ($snapshot): bool {
            $s = $snapshot[$key];

            return $a->date->date->format('Y-m-d') !== $s->date->format('Y-m-d')
                || (string) $a->date->label !== (string) $s->label
                || (string) $a->note !== (string) $s->note;
        });

        $added = $current->diffKeys($snapshot)->union($moved)->map(fn (RotaAssignment $a): array => [
            'person' => $a->person,
            'date' => $a->date->date,
            'label' => $a->date->label,
            'role_name' => $a->role?->name,
            'note' => $a->note,
        ])->values()->all();

        $removed = $snapshot->diffKeys($current)->union($snapshot->intersectByKeys($moved))->map(fn (RotaPublishedAssignment $s): array => [
            'person' => $s->person,
            'date' => $s->date,
            'label' => $s->label,
            'role_name' => $s->role_name,
            'note' => $s->note,
        ])->values()->all();

        $detailsChanged = $current->intersectByKeys($snapshot)->contains(
            fn (RotaAssignment $a, string $key): bool => (string) $a->role?->name !== (string) $snapshot[$key]->role_name,
        );

        return new RotaChanges($added, $removed, $detailsChanged, $this->clean($rota->announcement) !== $this->clean($rota->published_announcement));
    }

    /**
     * $notify false publishes silently: the snapshot and published announcement are replaced as normal, so the changes
     * are absorbed (a later notified publish does not tell anyone about them), but nobody is mailed or notified now.
     */
    public function publishChanges(Rota $rota, bool $notify = true): RotaChanges
    {
        $changes = $this->pendingChanges($rota);

        DB::transaction(function () use ($rota): void {
            $this->snapshot($rota);
            $rota->update(['changes_published_at' => now(), 'published_announcement' => $this->clean($rota->announcement)]);
        });

        if (! $notify) {
            return $changes;
        }

        $people = collect([...$changes->added, ...$changes->removed])->pluck('person')->unique('id');
        $announcement = $changes->announcementChanged ? $this->clean($rota->published_announcement) : null;

        $this->announce($rota, changed: $changes->announcementChanged, withMail: true, mailExcept: $people->pluck('id')->all());

        foreach ($people as $person) {
            $mine = fn (array $list): array => collect($list)
                ->filter(fn (array $c): bool => $c['person']->is($person))
                ->map(fn (array $c): string => $this->line($c['date'], $c['label'], $c['role_name'], $c['note'] ?? null))
                ->values()->all();

            $this->notifyPerson($person, new RotaChangedNotification($rota, $mine($changes->added), $mine($changes->removed), $this->shareUrl($rota), $announcement));
        }

        return $changes;
    }

    public function unpublish(Rota $rota): void
    {
        if (! $rota->isPublished()) {
            return;
        }

        $this->withdraw($rota);
        $rota->update(['status' => RotaStatus::Draft]);
    }

    public function delete(Rota $rota): void
    {
        if ($rota->isPublished()) {
            $this->withdraw($rota);
        }

        DB::transaction(function () use ($rota): void {
            PublicShare::query()->where('shareable_type', $rota->getMorphClass())->where('shareable_id', $rota->getKey())->delete();
            $rota->delete();
        });
    }

    public function requestAvailability(Rota $rota): void
    {
        $rota->update(['availability_open' => true]);

        $first = Rota::query()->whereKey($rota->getKey())->whereNull('availability_requested_at')->update(['availability_requested_at' => now()]) === 1;

        if (! $first) {
            return;
        }

        $rota->refresh();

        // Account holders only: people without an account are never emailed; they answer on the public rota link.
        foreach ($rota->section->members()->has('user')->with('user')->get() as $member) {
            $this->notifyPerson($member, new RotaAvailabilityRequestNotification($rota));
        }
    }

    public function closeAvailability(Rota $rota): void
    {
        $rota->update(['availability_open' => false]);
    }

    /**
     * Tells account holders on the future snapshot, once, when a non-empty announcement has just been published:
     * the bell, plus the email when $withMail. People without an account are never notified.
     *
     * @param  list<int>  $mailExcept  person ids who already get the text in another email
     */
    private function announce(Rota $rota, bool $changed, bool $withMail, array $mailExcept = []): void
    {
        $text = $this->clean($rota->published_announcement);

        if (! $changed || $text === null) {
            return;
        }

        $url = RotaMailLines::rotaUrl($rota);

        $this->futureSnapshot($rota)->pluck('person')->filter()->unique('id')->each(function (Person $person) use ($rota, $text, $url, $withMail, $mailExcept): void {
            $mail = $withMail && ! in_array($person->id, $mailExcept, true);

            $person->user?->notify(new RotaAnnouncementNotification($rota, $text, $url, mail: $mail));
        });
    }

    private function clean(?string $text): ?string
    {
        $text = trim((string) $text);

        return $text === '' ? null : $text;
    }

    private function shareUrl(Rota $rota): ?string
    {
        $share = app(PublicShares::class)->activeFor($rota);

        return $share ? rtrim(PortalHosts::homeUrl(), '/').'/share/'.$share->token : null;
    }

    private function withdraw(Rota $rota): void
    {
        $this->futureSnapshot($rota)->pluck('person')->filter()->unique('id')->each(
            fn (Person $person) => $this->notifyPerson($person, new RotaWithdrawnNotification($rota->name)),
        );
    }

    /** Replaces the future snapshot with the current assignments; existing past rows are kept as published. The first snapshot takes everything. */
    private function snapshot(Rota $rota): void
    {
        $today = PortalTime::today()->format('Y-m-d');
        $keepPast = $rota->publishedAssignments()->whereDate('date', '<', $today)->exists();

        $rota->publishedAssignments()->whereDate('date', '>=', $today)->delete();

        $now = now();
        $rows = RotaAssignment::query()
            ->whereHas('date', fn ($q) => $q->where('rota_id', $rota->getKey())->when($keepPast, fn ($q) => $q->from($today)))
            ->with(['date', 'role', 'person'])
            ->get()
            ->map(fn (RotaAssignment $a): array => [
                'rota_id' => $rota->getKey(),
                'person_id' => $a->person_id,
                'person_name' => $a->person->name,
                'rota_date_id' => $a->rota_date_id,
                'rota_role_id' => $a->rota_role_id,
                'calendar_entry_id' => $a->date->calendar_entry_id,
                'date' => $a->date->date->format('Y-m-d'),
                'label' => $a->date->label,
                'role_name' => $a->role?->name,
                'role_sort' => $a->role?->sort,
                'note' => $a->note,
                'created_at' => $now,
                'updated_at' => $now,
            ])->all();

        RotaPublishedAssignment::query()->insert($rows);
    }

    /** @return Collection<int, RotaPublishedAssignment> */
    private function futureSnapshot(Rota $rota): Collection
    {
        return $rota->publishedAssignments()
            ->whereDate('date', '>=', PortalTime::today()->format('Y-m-d'))
            ->with('person.user')
            ->orderBy('date')
            ->orderBy('role_sort')
            ->get();
    }

    /** A snapshot row whose date or role has since been deleted can never match a current assignment. */
    private function snapshotKey(RotaPublishedAssignment $s): string
    {
        $orphan = $s->rota_date_id === null || ($s->rota_role_id === null && $s->role_name !== null);

        return $orphan ? 'orphan:'.$s->getKey() : $this->key($s->rota_date_id, $s->person_id, $s->rota_role_id);
    }

    private function key(int $dateId, int $personId, ?int $roleId): string
    {
        return $dateId.':'.$personId.':'.($roleId ?? 'none');
    }

    private function line(\DateTimeInterface $date, ?string $label, ?string $role, ?string $note = null): string
    {
        return $date->format('D j M Y')
            .($label ? ' - '.$label : '')
            .($role ? ' ('.$role.')' : '')
            .($note ? ' ['.$note.']' : '');
    }

    /** Account holders only (mail and bell); a person without an account is never notified. */
    public function notifyPerson(Person $person, Notification $notification): void
    {
        $user = $person->user;

        if ($user !== null && trim((string) $user->email) !== '') {
            $user->notify($notification);
        }
    }
}
