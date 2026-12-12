<?php

namespace App\Http\Controllers;

use App\Jmap\Api;
use App\Jmap\Session;
use Illuminate\Http\Request;

/**
 * The app's API: JMAP (RFC 8620) with Tallport's own types (App\Jmap).
 */
class JmapController extends Controller
{
    public function __construct()
    {
        $this->middleware('auth');
    }

    /**
     * Where JMAP clients look for the session (RFC 8620 2.2).
     */
    public function discover()
    {
        return redirect()->route('jmap.session');
    }

    public function session(Request $request)
    {
        return response()->json(Session::resource($request->user()))->header('Cache-Control', 'no-cache, no-store');
    }

    public function api(Request $request)
    {
        [$status, $data] = (new Api($request->user()))->handle($request->getContent());

        return response()->json($data, $status, $status == 200 ? [] : ['Content-Type' => 'application/problem+json'])
            ->header('Cache-Control', 'no-store');
    }
}
