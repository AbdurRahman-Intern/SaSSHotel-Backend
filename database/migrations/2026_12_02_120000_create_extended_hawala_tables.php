<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        Schema::table('menu_fresh_recipes', function (Blueprint $table) {
            $table->string('formula_type', 24)->default('per_guest');
            $table->decimal('fixed_quantity', 12, 4)->nullable();
            $table->json('guest_ranges')->nullable();
        });
        Schema::create('hawala_special_recipes', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('menu_id')->constrained('menus')->cascadeOnDelete();
            $table->string('type', 32);
            $table->string('name');
            $table->string('unit', 20);
            $table->string('formula_type', 24)->default('per_guest');
            $table->decimal('per_person', 12, 4)->default(0);
            $table->decimal('fixed_quantity', 12, 4)->nullable();
            $table->json('guest_ranges')->nullable();
            $table->decimal('default_unit_price', 14, 2)->nullable();
            $table->timestamps();
            $table->unique(['menu_id','type','name'], 'special_recipe_menu_type_name');
        });
        Schema::create('hawala_additions', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained('hotels')->restrictOnDelete();
            $table->foreignUlid('booking_id')->constrained('bookings')->restrictOnDelete();
            $table->string('type', 32);
            $table->string('kind', 12); // standard or extra
            $table->json('lines');
            $table->decimal('total_cost', 15, 2);
            $table->string('request_key', 100)->unique();
            $table->foreignId('confirmed_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('confirmed_at');
            $table->timestamps();
            $table->index(['booking_id','type']);
        });
    }
    public function down(): void {
        Schema::dropIfExists('hawala_additions');
        Schema::dropIfExists('hawala_special_recipes');
        Schema::table('menu_fresh_recipes', function (Blueprint $table) {
            $table->dropColumn(['formula_type','fixed_quantity','guest_ranges']);
        });
    }
};
