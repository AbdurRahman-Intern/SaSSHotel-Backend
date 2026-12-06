<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/* audit_logs  -  who changed what, per hotel (written by the Auditable trait and by login/logout/password events). */

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audit_logs', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('tenant_id')->index();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('user_name')->nullable();
            $table->string('event', 20);                    // created | updated | deleted | login | custom action name
            $table->string('subject_type', 60)->nullable(); // Booking, Expense ...
            $table->string('subject_id', 40)->nullable();
            $table->string('label')->nullable();            // human text: "BK-2026-004 - Ali Khan"
            $table->json('old_values')->nullable();
            $table->json('new_values')->nullable();
            $table->string('ip', 45)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['tenant_id', 'created_at']);
            $table->index(['tenant_id', 'subject_type']);
            $table->foreign('tenant_id')->references('id')->on('hotels')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_logs');
    }
};
