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
        // Standard meat and vegetable formulas
        Schema::create('menu_fresh_recipes', function (Blueprint $table) {
            $table->id();

            $table->foreignUlid('menu_id')
                ->constrained('menus')
                ->cascadeOnDelete();

            $table->enum('type', ['meat', 'vegetables']);

            $table->string('name');
            $table->string('unit', 20);
            $table->decimal('per_person', 12, 4);

            $table->timestamps();

            $table->unique(['menu_id', 'type', 'name']);
        });

        // Confirmed Hawalas
        Schema::create('hawalas', function (Blueprint $table) {
            $table->ulid('id')->primary();

            $table->foreignUlid('tenant_id')
                ->constrained('hotels')
                ->restrictOnDelete();

            $table->foreignUlid('booking_id')
                ->constrained('bookings')
                ->restrictOnDelete();

            $table->enum('type', [
                'meat',
                'vegetables',
                'godam'
            ]);

            $table->string('status')
                ->default('confirmed');

            // Save quantities and prices at confirmation
            $table->json('lines');

            $table->decimal('total_cost', 15, 2);

            $table->foreignId('confirmed_by')
                ->constrained('users')
                ->restrictOnDelete();

            $table->timestamp('confirmed_at');
            $table->timestamps();

            // One confirmed Hawala of each type per booking
            $table->unique(['booking_id', 'type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hawalas');
        Schema::dropIfExists('menu_fresh_recipes');
    }
};
