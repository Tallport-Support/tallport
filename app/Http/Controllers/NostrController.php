<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Mailbox;
use Illuminate\Http\Request;
use App\Nostr\NostrMailbox;

class NostrController extends Controller
{
    /**
     * Mailbox Settings » Nostr (drawn by the browser, js/app/mailboxchannels.js; changed with MailboxNostr/*).
     */
    public function mailboxSettings($id)
    {
        $mailbox = Mailbox::findOrFail($id);
        $this->authorize('update', $mailbox);

        return view('nostr/mailbox_settings', ['mailbox' => $mailbox]);
    }

    /**
     * A customer's Nostr keys (drawn by the browser, js/app/customer.js; changed with NostrKey/set).
     */
    public function customerKeys($id)
    {
        return app(\App\Http\Controllers\CustomersController::class)->profile($id, 'nostr');
    }

    /**
     * NIP-05: /.well-known/nostr.json?name=support
     */
    public function nip05(Request $request)
    {
        $name = strtolower(trim((string) $request->input('name', '')));
        $names = [];
        $relays = [];

        $rows = NostrMailbox::where('enabled', true)
            ->whereNotNull('pubkey')
            ->whereNotNull('nip05')
            ->get();

        foreach ($rows as $cfg) {
            $localPart = strtolower($cfg->getNip05Name());
            if ($localPart === '' || ($name !== '' && $localPart !== $name)) {
                continue;
            }
            $names[$localPart] = $cfg->pubkey;
            if ($cfg->getInboxRelays()) {
                $relays[$cfg->pubkey] = $cfg->getInboxRelays();
            }
        }

        return response()->json(['names' => (object) $names, 'relays' => (object) $relays], 200, [
            'Access-Control-Allow-Origin' => '*',
            'Cache-Control' => 'public, max-age=300',
        ], JSON_UNESCAPED_SLASHES);
    }
}
