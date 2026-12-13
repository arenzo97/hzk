<?php

declare(strict_types=1);

namespace App\Portal;

/** The one rule for free-text tags (membership tags, rota role tags): lowercase, trimmed, unique. */
class Tags
{
    /**
     * @param  array<int|string, mixed>  $tags
     * @return list<string>
     */
    public static function normalise(array $tags): array
    {
        $clean = [];

        foreach ($tags as $tag) {
            $tag = mb_strtolower(trim((string) $tag));

            if ($tag !== '') {
                $clean[$tag] = true;
            }
        }

        return array_map('strval', array_keys($clean));
    }
}
