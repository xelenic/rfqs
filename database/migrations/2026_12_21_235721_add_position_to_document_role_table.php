<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Each role's documents become a step-by-step guide (App\DocumentGuides):
     * position is a document's step in the role's guide. Those given already
     * are put in the order they were uploaded. Documents aren't given to
     * Admin any more, so any given to it are taken off.
     */
    public function up(): void
    {
        Schema::table('document_role', function (Blueprint $table) {
            $table->unsignedInteger('position')->default(0)->after('role_id');
        });

        $adminIds = DB::table('roles')->where('slug', 'admin')->pluck('id');
        DB::table('document_role')->whereIn('role_id', $adminIds)->delete();

        foreach (DB::table('document_role')->distinct()->pluck('role_id') as $roleId) {
            $ids = DB::table('document_role')->where('role_id', $roleId)->orderBy('document_id')->pluck('id');

            foreach ($ids->values() as $index => $id) {
                DB::table('document_role')->where('id', $id)->update(['position' => $index + 1]);
            }
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('document_role', function (Blueprint $table) {
            $table->dropColumn('position');
        });
    }
};
