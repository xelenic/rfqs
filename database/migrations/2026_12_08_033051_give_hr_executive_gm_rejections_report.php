<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * Who else (by slug) has the feature to begin with, after
     * add_gm_rejections_report_permission.
     *
     * @var array<string, array<int, string>>
     */
    private const FEATURES = [
        'reports.gm-rejections' => ['hr-executive'],
    ];

    /**
     * HR Executive sees the GM Rejections report too, at the user's request.
     */
    public function up(): void
    {
        foreach ($this->grants() as $grant) {
            if (DB::table('role_has_permissions')->where($grant)->doesntExist()) {
                DB::table('role_has_permissions')->insert($grant);
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * Takes it away from HR Executive again.
     */
    public function down(): void
    {
        foreach ($this->grants() as $grant) {
            DB::table('role_has_permissions')->where($grant)->delete();
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * Each permission and role to pair, in the same guard.
     *
     * @return array<int, array{permission_id: int, role_id: int}>
     */
    private function grants(): array
    {
        return collect(self::FEATURES)->flatMap(fn (array $slugs, string $name) => DB::table('permissions')
            ->join('roles', 'roles.guard_name', '=', 'permissions.guard_name')
            ->where('permissions.name', $name)
            ->whereIn('roles.slug', $slugs)
            ->get(['permissions.id as permission_id', 'roles.id as role_id'])
            ->map(fn (object $grant) => (array) $grant))->values()->all();
    }
};
