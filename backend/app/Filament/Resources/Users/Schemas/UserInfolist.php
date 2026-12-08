<?php

namespace App\Filament\Resources\Users\Schemas;

use App\Models\User;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Schema;

class UserInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextEntry::make('name'),
                TextEntry::make('email')
                    ->label('Email address'),
                // Earliest SSO link, so it covers every sign-in provider. Blank for password-only users.
                TextEntry::make('account_linked_at')
                    ->label('Account linked')
                    ->state(fn (User $record) => $record->socialiteUsers()->min('created_at'))
                    ->dateTime()
                    ->placeholder('-'),
                IconEntry::make('linked_to_microsoft')
                    ->label('Linked to Microsoft')
                    ->boolean()
                    ->state(fn (User $record): bool => $record->socialiteUsers()->where('provider', 'microsoft')->exists()),
                TextEntry::make('created_at')
                    ->dateTime()
                    ->placeholder('-'),
                TextEntry::make('updated_at')
                    ->dateTime()
                    ->placeholder('-'),
            ]);
    }
}
