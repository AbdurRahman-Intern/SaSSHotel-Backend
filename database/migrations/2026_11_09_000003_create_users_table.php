<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| users  -  every login of the platform, in ONE table.
|   role                 super_admin (platform owner) | hotel_owner (runs ONE hotel) | hotel_staff (max 3 per hotel, rights = Spatie permissions)
|   tenant_id            the hotel of an owner/staff. NULL for the super admin.
|   must_change_password true after a generated/reset password: the user must choose his own at first login.
| users.id stays a normal auto-increment number so Laravel Sanctum's token table works unchanged.
| (This file runs after `hotels`, because tenant_id points to hotels.id.)
*/

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();          // always stored lower case (see User model + NormalizeEmails)
            $table->enum('role', ['super_admin', 'hotel_owner', 'hotel_staff'])->default('hotel_owner');
            $table->ulid('tenant_id')->nullable();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password');
            $table->boolean('must_change_password')->default(false);
            $table->rememberToken();
            $table->timestamps();

            $table->foreign('tenant_id')->references('id')->on('hotels')->restrictOnDelete();
            $table->index('role');
        });

        Schema::create('password_reset_tokens', function (Blueprint $table) {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('sessions', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->foreignId('user_id')->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sessions');
        Schema::dropIfExists('password_reset_tokens');
        Schema::dropIfExists('users');
    }
};
