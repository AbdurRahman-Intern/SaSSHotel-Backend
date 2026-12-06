<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * NormalizeEmails  -  trims and lower-cases every e-mail field of an API request BEFORE validation.
 *
 * Phones auto-capitalize the first letter ("Ali@Mail.com"). E-mail addresses are treated as case-insensitive,
 * so we store and compare them in lower case everywhere (login, register, staff, forgot/reset password, unique rules).
 */
class NormalizeEmails
{
    /** Request keys that hold an e-mail address. */
    private const KEYS = ['email', 'ownerEmail', 'contactEmail', 'supportEmail'];

    public function handle(Request $request, Closure $next)
    {
        $clean = [];
        foreach (self::KEYS as $key) {
            $value = $request->input($key);
            if (is_string($value)) {
                $clean[$key] = mb_strtolower(trim($value));
            }
        }
        if ($clean) {
            $request->merge($clean);
        }

        return $next($request);
    }
}
