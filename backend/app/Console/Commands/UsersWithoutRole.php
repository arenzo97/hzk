<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

class UsersWithoutRole extends Command
{
    protected $signature = 'portal:users-without-role';

    protected $description = 'List users who have no role and so cannot enter the admin panel';

    public function handle(): int
    {
        $users = User::query()->whereDoesntHave('roles')->orderBy('id')->get();

        if ($users->isEmpty()) {
            $this->info('Every user has a role.');

            return self::SUCCESS;
        }

        $this->table(
            ['id', 'email', 'name'],
            $users->map(fn (User $user) => [$user->id, $user->email, $user->name])->all(),
        );

        return self::SUCCESS;
    }
}
