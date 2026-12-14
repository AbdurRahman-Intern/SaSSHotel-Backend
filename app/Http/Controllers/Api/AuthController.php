<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * AuthController  -  login / who am I / logout, using Sanctum bearer tokens.
 *
 * FLOW: React POSTs email+password -> we return { token, user } -> React stores the token and sends
 * "Authorization: Bearer <token>" on every later request (see src/lib/axios.ts).
 */
class AuthController extends Controller
{
    /** POST /api/auth/login  (public) */
    public function login(Request $request)
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        // Case-insensitive lookup (also finds old rows saved with capitals before e-mails were normalized).
        $email = mb_strtolower(trim($credentials['email']));
        $user = User::whereRaw('LOWER(email) = ?', [$email])->first();

        // Same message for "no such user" and "wrong password" so attackers cannot discover emails.
        // A dummy hash check keeps the response time similar when the user does not exist.
        $ok = Hash::check($credentials['password'], $user?->password ?? '$2y$12$UI6SowNM4D9grjmBqeO5jurOQu.8.99zqF0cst5hDoTNE5u4TX4Oy');
        if (! $user || ! $ok) {
            throw ValidationException::withMessages(['email' => 'Invalid email or password.']);
        }

        // Suspended hotel owners cannot log in at all.
        if ($user->tenant_id && $user->hotel?->status === 'suspended') {
            return response()->json([
                'message' => 'This hotel account is suspended. Contact the platform administrator.',
                'code' => 'hotel_suspended',
            ], 403);
        }

        if ($user->tenant_id && $user->hotel?->subscription_ends_at?->isBefore(today())) {
            return response()->json([
                'message' => 'The subscription of this hotel has ended. Contact the platform administrator.',
                'code' => 'subscription_expired',
            ], 402);
        }

        // The audit log needs to know who is acting, so sign this request in before recording the login.
        \Illuminate\Support\Facades\Auth::setUser($user);
        \App\Models\AuditLog::record('login', 'Signed in');

        return response()->json([
            'token' => $user->createToken('react-app')->plainTextToken,
            'user' => new UserResource($user),
        ]);
    }

    /** POST /api/auth/forgot-password { email } -> always 200 (does not reveal whether the e-mail exists) */
    public function forgotPassword(Request $request)
    {
        $data = $request->validate(['email' => ['required', 'email']]);
        try {
            \Illuminate\Support\Facades\Password::sendResetLink($data);
        } catch (\Throwable $e) {
            report($e); // mail not configured: the Super Admin can still reset the password by hand
        }

        return response()->json(['message' => 'If this e-mail exists, a reset link was sent.']);
    }

    /** POST /api/auth/reset-password { email, token, password, passwordConfirmation } */
    public function resetPassword(Request $request)
    {
        $data = $request->validate([
            'email' => ['required', 'email'], 'token' => ['required', 'string'],
            'password' => ['required', 'string', 'min:8', 'max:100', 'same:passwordConfirmation'], 'passwordConfirmation' => ['required', 'string'],
        ]);

        $status = \Illuminate\Support\Facades\Password::reset(
            ['email' => $data['email'], 'password' => $data['password'], 'password_confirmation' => $data['passwordConfirmation'], 'token' => $data['token']],
            function (User $user, string $password) {
                $user->password = $password;
                $user->save();
                $user->tokens()->delete();
            }
        );
        if ($status !== \Illuminate\Support\Facades\Password::PASSWORD_RESET) {
            throw ValidationException::withMessages(['email' => 'This reset link is invalid or has expired.']);
        }

        return response()->json(['message' => 'Password changed.']);
    }

    /** GET /api/public/platform (no login) - what the login page shows */
    public function publicInfo()
    {
        $s = \App\Models\PlatformSetting::all_();

        return response()->json(['platformName' => $s['platformName'], 'supportEmail' => $s['supportEmail'], 'supportPhone' => $s['supportPhone']]);
    }

    /** GET /api/auth/me */
    public function me(Request $request)
    {
        return new UserResource($request->user());
    }

    /** POST /api/auth/logout  -> deletes only the token used for this request */
    public function logout(Request $request)
    {
        $token = $request->user()?->currentAccessToken();
        
        if ($token instanceof PersonalAccessToken) {
            $token->delete();
        } elseif ($request->bearerToken()) {
            // Some session-authenticated test requests retain the authenticated user,
            // so currentAccessToken() is null or transient even with a bearer header.
            // Never revoke a token unless it belongs to that same authenticated user.
            $bearerToken = PersonalAccessToken::findToken($request->bearerToken());
            if ($bearerToken
                && $request->user()
                && $bearerToken->tokenable_type === $request->user()->getMorphClass()
                && (string) $bearerToken->tokenable_id === (string) $request->user()->getKey()) {
                $bearerToken->delete();
            }
        }

        return response()->noContent();
    }
}