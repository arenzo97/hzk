<?php

namespace App\Models;

use Spatie\MailTemplates\Models\MailTemplate as BaseMailTemplate;

/**
 * An editable email (spatie/laravel-database-mail-templates), one row per mailable class.
 *
 * The body is edited in Filament's rich editor, which stores placeholders as merge-tag spans;
 * getHtmlTemplate() turns those into Mustache tags the package fills (escaped) when sending.
 */
class MailTemplate extends BaseMailTemplate
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['settings' => 'array'];
    }

    /**
     * The template for a mailable, created with the mailable's default copy when missing.
     *
     * @param  class-string  $mailable  a mailable with static defaultSubject() and defaultBody()
     */
    public static function findOrCreateFor(string $mailable): self
    {
        return static::query()->firstOrCreate(['mailable' => $mailable], [
            'subject' => $mailable::defaultSubject(),
            'html_template' => $mailable::defaultBody(),
            'settings' => array_filter([
                'enabled' => true,
                'also_send_to_role_ids' => [],
                'password_sentence' => method_exists($mailable, 'defaultPasswordSentence') ? $mailable::defaultPasswordSentence() : null,
            ], fn ($value): bool => $value !== null),
        ]);
    }

    public function isEnabled(): bool
    {
        return (bool) ($this->settings['enabled'] ?? true);
    }

    /** @return array<int, int> */
    public function alsoSendToRoleIds(): array
    {
        return array_values(array_map('intval', array_filter(
            (array) ($this->settings['also_send_to_role_ids'] ?? []),
            'is_numeric',
        )));
    }

    /** The sentence shown with the password, containing {{ password }}. */
    public function passwordSentence(): string
    {
        $sentence = $this->settings['password_sentence'] ?? null;

        if (is_string($sentence) && trim($sentence) !== '') {
            return $sentence;
        }

        return method_exists($this->mailable, 'defaultPasswordSentence') ? $this->mailable::defaultPasswordSentence() : '';
    }

    public function getHtmlTemplate(): string
    {
        $placeholders = class_exists($this->mailable) && defined($this->mailable.'::PLACEHOLDERS')
            ? $this->mailable::PLACEHOLDERS
            : [];

        return (string) preg_replace_callback(
            '/<span\b[^>]*\bdata-type="mergeTag"[^>]*>.*?<\/span>/s',
            function (array $match) use ($placeholders): string {
                preg_match('/\bdata-id="([a-z_]+)"/', $match[0], $id);

                return isset($id[1]) && in_array($id[1], $placeholders, true) ? '{{ '.$id[1].' }}' : '';
            },
            parent::getHtmlTemplate(),
        );
    }
}
