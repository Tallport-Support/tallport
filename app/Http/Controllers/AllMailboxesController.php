<?php

namespace App\Http\Controllers;

use App\Folder;
use App\Misc\Addresses;
use App\Misc\AllMailboxes;
use Illuminate\Http\Request;

/**
 * All Mailboxes: a folder of every mailbox of the user, as one list.
 */
class AllMailboxesController extends Controller
{
    public function __construct()
    {
        $this->middleware('auth');
    }

    /**
     * A folder of All Mailboxes, and a conversation beside its list (App\Misc\Addresses):
     * /mailbox/all/unassigned[/1042[/58231]], drawn by the browser (js/app/inboxpage.js). An older
     * address (folder IDs) goes to the one it has now.
     */
    public function view(Request $request, $folder_id = null, $number = null, $thread_id = null)
    {
        $user = auth()->user();
        if (!AllMailboxes::isAvailable($user)) {
            return redirect()->route('dashboard', ['dashboard' => 1]);
        }

        $folder = Addresses::findFolder(null, $folder_id ?? Addresses::FOLDER_WORDS[Folder::TYPE_UNASSIGNED], $user);
        if (!$folder) {
            abort(404);
        }
        if ($number) {
            $conversation = Addresses::findConversation(null, $number);
            if (!$conversation || !$user->can('viewCached', $conversation)) {
                abort(404);
            }
            // Not in that folder (any more): its own folder's address, in All Mailboxes still.
            if (!(clone AllMailboxes::query($folder, $user))->where('conversations.id', $conversation->id)->exists()) {
                \App\Misc\Sidebar::select($folder);

                return redirect()->to(Addresses::forConversation($conversation, \App\Misc\Sidebar::conversationFolder($conversation, $user), $thread_id));
            }
        }
        if ($folder_id !== null && $folder_id !== Addresses::folderWord($folder)) {
            return Addresses::moved($request, $folder, $number, $thread_id);
        }

        return view('app', ['mailbox' => AllMailboxes::mailbox(), 'folder' => $folder, 'conversation' => $conversation ?? null]);
    }
}
