<?php

namespace App\Portal\People;

/**
 * Initials and a stable colour hue for a person's name, used by the avatar badge.
 */
final class Initials
{
    public static function for(string $name): string
    {
        $words = preg_split('/\s+/u', trim($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if ($words === []) {
            return '?';
        }

        $first = mb_strtoupper(mb_substr($words[0], 0, 1));

        if (count($words) === 1) {
            return $first;
        }

        return $first.mb_strtoupper(mb_substr($words[array_key_last($words)], 0, 1));
    }

    /** Deterministic hue (0-359): the same name always gets the same colour. */
    public static function hue(string $name): int
    {
        $normalised = mb_strtolower(implode(' ', preg_split('/\s+/u', trim($name), -1, PREG_SPLIT_NO_EMPTY) ?: []));

        return crc32($normalised) % 360;
    }
}
