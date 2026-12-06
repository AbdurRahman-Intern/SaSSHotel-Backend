<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| hawalas           the confirmed purchase order (meat / vegetables / godam = warehouse) of ONE booking.
| hawala_additions  later extra lines added to a confirmed hawala (standard or extra), one row per request.
| (The recipes of the menus live in create_menus_tables.)
*/

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hawalas', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained('hotels')->restrictOnDelete();
            $table->foreignUlid('booking_id')->constrained('bookings')->restrictOnDelete();
            $table->enum('type', ['meat', 'vegetables', 'godam']);
            $table->string('status')->default('confirmed');
            $table->json('lines');
            $table->decimal('total_cost', 15, 2);
            $table->foreignId('confirmed_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('confirmed_at');
            $table->timestamps();

            $table->unique(['booking_id', 'type']); // one confirmed hawala of each type per booking
        });

        Schema::create('hawala_additions', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained('hotels')->restrictOnDelete();
            $table->foreignUlid('booking_id')->constrained('bookings')->restrictOnDelete();
            $table->string('type', 32);
            $table->string('kind', 12);                     // standard | extra
            $table->json('lines');
            $table->decimal('total_cost', 15, 2);
            $table->string('request_key', 100)->unique();   // makes a double click harmless
            $table->foreignId('confirmed_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('confirmed_at');
            $table->timestamps();

            $table->index(['booking_id', 'type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hawala_additions');
        Schema::dropIfExists('hawalas');
    }
};
