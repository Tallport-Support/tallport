<?php

namespace App\Http\Controllers;

use App\ActivityLog;
use App\Misc\BrowserApp;
use App\Misc\Helper;
use App\User;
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
        return view('secure/log', ['log' => BrowserApp::logData(auth()->user(), $request->name ?: ActivityLog::NAME_OUT_EMAILS, $request->query())]);
    }

    /**
     * Upload files and images.
     */
    public function upload(Request $request)
    {
        // 'jpg','gif','png'
        $response = [
            'status' => 'error',
            'msg'    => '', // this is error message
        ];

        $user = auth()->user();

        if (!$user) {
            $response['msg'] = __('Please login to upload file');
        }

        if (!$request->hasFile('file') || !$request->file('file')->isValid() || !$request->file) {
            $response['msg'] = __('Error occurred uploading file');
        }

        if (!$response['msg']) {

            $uploaded_file_path = '';
            try {
                $uploaded_file_path = Helper::uploadFile($request->file);
            } catch (\Exception $e) {
                if ($e->getCode() == \Helper::EXCEPTION_NOT_ALLOWED_FILE_EXTENSION) {
                    $response['msg'] = $e->getMessage();
                }
            }

            if (!$response['msg']) {
                $filename = basename($uploaded_file_path);

                if ($uploaded_file_path) {
                    $response['status'] = 'success';
                    $response['url'] = Helper::uploadedFileUrl($filename);
                } else {
                    $response['msg'] = __('Error occurred uploading file');
                }
            }
        }

        return \Response::json($response);
    }
}
