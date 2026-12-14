<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        Schema::create('hawala_drafts', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('tenant_id')->constrained('hotels')->cascadeOnDelete();
            $table->foreignUlid('booking_id')->constrained('bookings')->cascadeOnDelete();
            $table->string('type', 30);
            $table->json('additions');
            $table->json('removed_keys');
            $table->timestamps();
            $table->unique(['booking_id','type']);
        });
    }
    public function down(): void { Schema::dropIfExists('hawala_drafts'); }
};
