<?php

declare(strict_types=1);

namespace App\Portal\Rotas;

use App\Models\PortalSection;
use App\Models\Rota;
use App\Models\User;
use App\Portal\Sections\SectionDirectory;
use Illuminate\Support\Collection;

/** Which rotas of a section a viewer may see. The caller has already resolved the section through SectionDirectory. */
class RotaDirectory
{
    /** @return Collection<int, Rota> */
    public function visibleTo(User $user, PortalSection $section): Collection
    {
        $query = $section->rotas()->with('dates')->orderBy('name')->orderBy('id');

        if (! app(SectionDirectory::class)->canManageRotas($user, $section)) {
            $query->where(fn ($q) => $q->where('status', 'published')->orWhere('availability_open', true));
        }

        return $query->get();
    }
}
