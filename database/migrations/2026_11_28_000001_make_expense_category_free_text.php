<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lets the hotel owner TYPE any expense category (Rent, Photographer, Generator repair ...).
 *
 * Before: `category` was an ENUM with 9 fixed values, so a new kind of cost could not be saved.
 * After:  `category` is a normal text column (max 60 characters). Existing rows keep their value.
 *
 * Run:  php artisan migrate
 * down(): we do NOT turn it back into an ENUM, because rows with custom categories would be lost.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('expenses', function (Blueprint $table) {
            $table->string('category', 60)->default('Miscellaneous')->change();
        });
    }

    public function down(): void
    {
        // Intentionally empty: see the note above.
    }
};
