<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A Sourcing member's request for more RFQs, and HBDs Operations' answer
     * (App\Models\RfqRequest): how many they asked for and why, how many
     * parts they had with them when they asked, and — once answered — whether
     * it was approved (and for how many) or declined, with the answer's
     * message, who gave it and when.
     */
    public function up(): void
    {
        Schema::create('rfq_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('rfq_count');
            $table->text('reason')->nullable();
            $table->unsignedSmallInteger('pending_when_asked')->default(0);
            $table->string('status', 20)->default('pending')->index();
            $table->unsignedSmallInteger('approved_count')->nullable();
            $table->text('response')->nullable();
            $table->foreignId('responded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('responded_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('rfq_requests');
    }
};
