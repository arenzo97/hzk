<?php

namespace App\Filament\Resources\Users\Pages;

use App\Filament\Resources\Users\UserResource;
use App\Integrations\Mail\GraphErrorMessage;
use App\Mail\NewUserMail;
use App\Models\MailTemplate;
use App\Models\User;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Mail;
use Spatie\Permission\Models\Role;
use Throwable;

/**
 * Users → User settings: the editable emails sent to users. Behind ManageSettings:User.
 */
class UserSettings extends Page
{
    protected static string $resource = UserResource::class;

    protected static ?string $title = 'User settings';

    protected static ?string $breadcrumb = 'User settings';

    /** Shown instead of the real password in previews. */
    public const MASKED_PASSWORD = '••••••••';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public static function canAccess(array $parameters = []): bool
    {
        $user = auth()->user();

        return $user instanceof User && $user->can('manageSettings', User::class);
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);

        $template = $this->template();

        $this->form->fill([
            'enabled' => $template->isEnabled(),
            'subject' => $template->subject,
            'html_template' => $template->html_template,
            'password_sentence' => $template->passwordSentence(),
            'also_send_to_role_ids' => $template->alsoSendToRoleIds(),
        ]);
    }

    public function getSubNavigation(): array
    {
        return UserResource::tabs();
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                Section::make('New user added')
                    ->description('Sent to the new user when their account is created, by an admin or on first Microsoft sign-in.')
                    ->headerActions([$this->sendPreviewAction()])
                    ->schema([
                        Toggle::make('enabled')
                            ->label('Send this email'),

                        TextInput::make('subject')
                            ->required()
                            ->maxLength(200)
                            ->rule(fn (): Closure => self::placeholderRule(NewUserMail::PLACEHOLDERS))
                            ->helperText('Placeholders: '.implode(', ', array_map(fn (string $name): string => '{{ '.$name.' }}', NewUserMail::PLACEHOLDERS)).'.'),

                        RichEditor::make('html_template')
                            ->label('Body')
                            ->required()
                            ->mergeTags(NewUserMail::PLACEHOLDERS)
                            ->fileAttachments(false)
                            ->helperText('Insert placeholders with the merge tags button. {{ password_sentence }} shows the sentence below, only when the new user has a password.'),

                        TextInput::make('password_sentence')
                            ->label('Password sentence')
                            ->required()
                            ->maxLength(300)
                            ->rule(fn (): Closure => self::placeholderRule(['password']))
                            ->helperText('Shown where {{ password_sentence }} is in the body, only when the new user has a password (not for Microsoft sign-in accounts). Use {{ password }} for the password. It is never included in the copies.'),

                        Select::make('also_send_to_role_ids')
                            ->label('Also send to')
                            ->helperText('Everyone with these roles gets their own copy, without the password.')
                            ->multiple()
                            ->options(fn (): array => Role::query()->orderBy('name')->pluck('name', 'id')->all()),
                    ]),
            ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            EmbeddedSchema::make('form'),
        ]);
    }

    /** @return array<int, Action> */
    protected function getFormActions(): array
    {
        return [];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('save')
                ->label('Save')
                ->action('save'),
        ];
    }

    public function save(): void
    {
        abort_unless(static::canAccess(), 403);

        $state = $this->form->getState();
        $template = $this->template();

        $template->update([
            'subject' => $state['subject'],
            'html_template' => $state['html_template'],
            'settings' => [
                ...($template->settings ?? []),
                'enabled' => (bool) ($state['enabled'] ?? false),
                'password_sentence' => $state['password_sentence'],
                'also_send_to_role_ids' => array_values(array_map('intval', (array) ($state['also_send_to_role_ids'] ?? []))),
            ],
        ]);

        Notification::make()
            ->success()
            ->title('Saved')
            ->send();
    }

    public function sendPreviewAction(): Action
    {
        return Action::make('sendPreview')
            ->label('Send me a preview')
            ->link()
            ->action(function (): void {
                abort_unless(static::canAccess(), 403);

                /** @var User $me */
                $me = auth()->user();

                try {
                    Mail::to($me->email)->send(new NewUserMail($me, self::MASKED_PASSWORD));
                } catch (Throwable $exception) {
                    Notification::make()
                        ->danger()
                        ->title('Preview failed')
                        ->body(GraphErrorMessage::readable($exception->getMessage()))
                        ->persistent()
                        ->send();

                    return;
                }

                Notification::make()
                    ->success()
                    ->title('Preview sent to '.$me->email)
                    ->body('It uses the saved version, filled with your own details.')
                    ->send();
            });
    }

    /**
     * Rejects any {{ … }} tag that isn't one of $allowed.
     *
     * @param  array<int, string>  $allowed
     */
    private static function placeholderRule(array $allowed): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($allowed): void {
            preg_match_all('/{{\s*[#\/^&{]?\s*([^}\s]*)\s*}?}}/', (string) $value, $matches, PREG_SET_ORDER);

            foreach ($matches as [$tag, $name]) {
                if (! in_array($name, $allowed, true)) {
                    $fail('Unknown placeholder: '.$tag);

                    return;
                }
            }
        };
    }

    private function template(): MailTemplate
    {
        return MailTemplate::findOrCreateFor(NewUserMail::class);
    }
}
