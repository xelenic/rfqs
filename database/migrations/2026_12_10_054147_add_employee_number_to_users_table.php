<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A person's three-digit employee number (User::$employee_number), set on
     * the Users page. It's unique among active accounts only — checked by
     * UserController's validation, not by a unique index — so a deactivated
     * person's number is free for someone new. Null until it's given.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('employee_number', 3)->nullable()->after('email')->index();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['employee_number']);
            $table->dropColumn('employee_number');
        });
    }
};
