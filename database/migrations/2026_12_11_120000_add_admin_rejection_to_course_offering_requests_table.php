<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('course_offering_requests', function (Blueprint $table) {
            $table->string('admin_rejected_by')->nullable();
            $table->foreign('admin_rejected_by')->references('id')->on('users')->cascadeOnUpdate()->nullOnDelete();
            $table->text('admin_rejection_note')->nullable();
            $table->timestamp('admin_rejected_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('course_offering_requests', function (Blueprint $table) {
            $table->dropForeign(['admin_rejected_by']);
            $table->dropColumn(['admin_rejected_by', 'admin_rejection_note', 'admin_rejected_at']);
        });
    }
};
