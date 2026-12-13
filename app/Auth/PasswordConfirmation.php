<?php

namespace App\Auth;

/**
 * "Confirmed the password recently" (auth.password_timeout, as Laravel's
 * password.confirm): security settings and API keys (App\Jmap\Types\Security,
 * ApiKeys) are given only then; otherwise the app asks for the password in place
 * (UserAccount/confirmPassword).
 */
class PasswordConfirmation
{
    public static function isRecent()
    {
        $confirmed_at = (int) session('auth.password_confirmed_at', 0);

        return $confirmed_at && time() - $confirmed_at < (int) config('auth.password_timeout', 10800);
    }

    public static function mark()
    {
        session()->put('auth.password_confirmed_at', time());
    }
}
