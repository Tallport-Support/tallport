<?php

namespace App\Http\Controllers;

use App\User;

/**
 * A user's own API keys (Profile » API Keys).
 */
class ApiKeysController extends Controller
{
    public function __construct()
    {
        $this->middleware('auth');
    }

    public function index($id)
    {
        $this->ownUser($id);

        return redirect()->route('own.api_keys');
    }

    /**
     * One's own API keys (/api-keys), drawn in the browser (js/app/security.js, App\Jmap\Types\ApiKeys).
     */
    public function own()
    {
        return view('users/api_keys', ['user' => auth()->user()]);
    }

    /**
     * Keys are their user's only.
     */
    protected function ownUser($id)
    {
        $user = User::findOrFail($id);
        if ($user->id != auth()->user()->id) {
            abort(403);
        }

        return $user;
    }
}
