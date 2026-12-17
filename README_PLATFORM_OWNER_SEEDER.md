# Platform Owner Seeder — Installation

This update is based on the uploaded `backend(1).zip`.

## Changes

- `database/seeders/DatabaseSeeder.php`: creates the Starter, Professional and Enterprise plans and ONE platform owner account: `wejahatullahkakozai1122@gmail.com` with `super_admin` role and no hotel tenant.
- No demo administrator or hotel-owner accounts are created by this seeder.
- No demo hotels, halls, inventory, menus, bookings or salaries are created.
- `config/platform_owner.php` reads the owner password from `PLATFORM_OWNER_PASSWORD`.
- The password is not embedded in this ZIP or committed PHP source. The User model hashes passwords automatically.

## How to apply

1. Back up your backend and MySQL database.
2. Copy `database/seeders/DatabaseSeeder.php` and `config/platform_owner.php` into their respective locations.
3. In your backend's private `.env`, add this line with the password you specified in chat (do not include quote marks unless needed):

    PLATFORM_OWNER_PASSWORD=<your chosen password>

4. Execute in your backend directory:

    php artisan config:clear
    php artisan db:seed --class=DatabaseSeeder

5. Verify the login using the configured owner email and password. Never paste the password into public logs or GitHub.

## Important warnings

- This changes what future seeding creates; it does NOT delete existing demo accounts or demo hotel records. We intentionally avoid destructive changes to existing databases.
- `updateOrCreate` updates the password if this owner email already exists. Running the seeder again will reset that owner's password to `PLATFORM_OWNER_PASSWORD`.
- If you want to delete old demo accounts that already exist in your database, inspect their IDs and associated records and remove them through a deliberate, backed-up admin process; this seeder does not attempt it.
- Do not use `php artisan migrate:fresh` on an existing database; it deletes data.
- Keep `.env` excluded from version control. Remove this provisioning variable from `.env` when not needed, and clear config cache, or use a secure deployment secret.
- This project may separately use permission seeding. This patch retains the existing Spatie permission configuration and does not change it.
