<?php

namespace App\Http\Controllers;

use App\Inbox\Sync;
use Illuminate\Http\Request;

/**
 * The browser's local copy of the inbox (public/js/inbox.js), which syncs through the API
 * (App\Jmap): a conversation fetched ahead.
 */
class InboxController extends Controller
{
    public function __construct()
    {
        $this->middleware('auth');
    }

    /**
     * A conversation fetched ahead (public/js/conversations.js): its pane, toolbar and customer
     * as they'd show, rendered without what opening it does (read, viewing, AI requests:
     * Sync::prefetching()).
     */
    public function pane(Request $request, $id)
    {
        $conversation = \App\Conversation::find($id);
        if (!$conversation || $conversation->state == \App\Conversation::STATE_DRAFT || !$request->user()->can('view', $conversation)) {
            abort(404);
        }
        $request->attributes->set('inbox_prefetch', true);
        $folder = $conversation->folder;

        return response()->json([
            'id'      => $conversation->id,
            'version' => Sync::paneVersions([$conversation])[$conversation->id],
            'parts'   => [
                '.conv-pane'            => \Livewire\Livewire::mount('conversation-pane', ['conversation' => $conversation, 'folder' => $folder]),
                '#conv-toolbar'         => \Livewire\Livewire::mount('conversation-toolbar', ['conversation' => $conversation]),
                '#conv-layout-customer' => \Livewire\Livewire::mount('conversation-inspector', ['conversation' => $conversation, 'folder' => $folder]),
            ],
        ])->header('Cache-Control', 'no-store');
    }
}
