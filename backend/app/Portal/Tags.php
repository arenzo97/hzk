<?php

declare(strict_types=1);

namespace App\Portal;

/** The one rule for free-text tags (membership tags, rota role tags): lowercase, trimmed, unique. */
class Tags
{
    public const MAX_LENGTH = 30;

    public const MAX_COUNT = 20;

    /**
     * @param  array<int|string, mixed>  $tags
     * @return list<string>
     */
    public static function normalise(array $tags): array
    {
        $clean = [];

        foreach ($tags as $tag) {
            if (! is_scalar($tag)) {
                continue;
            }

            $tag = mb_substr(mb_strtolower(trim((string) $tag)), 0, self::MAX_LENGTH);

            if ($tag !== '') {
                $clean[$tag] = true;
            }
        }

        return array_slice(array_map('strval', array_keys($clean)), 0, self::MAX_COUNT);
    }
}
