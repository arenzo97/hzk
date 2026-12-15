<?php

declare(strict_types=1);

namespace App\Filament\Portal\Pages;

use App\Models\PortalFaqTopic;
use App\Models\User;
use App\Portal\Support\FeedbackInbox;
use App\Support\SafeMarkdown;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\EmptyState;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Illuminate\Support\HtmlString;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

/** Support: send feedback to the admins, and read the FAQ. */
class Support extends Page
{
    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $slug = 'support';

    protected string $view = 'filament.portal.support';

    /** @var array<string, mixed> */
    public ?array $data = [];

    public function mount(): void
    {
        $this->form->fill();
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                Tabs::make('support')->persistTabInQueryString()->tabs([
                    Tab::make('Feedback')->schema([
                        Form::make([
                            TextInput::make('subject')->required()->maxLength(150),
                            Textarea::make('message')->required()->maxLength(5000)->rows(8),
                            Actions::make([
                                Action::make('send')->label('Send feedback')->submit('submit'),
                            ]),
                        ])->livewireSubmitHandler('submit'),
                    ]),
                    Tab::make('FAQ')->schema($this->faqComponents()),
                ]),
            ]);
    }

    /** @return array<string|int, string> */
    public function getBreadcrumbs(): array
    {
        return [Home::getUrl() => 'Home', 'Support'];
    }

    /** @return array<int, Component> */
    private function faqComponents(): array
    {
        $topics = PortalFaqTopic::query()->published()->ordered()->get();

        if ($topics->isEmpty()) {
            return [EmptyState::make('No FAQ topics yet.')->icon('heroicon-o-question-mark-circle')];
        }

        return $topics->map(fn (PortalFaqTopic $topic): Section => Section::make($topic->title)
            ->collapsible()
            ->collapsed()
            ->compact()
            ->schema([
                Text::make(new HtmlString(SafeMarkdown::toHtml($topic->body)))
                    ->extraAttributes(['class' => 'fi-prose max-w-none', 'style' => 'overflow-wrap: anywhere;']),
            ]))->all();
    }

    public function submit(): void
    {
        $state = $this->form->getState();

        /** @var User $user */
        $user = auth()->user();

        try {
            app(FeedbackInbox::class)->submit($user, (string) $state['subject'], (string) $state['message']);
        } catch (TooManyRequestsHttpException) {
            Notification::make()->danger()->title("You've sent a lot of feedback recently. Please try again in a little while.")->send();

            return;
        }

        $this->form->fill();

        Notification::make()->success()->title("Thanks, we've received your feedback")->send();
    }
}
