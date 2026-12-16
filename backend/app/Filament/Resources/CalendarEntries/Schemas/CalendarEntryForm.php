<?php

declare(strict_types=1);

namespace App\Filament\Resources\CalendarEntries\Schemas;

use App\Models\CalendarEntry;
use App\Models\CalendarSeries;
use App\Models\PortalSection;
use App\Models\User;
use App\Portal\Calendar\CalendarEntries;
use App\Portal\Calendar\CalendarSeriesService;
use App\Portal\Calendar\RepeatFor;
use App\Portal\PortalTime;
use Carbon\CarbonImmutable;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\TimePicker;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;

/** The entry fields shared by Admin → Portal → Calendar and the portal Calendar page. */
class CalendarEntryForm
{
    public const REMOVED_TEAMS_WARNING = 'Removing a team deletes its rota dates and notes on this entry.';

    public static function configure(Schema $schema, bool $creating = false): Schema
    {
        return $schema->components(self::components($creating));
    }

    /** @return list<Component> */
    public static function components(bool $creating): array
    {
        return [
            Select::make('type')->required()->native(false)->live()->default('event')
                ->options(['event' => 'Event', 'holiday' => 'Holiday'])
                ->helperText(fn (Get $get): ?string => ! $creating && $get('type') === 'holiday'
                    ? 'A holiday has no teams: every team\'s rota dates and notes on this entry will be deleted.'
                    : null),
            Toggle::make('repeat')->label('Repeats')->live()->default(false)
                ->visible(fn (Get $get): bool => $creating && $get('type') !== 'holiday'),
            DatePicker::make('date')->required()->native(false)
                ->label(fn (Get $get): string => $get('repeat') ? 'First date' : 'Date')
                ->default(fn () => PortalTime::today()->format('Y-m-d')),
            TextInput::make('title')->required()->maxLength(120),
            TimePicker::make('starts_at')->label('Starts')->seconds(false),
            TimePicker::make('ends_at')->label('Ends')->seconds(false)->after('starts_at'),
            TextInput::make('venue')->maxLength(120),
            Select::make('freq')->label('Repeat')->native(false)->live()->default('weekly')
                ->options(['weekly' => 'Every N weeks', 'monthly' => 'Monthly'])
                ->required(fn (Get $get): bool => (bool) $get('repeat'))
                ->visible(fn (Get $get): bool => $creating && (bool) $get('repeat')),
            TextInput::make('interval')->label('Every N weeks')->numeric()->minValue(1)->maxValue(52)->default(1)
                ->required(fn (Get $get): bool => (bool) $get('repeat') && $get('freq') === 'weekly')
                ->visible(fn (Get $get): bool => $creating && (bool) $get('repeat') && $get('freq') === 'weekly'),
            Select::make('nth')->label('Which')->native(false)->default(1)
                ->options([1 => 'First', 2 => 'Second', 3 => 'Third', 4 => 'Fourth', -1 => 'Last'])
                ->required(fn (Get $get): bool => (bool) $get('repeat') && $get('freq') === 'monthly')
                ->visible(fn (Get $get): bool => $creating && (bool) $get('repeat') && $get('freq') === 'monthly'),
            Select::make('weekday')->native(false)->default(7)
                ->options([1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'])
                ->required(fn (Get $get): bool => (bool) $get('repeat'))
                ->visible(fn (Get $get): bool => $creating && (bool) $get('repeat')),
            ...RepeatFor::fields('date', fn (Get $get): bool => $creating && (bool) $get('repeat')),
            Select::make('section_ids')->label('Teams')->multiple()->native(false)
                ->options(fn (): array => PortalSection::query()->active()->ordered()->pluck('name', 'id')->all())
                ->helperText($creating ? null : self::REMOVED_TEAMS_WARNING)
                ->visible(fn (Get $get): bool => $get('type') !== 'holiday'),
        ];
    }

    /** Creates a one-off entry, or a series when "Repeats" is on. */
    public static function create(User $by, array $data): CalendarEntry|CalendarSeries
    {
        $common = [
            'title' => $data['title'] ?? null,
            'venue' => $data['venue'] ?? null,
            'starts_at' => $data['starts_at'] ?? null,
            'ends_at' => $data['ends_at'] ?? null,
            'section_ids' => self::ids($data),
        ];
        $date = self::day($data['date'] ?? null);

        if (! empty($data['repeat']) && ($data['type'] ?? 'event') !== 'holiday') {
            $rule = ($data['freq'] ?? 'weekly') === 'monthly'
                ? ['freq' => 'monthly', 'nth' => (int) ($data['nth'] ?? 1), 'weekday' => (int) ($data['weekday'] ?? 7)]
                : ['freq' => 'weekly', 'interval' => (int) ($data['interval'] ?? 1), 'weekday' => (int) ($data['weekday'] ?? 7)];

            return app(CalendarSeriesService::class)->create($by, $common + [
                'starts_on' => $date,
                'until' => RepeatFor::until($data['repeat_for'] ?? null, CarbonImmutable::parse((string) $date, PortalTime::timezone()), $data['until'] ?? null),
                'rule' => $rule,
            ], null);
        }

        return app(CalendarEntries::class)->create($by, $common + ['type' => $data['type'] ?? 'event', 'date' => $date], null);
    }

    /** Updates just this entry. */
    public static function update(User $by, CalendarEntry $entry, array $data): CalendarEntry
    {
        return app(CalendarEntries::class)->update($by, $entry, [
            'type' => $data['type'] ?? 'event',
            'date' => self::day($data['date'] ?? null),
            'title' => $data['title'] ?? null,
            'venue' => $data['venue'] ?? null,
            'starts_at' => $data['starts_at'] ?? null,
            'ends_at' => $data['ends_at'] ?? null,
            'section_ids' => self::ids($data),
        ]);
    }

    /** @return array<string, mixed> */
    public static function fill(CalendarEntry $entry): array
    {
        return [
            'type' => $entry->type->value,
            'date' => $entry->date->format('Y-m-d'),
            'title' => $entry->title,
            'venue' => $entry->venue,
            'starts_at' => app(CalendarEntries::class)->time($entry->starts_at),
            'ends_at' => app(CalendarEntries::class)->time($entry->ends_at),
            'section_ids' => $entry->sections()->pluck('portal_sections.id')->all(),
        ];
    }

    /** @return list<int> */
    private static function ids(array $data): array
    {
        return array_map('intval', (array) ($data['section_ids'] ?? []));
    }

    private static function day(mixed $value): ?string
    {
        return filled($value) ? CarbonImmutable::parse((string) $value, PortalTime::timezone())->format('Y-m-d') : null;
    }
}
