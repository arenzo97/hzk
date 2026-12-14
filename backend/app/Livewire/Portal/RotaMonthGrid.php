<?php

declare(strict_types=1);

namespace App\Livewire\Portal;

use App\Models\Person;
use App\Models\Rota;
use App\Models\User;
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
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Illuminate\Contracts\View\View;
use InvalidArgumentException;
use Livewire\Attributes\Locked;
use Livewire\Component;

/** A month grid of a rota's days: managers pick dates ("dates" mode), members answer them ("availability" mode). */
class RotaMonthGrid extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    #[Locked]
    public int $rotaId = 0;

    #[Locked]
    public string $mode = 'dates';

    public int $year = 0;

    public int $month = 0;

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

    public function clickDay(string $date): void
    {
        $rota = $this->rota();
        $day = $this->parseDate($date);

        if ($day === null) {
            return;
        }

        try {
            if ($this->mode === 'dates') {
                abort_unless($this->canManage(), 403);
                app(RotaCalendar::class)->toggleDate($rota, $day);

                return;
            }

            $rotaDate = $rota->dates()->whereDate('date', $day->format('Y-m-d'))->first();

            if ($rotaDate === null) {
                return;
            }

            $person = $this->user()->person;

            if ($person === null || ! $rota->section->members()->whereKey($person->getKey())->exists()) {
                throw new InvalidArgumentException('Only members of the section can give availability.');
            }

            app(RotaAvailability::class)->cycle($rotaDate, $person);
        } catch (InvalidArgumentException $e) {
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

    public function repeatAction(): Action
    {
        return Action::make('repeat')
            ->label('Repeat…')
            ->icon('heroicon-o-arrow-path')
            ->color('gray')
            ->modalHeading('Repeat on a weekday')
            ->modalSubmitActionLabel('Add dates')
            ->schema([
                Select::make('weekday')->label('Every')->required()->native(false)->options([
                    1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday',
                ]),
                DatePicker::make('from')->required()->default(fn () => PortalTime::today()->format('Y-m-d')),
                DatePicker::make('to')->required()->afterOrEqual('from')->default(fn () => PortalTime::today()->addMonths(3)->format('Y-m-d')),
            ])
            ->action(function (array $data): void {
                $rota = $this->requireManager();

                try {
                    $added = app(RotaCalendar::class)->addPattern(
                        $rota,
                        (int) $data['weekday'],
                        CarbonImmutable::parse($data['from'], PortalTime::timezone()),
                        CarbonImmutable::parse($data['to'], PortalTime::timezone()),
                    );
                    Notification::make()->success()->title($added === 1 ? '1 date added' : $added.' dates added')->send();
                } catch (InvalidArgumentException $e) {
                    $this->refuse($e->getMessage());
                }
            });
    }

    public function editDateAction(): Action
    {
        return Action::make('editDate')
            ->label('Edit date')
            ->modalHeading('Edit date')
            ->fillForm(function (array $arguments): array {
                $date = $this->requireManager()->dates()->whereKey($arguments['dateId'] ?? 0)->firstOrFail();

                return ['label' => $date->label, 'notes' => $date->notes];
            })
            ->schema([
                TextInput::make('label')->maxLength(120),
                Textarea::make('notes')->maxLength(1000),
            ])
            ->action(function (array $data, array $arguments): void {
                $date = $this->requireManager()->dates()->whereKey($arguments['dateId'] ?? 0)->firstOrFail();

                try {
                    app(RotaCalendar::class)->updateDate($date, $data['label'] ?? null, $data['notes'] ?? null);
                } catch (InvalidArgumentException $e) {
                    $this->refuse($e->getMessage());
                }
            });
    }

    private function refuse(string $message): void
    {
        Notification::make()->danger()->title($message)->send();
    }

    private function parseDate(string $date): ?CarbonImmutable
    {
        $parsed = CarbonImmutable::createFromFormat('!Y-m-d', $date, PortalTime::timezone());

        return $parsed !== false && $parsed->format('Y-m-d') === $date ? $parsed : null;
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
            'manager' => $this->canManage(),
            'canAnswer' => $this->mode === 'availability' && $rota->availability_open
                && $person instanceof Person && $rota->section->members()->whereKey($person->getKey())->exists(),
        ]);
    }
}
