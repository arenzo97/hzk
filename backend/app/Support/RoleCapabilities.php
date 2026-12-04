<?php

namespace App\Support;

use Spatie\Permission\Models\Role;

class RoleCapabilities
{
    /** Whether the role can change content: it holds any "Create:*", "Update:*" or "Delete:*" permission, or is the super admin. */
    public static function canEdit(?Role $role): bool
    {
        if (! $role) {
            return false;
        }

        if ($role->name === config('filament-shield.super_admin.name')) {
            return true;
        }

        return $role->permissions->contains(
            fn ($permission) => str_starts_with($permission->name, 'Create:')
                || str_starts_with($permission->name, 'Update:')
                || str_starts_with($permission->name, 'Delete:')
        );
    }
}
