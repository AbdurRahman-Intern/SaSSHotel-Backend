<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        Schema::table('bookings', function (Blueprint $table) {
            $table->decimal('salon_tax', 14, 2)->default(0);
        });
        Schema::create('booking_extra_incomes', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained('hotels')->cascadeOnDelete();
            $table->foreignUlid('booking_id')->constrained('bookings')->cascadeOnDelete();
            $table->date('earned_on');
            $table->string('description', 255);
            $table->decimal('amount', 14, 2);
            $table->timestamps();
            $table->index(['tenant_id', 'booking_id']);
        });
    }
    public function down(): void {
        Schema::dropIfExists('booking_extra_incomes');
        Schema::table('bookings', fn (Blueprint $table) => $table->dropColumn('salon_tax'));
    }
};
