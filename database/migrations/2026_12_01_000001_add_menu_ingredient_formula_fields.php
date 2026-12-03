<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('menu_ingredients', function (Blueprint $table) {
            $table->enum('formula_type', ['per_guest', 'per_wedding', 'guest_range'])->default('per_guest');
            $table->decimal('fixed_quantity', 12, 4)->nullable();
            // JSON array of {minGuests,maxGuests,perPerson}; maxGuests null = infinity.
            $table->json('guest_ranges')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('menu_ingredients', function (Blueprint $table) {
            $table->dropColumn(['formula_type', 'fixed_quantity', 'guest_ranges']);
        });
    }
};
