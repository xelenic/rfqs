<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The day someone's probation ended and they were made permanent
     * (User::$permanent_on), set on the Users page by Admin or HR Executive.
     * From that day the Sourcing KPI report and the Procurement Evaluation
     * expect Setting::kpiPermanentRate() RFQs a day of them. Null while
     * they're on probation, or until it's given.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->date('permanent_on')->nullable()->after('joined_on');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('permanent_on');
        });
    }
};
