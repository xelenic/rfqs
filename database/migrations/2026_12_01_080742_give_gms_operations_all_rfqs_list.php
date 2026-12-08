<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * Since 2026-12-01, at the user's request, GMs Operations has "All RFQs"
     * in the sidebar (rfqs.list-all) — given to the role as it stands; a
     * role made later gets it from App\Permissions.
     */
    public function up(): void
    {
        $roles = DB::table('roles')->where('slug', 'gms-operations')->get(['id', 'guard_name']);

        foreach ($roles as $role) {
            $permissionId = DB::table('permissions')->where('name', 'rfqs.list-all')->where('guard_name', $role->guard_name)->value('id')
                ?? DB::table('permissions')->insertGetId(['name' => 'rfqs.list-all', 'guard_name' => $role->guard_name, 'created_at' => now(), 'updated_at' => now()]);

            DB::table('role_has_permissions')->insertOrIgnore(['permission_id' => $permissionId, 'role_id' => $role->id]);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $roleIds = DB::table('roles')->where('slug', 'gms-operations')->pluck('id');
        $permissionIds = DB::table('permissions')->where('name', 'rfqs.list-all')->pluck('id');

        DB::table('role_has_permissions')->whereIn('role_id', $roleIds)->whereIn('permission_id', $permissionIds)->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
