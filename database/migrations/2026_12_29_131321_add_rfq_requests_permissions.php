<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * The features this adds, and the roles (by slug) that have them to
     * begin with — as App\Permissions listed them on 2026-12-29.
     *
     * @var array<string, array<int, string>>
     */
    private const FEATURES = [
        'rfq-requests.create' => ['sourcing'],
        'rfq-requests.respond' => ['admin', 'hbds-operations', 'operation-assistant-trainee'],
    ];

    /**
     * Requests for more RFQs, at the user's request: Sourcing asks, and HBDs
     * Operations (with its trainees) and Admin answer. Makes the two
     * permissions and gives them to those roles.
     */
    public function up(): void
    {
        $guards = DB::table('roles')->distinct()->pluck('guard_name')->push(config('auth.defaults.guard'))->unique();

        foreach ($guards as $guard) {
            foreach (self::FEATURES as $name => $slugs) {
                $permissionId = DB::table('permissions')->where('name', $name)->where('guard_name', $guard)->value('id')
                    ?? DB::table('permissions')->insertGetId(['name' => $name, 'guard_name' => $guard, 'created_at' => now(), 'updated_at' => now()]);

                $roleIds = DB::table('roles')->where('guard_name', $guard)->whereIn('slug', $slugs)->pluck('id');
                $given = DB::table('role_has_permissions')->where('permission_id', $permissionId)->pluck('role_id');

                DB::table('role_has_permissions')->insert(
                    $roleIds->diff($given)->map(fn ($roleId) => ['permission_id' => $permissionId, 'role_id' => $roleId])->values()->all()
                );
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * Takes the permissions away again, from everyone who has them.
     */
    public function down(): void
    {
        $ids = DB::table('permissions')->whereIn('name', array_keys(self::FEATURES))->pluck('id');

        DB::table('role_has_permissions')->whereIn('permission_id', $ids)->delete();
        DB::table('model_has_permissions')->whereIn('permission_id', $ids)->delete();
        DB::table('permissions')->whereIn('id', $ids)->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
