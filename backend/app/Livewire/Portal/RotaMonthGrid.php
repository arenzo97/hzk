<?php

declare(strict_types=1);

namespace App\Livewire\Portal;

use App\Models\CalendarSeries;
use App\Models\Person;
use App\Models\Rota;
use App\Models\User;
use App\Portal\Calendar\RepeatFor;
use App\Portal\PortalTime;
use App\Portal\Rotas\RotaAvailability;
use App\Portal\Rotas\RotaCalendar;
use App\Portal\Rotas\RotaDirectory;
use App\Portal\Rotas\RotaPublisher;
use App\Portal\Sections\SectionDirectory;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\TimePicker;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Throwable;

/**
 * A month grid of the section's calendar entries: managers pick the entries the rota covers ("dates" mode),
 * members answer the rota's dates ("availability" mode).
 */
class RotaMonthGrid extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    private const WEEKDAYS = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'];

    #[Locked]
    public int $rotaId = 0;

    #[Locked]
    public string $mode = 'dates';

    public int $year = 0;

    public int $month = 0;

    /** Availability mode: what the status region says after the last answer, e.g. "Thursday 10 December, Carol service: Available". */
    #[Locked]
    public string $announcement = '';

    public function mount(int $rotaId, string $mode): void
    {
        abort_unless(in_array($mode, ['dates', 'availability'], true), 404);

        $this->rotaId = $rotaId;
        $this->mode = $mode;
        $this->rota();

        $today = PortalTime::today();
        $this->year = $today->year;
        $this->month = $today->month;
    }

    /** Re-resolved on every call: the section must be visible to the user and the rota visible within it. */
    private function rota(): Rota
    {
        $rota = Rota::query()->with('section')->find($this->rotaId);
        abort_if($rota === null, 404);

        $section = app(SectionDirectory::class)->findForUser($this->user(), $rota->section->slug);
        abort_unless(app(RotaDirectory::class)->visibleTo($this->user(), $section)->contains('id', $rota->getKey()), 404);

        return $rota;
    }

    private function user(): User
    {
        /** @var User $user */
        $user = auth()->user();

        return $user;
    }

    public function canManage(): bool
    {
        $rota = $this->rota();

        return app(SectionDirectory::class)->canManageRotas($this->user(), $rota->section);
    }

    private function requireManager(): Rota
    {
        $rota = $this->rota();
        abort_unless(app(SectionDirectory::class)->canManageRotas($this->user(), $rota->section), 403);
        abort_unless($this->mode === 'dates', 403);

        return $rota;
    }

    public function updatedMonth(): void
    {
        if ($this->month < 1 || $this->month > 12) {
            $this->month = PortalTime::today()->month;
        }
    }

    public function updatedYear(): void
    {
        if ($this->year < 2000 || $this->year > 2100) {
            $this->year = PortalTime::today()->year;
        }
    }

    public function previousMonth(): void
    {
        $this->shiftMonth(-1);
    }

    public function nextMonth(): void
    {
        $this->shiftMonth(1);
    }

    private function shiftMonth(int $by): void
    {
        $this->rota();
        $first = CarbonImmutable::create($this->year, $this->month, 1)->addMonthsNoOverflow($by);
        $this->year = $first->year;
        $this->month = $first->month;
    }

    /** Dates mode: adds the section's entry to the rota, or removes it. */
    public function toggleEntry(int $entryId): void
    {
        $rota = $this->requireManager();
        $entry = app(RotaCalendar::class)->sectionEntries($rota->section)->whereKey($entryId)->first();

        if ($entry === null) {
            return;
        }

        try {
            app(RotaCalendar::class)->toggleEntry($rota, $entry);
        } catch (InvalidArgumentException $e) {
            $this->refuse($e->getMessage());
        }
    }

    /** Availability mode: cycles the member's answer for one of the rota's dates. */
    public function answer(int $rotaDateId): void
    {
        $rota = $this->rota();
        $rotaDate = $rota->dates()->whereKey($rotaDateId)->first();

        if ($rotaDate === null || $this->mode !== 'availability') {
            return;
        }

        try {
            $person = $this->user()->person;

            if ($person === null || ! $rota->section->members()->whereKey($person->getKey())->exists()) {
                throw new InvalidArgumentException('Only members of the section can give availability.');
            }

            $status = app(RotaAvailability::class)->cycle($rotaDate, $person);
            $this->announcement = app(RotaAvailability::class)->announcement($rotaDate, $status);
        } catch (InvalidArgumentException $e) {
            // One channel for errors: the Filament notification (its container is a live region), not the status region too.
            $this->announcement = '';
            $this->refuse($e->getMessage());
        }
    }

    public function toggleCollecting(): void
    {
        $rota = $this->requireManager();

        if ($rota->availability_open) {
            app(RotaPublisher::class)->closeAvailability($rota);
        } else {
            app(RotaPublisher::class)->requestAvailability($rota);
        }
    }

    public function newEntryAction(): Action
    {
        return Action::make('newEntry')
            ->label('New entry')
            ->icon('heroicon-o-plus')
            ->color('gray')
            ->modalHeading('New team entry')
            ->modalDescription('Creates an entry on this team\'s calendar and adds it to the rota.')
            ->modalSubmitActionLabel('Create and add')
            ->mountUsing(function (Schema $schema, array $arguments, Action $action): void {
                $date = $this->ymd($arguments['date'] ?? null) ?? PortalTime::today()->format('Y-m-d');

                if (! $this->canManage() || $this->mode !== 'dates' || $date < PortalTime::today()->format('Y-m-d')) {
                    $action->halt();
                }

                $schema->fill(['date' => $date]);
            })
            ->schema([
                DatePicker::make('date')->required()->native(false)->minDate(fn () => PortalTime::today()->format('Y-m-d')),
                ...$this->entryFields(),
            ])
            ->action(function (array $data): void {
                $rota = $this->requireManager();

                try {
                    app(RotaCalendar::class)->createTeamEntry($rota, $this->user(), $this->entryData($data) + ['date' => $this->ymd($data['date'] ?? null)]);
                    Notification::make()->success()->title('Entry added')->send();
                } catch (InvalidArgumentException|AuthorizationException|ValidationException $e) {
                    $this->refuse($this->reason($e));
                }
            });
    }

    public function addSeriesAction(): Action
    {
        return Action::make('addSeries')
            ->label('Add a series')
            ->icon('heroicon-o-arrow-path')
            ->color('gray')
            ->modalHeading('Add all entries in a series')
            ->modalDescription('Adds the series\' upcoming entries on this team\'s calendar. Entries the series gets later are not added automatically.')
            ->modalSubmitActionLabel('Add entries')
            ->schema([
                Select::make('series')->required()->native(false)->options(fn (): array => $this->seriesOptions()),
            ])
            ->action(function (array $data): void {
                $rota = $this->requireManager();
                $series = CalendarSeries::query()->whereKey(array_keys($this->seriesOptions()))->find($data['series'] ?? 0);

                if ($series === null) {
                    $this->refuse('That series is not on this team\'s calendar.');

                    return;
                }

                $added = app(RotaCalendar::class)->addSeries($rota, $series);
                Notification::make()->success()->title($added === 1 ? '1 date added' : $added.' dates added')->send();
            });
    }

    public function newSeriesAction(): Action
    {
        return Action::make('newSeries')
            ->label('New repeating entry')
            ->icon('heroicon-o-calendar-days')
            ->color('gray')
            ->modalHeading('New repeating team entry')
            ->modalDescription('Creates repeating entries on this team\'s calendar and adds them to the rota.')
            ->modalSubmitActionLabel('Create and add')
            ->schema([
                ...$this->entryFields(),
                Select::make('freq')->label('Repeats')->required()->native(false)->live()->default('weekly')
                    ->options(['weekly' => 'Weekly', 'monthly' => 'Monthly']),
                Select::make('weekday')->label('On')->required()->native(false)->options(self::WEEKDAYS),
                TextInput::make('interval')->label('Every how many weeks')->integer()->minValue(1)->maxValue(52)->default(1)
                    ->required(fn (Get $get): bool => $get('freq') === 'weekly')->visible(fn (Get $get): bool => $get('freq') === 'weekly'),
                Select::make('nth')->label('Which one')->native(false)
                    ->options([1 => 'First', 2 => 'Second', 3 => 'Third', 4 => 'Fourth', -1 => 'Last'])
                    ->required(fn (Get $get): bool => $get('freq') === 'monthly')->visible(fn (Get $get): bool => $get('freq') === 'monthly'),
                DatePicker::make('starts_on')->label('From')->required()->native(false)->default(fn () => PortalTime::today()->format('Y-m-d')),
                ...RepeatFor::fields('starts_on'),
            ])
            ->action(function (array $data): void {
                $rota = $this->requireManager();
                $rule = ($data['freq'] ?? null) === 'monthly'
                    ? ['freq' => 'monthly', 'weekday' => (int) ($data['weekday'] ?? 0), 'nth' => (int) ($data['nth'] ?? 0)]
                    : ['freq' => 'weekly', 'weekday' => (int) ($data['weekday'] ?? 0), 'interval' => (int) ($data['interval'] ?? 1)];

                try {
                    $added = app(RotaCalendar::class)->createTeamSeries($rota, $this->user(), $this->entryData($data) + [
                        'rule' => $rule,
                        'starts_on' => $this->ymd($data['starts_on'] ?? null),
                        'until' => RepeatFor::until($data['repeat_for'] ?? null, CarbonImmutable::parse((string) $this->ymd($data['starts_on'] ?? null), PortalTime::timezone()), $data['until'] ?? null),
                    ]);
                    Notification::make()->success()->title($added === 1 ? '1 date added' : $added.' dates added')->send();
                } catch (InvalidArgumentException|AuthorizationException|ValidationException $e) {
                    $this->refuse($this->reason($e));
                }
            });
    }

    /** @return list<Field> */
    private function entryFields(): array
    {
        return [
            TextInput::make('title')->required()->maxLength(120),
            TimePicker::make('starts_at')->label('Starts')->seconds(false),
            TimePicker::make('ends_at')->label('Ends')->seconds(false)->after('starts_at'),
            TextInput::make('venue')->maxLength(120),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function entryData(array $data): array
    {
        return [
            'title' => $data['title'] ?? null,
            'starts_at' => $data['starts_at'] ?? null,
            'ends_at' => $data['ends_at'] ?? null,
            'venue' => $data['venue'] ?? null,
        ];
    }

    private function reason(Throwable $e): string
    {
        return match (true) {
            $e instanceof AuthorizationException => 'You cannot create entries for this team.',
            $e instanceof ValidationException => (string) collect($e->errors())->flatten()->first(),
            default => $e->getMessage(),
        };
    }

    private function ymd(mixed $value): ?string
    {
        return filled($value) ? CarbonImmutable::parse((string) $value, PortalTime::timezone())->format('Y-m-d') : null;
    }

    /** Series with upcoming entries on this team's calendar. @return array<int, string> */
    private function seriesOptions(): array
    {
        $rota = $this->requireManager();
        $ids = app(RotaCalendar::class)->sectionEntries($rota->section)
            ->whereNotNull('calendar_series_id')
            ->whereDate('date', '>=', PortalTime::today()->format('Y-m-d'))
            ->distinct()
            ->pluck('calendar_series_id');

        return CalendarSeries::query()->whereKey($ids)->orderBy('title')->get()
            ->mapWithKeys(fn (CalendarSeries $s): array => [$s->getKey() => $s->title.($s->starts_at ? ' · '.substr((string) $s->starts_at, 0, 5) : '')])
            ->all();
    }

    private function refuse(string $message): void
    {
        Notification::make()->danger()->title($message)->send();
    }

    public function render(): View
    {
        $rota = $this->rota();
        $person = $this->user()->person;
        $answers = $this->mode === 'availability' && $person instanceof Person ? app(RotaAvailability::class)->forMember($rota, $person) : [];

        return view('livewire.portal.rota-month-grid', [
            'rota' => $rota,
            'weeks' => app(RotaCalendar::class)->month($rota, $this->year, $this->month),
            'monthLabel' => CarbonImmutable::create($this->year, $this->month, 1)->format('F Y'),
            'answers' => $answers,
            'announcement' => $this->announcement,
            'manager' => $this->canManage(),
            'canAnswer' => $this->mode === 'availability' && $rota->availability_open
                && $person instanceof Person && $rota->section->members()->whereKey($person->getKey())->exists(),
        ]);
    }
}
