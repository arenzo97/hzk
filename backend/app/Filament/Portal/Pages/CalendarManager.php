<?php

declare(strict_types=1);

namespace App\Filament\Portal\Pages;

use App\Filament\Resources\CalendarEntries\Schemas\CalendarEntryForm;
use App\Filament\Resources\CalendarEntries\Tables\CalendarEntriesTable;
use App\Models\CalendarEntry;
use App\Models\User;
use App\Portal\Calendar\CalendarEntries;
use App\Portal\Calendar\CalendarSeriesService;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Radio;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/** Every calendar entry and series, for holders of Manage:CalendarEntry. A 404 for everyone else. */
class CalendarManager extends Page implements HasActions, HasSchemas, HasTable
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use InteractsWithTable;

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $slug = 'calendar';

    protected static ?string $title = 'Calendar';

    protected string $view = 'filament.portal.calendar-manager';

    /** Runs on every request, so a Livewire call can never outlive the permission. */
    public function boot(): void
    {
        abort_unless(app(CalendarEntries::class)->holdsManage($this->user()), 404);
    }

    public static function canAccess(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return CalendarEntriesTable::configure($table->query(CalendarEntry::query()))
            ->recordActions([
                Action::make('edit')->label('Edit')->icon('heroicon-o-pencil-square')
                    ->modalHeading('Edit entry')
                    ->fillForm(fn (CalendarEntry $record): array => CalendarEntryForm::fill($record) + ['scope' => 'this'])
                    ->schema(fn (CalendarEntry $record): array => [
                        Radio::make('scope')->label('Apply to')
                            ->options(['this' => 'This one', 'following' => 'This and following'])
                            ->default('this')->required()->live()
                            ->visible($record->calendar_series_id !== null),
                        ...$this->editComponents(),
                    ])
                    ->action(fn (CalendarEntry $record, array $data) => $this->guard(function () use ($record, $data): void {
                        if (($data['scope'] ?? 'this') === 'following' && $record->calendar_series_id !== null) {
                            app(CalendarSeriesService::class)->updateFollowing($this->user(), $record, [
                                'title' => $data['title'] ?? null,
                                'venue' => $data['venue'] ?? null,
                                'starts_at' => $data['starts_at'] ?? null,
                                'ends_at' => $data['ends_at'] ?? null,
                                'section_ids' => array_map('intval', (array) ($data['section_ids'] ?? [])),
                            ]);
                        } else {
                            CalendarEntryForm::update($this->user(), $record, $data);
                        }
                        Notification::make()->success()->title('Entry saved')->send();
                    })),
                Action::make('delete')->label('Delete')->icon('heroicon-o-trash')->color('danger')
                    ->requiresConfirmation()
                    ->modalDescription('Deletes this entry. Its rota dates and notes go with it.')
                    ->action(fn (CalendarEntry $record) => $this->guard(function () use ($record): void {
                        app(CalendarEntries::class)->delete($this->user(), $record);
                        Notification::make()->success()->title('Entry deleted')->send();
                    })),
                Action::make('deleteFuture')->label('Delete series from here')->icon('heroicon-o-archive-box-x-mark')->color('danger')
                    ->visible(fn (CalendarEntry $record): bool => $record->calendar_series_id !== null)
                    ->requiresConfirmation()
                    ->modalDescription("Deletes this series' entries from today onward. Past entries stay.")
                    ->action(fn (CalendarEntry $record) => $this->guard(function () use ($record): void {
                        app(CalendarSeriesService::class)->deleteFuture($this->user(), $record->series);
                        Notification::make()->success()->title('Series deleted')->send();
                    })),
            ]);
    }

    /**
     * The entry fields; Date and Type only apply to "This one", so they hide for "This and following".
     *
     * @return list<Component>
     */
    private function editComponents(): array
    {
        return array_map(
            fn (Component $component): Component => $component instanceof Field && in_array($component->getName(), ['date', 'type'], true)
                ? $component->hidden(fn (Get $get): bool => $get('scope') === 'following')
                : $component,
            CalendarEntryForm::components(false),
        );
    }

    public function newEntryAction(): Action
    {
        return Action::make('newEntry')
            ->label('New entry')
            ->icon('heroicon-o-plus')
            ->modalHeading('New entry')
            ->modalSubmitActionLabel('Create')
            ->schema(CalendarEntryForm::components(true))
            ->action(fn (array $data) => $this->guard(function () use ($data): void {
                CalendarEntryForm::create($this->user(), $data);
                Notification::make()->success()->title(empty($data['repeat']) ? 'Entry added' : 'Series added')->send();
            }));
    }

    private function user(): User
    {
        /** @var User $user */
        $user = auth()->user();

        return $user;
    }

    private function guard(callable $work): void
    {
        try {
            $work();
        } catch (ValidationException $e) {
            $this->refuse((string) collect($e->errors())->flatten()->first());
        } catch (AuthorizationException) {
            $this->refuse('You cannot change this entry.');
        } catch (InvalidArgumentException $e) {
            $this->refuse($e->getMessage());
        }
    }

    private function refuse(string $message): void
    {
        Notification::make()->danger()->title($message)->send();
    }
}
