<?php

declare(strict_types=1);

namespace App\Portal\Rotas;

use App\Models\Person;
use Carbon\CarbonInterface;

/**
 * What differs between the draft and the published snapshot, for future dates.
 *
 * @phpstan-type Change array{person: Person, date: CarbonInterface, label: ?string, role_name: ?string, note?: ?string}
 */
final class RotaChanges
{
    /**
     * @param  list<Change>  $added
     * @param  list<Change>  $removed
     */
    public function __construct(
        public readonly array $added,
        public readonly array $removed,
        public readonly bool $detailsChanged,
        public readonly bool $announcementChanged = false,
    ) {}

    public function isEmpty(): bool
    {
        return $this->added === [] && $this->removed === [] && ! $this->detailsChanged && ! $this->announcementChanged;
    }
}
