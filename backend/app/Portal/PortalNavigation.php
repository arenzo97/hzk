<?php

declare(strict_types=1);

namespace App\Portal;

use App\Enums\PortalRole;
use App\Filament\Portal\Pages\CalendarManager;
use App\Filament\Portal\Pages\Home;
use App\Filament\Portal\Pages\SectionPage;
use App\Filament\Portal\Pages\Support;
use App\Models\PortalSection;
use App\Models\User;
use App\Portal\Calendar\CalendarEntries;
use App\Portal\Sections\SectionDirectory;
use Filament\Navigation\NavigationBuilder;
use Filament\Navigation\NavigationItem;

class PortalNavigation
{
    public const DEFAULT_ICON = 'heroicon-o-squares-2x2';

    public static function build(NavigationBuilder $builder): NavigationBuilder
    {
        $user = auth()->user();
        $directory = app(SectionDirectory::class);

        $items = [
            NavigationItem::make('Home')
                ->icon('heroicon-o-home')
                ->url(fn (): string => Home::getUrl())
                ->isActiveWhen(fn (): bool => request()->routeIs('*pages.dashboard')),
        ];

        if ($user instanceof User) {
            foreach ($directory->visibleTo($user) as $section) {
                $items[] = NavigationItem::make($section->name)
                    ->icon(self::icon($section))
                    ->url(SectionPage::getUrl(['slug' => $section->slug]))
                    ->isActiveWhen(fn (): bool => request()->is('sections/'.$section->slug, 'sections/'.$section->slug.'/*'))
                    ->badge($badge = self::badge($user, $section), $badge === 'Admin' ? 'primary' : 'gray');
            }
        }

        if ($user instanceof User && app(CalendarEntries::class)->holdsManage($user)) {
            $items[] = NavigationItem::make('Calendar')
                ->icon('heroicon-o-calendar-days')
                ->url(fn (): string => CalendarManager::getUrl())
                ->isActiveWhen(fn (): bool => request()->is('calendar'));
        }

        $items[] = NavigationItem::make('Support')
            ->icon('heroicon-o-lifebuoy')
            ->url(fn (): string => Support::getUrl())
            ->isActiveWhen(fn (): bool => request()->is('support'));

        return $builder->items($items);
    }

    public static function icon(PortalSection $section): string
    {
        return $section->icon ?: self::DEFAULT_ICON;
    }

    /** Admin where they hold the Portal Admin role, Viewing where they only look in, Inactive where switched off. */
    public static function badge(User $user, PortalSection $section): ?string
    {
        $role = $user->portalRoleIn($section);

        return match (true) {
            ! $section->is_active => 'Inactive',
            $role === PortalRole::Admin => 'Admin',
            $role === null => 'Viewing',
            default => null,
        };
    }
}
