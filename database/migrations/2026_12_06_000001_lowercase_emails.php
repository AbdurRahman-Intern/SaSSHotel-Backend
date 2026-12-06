<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Lower-cases every stored e-mail (login must not depend on capital letters). Duplicates after lower-casing are left untouched. */
return new class extends Migration {
    public function up(): void
    {
        $seen = [];
        foreach (DB::table('users')->select('id', 'email')->orderBy('id')->get() as $u) {
            $lower = mb_strtolower(trim($u->email));
            if (isset($seen[$lower])) { continue; } // would collide with an earlier user: keep as is, fix by hand
            $seen[$lower] = true;
            if ($lower !== $u->email) { DB::table('users')->where('id', $u->id)->update(['email' => $lower]); }
        }
        foreach (['owner_email', 'contact_email'] as $col) {
            foreach (DB::table('hotels')->select('id', $col)->whereNotNull($col)->get() as $h) {
                $lower = mb_strtolower(trim($h->$col));
                if ($lower !== $h->$col) { DB::table('hotels')->where('id', $h->id)->update([$col => $lower]); }
            }
        }
    }

    public function down(): void
    {
        // lower-casing cannot be undone
    }
};
