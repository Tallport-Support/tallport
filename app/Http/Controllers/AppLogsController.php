<?php

namespace App\Http\Controllers;

use App\Misc\BrowserApp;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Rap2hpoutre\LaravelLogViewer\LaravelLogViewer;

/**
 * Manage » Logs » App Logs: the application log files in storage/logs, drawn in the browser
 * (secure/log, Log/query) and downloaded here. Only files listed in that folder can be
 * downloaded (file names arrive encrypted, and are checked against the listing).
 */
class AppLogsController extends Controller
{
    /**
     * Download a log file, or show the log.
     */
    public function index(Request $request)
    {
        if ($request->input('dl')) {
            $viewer = new LaravelLogViewer();

            return response()->download($this->logPath($viewer, $viewer->getFiles(true), $request->input('dl')));
        }

        $name = \App\ActivityLog::NAME_APP_LOGS;

        return view('secure/log', ['log_name' => $name, 'log' => BrowserApp::logData(auth()->user(), $name, $request->query())]);
    }

    /**
     * Full path of a log file from its encrypted name; only files in the log
     * folder's listing.
     */
    protected function logPath(LaravelLogViewer $viewer, array $files, $encrypted_name)
    {
        try {
            $name = Crypt::decrypt($encrypted_name);
        } catch (\Exception $e) {
            abort(404);
        }
        if (!is_string($name) || !in_array($name, $files, true) || basename($name) !== $name) {
            abort(404);
        }

        return $viewer->getStoragePath().'/'.$name;
    }
}
