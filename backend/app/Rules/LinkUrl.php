<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A link target: a path on this site ("/events") or a full http(s) web address.
 */
class LinkUrl implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! self::passes($value)) {
            $fail('Enter a page on this site (e.g. /events) or a full web address starting with https://.');
        }
    }

    public static function passes(string $value): bool
    {
        if (preg_match('#^/(?!/)\S*$#', $value)) {
            return true;
        }

        return filter_var($value, FILTER_VALIDATE_URL) !== false
            && in_array(strtolower((string) parse_url($value, PHP_URL_SCHEME)), ['http', 'https'], true);
    }
}
