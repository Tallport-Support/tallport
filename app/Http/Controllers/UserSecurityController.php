<?php

namespace App\Http\Controllers;

use App\User;
use Illuminate\Http\Request;

/**
 * A user's security page: two-factor authentication and passkeys, drawn in the browser
 * (js/app/security.js, App\Jmap\Types\Security). Users manage their own; admins can reset
 * a user's, for someone who lost their phone.
 */
class UserSecurityController extends Controller
{
    public function __construct()
    {
        $this->middleware('auth');
    }

    public function show($id, Request $request)
    {
        // One's own is /security; here, an admin's actions for someone else.
        if ($id == $request->user()->id) {
            return redirect()->route('own.security');
        }

        return $this->page(User::findOrFail($id), $request);
    }

    /**
     * One's own Security (/security): two-factor authentication and passkeys.
     */
    public function own(Request $request)
    {
        return $this->page($request->user(), $request);
    }

    protected function page(User $user, Request $request)
    {
        $auth_user = $request->user();
        if ($auth_user->id != $user->id && !$auth_user->isAdmin()) {
            abort(403);
        }

        return view('users/security', ['user' => $user, 'own' => $auth_user->id == $user->id]);
    }
}
