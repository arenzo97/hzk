<?php

namespace App\Filament\Pages;

use App\Integrations\Mail\GraphErrorMessage;
use App\Mail\BrandedTemplateMailable;
use App\Mail\PortalAddedMail;
use App\Mail\PortalInviteMail;
use App\Models\MailTemplate;
use App\Models\PortalSection;
use App\Models\User;
use App\Support\PlaceholderRule;
use BackedEnum;
use BezhanSalleh\FilamentShield\Traits\HasPageShield;
use Filament\Actions\Action;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Mail;
use Throwable;
use UnitEnum;

/**
 * Portal → Email settings: the editable portal emails. They are always sent, so there is no on/off switch.
 */
class PortalEmailSettings extends Page
{
    use HasPageShield;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-envelope';

    protected static string|UnitEnum|null $navigationGroup = 'Portal';

    protected static ?string $navigationLabel = 'Email settings';

    protected static ?string $title = 'Email settings';

    protected static ?string $slug = 'portal-email-settings';

    protected static ?int $navigationSort = 90;

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public function mount(): void
    {
        $invite = MailTemplate::findOrCreateFor(PortalInviteMail::class);
        $added = MailTemplate::findOrCreateFor(PortalAddedMail::class);

        $this->form->fill([
            'invite_subject' => $invite->subject,
            'invite_html_template' => $invite->html_template,
            'added_subject' => $added->subject,
            'added_html_template' => $added->html_template,
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                $this->section('invite', 'Portal invite', 'Sent to someone with no account yet, with a link to set a password.', PortalInviteMail::PLACEHOLDERS, 'sendInvitePreview'),
                $this->section('added', 'Added to a portal section', 'Sent to someone who already has an account when they are added to a section.', PortalAddedMail::PLACEHOLDERS, 'sendAddedPreview'),
            ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            EmbeddedSchema::make('form'),
        ]);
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

        foreach ([PortalInviteMail::class => 'invite', PortalAddedMail::class => 'added'] as $mailable => $prefix) {
            MailTemplate::findOrCreateFor($mailable)->update([
                'subject' => $state[$prefix.'_subject'],
                'html_template' => $state[$prefix.'_html_template'],
            ]);
        }

        Notification::make()
            ->success()
            ->title('Saved')
            ->send();
    }

    public function sendInvitePreviewAction(): Action
    {
        return $this->previewAction('sendInvitePreview', fn (User $me): BrandedTemplateMailable => new PortalInviteMail($me, self::sampleSection(), $me, 'sample-token'));
    }

    public function sendAddedPreviewAction(): Action
    {
        return $this->previewAction('sendAddedPreview', fn (User $me): BrandedTemplateMailable => new PortalAddedMail($me, self::sampleSection()));
    }

    private function previewAction(string $name, \Closure $mailable): Action
    {
        return Action::make($name)
            ->label('Send me a preview')
            ->link()
            ->action(function () use ($mailable): void {
                abort_unless(static::canAccess(), 403);

                /** @var User $me */
                $me = auth()->user();

                try {
                    Mail::to($me->email)->send($mailable($me));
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
                    ->body('It uses the saved version, with a sample section and your own details.')
                    ->send();
            });
    }

    private static function sampleSection(): PortalSection
    {
        return new PortalSection(['name' => 'Youth Group']);
    }

    /** @param array<int, string> $placeholders */
    private function section(string $prefix, string $heading, string $description, array $placeholders, string $previewAction): Section
    {
        return Section::make($heading)
            ->description($description)
            ->headerActions([$this->{$previewAction.'Action'}()])
            ->schema([
                TextInput::make($prefix.'_subject')
                    ->label('Subject')
                    ->required()
                    ->maxLength(200)
                    ->rule(fn (): \Closure => PlaceholderRule::make($placeholders))
                    ->helperText('Placeholders: '.implode(', ', array_map(fn (string $name): string => '{{ '.$name.' }}', $placeholders)).'.'),

                RichEditor::make($prefix.'_html_template')
                    ->label('Body')
                    ->required()
                    ->mergeTags($placeholders)
                    ->fileAttachments(false)
                    ->helperText('Insert placeholders with the merge tags button.'),
            ]);
    }
}
