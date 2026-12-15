<?php

declare(strict_types=1);

namespace App\Filament\Portal\Pages;

use App\Enums\AvailabilityMode;
use App\Models\PortalSection;
use App\Models\Rota;
use App\Models\User;
use App\Portal\Rotas\RotaBuilder;
use App\Portal\Rotas\RotaDirectory;
use App\Portal\Sections\SectionDirectory;
use Filament\Actions\Action;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Panel;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use Livewire\Attributes\Locked;

class SectionRotasPage extends Page
{
    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'filament.portal.section-rotas';

    #[Locked]
    public string $sectionSlug = '';

    public static function getRoutePath(Panel $panel): string
    {
        return '/sections/{slug}/rotas';
    }

    public function mount(string $slug): void
    {
        $this->sectionSlug = $slug;
        $this->section();
    }

    public function getTitle(): string|Htmlable
    {
        return $this->section()->name.' rotas';
    }

    /** @return array<string|int, string> Home > Section > Rotas */
    public function getBreadcrumbs(): array
    {
        return [
            Home::getUrl() => 'Home',
            SectionPage::getUrl(['slug' => $this->sectionSlug]) => $this->section()->name,
            'Rotas',
        ];
    }

    /** Re-resolved on every request; a non-visible section is a 404. */
    public function section(): PortalSection
    {
        /** @var User $user */
        $user = auth()->user();

        return app(SectionDirectory::class)->findForUser($user, $this->sectionSlug);
    }

    public function canManageRotas(): bool
    {
        /** @var User $user */
        $user = auth()->user();

        return app(SectionDirectory::class)->canManageRotas($user, $this->section());
    }

    /** @return Collection<int, Rota> */
    public function rotas(): Collection
    {
        /** @var User $user */
        $user = auth()->user();

        return app(RotaDirectory::class)->visibleTo($user, $this->section());
    }

    public function backUrl(): string
    {
        return SectionPage::getUrl(['slug' => $this->sectionSlug]);
    }

    /** @return array<int, Action> */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('newRota')
                ->label('New rota')
                ->icon('heroicon-o-plus')
                ->visible(fn (): bool => $this->canManageRotas())
                ->authorize(fn (): bool => $this->canManageRotas())
                ->schema([
                    TextInput::make('name')->required()->maxLength(120),
                    Textarea::make('description')->maxLength(1000),
                    Select::make('availability_mode')
                        ->label('Availability')
                        ->options(collect(AvailabilityMode::cases())->mapWithKeys(fn (AvailabilityMode $m) => [$m->value => $m->label()])->all())
                        ->default(AvailabilityMode::AvailableUnavailable->value)
                        ->required()
                        ->selectablePlaceholder(false),
                    Select::make('copy_roles_from')
                        ->label('Copy roles from…')
                        ->helperText('Copies role names, suggested tags and order. Roles you add below come after.')
                        ->options(fn (): array => $this->section()->rotas()->orderBy('name')->orderBy('id')->pluck('name', 'id')->all())
                        ->placeholder('Start with no roles'),
                    Repeater::make('roles')
                        ->label('Roles')
                        ->helperText('Optional. You can add more later.')
                        ->addActionLabel('Add role')
                        ->schema([
                            TextInput::make('name')->required()->maxLength(120),
                            TagsInput::make('tags')->nestedRecursiveRules(['max:30'])->rule('max:20'),
                        ])
                        ->defaultItems(0),
                ])
                ->action(function (array $data): void {
                    abort_unless($this->canManageRotas(), 404);

                    try {
                        $rota = app(RotaBuilder::class)->createRota($this->section(), $data);
                    } catch (InvalidArgumentException $e) {
                        Notification::make()->title($e->getMessage())->danger()->send();

                        return;
                    }

                    $this->redirect(RotaPage::urlFor($this->section(), $rota));
                }),
        ];
    }
}
