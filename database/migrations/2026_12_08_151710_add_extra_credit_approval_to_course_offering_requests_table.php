<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('course_offering_requests', function (Blueprint $table) {
            $table->string('extra_credit_status', 20)->nullable();
            $table->unsignedSmallInteger('extra_credits')->default(0);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('course_offering_requests', function (Blueprint $table) {
            $table->dropColumn(['extra_credit_status', 'extra_credits']);
        });
    }
};
