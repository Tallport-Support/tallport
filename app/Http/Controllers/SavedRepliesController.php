<?php

namespace App\Http\Controllers;

use App\Mailbox;
use App\SavedReply;

/**
 * Saved replies: Mailbox Settings » Saved Replies (pages drawn in the browser). The editor's saved
 * replies menu uses SavedReply/render and SavedReply/set.
 */
class SavedRepliesController extends Controller
{
    public function __construct()
    {
        $this->middleware('auth');
    }

    /**
     * The list, a saved reply and a new one: drawn in the browser (js/app/savedreplies.js), changed
     * with SavedReply/set and SavedReply/sort (App\Jmap\Types\SavedReplies).
     */
    public function index($id)
    {
        return view('mailboxes/saved_replies', ['mailbox' => $this->manageable($id)]);
    }

    public function edit($id, $saved_reply_id = null)
    {
        $mailbox = $this->manageable($id);
        $saved_reply = $saved_reply_id ? SavedReply::where('mailbox_id', $mailbox->id)->findOrFail($saved_reply_id) : null;

        return view('mailboxes/saved_reply', ['mailbox' => $mailbox, 'saved_reply' => $saved_reply]);
    }

    /**
     * A mailbox whose saved replies the user may manage.
     */
    protected function manageable($id)
    {
        $mailbox = Mailbox::findOrFail($id);
        if (!SavedReply::canManage(auth()->user(), $mailbox)) {
            abort(403);
        }

        return $mailbox;
    }
}
