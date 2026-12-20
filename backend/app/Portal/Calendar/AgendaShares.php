<?php

declare(strict_types=1);

namespace App\Portal\Calendar;

use App\Enums\PortalRole;
use App\Models\PortalSection;
use App\Models\PublicShare;
use App\Models\User;
use App\Portal\PortalTime;
use App\Portal\Shares\PublicShares;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;
use InvalidArgumentException;

/** Public read-only agenda links for a team and a range of dates. Several live links per team are allowed. */
class AgendaShares
{
    /** A link keeps working this many days after its last date. */
    private const GRACE_DAYS = 30;

    public function canShare(User $user, PortalSection $section): bool
    {
        return $section->is_active && ($user->portalRoleIn($section) !== null || $this->isSuperAdmin($user));
    }

    public function create(User $by, PortalSection $section, CarbonImmutable $from, CarbonImmutable $to): PublicShare
    {
        if (! $this->canShare($by, $section)) {
            throw new AuthorizationException('You cannot share this team\'s agenda.');
        }

        if ($to->lt($from)) {
            throw new InvalidArgumentException('The end date must be on or after the start date.');
        }

        if ($to->gt($from->addMonthsNoOverflow(3))) {
            throw new InvalidArgumentException('Share at most 3 months at a time.');
        }

        return PublicShare::query()->create([
            'shareable_type' => $section->getMorphClass(),
            'shareable_id' => $section->getKey(),
            'kind' => PublicShares::AGENDA,
            'starts_on' => $from->toDateString(),
            'ends_on' => $to->toDateString(),
            'token' => Str::random(64),
            'created_by' => $by->getKey(),
        ]);
    }

    public function canRevoke(User $user, PublicShare $share): bool
    {
        if ($share->created_by === $user->getKey() || $this->isSuperAdmin($user)) {
            return true;
        }

        $section = $share->shareable;

        return $section instanceof PortalSection && $user->portalRoleIn($section) === PortalRole::Admin;
    }

    public function revoke(User $by, PublicShare $share): void
    {
        if (! $this->canRevoke($by, $share)) {
            throw new AuthorizationException('You cannot revoke this link.');
        }

        app(PublicShares::class)->revoke($share);
    }

    /** @return Collection<int, PublicShare> */
    public function listFor(User $user, PortalSection $section): Collection
    {
        $query = $this->forSection($section)->whereNull('revoked_at')->with('creator')->orderBy('starts_on')->orderBy('id');

        if (! $this->isSuperAdmin($user) && $user->portalRoleIn($section) !== PortalRole::Admin) {
            $query->where('created_by', $user->getKey());
        }

        return $query->get();
    }

    public function live(string $token): ?PublicShare
    {
        $share = PublicShare::query()
            ->where('token', $token)
            ->where('kind', PublicShares::AGENDA)
            ->whereNull('revoked_at')
            ->with(['shareable', 'creator'])
            ->first();

        $section = $share?->shareable;

        if (! $share instanceof PublicShare || ! $section instanceof PortalSection || $share->creator === null
            || $share->ends_on === null || ! $this->canShare($share->creator, $section)) {
            return null;
        }

        return PortalTime::today()->lte(CarbonImmutable::parse($share->ends_on->toDateString(), PortalTime::timezone())->addDays(self::GRACE_DAYS))
            ? $share
            : null;
    }

    /** @return Builder<PublicShare> */
    private function forSection(PortalSection $section): Builder
    {
        return PublicShare::query()
            ->where('shareable_type', $section->getMorphClass())
            ->where('shareable_id', $section->getKey())
            ->where('kind', PublicShares::AGENDA);
    }

    private function isSuperAdmin(User $user): bool
    {
        return $user->hasRole(config('filament-shield.super_admin.name'));
    }
}
