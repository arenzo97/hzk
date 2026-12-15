<?php

namespace App\Support;

use Closure;

/**
 * Validation rule for editable email templates.
 */
class PlaceholderRule
{
    /**
     * Rejects any {{ … }} tag that isn't one of $allowed.
     *
     * @param  array<int, string>  $allowed
     */
    public static function make(array $allowed): Closure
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
}
