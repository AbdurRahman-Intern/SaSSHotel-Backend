<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| 1. bookings.completed_at          when the event was marked completed (null = not completed)
|    bookings.vendor_name           the photographer / videographer who gets his share of the photography money
| 2. booking_extras                 "Extra exchanges" of an event: hall rent, other miscellaneous charges ... (money IN)
| 3. service_charge_shares          the service charge of a completed event, shared among the eligible staff
| 4. hotels.service_charge_percent  % of the booking's service charge that goes to the staff
|    hotels.vendor_share_percent    % of photography/videography money that goes to the vendor (50 = half/half)
*/

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->timestamp('completed_at')->nullable();
            $table->string('vendor_name')->nullable();
        });

        Schema::table('hotels', function (Blueprint $table) {
            $table->decimal('service_charge_percent', 5, 2)->default(10);
            $table->decimal('vendor_share_percent', 5, 2)->default(50);
        });

        Schema::create('booking_extras', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained('hotels')->cascadeOnDelete();
            $table->foreignUlid('booking_id')->constrained('bookings')->cascadeOnDelete();
            $table->string('label');
            $table->decimal('amount', 12, 2)->default(0);
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();

            $table->index(['tenant_id', 'booking_id']);
        });

        Schema::create('service_charge_shares', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained('hotels')->cascadeOnDelete();
            $table->foreignUlid('booking_id')->constrained('bookings')->cascadeOnDelete();
            $table->foreignUlid('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->char('month', 7);                      // 'YYYY-MM' of the event, used by the salary page
            $table->decimal('percent', 5, 2);              // the staff percentage that was used
            $table->decimal('amount', 12, 2);              // this employee's share
            $table->timestamps();

            $table->unique(['booking_id', 'employee_id']);
            $table->index(['tenant_id', 'month']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('service_charge_shares');
        Schema::dropIfExists('booking_extras');
        Schema::table('hotels', fn (Blueprint $t) => $t->dropColumn(['service_charge_percent', 'vendor_share_percent']));
        Schema::table('bookings', fn (Blueprint $t) => $t->dropColumn(['completed_at', 'vendor_name']));
    }
};
