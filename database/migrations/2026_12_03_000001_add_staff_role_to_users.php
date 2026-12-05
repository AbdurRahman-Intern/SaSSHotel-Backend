<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| A hotel owner can create up to 3 staff logins. They get the role `hotel_staff`; what they may do is decided by
| their Spatie permissions (e.g. "bookings.view", "bookings.manage").
*/

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->enum('role', ['super_admin', 'hotel_owner', 'hotel_staff'])->default('hotel_owner')->change();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->enum('role', ['super_admin', 'hotel_owner'])->default('hotel_owner')->change();
        });
    }
};
