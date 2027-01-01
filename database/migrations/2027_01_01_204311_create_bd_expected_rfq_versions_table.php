<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A Business Development person's usual expected RFQs a month
     * (App\Models\BdExpectedRfqVersion), set on the Add/Edit user form or
     * their user page — since 2027-01-02, at the user's request. Each
     * version carries on from starts_month ("Y-m") until the next; null is
     * "none from then on".
     */
    public function up(): void
    {
        Schema::create('bd_expected_rfq_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('expected_rfqs')->nullable();
            $table->string('starts_month', 7);
            $table->foreignId('set_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['user_id', 'starts_month']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('bd_expected_rfq_versions');
    }
};
