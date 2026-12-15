<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        Schema::table('hawalas', fn (Blueprint $table) => $table->text('description')->nullable());
        Schema::table('hawala_additions', fn (Blueprint $table) => $table->text('description')->nullable());
        Schema::table('hawala_drafts', fn (Blueprint $table) => $table->text('description')->nullable());
    }

    public function down(): void {
        Schema::table('hawala_drafts', fn (Blueprint $table) => $table->dropColumn('description'));
        Schema::table('hawala_additions', fn (Blueprint $table) => $table->dropColumn('description'));
        Schema::table('hawalas', fn (Blueprint $table) => $table->dropColumn('description'));
    }
};
