<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * The features this adds, and the roles (by slug) that have them to
     * begin with — as App\Permissions listed them on 2027-01-02.
     *
     * @var array<string, array<int, string>>
     */
    private const FEATURES = [
        'reports.bd-expected-rfqs' => ['admin'],
    ];

    /**
     * Setting each Business Development person's expected RFQs for a month
     * (App\Models\BdExpectedRfq), at the user's request: Admin's, to begin
     * with. Makes the permission and gives it to that role.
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
     * Takes the permission away again, from everyone who has them.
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
