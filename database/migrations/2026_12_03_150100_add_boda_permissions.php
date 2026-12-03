<?php

declare(strict_types=1);

use App\Auth\Roles;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * The boda console's read and write permissions. Deploy never seeds, so this is
 * what puts them on an existing environment. Super Admin only; a missing role
 * is skipped, never created. PLATFORM_ONLY in Roles keeps them off SACCO roles.
 */
return new class extends Migration
{
    private const PERMISSIONS = ['View Boda', 'Manage Boda'];

    private const GUARD = 'web';

    /** @var array<int, string> */
    private const GRANTED_TO = [Roles::SUPER_ADMIN];

    public function up(): void
    {
        foreach (self::PERMISSIONS as $name) {
            $permission = Permission::firstOrCreate([
                'name' => $name,
                'guard_name' => self::GUARD,
            ]);

            foreach ($this->roles() as $role) {
                if (! $role->hasPermissionTo($permission)) {
                    $role->givePermissionTo($permission);
                }
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        foreach (self::PERMISSIONS as $name) {
            $permission = Permission::where('name', $name)
                ->where('guard_name', self::GUARD)
                ->first();

            if ($permission === null) {
                continue;
            }

            foreach ($this->roles() as $role) {
                if ($role->hasPermissionTo($permission)) {
                    $role->revokePermissionTo($permission);
                }
            }

            $permission->delete();
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /** @return array<int, Role> */
    private function roles(): array
    {
        return Role::whereIn('name', self::GRANTED_TO)
            ->where('guard_name', self::GUARD)
            ->get()
            ->all();
    }
};
