<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A link target: a path on this site ("/events"), a full http(s) web address,
 * an email link (mailto:) or a phone link (tel:).
 */
class LinkUrl implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! self::passes($value)) {
            $fail('Enter a page on this site (e.g. /events), a full web address starting with https://, or a mailto: / tel: link.');
        }
    }

    public static function passes(string $value): bool
    {
        if (preg_match('#^/(?!/)\S*$#', $value)) {
            return true;
        }

        if (str_starts_with(strtolower($value), 'mailto:')) {
            return filter_var(substr($value, 7), FILTER_VALIDATE_EMAIL) !== false;
        }

        if (str_starts_with(strtolower($value), 'tel:')) {
            return (bool) preg_match('/^\+?[0-9][0-9 ()-]{2,}$/', substr($value, 4));
        }

        return filter_var($value, FILTER_VALIDATE_URL) !== false
            && in_array(strtolower((string) parse_url($value, PHP_URL_SCHEME)), ['http', 'https'], true);
    }
}
