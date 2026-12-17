<?php

namespace Database\Seeders;

use App\Models\Plan;
use App\Models\User;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * Production-safe baseline: plans and the platform owner only.
 * Does not create demonstration hotels, bookings or staff.
 * Does not delete existing data or accounts.
 */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // Never embed credentials in committed PHP files or ZIP archives.
        $password = config('platform_owner.password');

        if (! is_string($password) || $password === '') {
            throw new RuntimeException(
                'PLATFORM_OWNER_PASSWORD is missing. Set it in the backend .env before seeding.'
            );
        }

        foreach ([
            ['starter', 'Starter', 29, 3],
            ['professional', 'Professional', 79, 10],
            ['enterprise', 'Enterprise', 199, 50],
        ] as [$id, $name, $price, $maxUsers]) {
            Plan::updateOrCreate(
                ['id' => $id],
                ['name' => $name, 'price_monthly' => $price, 'max_users' => $maxUsers]
            );
        }

        User::updateOrCreate(
            ['email' => 'wejahatullahkakozai1122@gmail.com'],
            [
                'name' => 'Platform Owner',
                // User model's password cast hashes this automatically.
                'password' => $password,
                'role' => 'super_admin',
                'tenant_id' => null,
            ]
        );
    }
}
