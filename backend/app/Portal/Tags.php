<?php

declare(strict_types=1);

namespace App\Portal;

use App\Models\PortalSection;
use App\Models\RotaRole;
use Illuminate\Support\Facades\DB;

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

    /**
     * Distinct normalised tags already used in a section (membership tags and its rota roles' suggested tags), A to Z.
     *
     * @return list<string>
     */
    public static function suggestionsFor(PortalSection $section): array
    {
        $member = DB::table('portal_section_person')->where('portal_section_id', $section->getKey())->pluck('tags');
        $roles = RotaRole::query()->whereHas('rota', fn ($q) => $q->where('portal_section_id', $section->getKey()))->pluck('suggested_tags');

        $all = [];

        foreach ($member as $json) {
            $all = array_merge($all, (array) json_decode((string) $json, true));
        }

        foreach ($roles as $tags) {
            $all = array_merge($all, (array) $tags);
        }

        $unique = [];

        foreach ($all as $tag) {
            foreach (self::normalise([$tag]) as $clean) {
                $unique[$clean] = true;
            }
        }

        $list = array_map('strval', array_keys($unique));
        sort($list, SORT_STRING);

        return $list;
    }
}
