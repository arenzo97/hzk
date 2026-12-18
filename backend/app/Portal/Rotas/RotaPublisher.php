<?php

declare(strict_types=1);

namespace App\Portal\Rotas;

use App\Enums\RotaStatus;
use App\Mail\RotaMailLines;
use App\Models\Person;
use App\Models\PublicShare;
use App\Models\Rota;
use App\Models\RotaAssignment;
use App\Models\RotaAvailability as RotaAvailabilityAnswer;
use App\Models\RotaDate;
use App\Models\RotaPublishedAssignment;
use App\Models\User;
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
    /** $notify false publishes silently: same snapshot and status, no mail or bell. The announcement is never sent here; see sendAnnouncement(). */
    public function publish(Rota $rota, bool $notify = true): void
    {
        if ($rota->isPublished()) {
            return;
        }

        DB::transaction(function () use ($rota): void {
            $this->snapshot($rota);
            $rota->update(['status' => RotaStatus::Published, 'published_at' => now(), 'changes_published_at' => null]);
        });

        if (! $notify) {
            return;
        }

        $this->futureSnapshot($rota)->groupBy('person_id')->each(function (Collection $rows) use ($rota): void {
            $this->notifyPerson($rows->first()->person, new RotaPublishedNotification($rota, $rows->map(fn ($r) => $this->line($r->date, $r->label, $r->role_name, $r->note))->all(), $this->shareUrl($rota)));
        });
    }

    /**
     * Account holders on the published rota's future dates: who sendAnnouncement() tells. Empty while the rota is a draft.
     * People without an account are never notified.
     *
     * @return Collection<int, User>
     */
    public function announcementRecipients(Rota $rota): Collection
    {
        if (! $rota->isPublished()) {
            return collect();
        }

        return $this->futureSnapshot($rota)->pluck('person')->filter()->pluck('user')->filter()->unique('id')->values();
    }

    /**
     * Saves the text as the rota's announcement (draft and published, so the Rota tab shows the latest one sent) and
     * sends it now: the bell, plus the email when the person has one. Blank text or nobody to tell sends and saves nothing.
     *
     * @return int how many people were told
     */
    public function sendAnnouncement(Rota $rota, ?string $text): int
    {
        $text = $this->clean($text);
        $recipients = $this->announcementRecipients($rota);

        if ($text === null || $recipients->isEmpty()) {
            return 0;
        }

        $rota->update(['announcement' => $text, 'published_announcement' => $text]);
        $url = RotaMailLines::rotaUrl($rota);

        $recipients->each(fn (User $user) => $user->notify(new RotaAnnouncementNotification($rota, $text, $url)));

        return $recipients->count();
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

        return new RotaChanges($added, $removed, $detailsChanged);
    }

    /**
     * $notify false publishes silently: the snapshot is replaced as normal, so the changes are absorbed (a later
     * notified publish does not tell anyone about them), but nobody is mailed or notified now. Only the people added or
     * removed are told when $notify; the announcement is never sent here.
     */
    public function publishChanges(Rota $rota, bool $notify = true): RotaChanges
    {
        $changes = $this->pendingChanges($rota);

        DB::transaction(function () use ($rota): void {
            $this->snapshot($rota);
            $rota->update(['changes_published_at' => now()]);
        });

        if (! $notify) {
            return $changes;
        }

        $people = collect([...$changes->added, ...$changes->removed])->pluck('person')->unique('id');

        foreach ($people as $person) {
            $mine = fn (array $list): array => collect($list)
                ->filter(fn (array $c): bool => $c['person']->is($person))
                ->map(fn (array $c): string => $this->line($c['date'], $c['label'], $c['role_name'], $c['note'] ?? null))
                ->values()->all();

            $this->notifyPerson($person, new RotaChangedNotification($rota, $mine($changes->added), $mine($changes->removed), $this->shareUrl($rota)));
        }

        return $changes;
    }

    /** $notify false withdraws silently: nobody on the rota is emailed. */
    public function unpublish(Rota $rota, bool $notify = true): void
    {
        if (! $rota->isPublished()) {
            return;
        }

        if ($notify) {
            $this->withdraw($rota);
        }

        $rota->update(['status' => RotaStatus::Draft]);
    }

    /** $notify false deletes silently: nobody on the rota is emailed. */
    public function delete(Rota $rota, bool $notify = true): void
    {
        if ($notify && $rota->isPublished()) {
            $this->withdraw($rota);
        }

        DB::transaction(function () use ($rota): void {
            PublicShare::query()->where('shareable_type', $rota->getMorphClass())->where('shareable_id', $rota->getKey())->delete();
            $rota->delete();
        });
    }

    /**
     * Without $again: opens collection and, the first time only, asks every account holder in the section (the automatic
     * request when collection opens). With $again: a manager's resend while collecting; it never opens collection.
     * $onlyUnanswered skips people who have answered any date. Account holders only: people without an account are never
     * notified; they answer on the public rota link.
     *
     * @return int how many people were asked
     */
    public function requestAvailability(Rota $rota, bool $onlyUnanswered = false, bool $again = false): int
    {
        if ($again) {
            if (! $rota->fresh()?->availability_open) {
                return 0;
            }
        } else {
            $rota->update(['availability_open' => true]);

            $first = Rota::query()->whereKey($rota->getKey())->whereNull('availability_requested_at')->update(['availability_requested_at' => now()]) === 1;

            if (! $first) {
                return 0;
            }

            $rota->refresh();
        }

        $recipients = $this->availabilityRequestRecipients($rota, $onlyUnanswered);
        $recipients->each(fn (User $user) => $user->notify(new RotaAvailabilityRequestNotification($rota)));

        return $recipients->count();
    }

    /**
     * Account holders in the section, optionally only those with no answer on any of the rota's dates.
     *
     * @return Collection<int, User>
     */
    public function availabilityRequestRecipients(Rota $rota, bool $onlyUnanswered = false): Collection
    {
        return $rota->section->members()
            ->has('user')
            ->when($onlyUnanswered, fn ($q) => $q->whereNotIn((new Person)->getQualifiedKeyName(), RotaAvailabilityAnswer::query()
                ->whereIn('rota_date_id', RotaDate::query()->where('rota_id', $rota->getKey())->select('id'))
                ->select('person_id')))
            ->with('user')
            ->get()
            ->pluck('user')
            ->filter()
            ->unique('id')
            ->values();
    }

    public function closeAvailability(Rota $rota): void
    {
        $rota->update(['availability_open' => false]);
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
