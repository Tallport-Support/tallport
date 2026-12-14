<?php

namespace App\Http\Controllers;

use App\Misc\BrowserApp;

/**
 * The words the browser's app shows in a language (BrowserApp::words()), as the module it imports
 * (tallport/labels in its import map). Nothing in them is private: no login needed, so a session
 * that ended can't make this the page to return to.
 */
class LabelsController extends Controller
{
    public function show($locale)
    {
        if (!in_array($locale, config('app.locales'), true)) {
            abort(404);
        }
        app()->setLocale($locale);

        return response('export default '.json_encode(BrowserApp::words(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG).";\n", 200, [
            'Content-Type'  => 'text/javascript; charset=utf-8',
            // Its address changes with them (BrowserApp::wordsUrl()).
            'Cache-Control' => 'public, max-age=31536000, immutable',
        ]);
    }
}
