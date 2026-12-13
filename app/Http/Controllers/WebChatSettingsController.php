<?php

namespace App\Http\Controllers;

use App\Mailbox;

/**
 * A mailbox's Website Chat (App\WebChat), drawn in the browser (js/app/mailboxchannels.js) and
 * changed with MailboxWebChat/set.
 */
class WebChatSettingsController extends Controller
{
    public function __construct()
    {
        $this->middleware('auth');
    }

    public function settings($id)
    {
        return view('mailboxes/web_chat', ['mailbox' => Mailbox::findOrFail($id)]);
    }
}
