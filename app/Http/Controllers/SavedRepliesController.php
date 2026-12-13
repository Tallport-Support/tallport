<?php

namespace App\Http\Controllers;

use App\Conversation;
use App\Mailbox;
use App\SavedReply;
use Illuminate\Http\Request;

/**
 * Saved replies: Mailbox Settings » Saved Replies (pages drawn in the browser), and the editor's
 * saved replies menu.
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

    public function ajax(Request $request)
    {
        $user = auth()->user();
        $response = ['status' => 'error', 'msg' => ''];

        switch ($request->action) {
            // The text (variables filled in) and copies of the files.
            case 'get':
            case 'template':
                $mailbox = Mailbox::find($request->mailbox_id);
                if (!$mailbox || !in_array($mailbox->id, $user->mailboxesIdsCanView())) {
                    $response['msg'] = __('Not enough permissions');
                    break;
                }
                $saved_reply = $request->action == 'template'
                    ? SavedReply::template($mailbox->id)
                    : SavedReply::find($request->saved_reply_id);
                if (!$saved_reply || !$saved_reply->canUse($user)) {
                    $response['msg'] = $request->action == 'template' ? '' : __('Saved reply not found');
                    break;
                }
                $conversation = $request->conversation_id ? Conversation::find($request->conversation_id) : null;
                if ($conversation && !$user->can('view', $conversation)) {
                    $conversation = null;
                }
                $response['id'] = $saved_reply->id;
                $response['text'] = $saved_reply->render($mailbox, $user, $conversation);
                $response['markdown'] = $saved_reply->renderMarkdown($mailbox, $user, $conversation);
                $response['attachments'] = $saved_reply->copyAttachments();
                $response['status'] = 'success';
                break;

            // The current reply as a new saved reply.
            case 'save_from_reply':
                $mailbox = Mailbox::find($request->mailbox_id);
                if (!$mailbox || !SavedReply::canManage($user, $mailbox)) {
                    $response['msg'] = __('Not enough permissions');
                    break;
                }
                $name = mb_substr(trim((string) $request->name), 0, SavedReply::NAME_MAX_LENGTH);
                if ($name === '') {
                    $response['msg'] = __('Enter a name');
                    break;
                }
                if (SavedReply::where('mailbox_id', $mailbox->id)->where('name', $name)->exists()) {
                    $response['msg'] = __('A saved reply with this name already exists in this mailbox.');
                    break;
                }
                $saved_reply = new SavedReply();
                $saved_reply->mailbox_id = $mailbox->id;
                $saved_reply->user_id = $user->id;
                $saved_reply->name = $name;
                [$text, $saved_reply->text_markdown] = \App\Misc\Markdown::fromInput($request->all(), 'text') ?? ['', null];
                $saved_reply->text = \Helper::stripDangerousTags($text);
                $saved_reply->sort_order = (int) SavedReply::where('mailbox_id', $mailbox->id)->max('sort_order') + 1;
                $saved_reply->save();
                $response['id'] = $saved_reply->id;
                $response['name'] = $saved_reply->name;
                $response['msg_success'] = __('Saved');
                $response['status'] = 'success';
                break;
        }

        if ($response['status'] == 'error' && $response['msg'] === '' && $request->action != 'template') {
            $response['msg'] = __('Unknown error occurred');
        }

        return \Response::json($response);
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
