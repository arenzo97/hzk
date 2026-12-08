<?php

namespace App\Filament\Resources\Users;

use App\Filament\Resources\Users\Pages\CreateUser;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Filament\Resources\Users\Pages\UserSettings;
use App\Filament\Resources\Users\Pages\ViewUser;
use App\Filament\Resources\Users\Schemas\UserForm;
use App\Filament\Resources\Users\Schemas\UserInfolist;
use App\Filament\Resources\Users\Tables\UsersTable;
use App\Models\User;
use BackedEnum;
use Filament\Navigation\NavigationItem;
use Filament\Pages\Enums\SubNavigationPosition;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use UnitEnum;

class UserResource extends Resource
{
    protected static ?string $model = User::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-users';

    protected static string|UnitEnum|null $navigationGroup = 'Settings';

    protected static ?int $navigationSort = 0;

    /** Users | User settings as horizontal tabs above the page. */
    protected static ?SubNavigationPosition $subNavigationPosition = SubNavigationPosition::Top;

    // The accessor joining first and last name; used in breadcrumbs, page titles and search.
    protected static ?string $recordTitleAttribute = 'name';

    /** `name` is an accessor, not a column, so search the real columns. */
    public static function getGloballySearchableAttributes(): array
    {
        return ['first_name', 'last_name', 'email'];
    }

    public static function form(Schema $schema): Schema
    {
        return UserForm::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return UserInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return UsersTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    /**
     * The tabs shown above the user list and the User settings page.
     *
     * @return array<int, NavigationItem>
     */
    public static function tabs(): array
    {
        return [
            NavigationItem::make('Users')
                ->url(ListUsers::getUrl())
                ->isActiveWhen(fn (): bool => request()->routeIs(ListUsers::getRouteName())),
            NavigationItem::make('User settings')
                ->url(UserSettings::getUrl())
                ->visible(UserSettings::canAccess())
                ->isActiveWhen(fn (): bool => request()->routeIs(UserSettings::getRouteName())),
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListUsers::route('/'),
            'create' => CreateUser::route('/create'),
            // Before 'view', so /settings isn't taken for a record id.
            'settings' => UserSettings::route('/settings'),
            'view' => ViewUser::route('/{record}'),
            'edit' => EditUser::route('/{record}/edit'),
        ];
    }
}
