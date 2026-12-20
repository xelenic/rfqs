<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The reason given with each send-back (RfqReturn), kept with its record:
     * the thread's comment has it too, but whoever wrote that can delete it.
     * Null for those made before.
     */
    public function up(): void
    {
        Schema::table('rfq_returns', function (Blueprint $table) {
            $table->text('reason')->nullable()->after('is_return');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('rfq_returns', function (Blueprint $table) {
            $table->dropColumn('reason');
        });
    }
};
