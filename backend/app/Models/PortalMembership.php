<?php

namespace App\Models;

use App\Enums\PortalRole;
use Illuminate\Database\Eloquent\Relations\Pivot;

class PortalMembership extends Pivot
{
    public $incrementing = true;

    protected $table = 'portal_section_person';

    protected function casts(): array
    {
        return [
            'role' => PortalRole::class,
            'tags' => 'array',
        ];
    }
}
