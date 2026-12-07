<?php

namespace App\Integrations\SignIn;

use App\Integrations\Contracts\SignInIntegration;
use App\Models\Integration;
use App\Support\RoleCapabilities;
use Carbon\Carbon;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

/**
 * The three field groups of a sign-in integration, shared by the setup wizard (one step each)
 * and the view page's edit modals (one group each), so the two can't drift apart.
 *
 * Required rules never depend on an "enabled" field. Where a rule needs a value from another
 * group, it reads the form state when that group is in the same form, otherwise the stored
 * Integration. IntegrationSettingsWriter re-checks everything on the merged result.
 */
class SignInForm
{
    /** An email domain, optionally with a leading "@" (stripped on save). */
    public const DOMAIN_PATTERN = '/^@?[a-z0-9-]+(\.[a-z0-9-]+)+$/i';

    /** @return array<int, Component> */
    public static function connection(?Integration $stored = null, ?SignInIntegration $definition = null): array
    {
        $hasSecret = filled($stored?->safeCredentials()['client_secret'] ?? null);
        $hints = $definition?->fieldHints() ?? [];

        return [
            TextInput::make('credentials.client_id')
                ->label('Client ID')
                ->helperText($hints['credentials.client_id'] ?? null)
                ->required(),

            TextInput::make('credentials.client_secret')
                ->label('Client secret')
                ->password()
                ->revealable()
                ->autocomplete('new-password')
                ->required(! $hasSecret)
                ->helperText(self::help(
                    $hasSecret ? 'Set. Leave blank to keep the current secret.' : 'Not set.',
                    $hints['credentials.client_secret'] ?? null,
                )),

            DatePicker::make('credentials.secret_expires_at')
                ->label('Secret expires on')
                ->helperText(function (Get $get) use ($hints): ?string {
                    $date = $get('credentials.secret_expires_at');

                    return self::help(
                        filled($date) && Carbon::parse($date)->lte(now()->addDays(30)->endOfDay())
                            ? 'Warning: this secret expires within 30 days or has already expired. Create a new one and enter it above.'
                            : 'Optional. A warning shows within 30 days of this date.',
                        $hints['credentials.secret_expires_at'] ?? null,
                    );
                })
                ->live(),
        ];
    }

    /** @return array<int, Component> */
    public static function access(SignInIntegration $definition, ?Integration $stored = null): array
    {
        return [
            ...$definition->identityFormComponents(),

            TagsInput::make('settings.domains')
                ->label('Allowed email domains')
                ->helperText(self::help('Only these email domains may sign in. Leave empty to allow any account from the allowed tenants.', $definition->fieldHints()['settings.domains'] ?? null))
                ->nestedRecursiveRules(['regex:'.self::DOMAIN_PATTERN])
                ->dehydrateStateUsing(fn (?array $state): array => self::normaliseDomains($state))
                ->required(fn (Get $get): bool => self::domainsRequired($get, $stored)),
        ];
    }

    /** @return array<int, Component> */
    public static function newUsers(?Integration $stored = null): array
    {
        return [
            Toggle::make('settings.auto_register')
                ->label('Create accounts on first sign-in')
                ->live(),

            Select::make('settings.default_role_id')
                ->label('Default role for new users')
                ->options(fn (): array => Role::query()
                    ->where('name', '!=', config('filament-shield.super_admin.name'))
                    ->orderBy('name')
                    ->pluck('name', 'id')
                    ->all())
                ->live()
                ->required(fn (Get $get): bool => (bool) $get('settings.auto_register'))
                ->helperText('Domains become required when this role can create, change or delete content, so a stranger with a matching tenant account cannot get editing rights.'),
        ];
    }

    /**
     * A collapsible "Where to find this" panel for one instruction key, or null when the
     * integration has no text for it. The Markdown is rendered with HTML escaped.
     */
    public static function instructionsSection(SignInIntegration $definition, string $key, bool $open): ?Section
    {
        $text = $definition->instructions()[$key] ?? null;

        if (blank($text)) {
            return null;
        }

        return Section::make('Where to find this')
            ->key('instructions')
            ->collapsible()
            ->collapsed(! $open)
            ->compact()
            ->schema([self::markdown($text)]);
    }

    /** Markdown with HTML escaped and unsafe links dropped. */
    /**
     * Help text as HTML. Long values (commands, IDs, addresses) wrap instead of overflowing
     * narrow screens: code blocks keep their line breaks but wrap within them.
     */
    public static function markdown(string $text): Text
    {
        $html = Str::markdown($text, [
            'html_input' => 'escape',
            'allow_unsafe_links' => false,
        ]);

        return Text::make(new HtmlString(str_replace('<pre>', '<pre style="white-space: pre-wrap; overflow-wrap: anywhere;">', $html)))
            ->extraAttributes(['style' => 'overflow-wrap: anywhere;']);
    }

    /** Joins a field's existing helper text with its optional hint. */
    private static function help(?string $existing, ?string $hint): ?string
    {
        $text = trim(($existing ?? '').' '.($hint ?? ''));

        return $text === '' ? null : $text;
    }

    /**
     * Lower-cased, without a leading "@", blanks and duplicates removed.
     *
     * @param  array<int, mixed>|null  $domains
     * @return array<int, string>
     */
    public static function normaliseDomains(?array $domains): array
    {
        return collect($domains)
            ->filter(fn ($domain) => is_string($domain))
            ->map(fn (string $domain) => strtolower(ltrim(trim($domain), '@')))
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Domains are required when auto-register is on and the default role can edit. The
     * "New users" fields are read from the form when present (a Toggle always hydrates to a
     * bool), otherwise from the stored settings.
     */
    private static function domainsRequired(Get $get, ?Integration $stored): bool
    {
        $autoRegister = $get('settings.auto_register');

        if ($autoRegister === null) {
            $settings = $stored?->settings ?? [];
            $autoRegister = $settings['auto_register'] ?? false;
            $roleId = $settings['default_role_id'] ?? null;
        } else {
            $roleId = $get('settings.default_role_id');
        }

        return (bool) $autoRegister
            && filled($roleId)
            && RoleCapabilities::canEdit(Role::find($roleId));
    }
}
