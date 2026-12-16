<?php

declare(strict_types=1);

namespace App\Portal\Calendar;

use Carbon\CarbonImmutable;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Validation\ValidationException;

/** The "Repeat for" choices of a repeating series, converted to the series' last day. */
class RepeatFor
{
    public const DEFAULT = '4w';

    /** @return array<string, string> */
    public static function options(): array
    {
        return ['2w' => '2 weeks', '4w' => '4 weeks', '3m' => '3 months', '6m' => '6 months', '1y' => '1 year', 'custom' => 'Until a date…'];
    }

    /** The last day: start + duration - 1 day. A null choice means the default; "custom" needs a date. */
    public static function until(?string $choice, CarbonImmutable $start, ?string $customDate): string
    {
        $choice = filled($choice) ? $choice : self::DEFAULT;

        if (! array_key_exists($choice, self::options())) {
            throw ValidationException::withMessages(['repeat_for' => 'Choose how long to repeat for.']);
        }

        if ($choice === 'custom') {
            if (blank($customDate)) {
                throw ValidationException::withMessages(['until' => 'Pick the last date.']);
            }

            return CarbonImmutable::parse($customDate, $start->getTimezone())->format('Y-m-d');
        }

        $end = match ($choice) {
            '2w' => $start->addDays(14),
            '4w' => $start->addDays(28),
            '3m' => $start->addMonthsNoOverflow(3),
            '6m' => $start->addMonthsNoOverflow(6),
            '1y' => $start->addYearNoOverflow(),
        };

        return $end->subDay()->format('Y-m-d');
    }

    /** The two form fields; the date picker only shows (and is required) for "Until a date…". @param  callable(Get): bool  $visible */
    public static function fields(string $startField, ?callable $visible = null): array
    {
        $shown = fn (Get $get): bool => ($visible === null || $visible($get));
        $custom = fn (Get $get): bool => $shown($get) && $get('repeat_for') === 'custom';

        return [
            Select::make('repeat_for')->label('Repeat for')->native(false)->live()
                ->options(self::options())->default(self::DEFAULT)->selectablePlaceholder(false)
                ->required($shown)->visible($shown),
            DatePicker::make('until')->label('Last date')->native(false)
                ->afterOrEqual($startField)->required($custom)->visible($custom),
        ];
    }
}
