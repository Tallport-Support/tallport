<?php

namespace App\Jmap;

use App\User;

/**
 * Tallport's JMAP session (RFC 8620 2): the core capability with its limits, Tallport's own
 * capability (its types: App\Jmap\Api::METHODS) and one account, the help desk. What a user may
 * see in it is theirs (mailboxes, "only assigned"), as in the app.
 *
 * Files are uploaded to uploadUrl (Blobs); push comes from eventSourceUrl (EventSource). Downloads
 * (downloadUrl) come with the step that adds them.
 */
class Session
{
    const CORE = 'urn:ietf:params:jmap:core';

    /**
     * Tallport's types: Conversation, Folder, Mailbox, User, Presence.
     */
    const TALLPORT = 'https://github.com/Tallport-Support/tallport/jmap';

    const ACCOUNT_ID = 'helpdesk';

    const MAX_CALLS_IN_REQUEST = 64;
    const MAX_OBJECTS_IN_GET = 500;
    const MAX_OBJECTS_IN_SET = 500;
    const MAX_SIZE_REQUEST = 10000000;

    public static function capabilities()
    {
        return [
            self::CORE => [
                'maxSizeUpload'         => Blobs::maxSize(),
                'maxConcurrentUpload'   => 4,
                'maxSizeRequest'        => self::MAX_SIZE_REQUEST,
                'maxConcurrentRequests' => 4,
                'maxCallsInRequest'     => self::MAX_CALLS_IN_REQUEST,
                'maxObjectsInGet'       => self::MAX_OBJECTS_IN_GET,
                'maxObjectsInSet'       => self::MAX_OBJECTS_IN_SET,
                'collationAlgorithms'   => [],
            ],
            // The version running: when it changes (an update), the session's state does, and a
            // browser app loads anew.
            self::TALLPORT => ['version' => (string) config('app.version')],
        ];
    }

    public static function resource(User $user)
    {
        $session = [
            'capabilities' => self::capabilities(),
            'accounts'     => [
                self::ACCOUNT_ID => [
                    'name'                => (string) config('app.name'),
                    'isPersonal'          => false,
                    'isReadOnly'          => false,
                    // Who the user is in it, and what they may do there.
                    'accountCapabilities' => [self::TALLPORT => [
                        'userId'                 => (string) $user->id,
                        'mayDeleteConversations' => $user->can('delete', new \App\Conversation()),
                    ]],
                ],
            ],
            'primaryAccounts' => [self::TALLPORT => self::ACCOUNT_ID],
            'username'        => (string) $user->email,
            'apiUrl'          => route('jmap.api'),
            'uploadUrl'       => self::uploadUrl(),
            'eventSourceUrl'  => self::eventSourceUrl(),
        ];
        $session['state'] = self::stateOf($session);

        return $session;
    }

    /**
     * Each response's sessionState: when it changes, a client fetches the session again.
     */
    public static function state(User $user)
    {
        return self::resource($user)['state'];
    }

    /**
     * Where files are uploaded (RFC 8620 6.1): a template with {accountId}.
     */
    public static function uploadUrl()
    {
        return str_replace('ACCOUNT', '{accountId}', route('jmap.upload', ['accountId' => 'ACCOUNT']));
    }

    /**
     * Where push comes from (RFC 8620 7.3): a template with {types}, {closeafter} and {ping}.
     */
    public static function eventSourceUrl()
    {
        return route('jmap.eventsource').'?types={types}&closeafter={closeafter}&ping={ping}';
    }

    protected static function stateOf(array $session)
    {
        return substr(sha1(json_encode($session)), 0, 16);
    }
}
