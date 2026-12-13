<?php

namespace App\Http\Controllers;

use App\Mailbox;

/**
 * A mailbox's automatic messages for all its channels (App\AutoReply\ChannelMessages), each a page
 * of its settings: the greeting and the auto reply, drawn in the browser (js/app/mailboxmessages.js)
 * with App\Jmap\Types\AutomaticMessages.
 */
class AutomaticMessagesController extends Controller
{
    public function __construct()
    {
        $this->middleware('auth');
    }

    public function greeting($id)
    {
        $mailbox = Mailbox::findOrFail($id);
        $this->authorize('updateAutoReply', $mailbox);

        return view('mailboxes/greeting', ['mailbox' => $mailbox]);
    }

    public function autoReply($id)
    {
        $mailbox = Mailbox::findOrFail($id);
        $this->authorize('updateAutoReply', $mailbox);

        return view('mailboxes/auto_reply', ['mailbox' => $mailbox]);
    }
}
