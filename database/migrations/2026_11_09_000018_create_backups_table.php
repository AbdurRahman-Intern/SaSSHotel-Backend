<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/* backups  -  one row per backup file of a hotel's data (manual, nightly auto, or "before delete"). */

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('backups', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('tenant_id', 26)->nullable()->index(); // no foreign key: a "before delete" backup must survive its hotel
            $table->string('hotel_name')->nullable();
            $table->string('kind', 20);                           // manual | auto | before_delete
            $table->string('path');
            $table->unsignedBigInteger('size')->default(0);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('backups');
    }
};
