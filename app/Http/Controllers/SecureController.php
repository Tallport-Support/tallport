<?php

namespace App\Http\Controllers;

use App\ActivityLog;
use App\Misc\BrowserApp;
use Illuminate\Http\Request;

class SecureController extends Controller
{
    /**
     * Create a new controller instance.
     *
     * @return void
     */
    public function __construct()
    {
        $this->middleware('auth');
    }

    /**
     * Show the application dashboard.
     *
     * @return \Illuminate\Http\Response
     */
    public function dashboard()
    {
        $user = auth()->user();

        // With several mailboxes, the start is All Mailboxes (the dashboard
        // stays at ?dashboard=1).
        if (!request()->has('dashboard') && \App\Misc\AllMailboxes::isAvailable($user)) {
            return redirect()->route('mailboxes.all');
        }

        $mailboxes = $user->mailboxesCanViewWithSettings();

        // Sort by name.
        $mailboxes = \Eventy::filter('dashboard.mailboxes', $mailboxes->sortBy('name'));

        return view('secure/dashboard', ['mailboxes' => $mailboxes]);
    }

    /**
     * A log (secure/log), drawn in the browser (js/app/logs.js) from Log/query: Outgoing Emails
     * when none is named. The AI's and the channels' logs come here too (their routes' names).
     */
    public function logs(Request $request)
    {
        $name = $request->name ?: ActivityLog::NAME_OUT_EMAILS;

        return view('secure/log', ['log_name' => $name, 'log' => BrowserApp::logData(auth()->user(), $name, $request->query())]);
    }
}
