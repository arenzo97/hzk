<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Models\CalendarEntry;
use Closure;
use Filament\Forms\Components\Radio;

/** The "Just this entry" / "This and all following" choice shared by every calendar Delete action. */
class CalendarDeleteScope
{
    public const DESCRIPTION = 'Entries and their rota dates and notes are removed. Past entries are kept.';

    /** @param  Closure(): ?CalendarEntry  $entry  the entry the action acts on; the choice only shows for series entries */
    public static function field(Closure $entry): Radio
    {
        return Radio::make('scope')->label('Delete')
            ->options(['this' => 'Just this entry', 'following' => 'This and all following'])
            ->default('this')->required()
            ->visible(fn (): bool => $entry()?->calendar_series_id !== null);
    }
}
