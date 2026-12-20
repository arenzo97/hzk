<?php

declare(strict_types=1);

namespace App\Livewire\Portal;

use App\Enums\CalendarEntryType;
use App\Enums\CalendarModuleKind;
use App\Filament\Support\CalendarDeleteScope;
use App\Models\CalendarEntry;
use App\Models\CalendarModule;
use App\Models\PortalSection;
use App\Models\PublicShare;
use App\Models\User;
use App\Portal\Calendar\AgendaShares;
use App\Portal\Calendar\AgendaText;
use App\Portal\Calendar\CalendarDirectory;
use App\Portal\Calendar\CalendarEntries;
use App\Portal\Calendar\CalendarModules;
use App\Portal\Calendar\CalendarSeriesService;
use App\Portal\Calendar\SharedAgenda;
use App\Portal\PortalTime;
use App\Portal\Sections\SectionDirectory;
use App\Portal\Shares\PublicShares;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\TimePicker;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * A section's Calendar tab: an agenda of entry cards with their modules' content inline (or a month grid),
 * a pop-up per entry with full details, and inline text editing for the section's Portal Admins. Every id is re-resolved
 * through CalendarDirectory, so a tampered id 404s.
 */
class SectionCalendar extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public const PAGE_SIZE = 50;

    /** How far the agenda looks ahead or back. Series are generated 12 months ahead. */
    private const RANGE_MONTHS = 24;

    #[Locked]
    public string $sectionSlug = '';

    public string $view = 'agenda';

    public bool $showPast = false;

    #[Locked]
    public int $limit = self::PAGE_SIZE;

    #[Locked]
    public int $year = 0;

    #[Locked]
    public int $month = 0;

    /** The month view's tapped day (Y-m-d) for the narrow-screen mini calendar; null picks a sensible default. */
    #[Locked]
    public ?string $selectedDay = null;

    #[Locked]
    public ?int $openEntryId = null;

    #[Locked]
    public ?int $editingModuleId = null;

    /** @var array<string, mixed>|null */
    public ?array $textData = [];

    /** The Calendar settings side panel (managers only). */
    #[Locked]
    public bool $settingsOpen = false;

    /** $entry is a deep link (portal home's Coming up): opened when the viewer may see it from here, else ignored. */
    public function mount(string $sectionSlug, ?int $entry = null, bool $settings = false): void
    {
        $this->sectionSlug = $sectionSlug;
        $this->section();
        $this->settingsOpen = $settings && $this->canManageSettings();

        $today = PortalTime::today();
        $this->year = $today->year;
        $this->month = $today->month;

        if ($entry !== null) {
            try {
                $this->openEntry($entry);
            } catch (NotFoundHttpException) {
                $this->openEntryId = null;
            }
        }
    }

    public function section(): PortalSection
    {
        return app(SectionDirectory::class)->findForUser($this->user(), $this->sectionSlug);
    }

    public function canManageSettings(): bool
    {
        return app(CalendarModules::class)->canManage($this->user(), $this->section());
    }

    public function canShareAgenda(): bool
    {
        return app(AgendaShares::class)->canShare($this->user(), $this->section());
    }

    public function shareAgendaAction(): Action
    {
        return Action::make('shareAgenda')
            ->label('Share agenda')
            ->icon('heroicon-o-share')
            ->visible(fn (): bool => $this->canShareAgenda())
            ->modalHeading('Share agenda')
            ->modalDescription('Anyone with the link can see the dates you choose, without signing in.')
            ->modalSubmitActionLabel('Create link')
            ->fillForm(['range' => '4w'])
            ->schema([
                Radio::make('range')->label('Dates')->required()->live()
                    ->options(['week' => 'This week', '4w' => 'Next 4 weeks', 'custom' => 'Custom']),
                DatePicker::make('from')->required()->native(false)
                    ->visible(fn (Get $get): bool => $get('range') === 'custom'),
                DatePicker::make('to')->required()->native(false)
                    ->visible(fn (Get $get): bool => $get('range') === 'custom'),
            ])
            ->action(function (array $data): void {
                $today = PortalTime::today();

                [$from, $to] = match ($data['range'] ?? '4w') {
                    'week' => [$today, $today->endOfWeek(CarbonInterface::SUNDAY)->startOfDay()],
                    'custom' => [
                        CarbonImmutable::parse((string) $data['from'], PortalTime::timezone())->startOfDay(),
                        CarbonImmutable::parse((string) $data['to'], PortalTime::timezone())->startOfDay(),
                    ],
                    default => [$today, $today->addDays(27)],
                };

                $this->shareRange($from, $to);
            });
    }

    public function shareDayAction(): Action
    {
        return Action::make('shareDay')
            ->label('Share this day')
            ->icon('heroicon-o-share')
            ->color('gray')
            ->size('sm')
            ->visible(fn (): bool => $this->canShareAgenda())
            ->action(function (array $arguments): void {
                $entry = $this->directory()->findEntry($this->user(), $this->section(), (int) ($arguments['entry'] ?? 0));
                $day = CarbonImmutable::parse($entry->date->format('Y-m-d'), PortalTime::timezone())->startOfDay();

                $this->shareRange($day, $day);
            });
    }

    public function agendaLinkAction(): Action
    {
        return Action::make('agendaLink')
            ->modalHeading('Agenda link')
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Close')
            ->modalContent(fn (array $arguments) => view('filament.portal.partials.agenda-link', $this->linkFor((int) ($arguments['share'] ?? 0))));
    }

    public function agendaLinksAction(): Action
    {
        return Action::make('agendaLinks')
            ->modalHeading('Shared agenda links')
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Close')
            ->visible(fn (): bool => $this->canShareAgenda())
            ->modalContent(fn () => view('filament.portal.partials.agenda-links', [
                'shares' => app(AgendaShares::class)->listFor($this->user(), $this->section()),
                'canRevoke' => fn (PublicShare $share): bool => app(AgendaShares::class)->canRevoke($this->user(), $share),
            ]));
    }

    public function revokeAgendaLink(int $shareId): void
    {
        $share = PublicShare::query()->whereMorphedTo('shareable', $this->section())
            ->where('kind', PublicShares::AGENDA)->findOrFail($shareId);

        try {
            app(AgendaShares::class)->revoke($this->user(), $share);
        } catch (AuthorizationException) {
            $this->refuse('You cannot revoke this link.');
        }
    }

    private function shareRange(CarbonImmutable $from, CarbonImmutable $to): void
    {
        try {
            $share = app(AgendaShares::class)->create($this->user(), $this->section(), $from, $to);
        } catch (AuthorizationException) {
            $this->refuse('You cannot share this agenda.');

            return;
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['mountedActions.0.data.to' => $e->getMessage()]);
        }

        $this->replaceMountedAction('agendaLink', ['share' => $share->getKey()]);
    }

    /** @return array{url: string, text: string} */
    private function linkFor(int $shareId): array
    {
        $section = $this->section();
        abort_unless($this->canShareAgenda(), 403);

        $share = PublicShare::query()->whereMorphedTo('shareable', $section)->findOrFail($shareId);
        $url = route('filament.portal.public-agenda', ['token' => $share->token]);
        $agenda = app(SharedAgenda::class)->for($section, CarbonImmutable::instance($share->starts_on), CarbonImmutable::instance($share->ends_on));

        return ['url' => $url, 'text' => AgendaText::render($agenda, $url)];
    }

    public function openSettings(): void
    {
        abort_unless($this->canManageSettings(), 403);
        $this->settingsOpen = true;
    }

    public function closeSettings(): void
    {
        $this->settingsOpen = false;
        // The drawer was opened from a dropdown item that is hidden by now: send focus back to the visible ⋯ button.
        $this->dispatch('portal-focus', id: 'calendar-options-trigger');
    }

    private function user(): User
    {
        /** @var User $user */
        $user = auth()->user();

        return $user;
    }

    private function directory(): CalendarDirectory
    {
        return app(CalendarDirectory::class);
    }

    public function updatedView(): void
    {
        if (! in_array($this->view, ['agenda', 'month'], true)) {
            $this->view = 'agenda';
        }
    }

    public function updatedShowPast(): void
    {
        $this->limit = self::PAGE_SIZE;
    }

    public function loadMore(): void
    {
        $this->limit += self::PAGE_SIZE;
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
        $first = CarbonImmutable::create($this->year, $this->month, 1)->addMonthsNoOverflow($by);
        $this->year = $first->year;
        $this->month = $first->month;
        $this->selectedDay = null;
    }

    /** Selects a day of the shown month in the mini calendar; anything else is ignored. */
    public function selectDay(string $date): void
    {
        if ($this->inShownMonth($date)) {
            $this->selectedDay = $date;
        }
    }

    private function inShownMonth(?string $date): bool
    {
        if ($date === null || preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
            return false;
        }

        $day = CarbonImmutable::createFromFormat('!Y-m-d', $date);

        return $day !== null && $day->format('Y-m-d') === $date && $day->year === $this->year && $day->month === $this->month;
    }

    public function openEntry(int $entryId): void
    {
        $this->openEntryId = $this->directory()->findEntry($this->user(), $this->section(), $entryId)->getKey();
        $this->editingModuleId = null;
    }

    public function closeEntry(): void
    {
        $this->openEntryId = null;
        $this->editingModuleId = null;
    }

    /**
     * Esc or a click outside the pop-up. Unlike the close button it keeps the pop-up open while a text is
     * being edited (unsaved changes) or a nested dialog (an action, the editor's link dialog) is open.
     * The view checks the same on the client first.
     */
    public function dismissEntry(): void
    {
        if ($this->editingModuleId !== null || $this->mountedActions !== []) {
            return;
        }

        $this->closeEntry();
    }

    public function editText(int $moduleId): void
    {
        $section = $this->section();
        abort_if($this->openEntryId === null, 404);
        $entry = $this->directory()->findEntry($this->user(), $section, $this->openEntryId);
        $module = $this->ownTextModule($section, $moduleId);
        abort_unless($this->canWriteOn($section, $entry), 403);

        $this->editingModuleId = $module->getKey();
        $this->textForm->fill([
            'body' => $module->texts()->where('calendar_entry_id', $entry->getKey())->value('body'),
        ]);
    }

    public function cancelEdit(): void
    {
        $this->editingModuleId = null;
    }

    public function saveEditing(): void
    {
        if ($this->editingModuleId === null || $this->openEntryId === null) {
            return;
        }

        $this->saveText($this->editingModuleId, $this->openEntryId, (string) ($this->textForm->getState()['body'] ?? ''));
    }

    /** The section's own text module on an entry it sees; CalendarModules decides who may write. */
    public function saveText(int $moduleId, int $entryId, string $html): void
    {
        $section = $this->section();
        $entry = $this->directory()->findEntry($this->user(), $section, $entryId);
        $module = $this->ownTextModule($section, $moduleId);

        try {
            app(CalendarModules::class)->saveText($this->user(), $module, $entry, $html);
        } catch (AuthorizationException) {
            abort(403);
        } catch (InvalidArgumentException $e) {
            $this->refuse($e->getMessage());

            return;
        }

        $this->editingModuleId = null;
        Notification::make()->success()->title('Saved')->send();
    }

    public function textForm(Schema $schema): Schema
    {
        return $schema
            ->components([
                RichEditor::make('body')
                    ->label(fn (): string => $this->editingModuleName())
                    ->hiddenLabel()
                    ->toolbarButtons([['bold', 'italic', 'link'], ['bulletList', 'orderedList']])
                    ->fileAttachments(false),
            ])
            ->statePath('textData');
    }

    /** The editor's (visually hidden) label: the name of the text module being edited. */
    private function editingModuleName(): string
    {
        return $this->editingModuleId === null
            ? 'Text'
            : (string) ($this->section()->modules()->whereKey($this->editingModuleId)->value('name') ?? 'Text');
    }

    private function ownTextModule(PortalSection $section, int $moduleId): CalendarModule
    {
        $module = $section->modules()->where('kind', CalendarModuleKind::Text->value)->whereKey($moduleId)->first();
        abort_if($module === null, 404);
        $module->setRelation('section', $section);

        return $module;
    }

    private function canWriteOn(PortalSection $section, CalendarEntry $entry): bool
    {
        return $entry->type !== CalendarEntryType::Holiday
            && ! $entry->isPast()
            && app(CalendarModules::class)->canWrite($this->user(), $section)
            && $entry->sections()->whereKey($section->getKey())->exists();
    }

    /**
     * One "New entry" button. Users who may add both kinds first pick "Add team entry" (this team's own
     * calendar) or "Add public entry" (linked to the teams they choose); others go straight to their form.
     */
    public function newEntryAction(): Action
    {
        return Action::make('newEntry')
            ->label('New entry')
            ->icon('heroicon-o-plus')
            ->modalHeading(fn (): string => match ($this->onlyEntryKind()) {
                'team' => 'Add team entry',
                'public' => 'Add public entry',
                default => 'New entry',
            })
            ->modalDescription(fn (): ?string => match ($this->onlyEntryKind()) {
                'team' => 'Creates an entry on this team\'s calendar.',
                'public' => 'Creates a calendar entry and links it to the teams you choose.',
                default => null,
            })
            ->modalSubmitActionLabel('Create')
            ->visible(fn (): bool => $this->entryKinds() !== [])
            ->schema([
                ToggleButtons::make('kind')->hiddenLabel()->inline()->live()->required()
                    ->options(['team' => 'Add team entry', 'public' => 'Add public entry'])
                    ->visible(fn (): bool => count($this->entryKinds()) > 1),
                Select::make('type')->required()->native(false)->live()->default('event')
                    ->options(['event' => 'Event', 'holiday' => 'Holiday'])
                    ->visible(fn (Get $get): bool => $this->chosenEntryKind($get('kind')) === 'public'),
                DatePicker::make('date')->required()->native(false)
                    ->minDate(fn (Get $get) => $this->chosenEntryKind($get('kind')) === 'team' ? PortalTime::today()->format('Y-m-d') : null)
                    ->default(fn () => PortalTime::today()->format('Y-m-d'))
                    ->visible(fn (Get $get): bool => $this->chosenEntryKind($get('kind')) !== null),
                ...array_map(
                    fn (Field $field): Field => $field->visible(fn (Get $get): bool => $this->chosenEntryKind($get('kind')) !== null),
                    $this->entryFields(),
                ),
                Select::make('section_ids')->label('Teams')->multiple()->native(false)
                    ->options(fn (): array => PortalSection::query()->active()->ordered()->pluck('name', 'id')->all())
                    ->default(fn (): array => [$this->section()->getKey()])
                    ->visible(fn (Get $get): bool => $this->chosenEntryKind($get('kind')) === 'public' && $get('type') !== 'holiday'),
            ])
            ->action(function (array $data): void {
                $kind = $this->chosenEntryKind($data['kind'] ?? null);
                abort_if($kind === null, 403);
                $this->createEntry($data, $kind === 'team' ? $this->section() : null);
            });
    }

    /**
     * The kinds of entry this user may add here: a team entry for the section's Portal Admins, a public
     * (central) entry for Manage:CalendarEntry holders. CalendarEntries re-checks on create.
     *
     * @return list<'team'|'public'>
     */
    private function entryKinds(): array
    {
        $section = $this->section();

        return array_values(array_filter([
            app(SectionDirectory::class)->canManageRotas($this->user(), $section) ? 'team' : null,
            app(CalendarEntries::class)->holdsManage($this->user()) ? 'public' : null,
        ]));
    }

    /** The one kind this user may add, or null when they may add both (or none). */
    private function onlyEntryKind(): ?string
    {
        $kinds = $this->entryKinds();

        return count($kinds) === 1 ? $kinds[0] : null;
    }

    /** The kind being added: the user's pick when they have a choice (only an allowed one), else their only kind. */
    private function chosenEntryKind(mixed $picked): ?string
    {
        $kinds = $this->entryKinds();

        if (count($kinds) === 1) {
            return $kinds[0];
        }

        return in_array($picked, $kinds, true) ? $picked : null;
    }

    /** Edit for the owning team's Portal Admins (and calendar managers) on the open team entry. */
    public function editTeamEntryAction(): Action
    {
        return Action::make('editTeamEntry')
            ->label('Edit entry')
            ->icon('heroicon-o-pencil-square')
            ->color('gray')
            ->size('sm')
            ->modalHeading('Edit entry')
            ->modalSubmitActionLabel('Save')
            ->visible(fn (): bool => $this->manageableTeamEntry() !== null)
            ->fillForm(function (): array {
                $entry = $this->manageableTeamEntry();

                return $entry === null ? [] : [
                    'scope' => 'this',
                    'date' => $entry->date->format('Y-m-d'),
                    'title' => $entry->title,
                    'starts_at' => app(CalendarEntries::class)->time($entry->starts_at),
                    'ends_at' => app(CalendarEntries::class)->time($entry->ends_at),
                    'venue' => $entry->venue,
                ];
            })
            ->schema([
                Radio::make('scope')->label('Apply to')
                    ->options(['this' => 'This one', 'following' => 'This and following'])
                    ->default('this')->required()->live()
                    ->visible(fn (): bool => $this->manageableTeamEntry()?->calendar_series_id !== null),
                DatePicker::make('date')->required()->native(false)->minDate(fn () => PortalTime::today()->format('Y-m-d'))
                    ->hidden(fn (Get $get): bool => $get('scope') === 'following'),
                ...$this->entryFields(),
            ])
            ->action(fn (array $data) => $this->updateTeamEntry($data));
    }

    public function deleteTeamEntryAction(): Action
    {
        return Action::make('deleteTeamEntry')
            ->label('Delete entry')
            ->icon('heroicon-o-trash')
            ->color('danger')
            ->size('sm')
            ->visible(fn (): bool => $this->manageableTeamEntry() !== null)
            ->requiresConfirmation()
            ->modalHeading('Delete entry')
            ->modalDescription(CalendarDeleteScope::DESCRIPTION)
            ->schema([CalendarDeleteScope::field(fn (): ?CalendarEntry => $this->manageableTeamEntry())])
            ->action(fn (array $data) => $this->deleteTeamEntry($data['scope'] ?? 'this'));
    }

    /** @param  array<string, mixed>  $data */
    public function updateTeamEntry(array $data): void
    {
        $entry = $this->ownedOpenEntry();
        $fields = [
            'title' => $data['title'] ?? null,
            'starts_at' => $data['starts_at'] ?? null,
            'ends_at' => $data['ends_at'] ?? null,
            'venue' => $data['venue'] ?? null,
        ];

        try {
            if (($data['scope'] ?? 'this') === 'following' && $entry->calendar_series_id !== null) {
                app(CalendarSeriesService::class)->updateFollowing($this->user(), $entry, $fields);
            } else {
                app(CalendarEntries::class)->update($this->user(), $entry, $fields + [
                    'date' => filled($data['date'] ?? null) ? CarbonImmutable::parse((string) $data['date'], PortalTime::timezone())->format('Y-m-d') : null,
                ]);
            }
        } catch (InvalidArgumentException|AuthorizationException|ValidationException $e) {
            $this->refuse($this->reason($e, 'You cannot change this entry.'));

            return;
        }

        Notification::make()->success()->title('Entry saved')->send();
    }

    public function deleteTeamEntry(string $scope = 'this'): void
    {
        $entry = $this->ownedOpenEntry();

        try {
            app(CalendarSeriesService::class)->delete($this->user(), $entry, $scope);
        } catch (InvalidArgumentException|AuthorizationException $e) {
            $this->refuse($this->reason($e, 'You cannot delete this entry.'));

            return;
        }

        $this->closeEntry();
        Notification::make()->success()->title($scope === 'following' && $entry->calendar_series_id !== null ? 'Entries deleted' : 'Entry deleted')->send();
        // The chip that opened the pop-up is gone: focus the current view button so keyboard users are not left on <body>.
        $this->dispatch('portal-focus', id: 'calendar-view-current');
    }

    /** The open entry, re-resolved; a 404 unless it is a team entry of this section. */
    private function ownedOpenEntry(): CalendarEntry
    {
        abort_if($this->openEntryId === null, 404);
        $section = $this->section();
        $entry = $this->directory()->findEntry($this->user(), $section, $this->openEntryId);
        abort_unless((int) $entry->owner_section_id === (int) $section->getKey(), 404);

        return $entry;
    }

    /** The open entry when this user may edit or delete it here: a current team entry of this section. */
    private function manageableTeamEntry(): ?CalendarEntry
    {
        if ($this->openEntryId === null) {
            return null;
        }

        $section = $this->section();
        $entry = $this->directory()->findEntry($this->user(), $section, $this->openEntryId);

        return (int) $entry->owner_section_id === (int) $section->getKey()
            && app(CalendarEntries::class)->canManageEntry($this->user(), $entry)
            ? $entry
            : null;
    }

    /** @param  array<string, mixed>  $data */
    private function createEntry(array $data, ?PortalSection $owner): void
    {
        $this->section();

        try {
            app(CalendarEntries::class)->create($this->user(), [
                'type' => $owner === null ? ($data['type'] ?? 'event') : 'event',
                'date' => filled($data['date'] ?? null) ? CarbonImmutable::parse((string) $data['date'], PortalTime::timezone())->format('Y-m-d') : null,
                'title' => $data['title'] ?? null,
                'starts_at' => $data['starts_at'] ?? null,
                'ends_at' => $data['ends_at'] ?? null,
                'venue' => $data['venue'] ?? null,
                'section_ids' => array_map('intval', (array) ($data['section_ids'] ?? [])),
            ], $owner);
            Notification::make()->success()->title('Entry added')->send();
        } catch (InvalidArgumentException|AuthorizationException|ValidationException $e) {
            $this->refuse($this->reason($e, 'You cannot create this entry.'));
        }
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

    private function reason(Throwable $e, string $forbidden): string
    {
        return match (true) {
            $e instanceof AuthorizationException => $forbidden,
            $e instanceof ValidationException => (string) collect($e->errors())->flatten()->first(),
            default => $e->getMessage(),
        };
    }

    private function refuse(string $message): void
    {
        Notification::make()->danger()->title($message)->send();
    }

    /**
     * The agenda page, with each entry's visible module content batch-loaded for inline cards.
     *
     * @return array{months: Collection<string, Collection<int, CalendarEntry>>, hasMore: bool, blocks: array<int, list<array{module: CalendarModule, team: PortalSection, own: bool, data: array}>>}
     */
    private function agenda(PortalSection $section): array
    {
        $today = PortalTime::today();
        [$from, $to] = $this->showPast
            ? [$today->subMonthsNoOverflow(self::RANGE_MONTHS), $today->subDay()]
            : [$today, $today->addMonthsNoOverflow(self::RANGE_MONTHS)];

        $entries = $this->directory()->entriesFor($this->user(), $section, $from, $to);

        if ($this->showPast) {
            $entries = $entries->reverse()->values();
        }

        $shown = $entries->take($this->limit);

        return [
            'months' => $shown->groupBy(fn (CalendarEntry $e): string => $e->date->format('Y-m')),
            'hasMore' => $entries->count() > $this->limit,
            'blocks' => array_map(CalendarDirectory::agendaOrder(...), $this->directory()->modulesForEntries($this->user(), $section, $shown)),
        ];
    }

    /**
     * The month grid, with a one-line summary per entry chip from the same batched module content as the agenda,
     * plus the narrow-screen mini calendar's selected day and its entries' agenda blocks.
     *
     * @return array{
     *     weeks: list<list<array{date: CarbonImmutable, inMonth: bool, isToday: bool, isPast: bool, entries: Collection<int, CalendarEntry>}>>,
     *     chips: array<int, array{you: ?string, preview: ?string, mine: bool}>,
     *     blocks: array<int, list<array{module: CalendarModule, team: PortalSection, own: bool, data: array}>>,
     *     selected: ?CarbonImmutable,
     *     selectedEntries: Collection<int, CalendarEntry>,
     * }
     */
    private function monthGrid(PortalSection $section): array
    {
        $first = CarbonImmutable::create($this->year, $this->month, 1, 0, 0, 0, PortalTime::timezone());
        $start = $first->startOfWeek(CarbonInterface::MONDAY);
        $end = $first->endOfMonth()->startOfDay()->endOfWeek(CarbonInterface::SUNDAY)->startOfDay();
        $today = PortalTime::today()->format('Y-m-d');

        $entries = $this->directory()->entriesFor($this->user(), $section, $start, $end);
        $byDay = $entries->groupBy(fn (CalendarEntry $e): string => $e->date->format('Y-m-d'));
        $me = $this->user()->person_id === null ? null : (int) $this->user()->person_id;
        $blocks = array_map(CalendarDirectory::agendaOrder(...), $this->directory()->modulesForEntries($this->user(), $section, $entries));
        $chips = array_map(fn (array $entryBlocks): array => self::chip($entryBlocks, $me), $blocks);

        $weeks = [];
        $week = [];

        for ($day = $start; $day <= $end; $day = $day->addDay()) {
            $key = $day->format('Y-m-d');
            $week[] = [
                'date' => $day,
                'inMonth' => $day->month === $this->month,
                'isToday' => $key === $today,
                'isPast' => $key < $today,
                'entries' => $byDay->get($key, collect()),
            ];

            if (count($week) === 7) {
                $weeks[] = $week;
                $week = [];
            }
        }

        $selected = $this->inShownMonth($this->selectedDay) ? $this->selectedDay : null;
        if ($selected === null) {
            $inMonth = $byDay->keys()->filter(fn (string $key): bool => $this->inShownMonth($key))->sort()->values();
            $selected = $inMonth->contains($today) ? $today : $inMonth->first();
        }

        return [
            'weeks' => $weeks,
            'chips' => $chips,
            'blocks' => $blocks,
            'selected' => $selected === null ? null : CarbonImmutable::createFromFormat('!Y-m-d', $selected, PortalTime::timezone()),
            'selectedEntries' => $selected === null ? collect() : $byDay->get($selected, collect()),
        ];
    }

    /**
     * "Bass, Vocals (harmony)" for the viewer's published roles, and a plain-text line from the first text module.
     *
     * @param  list<array{module: CalendarModule, team: PortalSection, own: bool, data: array}>  $blocks
     * @return array{you: ?string, preview: ?string, mine: bool}
     */
    private static function chip(array $blocks, ?int $me): array
    {
        $roles = CalendarDirectory::myRoles($blocks, $me);
        $preview = null;

        foreach ($blocks as $block) {
            if ($preview === null && $block['module']->kind === CalendarModuleKind::Text) {
                $text = html_entity_decode(strip_tags((string) preg_replace('/<(br|\/p|\/li)\b[^>]*>/i', ' ', $block['data']['html'])), ENT_QUOTES | ENT_HTML5);
                $text = trim((string) preg_replace('/\s+/u', ' ', $text));
                $preview = $text === '' ? null : Str::limit($text, 60);
            }
        }

        return ['you' => $roles === [] ? null : 'You: '.implode(', ', $roles), 'preview' => $preview, 'mine' => $roles !== []];
    }

    /** @return array{entry: CalendarEntry, blocks: list<array{module: CalendarModule, team: PortalSection, own: bool, data: ?array, editable: bool}>}|null */
    private function popup(PortalSection $section): ?array
    {
        if ($this->openEntryId === null) {
            return null;
        }

        $entry = $this->directory()->findEntry($this->user(), $section, $this->openEntryId);
        $entry->load('sections');
        $visible = collect($this->directory()->modulesFor($this->user(), $section, $entry));
        $canWrite = $this->canWriteOn($section, $entry);

        $own = $visible->where('own', true)->keyBy(fn (array $b): int => $b['module']->getKey());

        if ($canWrite) {
            foreach ($section->modules()->where('kind', CalendarModuleKind::Text->value)->get() as $module) {
                if (! $own->has($module->getKey())) {
                    $own->put($module->getKey(), ['module' => $module, 'team' => $section, 'own' => true, 'data' => null]);
                }
            }
        }

        $blocks = $own->sortBy(fn (array $b): array => [$b['module']->sort, $b['module']->getKey()])->values()
            ->concat($visible->where('own', false)->values())
            ->map(fn (array $b): array => $b + [
                'editable' => $canWrite && $b['own'] && $b['module']->kind === CalendarModuleKind::Text,
            ])
            ->all();

        return ['entry' => $entry, 'blocks' => $blocks];
    }

    /** "10:30–12:30", "19:30", or "" for an all-day entry. */
    public static function timeLabel(CalendarEntry $entry): string
    {
        $start = $entry->starts_at ? substr((string) $entry->starts_at, 0, 5) : null;
        $end = $entry->ends_at ? substr((string) $entry->ends_at, 0, 5) : null;

        return $start === null ? '' : $start.($end !== null ? '–'.$end : '');
    }

    /** @return Collection<int, PortalSection> the entry's active teams, in section order */
    public static function teams(CalendarEntry $entry): Collection
    {
        return $entry->sections->where('is_active', true)->sortBy([['sort', 'asc'], ['id', 'asc']])->values();
    }

    public function render(): View
    {
        $section = $this->section();

        return view('livewire.portal.section-calendar', [
            'agenda' => $this->view === 'agenda' ? $this->agenda($section) : null,
            'grid' => $this->view === 'month' ? $this->monthGrid($section) : null,
            'monthLabel' => CarbonImmutable::create($this->year, $this->month, 1)->format('F Y'),
            'popup' => $this->popup($section),
            'me' => $this->user()->person_id === null ? null : (int) $this->user()->person_id,
        ]);
    }
}
