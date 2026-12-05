<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Cash payments, cancellation refunds, trial/subscription end, who-did-it for the platform feed,
| the hotel AUDIT LOG and the BACKUP list.
*/
return new class extends Migration
{
    public function up(): void
    {
        // Payment method is cash for now (the column is there so cards / bank can be added later) and who took the money.
        Schema::table('booking_payments', function (Blueprint $table) {
            $table->string('method', 20)->default('cash')->after('amount');
            $table->unsignedBigInteger('received_by')->nullable()->after('method');
            $table->string('note')->nullable()->after('received_by');
        });

        // Cancelled booking: how much cash was given back (the rest is kept and booked as external income).
        Schema::table('bookings', function (Blueprint $table) {
            $table->decimal('refund_amount', 14, 2)->default(0);
            $table->string('cancel_reason')->nullable();
        });

        // null = no end date (existing hotels keep working). New hotels get today + trialDays.
        Schema::table('hotels', function (Blueprint $table) {
            $table->date('subscription_ends_at')->nullable();
        });

        Schema::table('activity_logs', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id')->nullable()->after('id');
        });

        // One row per change made inside a hotel. Never edited, never shown to other hotels.
        Schema::create('audit_logs', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('tenant_id')->index();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('user_name')->nullable();
            $table->string('event', 20);                 // created | updated | deleted | login | custom action name
            $table->string('subject_type', 60)->nullable(); // Booking, Expense ...
            $table->string('subject_id', 40)->nullable();
            $table->string('label')->nullable();          // human text: "BK-2026-004 - Ali Khan"
            $table->json('old_values')->nullable();
            $table->json('new_values')->nullable();
            $table->string('ip', 45)->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['tenant_id', 'created_at']);
            $table->index(['tenant_id', 'subject_type']);
            $table->foreign('tenant_id')->references('id')->on('hotels')->cascadeOnDelete();
        });

        // Backup files live on disk (storage/app/backups). This table is the list the owner sees.
        Schema::create('backups', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('tenant_id', 26)->nullable()->index(); // kept (no foreign key) so a "before delete" backup survives its hotel
            $table->string('hotel_name')->nullable();
            $table->string('kind', 20);                   // manual | auto | before_delete
            $table->string('path');
            $table->unsignedBigInteger('size')->default(0);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('backups');
        Schema::dropIfExists('audit_logs');
        Schema::table('activity_logs', fn (Blueprint $t) => $t->dropColumn('user_id'));
        Schema::table('hotels', fn (Blueprint $t) => $t->dropColumn('subscription_ends_at'));
        Schema::table('bookings', fn (Blueprint $t) => $t->dropColumn(['refund_amount', 'cancel_reason']));
        Schema::table('booking_payments', fn (Blueprint $t) => $t->dropColumn(['method', 'received_by', 'note']));
    }
};
