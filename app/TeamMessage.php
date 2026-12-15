<?php

namespace App;

use Illuminate\Database\Eloquent\Model;

/**
 * A message in a mailbox's team chat: one room per mailbox, for the users who
 * can see the mailbox (App\Jmap\Types\TeamMessages, TeamRooms). Each user's
 * last read message is in team_chat_reads. The text is stored encrypted (the
 * app key); it isn't searched on the server.
 */
class TeamMessage extends Model
{
    const READS_TABLE = 'team_chat_reads';

    /**
     * A mention (@ and a name): dots inside the name, not at its end (a sentence's), and not an email address.
     */
    const MENTION = '/(?<![\w@])@((?>[\p{L}\p{N}_-]+(?:\.[\p{L}\p{N}_-]+)*))(?![@\p{L}\p{N}_-])/u';

    protected $guarded = ['id'];

    protected $casts = [
        'body'      => 'encrypted',
        'pinned_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function mailbox()
    {
        return $this->belongsTo(Mailbox::class);
    }

    public function attachments()
    {
        return $this->hasMany(Attachment::class, 'team_message_id');
    }

    /**
     * The mailbox's room, gone: its messages, their files and who read what.
     */
    public static function deleteForMailbox($mailbox_id)
    {
        $ids = self::where('mailbox_id', $mailbox_id)->pluck('id')->all();
        foreach (array_chunk($ids, \Helper::IN_LIMIT) as $chunk) {
            Attachment::deleteForever(Attachment::whereIn('team_message_id', $chunk)->get());
        }
        self::where('mailbox_id', $mailbox_id)->delete();
        \DB::table(self::READS_TABLE)->where('mailbox_id', $mailbox_id)->delete();
    }

    /**
     * The rooms a user can open: their mailboxes'.
     */
    public static function rooms(User $user)
    {
        return $user->mailboxesCanView(true);
    }

    /**
     * The room Team Chat opens for the user: the one they chose last, else their first mailbox's.
     */
    public static function roomFor(User $user)
    {
        $rooms = self::rooms($user);

        return $rooms->firstWhere('id', $user->team_chat_mailbox_id) ?: $rooms->first();
    }

    /**
     * A room the user opened: Team Chat opens it next time (roomFor()).
     */
    public static function open(User $user, $mailbox_id)
    {
        if ($user->team_chat_mailbox_id != $mailbox_id) {
            User::where('id', $user->id)->update(['team_chat_mailbox_id' => $mailbox_id]);
            $user->team_chat_mailbox_id = $mailbox_id;
        }
    }

    /**
     * Unread messages in all the user's rooms.
     */
    public static function unreadTotal(User $user)
    {
        return array_sum(self::unreadCounts($user, self::rooms($user)->pluck('id')->all()));
    }

    /**
     * The room's members: the users who can see the mailbox, active ones.
     */
    public static function members(Mailbox $mailbox)
    {
        return $mailbox->usersHavingAccess()->filter(function ($user) {
            return $user->status == User::STATUS_ACTIVE && $user->type != User::TYPE_ROBOT;
        })->sortBy('first_name')->values();
    }

    public static function lastReadId($mailbox_id, $user_id)
    {
        return (int) \DB::table(self::READS_TABLE)->where('mailbox_id', $mailbox_id)->where('user_id', $user_id)->value('last_read_id');
    }

    /**
     * Record the user's highest read message, without moving the marker backwards.
     */
    public static function markRead($mailbox_id, $user_id, $through_id = null)
    {
        $last_id = $through_id === null ? (int) self::where('mailbox_id', $mailbox_id)->max('id') : (int) $through_id;
        \DB::table(self::READS_TABLE)->insertOrIgnore(['mailbox_id' => $mailbox_id, 'user_id' => $user_id, 'last_read_id' => $last_id]);
        \DB::table(self::READS_TABLE)->where('mailbox_id', $mailbox_id)->where('user_id', $user_id)
            ->where('last_read_id', '<', $last_id)->update(['last_read_id' => $last_id]);
    }

    /**
     * The room read by the user, through a message (else all of it), with their mentions there.
     */
    public static function readBy(User $user, $mailbox_id, $through_id = null)
    {
        self::markRead($mailbox_id, $user->id, $through_id);
        $mentions = $user->unreadNotifications()->where('type', \App\Notifications\TeamMentionNotification::class)
            ->where('data', 'like', '%"mailbox_id":'.(int) $mailbox_id.',%');
        if ($through_id !== null) {
            $ids = $mentions->get(['id', 'data'])->filter(function ($notification) use ($through_id) {
                return !empty($notification->data['team_message_id']) && $notification->data['team_message_id'] <= $through_id;
            })->pluck('id');
            $marked = $ids->isNotEmpty() ? $user->unreadNotifications()->whereIn('id', $ids)->update(['read_at' => now()]) : 0;
        } else {
            $marked = $mentions->update(['read_at' => now()]);
        }
        if ($marked) {
            $user->clearWebsiteNotificationsCache();
        }
    }

    /**
     * Messages the user hasn't read, by others, per mailbox: [mailbox_id => count].
     */
    public static function unreadCounts(User $user, array $mailbox_ids)
    {
        if (!$mailbox_ids) {
            return [];
        }

        return self::unread($user, $mailbox_ids)
            ->selectRaw('COUNT(*) AS unread, team_messages.mailbox_id')
            ->pluck('unread', 'mailbox_id')
            ->map('intval')
            ->all();
    }

    /**
     * The newest message by others the user hasn't read in each room that has one, in short, as the
     * browser shows it beside the logo (js/app/teamnotice.js): [mailbox_id => id, mailboxId,
     * mailboxName, author, text]. Not of mailboxes whose notifications they muted.
     */
    public static function newestUnread(User $user, array $mailbox_ids)
    {
        // Not as remembered: an event stream runs on after the user mutes one.
        $muted = $user->mailboxesSettings(false)->where('mute', true)->pluck('mailbox_id')->all();
        $mailbox_ids = array_values(array_diff($mailbox_ids, $muted));
        if (!$mailbox_ids) {
            return [];
        }
        $ids = self::unread($user, $mailbox_ids)->selectRaw('MAX(team_messages.id) AS newest')->pluck('newest')->all();

        return self::whereIn('id', $ids)->with(['user', 'mailbox', 'attachments'])->get()->keyBy('mailbox_id')->map(fn ($message) => [
            'id'          => (string) $message->id,
            'mailboxId'   => (string) $message->mailbox_id,
            'mailboxName' => (string) $message->mailbox->name,
            'author'      => $message->user ? (string) ($message->user->first_name ?: $message->user->getFullName()) : '',
            'text'        => \Str::limit(\Str::squish((string) $message->body), 300, '…') ?: $message->attachments->pluck('file_name')->implode(', '),
        ])->all();
    }

    /**
     * The newest of them in all the user's rooms; null when they've read everything.
     */
    public static function newestUnreadOfAll(User $user)
    {
        return collect(self::newestUnread($user, self::rooms($user)->pluck('id')->all()))->sortByDesc(fn ($message) => (int) $message['id'])->first();
    }

    /**
     * Messages by others the user hasn't read, grouped by room.
     */
    private static function unread(User $user, array $mailbox_ids)
    {
        return self::query()
            ->leftJoin(self::READS_TABLE, function ($join) use ($user) {
                $join->on(self::READS_TABLE.'.mailbox_id', '=', 'team_messages.mailbox_id')->where(self::READS_TABLE.'.user_id', $user->id);
            })
            ->whereIn('team_messages.mailbox_id', $mailbox_ids)
            ->where('team_messages.user_id', '!=', $user->id)
            ->whereRaw('team_messages.id > COALESCE('.self::READS_TABLE.'.last_read_id, 0)')
            ->groupBy('team_messages.mailbox_id');
    }

    /**
     * The users a text mentions (@first name, as the composer inserts them), among the members.
     */
    public static function mentioned($body, $members)
    {
        preg_match_all(self::MENTION, (string) $body, $matches);
        $names = array_map('mb_strtolower', $matches[1]);

        return collect($members)->filter(function ($member) use ($names) {
            return in_array(mb_strtolower(self::mentionName($member)), $names);
        })->values();
    }

    /**
     * How a user is mentioned: @ and their first name without spaces (else their email's name).
     */
    public static function mentionName(User $user)
    {
        $name = preg_replace('/[^\p{L}\p{N}._-]+/u', '', (string) $user->first_name);

        return $name !== '' ? $name : strstr((string) $user->email, '@', true);
    }

    /**
     * The text as HTML: escaped, #1234 linking to that conversation when the
     * user may see it, @mentions of members in bold, line breaks kept.
     */
    public static function html($body, Mailbox $mailbox, User $viewer, $members)
    {
        $mention_names = collect($members)->map(fn ($member) => mb_strtolower(self::mentionName($member)))->all();
        preg_match_all('/(?<![\w&])#(\d{1,10})\b/', (string) $body, $numbers);
        $conversations = $numbers[1] ? Conversation::whereIn(Conversation::numberFieldName(), array_unique($numbers[1]))->get()->filter(fn ($conversation) => $viewer->can('view', $conversation))->keyBy('number') : collect();

        $html = preg_replace_callback('/(?<![\w&])#(\d{1,10})\b|'.trim(self::MENTION, '/u').'/u', function ($match) use ($conversations, $mention_names) {
            if (!empty($match[1])) {
                $conversation = $conversations->get($match[1]);

                return $conversation ? '<a href="'.e($conversation->url()).'" title="'.e($conversation->getSubject()).'">#'.$match[1].'</a>' : e($match[0]);
            }
            if (in_array(mb_strtolower($match[2]), $mention_names)) {
                return '<strong class="team-mention">@'.e($match[2]).'</strong>';
            }

            return e($match[0]);
        }, e((string) $body));

        return nl2br($html);
    }
}
