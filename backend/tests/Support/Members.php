<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Enums\PortalRole;
use App\Models\Person;
use App\Models\PortalSection;
use App\Models\User;
use App\Portal\People\People;

/** Puts someone in a section for a test. A user is given their person on the way in. */
class Members
{
    /** @param  list<string>  $tags */
    public static function add(PortalSection $section, User|Person $who, PortalRole $role = PortalRole::Member, array $tags = []): Person
    {
        $person = $who instanceof User ? app(People::class)->forUser($who) : $who;

        $section->members()->attach($person, ['role' => $role->value, 'tags' => $tags]);

        return $person;
    }
}
