<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('menu_fresh_recipes', function (Blueprint $table) {
            $table->decimal('default_unit_price', 14, 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('menu_fresh_recipes', function (Blueprint $table) {
            $table->dropColumn('default_unit_price');
        });
    }
};
