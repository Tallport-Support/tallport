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
        $api = new Api($request->user());
        [$status, $data] = $api->request($request->getContent());
        if ($status) {
            return response()->json($data, $status, ['Content-Type' => 'application/problem+json'])->header('Cache-Control', 'no-store');
        }
        if (Api::waits($data)) {
            // Spaces before the JSON while the AI works keep the request open: proxies close quiet ones.
            return response()->stream(function () use ($api, $data) {
                echo json_encode($api->run($data, function () {
                    echo ' ';
                    flush();
                })[1]);
            }, 200, ['Content-Type' => 'application/json', 'Cache-Control' => 'no-store', 'X-Accel-Buffering' => 'no']);
        }

        return response()->json($api->run($data)[1])->header('Cache-Control', 'no-store');
    }
}
