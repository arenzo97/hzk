<?php

namespace App\Integrations\Contracts;

use App\Integrations\Mail\MailConfig;
use App\Models\Integration;

/**
 * An integration that can send the app's email. Its settings live under `settings.mail_*` on
 * the integration's row, with its own on/off switch (`settings.mail_enabled`), separate
 * from sign-in's `enabled`.
 */
interface MailIntegration
{
    public function key(): string;

    public function label(): string;

    /** Whether the stored credentials and mail settings are complete enough to send with. */
    public function mailIsSetUp(Integration $integration): bool;

    /** Set up and switched on. */
    public function mailIsUsable(Integration $integration): bool;

    /**
     * What a transport needs to send. Null unless usable or, with $ignoreSwitch (e.g. for a
     * test email before turning email on), unless set up.
     */
    public function mailConfig(Integration $integration, bool $ignoreSwitch = false): ?MailConfig;

    /**
     * Hard checks on the `mail_*` keys present in $settings, re-applied when saving so a crafted
     * payload can't bypass them. Keyed by state path, e.g. ['settings.mail_tenant' => 'message'].
     *
     * @param  array<string, mixed>  $settings
     * @return array<string, string>
     */
    public function mailSettingsErrors(array $settings): array;

    /** How to set up sending, as Markdown. Rendered with HTML escaped. */
    public function mailInstructions(): string;
}
