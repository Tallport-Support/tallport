<?php

namespace App\Http\Controllers;

use App\Mailbox;
use App\Telegram\Incoming;
use App\Telegram\Telegram;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * A mailbox's Telegram bot: its settings, and the webhook Telegram sends
 * the bot's updates to.
 */
class TelegramController extends Controller
{
    /**
     * Days update IDs are kept to recognise updates Telegram sends again.
     */
    const KEEP_UPDATES_DAYS = 7;

    public function webhook(Request $request, $mailbox_id)
    {
        $mailbox = Mailbox::find($mailbox_id);
        if (!$mailbox || !Telegram::isEnabled($mailbox)) {
            // Nothing to do: Telegram need not send it again.
            return response()->json(['ok' => true]);
        }
        if (!hash_equals(Telegram::webhookSecret($mailbox), (string) $request->header('X-Telegram-Bot-Api-Secret-Token'))) {
            Telegram::log('Webhook request without the right secret from '.$request->ip().' ignored.', $mailbox);

            return response()->json(['ok' => false], 403);
        }
        $update = $request->json()->all();
        if (empty($update['update_id'])) {
            return response()->json(['ok' => true]);
        }

        DB::table('telegram_updates')->where('created_at', '<', now()->subDays(self::KEEP_UPDATES_DAYS))->delete();
        $new = DB::table('telegram_updates')->insertOrIgnore([
            'mailbox_id' => $mailbox->id,
            'update_id'  => (int) $update['update_id'],
            'created_at' => now(),
        ]);
        if (!$new) {
            // Processed already.
            return response()->json(['ok' => true]);
        }

        try {
            Incoming::handle($mailbox, $update);
        } catch (\Throwable $e) {
            // Telegram sends it again later.
            DB::table('telegram_updates')->where('mailbox_id', $mailbox->id)->where('update_id', (int) $update['update_id'])->delete();
            \Helper::logException($e, '[Telegram] Update '.$update['update_id'].' for mailbox '.$mailbox->id.':');
            \App\Misc\ChatLog::failure('telegram', $mailbox->id, 'receive', $e);

            return response()->json(['ok' => false], 500);
        }

        return response()->json(['ok' => true]);
    }

    /**
     * A mailbox's Telegram bot, drawn in the browser (js/app/mailboxchannels.js) and changed with
     * MailboxTelegram/set.
     */
    public function settings($id)
    {
        return view('mailboxes/telegram', ['mailbox' => Mailbox::findOrFail($id)]);
    }
}
