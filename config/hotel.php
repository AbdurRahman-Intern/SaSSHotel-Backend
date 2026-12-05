<?php

/*
|--------------------------------------------------------------------------
| config/hotel.php  -  business rules that an owner can rely on
|--------------------------------------------------------------------------
*/

return [
    // A hotel owner may create at most this many staff logins (permission based, see StaffController).
    'max_staff_users' => (int) env('MAX_STAFF_USERS', 3),

    // Rows added to every NEW booking in its "Extra exchanges" section (amount 0, the owner fills them in).
    'default_extras' => ['Hall rent', 'Other charges'],

    // Defaults for the two percentages every hotel can change in Settings (hotels table columns).
    //   service_charge_percent : % of a booking's service charge that is shared among eligible staff.
    //   vendor_share_percent   : % of photography/videography money that belongs to the photographer/videographer.
    'service_charge_percent' => (float) env('SERVICE_CHARGE_STAFF_PERCENT', 10),
    'vendor_share_percent' => (float) env('VENDOR_SHARE_PERCENT', 50),

    // How many automatic (nightly) backups are kept per hotel. Manual and "before delete" backups are never removed.
    'backup_keep' => (int) env('BACKUP_KEEP', 7),

    // Payment method for now: cash only (hotel <-> client, and platform <-> hotel subscription).
    'payment_methods' => ['cash'],

    // Where the React app runs (used in the "set your password" e-mail links).
    'frontend_url' => env('FRONTEND_URL', 'http://localhost:5173'),
];
