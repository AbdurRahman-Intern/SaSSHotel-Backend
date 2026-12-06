<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| THIS FILE: food menus and their RECIPES (two tables in one file because they belong together).
|
|   menus             : "Special Menu A", price per person.
|   menu_ingredients  : the recipe. "0.4 kg of Basmati rice per guest".
|
| The warehouse requisition (hawala) multiplies each recipe line by the guest count:
|   required quantity = per_person x guests          (see App\Services\RequisitionService)
*/

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('menus', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained('hotels')->cascadeOnDelete();
            $table->string('name');
            $table->decimal('price_per_person', 12, 2)->default(0);
            $table->timestamps();

            $table->unique(['tenant_id', 'name']);
        });

        Schema::create('menu_ingredients', function (Blueprint $table) {
            $table->id(); // simple auto-increment id; nobody references it from outside
            $table->foreignUlid('menu_id')->constrained('menus')->cascadeOnDelete();
            $table->foreignUlid('inventory_item_id')->constrained('inventory_items')->cascadeOnDelete();
            $table->decimal('per_person', 10, 4); // quantity per guest in the item's unit
            $table->enum('formula_type', ['per_guest', 'per_wedding', 'guest_range'])->default('per_guest');
            $table->decimal('fixed_quantity', 12, 4)->nullable();
            $table->json('guest_ranges')->nullable();
            $table->timestamps();

            $table->unique(['menu_id', 'inventory_item_id']); // an ingredient appears once per menu
        });

        // Fresh food (meat / vegetables) bought on the day for the hawala (purchase order)
        Schema::create('menu_fresh_recipes', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('menu_id')->constrained('menus')->cascadeOnDelete();
            $table->enum('type', ['meat', 'vegetables']);
            $table->string('name');
            $table->string('unit', 20);
            $table->decimal('per_person', 12, 4);
            $table->decimal('default_unit_price', 14, 2)->nullable();
            $table->string('formula_type', 24)->default('per_guest');
            $table->decimal('fixed_quantity', 12, 4)->nullable();
            $table->json('guest_ranges')->nullable();
            $table->timestamps();
            $table->unique(['menu_id', 'type', 'name']);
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
            $table->unique(['menu_id', 'type', 'name'], 'special_recipe_menu_type_name');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hawala_special_recipes');
        Schema::dropIfExists('menu_fresh_recipes');
        Schema::dropIfExists('menu_ingredients');
        Schema::dropIfExists('menus');
    }
};
