<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * How many RFQs each Business Development person is expected to close
     * in a month (App\Models\BdExpectedRfq), set by an Admin on Reports →
     * Marketing · Productivity — since 2027-01-02, at the user's request.
     * One row per person per month ("Y-m"); no row is "not set".
     */
    public function up(): void
    {
        Schema::create('bd_expected_rfqs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('month', 7);
            $table->unsignedInteger('expected_rfqs');
            $table->foreignId('set_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['user_id', 'month']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('bd_expected_rfqs');
    }
};
