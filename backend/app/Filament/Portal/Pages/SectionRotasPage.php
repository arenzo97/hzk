<?php

declare(strict_types=1);

namespace App\Filament\Portal\Pages;

use App\Models\PortalSection;
use App\Models\Rota;
use App\Models\User;
use App\Portal\Rotas\RotaBuilder;
use App\Portal\Rotas\RotaDirectory;
use App\Portal\Sections\SectionDirectory;
use Filament\Actions\Action;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Pages\Page;
use Filament\Panel;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Collection;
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

                    $rota = app(RotaBuilder::class)->createRota($this->section(), $data);

                    $this->redirect('/sections/'.$this->sectionSlug.'/rotas/'.$rota->getKey());
                }),
        ];
    }
}
