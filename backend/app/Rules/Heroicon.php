<?php

namespace App\Rules;

use App\Support\Heroicons;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** A Heroicons outline icon name, e.g. heroicon-o-calendar. */
class Heroicon implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! Heroicons::exists($value)) {
            $fail('Choose an icon from the list.');
        }
    }
}
