<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The PE No. given by hand on a Sourcing member's Procurement Evaluation
     * (App\Models\ProcurementEvaluation::$number), since 2026-12-30 at the
     * user's request. Null: the form's own (PE-YYYYMM-person). Each one only
     * once.
     */
    public function up(): void
    {
        Schema::table('procurement_evaluations', function (Blueprint $table) {
            $table->string('number', 40)->nullable()->unique()->after('month');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('procurement_evaluations', function (Blueprint $table) {
            $table->dropUnique(['number']);
            $table->dropColumn('number');
        });
    }
};
