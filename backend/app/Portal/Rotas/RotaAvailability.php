<?php

declare(strict_types=1);

namespace App\Portal\Rotas;

use App\Enums\AvailabilityStatus;
use App\Models\Person;
use App\Models\Rota;
use App\Models\RotaAvailability as Answer;
use App\Models\RotaDate;
use App\Portal\PortalTime;
use InvalidArgumentException;

/** Members saying which dates they can do. Only section members may answer, while collection is open, for today or later. */
class RotaAvailability
{
    public const SOURCE_PORTAL = 'portal';

    public const SOURCE_PUBLIC_LINK = 'public_link';

    /** $source records where the answer came from: the portal, or the public rota link. */
    public function set(RotaDate $date, Person $person, ?AvailabilityStatus $status, string $source = self::SOURCE_PORTAL): void
    {
        if (! in_array($source, [self::SOURCE_PORTAL, self::SOURCE_PUBLIC_LINK], true)) {
            throw new InvalidArgumentException('Unknown availability source.');
        }

        $rota = $date->rota;

        if (! $rota->availability_open) {
            throw new InvalidArgumentException('Availability is not being collected for this rota.');
        }

        if (! $rota->section->members()->whereKey($person->getKey())->exists()) {
            throw new InvalidArgumentException('Only members of the section can give availability.');
        }

        if ($date->date->format('Y-m-d') < PortalTime::today()->format('Y-m-d')) {
            throw new InvalidArgumentException('Availability cannot be changed for a past date.');
        }

        if ($status === null) {
            Answer::query()->where('rota_date_id', $date->getKey())->where('person_id', $person->getKey())->delete();

            return;
        }

        Answer::query()->updateOrCreate(
            ['rota_date_id' => $date->getKey(), 'person_id' => $person->getKey()],
            ['status' => $status, 'source' => $source],
        );
    }

    /** none, Available, Unavailable, none. */
    public function cycle(RotaDate $date, Person $person): ?AvailabilityStatus
    {
        $current = Answer::query()->where('rota_date_id', $date->getKey())->where('person_id', $person->getKey())->first()?->status;

        $next = match ($current) {
            null => AvailabilityStatus::Available,
            AvailabilityStatus::Available => AvailabilityStatus::Unavailable,
            AvailabilityStatus::Unavailable => null,
        };

        $this->set($date, $person, $next);

        return $next;
    }

    /** @return array<int, AvailabilityStatus> keyed by rota date id */
    public function forMember(Rota $rota, Person $person): array
    {
        return Answer::query()
            ->whereIn('rota_date_id', $rota->dates()->select('rota_dates.id'))
            ->where('person_id', $person->getKey())
            ->get()
            ->mapWithKeys(fn (Answer $answer) => [$answer->rota_date_id => $answer->status])
            ->all();
    }

    /** @return array<int, array{available: int, unavailable: int, unanswered: int}> keyed by rota date id */
    public function summary(Rota $rota): array
    {
        $memberIds = $rota->section->members()->pluck('people.id')->all();
        $answers = Answer::query()
            ->whereIn('rota_date_id', $rota->dates()->select('rota_dates.id'))
            ->whereIn('person_id', $memberIds)
            ->get()
            ->groupBy('rota_date_id');

        $summary = [];

        foreach ($rota->dates()->pluck('id') as $dateId) {
            $group = $answers->get($dateId, collect());
            $available = $group->where('status', AvailabilityStatus::Available)->count();
            $unavailable = $group->where('status', AvailabilityStatus::Unavailable)->count();

            $summary[$dateId] = [
                'available' => $available,
                'unavailable' => $unavailable,
                'unanswered' => count($memberIds) - $available - $unavailable,
            ];
        }

        return $summary;
    }
}
