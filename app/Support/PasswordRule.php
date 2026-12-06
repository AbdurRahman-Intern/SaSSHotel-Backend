<?php

namespace App\Support;

use Illuminate\Validation\Rules\Password;

/** One place for the password policy: 8+ characters with upper + lower case letters and a number. */
class PasswordRule
{
    public static function make(): Password
    {
        return Password::min(8)->mixedCase()->numbers();
    }
}
