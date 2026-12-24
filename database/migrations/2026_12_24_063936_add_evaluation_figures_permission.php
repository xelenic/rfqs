<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * The feature this adds, and the roles (by slug) that have it to begin
     * with — as App\Permissions listed it on 2026-12-24.
     *
     * @var array<string, array<int, string>>
     */
    private const FEATURES = [
        'reports.evaluation-figures' => ['admin', 'hbds-operations', 'operation-assistant-trainee', 'hr-executive'],
    ];

    /**
     * The Procurement Evaluation's figures entered by hand (items a, g, h, i
     * and k), at the user's request: makes its permission, and gives it to
     * the roles that prepare and sign the evaluation.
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
     * Takes the permission away again, from everyone who has it.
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
