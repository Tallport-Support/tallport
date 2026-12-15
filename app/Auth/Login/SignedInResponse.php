<?php

namespace App\Auth\Login;

use Laravel\Fortify\Contracts\LoginResponse;
use Laravel\Fortify\Contracts\TwoFactorLoginResponse;
use Laravel\Fortify\Fortify;

/**
 * Signed in: on to the page asked for before. The browser's sign-in page (js/app/guest.js) is told
 * where that is.
 */
class SignedInResponse implements LoginResponse, TwoFactorLoginResponse
{
    public function toResponse($request)
    {
        $response = redirect()->intended(Fortify::redirects('login'));

        return $request->wantsJson() ? response()->json(['redirect' => $response->getTargetUrl()]) : $response;
    }
}
