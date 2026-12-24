<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The figures of a Sourcing member's month that are entered by hand on
     * their Procurement Evaluation (App\Models\ProcurementEvaluation): its
     * items a, g, h, i and k. One row a person a month ("Y-m"); a figure
     * left blank is null, and the system's own is used.
     */
    public function up(): void
    {
        Schema::create('procurement_evaluations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('month', 7);
            $table->unsignedSmallInteger('working_days')->nullable();
            $table->decimal('calls_per_day', 7, 2)->nullable();
            $table->unsignedInteger('winning_quotations')->nullable();
            $table->decimal('winning_rate', 5, 2)->nullable();
            $table->unsignedInteger('unattended_calls')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['user_id', 'month']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('procurement_evaluations');
    }
};
