<?php

namespace App\Filament\Resources\Users\Schemas;

use App\Models\User;
use App\Policies\UserPolicy;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;

class UserForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('first_name')
                    ->required(),
                TextInput::make('last_name')
                    ->required(),
                TextInput::make('email')
                    ->label('Email address')
                    ->email()
                    ->required(),
                DateTimePicker::make('email_verified_at'),
                TextInput::make('password')
                    ->password()
                    ->required(fn (string $operation): bool => $operation === 'create')
                    ->dehydrated(fn (?string $state): bool => filled($state)),
                Select::make('roles')
                    ->relationship(
                        'roles',
                        'name',
                        // Only a super admin can hand out the super admin role. Filament also
                        // validates submitted values against this query, so it can't be forced.
                        modifyQueryUsing: fn (Builder $query) => static::canGrantSuperAdmin()
                            ? $query
                            : $query->where('name', '!=', config('filament-shield.super_admin.name')),
                    )
                    ->multiple()
                    ->preload(),
            ]);
    }

    protected static function canGrantSuperAdmin(): bool
    {
        $user = auth()->user();

        return $user instanceof User && UserPolicy::isSuperAdmin($user);
    }
}
