<?php

namespace App\Http\Controllers;

use App\Jmap\Api;
use App\Jmap\Blobs;
use App\Jmap\EventSource;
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

    /**
     * Push (RFC 8620 7.3): what happens, as it does, to the browser that keeps this open.
     */
    public function eventSource(Request $request)
    {
        $source = EventSource::fromRequest($request);

        return response()->stream(fn () => $source->run(), 200, EventSource::headers());
    }

    /**
     * A file for a later method call (RFC 8620 6.1): the request's body, its type in Content-Type.
     */
    public function upload(Request $request, $accountId)
    {
        if ($accountId !== Session::ACCOUNT_ID) {
            return response()->json(['type' => 'urn:ietf:params:jmap:error:notFound', 'status' => 404, 'detail' => 'No such account.'], 404, ['Content-Type' => 'application/problem+json']);
        }
        $contents = $request->getContent();
        if (strlen($contents) > Blobs::maxSize()) {
            return response()->json(['type' => 'urn:ietf:params:jmap:error:limit', 'limit' => 'maxSizeUpload', 'status' => 413, 'detail' => 'The file is larger than maxSizeUpload.'], 413, ['Content-Type' => 'application/problem+json']);
        }

        return response()->json(Blobs::store($request->user(), $contents, $request->header('Content-Type') ?: 'application/octet-stream'), 201)->header('Cache-Control', 'no-store');
    }
}
