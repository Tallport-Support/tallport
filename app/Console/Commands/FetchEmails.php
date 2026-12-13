<?php

namespace App\Console\Commands;

use App\Attachment;
use App\Conversation;
use App\Customer;
use App\Email;
use App\Events\ConversationCustomerChanged;
use App\Events\CustomerCreatedConversation;
use App\Events\CustomerReplied;
use App\Events\UserAddedNote;
use App\Events\UserReplied;
use App\Incoming\IncomingMessage;
use App\Jobs\SendEmailReplyError;
use App\Mailbox;
use App\Misc\Mail;
use App\Option;
use App\SendLog;
use App\Subscription;
use App\Thread;
use App\User;
use Illuminate\Console\Command;
//use Webklex\IMAP\Client;

class FetchEmails extends Command
{
    const FWD_AS_CUSTOMER_COMMAND = '@fwd';

    const MAX_SLEEP = 500000;

    /**
     * The name and signature of the console command.
     *
     * --identifier parameter is used to kill fetch-emails command running for too long.
     *
     * @var string
     */
    protected $signature = 'tallport:fetch-emails {--days=3} {--unseen=1} {--debug=0} {--identifier=dummy} {--mailboxes=0}';

    /**
     * The name FreeScout used, still accepted (modules, scripts, older updaters).
     *
     * @var array
     */
    protected $aliases = ['freescout:fetch-emails'];

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Fetch emails from mailboxes addresses';

    /**
     * Current mailbox.
     *
     * Used to process emails sent to multiple mailboxes.
     */
    public $mailbox;

    /**
     * Used to process emails sent to multiple mailboxes.
     */
    public $mailboxes;

    public $extra_import = [];

    /**
     * Whether the message being saved is a bounce: its thread is marked before the
     * new-conversation events, so the auto reply skips it (saveBounceData() adds the rest).
     */
    protected $saving_bounce = false;

    /**
     * Saving a delivery notice (DeliveryReport::DELIVERED): its conversation
     * starts closed, out of the inbox, and nobody is notified.
     *
     * @var bool
     */
    protected $saving_delivery_notice = false;

    /**
     * A delivery report's recipient (App\Incoming\DeliveryReport): its new conversation
     * is about them; the mail server or service that reported it stays the message's sender.
     *
     * @var \App\Incoming\Address|null
     */
    protected $saving_for_recipient = null;

    /**
     * Whether the last processMessage() failed (as opposed to saving the
     * email, or skipping it on purpose): tallport:receive tells the mail
     * server to try again.
     */
    public $last_message_failed = false;

    /**
     * Page size when requesting emails from mail server.
     */
    const PAGE_SIZE = 300;

    /**
     * Create a new command instance.
     *
     * @return void
     */
    public function __construct()
    {
        parent::__construct();
    }

    /**
     * Execute the console command.
     *
     * @return mixed
     */
    public function handle()
    {
        $now = time();
        $successfully = true;
        $debug = $this->option('debug');
        Option::set('fetch_emails_last_run', $now);

        if ($debug) {
            \Config::set('imap.options.debug', true);
        }

        $this->line('['.date('Y-m-d H:i:s').'] Fetching '.($this->option('unseen') ? 'UNREAD' : 'ALL').' emails for the last '.$this->option('days').' days.');

        if (Mailbox::getInProtocols() === Mailbox::$in_protocols) {
            $this->mailboxes = Mailbox::get();
        } else {
            // Get active mailboxes with the default in_protocols
            $this->mailboxes = Mailbox::whereIn('in_protocol', array_keys(Mailbox::$in_protocols))->get();
        }

        // https://github.com/freescout-helpdesk/freescout/issues/2563
        // Add small delay between connections to avoid blocking by mail servers,
        // especially when there many mailboxes.
        // Microseconds: 1 second = 1 000 000 microseconds.
        $sleep = 20000;

        // Fetches specific mailboxes only, in case the corresponding id is greater than zero.
        $mailboxIds = array_filter(
            array_map(
                'intval',
                explode(',', $this->option('mailboxes'))
            ),
            function ($mailboxId) {
                return $mailboxId > 0;
            }
        );

        foreach ($this->mailboxes as $mailbox) {
            if (!$mailbox->isInActive() || !$mailbox->isActive() || $mailbox->isDeliveredByMailServer()) {
                continue;
            }
            if ($mailboxIds !== [] && !in_array($mailbox->id, $mailboxIds, true)) {
                continue;
            }

            $sleep += 20000;
            if ($sleep > self::MAX_SLEEP) {
                $sleep = self::MAX_SLEEP;
            }

            $this->info('['.date('Y-m-d H:i:s').'] Mailbox: '.$mailbox->name);

            $this->mailbox = $mailbox;
            $this->extra_import = [];

            $debug_log = '';
            
            try {
                $debug_log = $this->executeFetch($mailbox, $debug);
            } catch (\Exception $e) {
                // If mail server starts to block the connection
                // (when there are many mailboxes for example),
                // we increase connection sleep time and retry after sleep.
                // https://github.com/freescout-help-desk/freescout/issues/4227
                if (\Str::startsWith($e->getMessage(), 'connection setup failed')) {
                    $sleep += 500000;

                    usleep(self::MAX_SLEEP);
                    
                    try {
                        $debug_log = $this->executeFetch($mailbox, $debug);
                    } catch (\Exception $e) {
                        $successfully = false;
                        $this->logError('Error: '.$e->getMessage().'; File: '.$e->getFile().' ('.$e->getLine().')').')';
                    }
                } else {
                    $successfully = false;

                    // When emails are fetched via POP3 we have to come through all the 
                    // emails and check dates in their headers - it may take some time.
                    // So there can be situations when more than one fetching imports same email.
                    if (!\Str::startsWith($e->getMessage(), 'SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry')
                    ) {
                        $this->logError('Error: '.$e->getMessage().'; File: '.$e->getFile().' ('.$e->getLine().')').')';
                    }
                }
            }

            if ($debug && $debug_log) {
                $this->line($debug_log);
            }

            // Import emails sent to several mailboxes at once.
            if (count($this->extra_import)) {
                $this->line('['.date('Y-m-d H:i:s').'] Importing emails sent to several mailboxes at once: '.count($this->extra_import));
                foreach ($this->extra_import as $i => $extra_import) {
                    $this->line('['.date('Y-m-d H:i:s').'] '.($i+1).') '.$extra_import['message']->getSubject());
                    $this->processMessage($extra_import['message'], $extra_import['message_id'], $extra_import['mailbox'], [], true);
                }
            }

            usleep($sleep);
        }

        if ($successfully && count($this->mailboxes)) {
            Option::set('fetch_emails_last_successful_run', $now);
        }

        // Middleware Terminate handler is not launched for commands,
        // so we need to run processing subscription events manually
        Subscription::processEvents();

        $this->info('['.date('Y-m-d H:i:s').'] Fetching finished');

        $this->extra_import = [];
        $this->mailbox = null;
        $this->mailboxes = [];
    }

    public function executeFetch($mailbox, $debug)
    {
        $debug_log = '';

        if ($debug) {
            ob_start();
        }

        try {
            $this->fetch($mailbox);
        } finally {
            if ($debug) {
                $debug_log = ob_get_contents();
                ob_end_clean();
            }
        }

        return $debug_log;
    }

    public function fetch($mailbox)
    {
        $no_charset = false;

        $client = \MailHelper::getMailboxClient($mailbox, (bool) $this->option('debug'));

        // Connect to the Server.
        try {
            $client->connect();
        } catch (\Exception $e) {
            $error = $e->getMessage();

            // For POP3. Before it used LegacyProtocol.php.
            // Keeping it in case PopProtocol.php also throws such error.
            // https://github.com/freescout-helpdesk/freescout/issues/4060
            if ($error && \Str::startsWith($error, 'Mailbox is empty')) {
                $this->line('['.date('Y-m-d H:i:s').'] Fetched: 0');
                return;
            }

            // Retry one transient TLS handshake failure.
            // https://github.com/freescout-help-desk/freescout/pull/5626
            if ($error
                && \Str::startsWith($error, 'connection failed - stream_socket_client(): SSL operation failed')
                && stripos($error, 'SSL routines::wrong version number') !== false
            ) {
                usleep(self::MAX_SLEEP);
                $client->connect();
            } else {
                throw $e;
            }
        }

        $folders = [];

        // Fetch emails from custom IMAP folders.
        //if ($mailbox->in_protocol == Mailbox::IN_PROTOCOL_IMAP) {
        $imap_folders = $mailbox->getInImapFolders();

        foreach ($imap_folders as $folder_name) {
            $folder = null;
            try {
                $folder = \MailHelper::getImapFolder($client, $folder_name);
            } catch (\Exception $e) {
                // Just log error and continue.
                $this->error('['.date('Y-m-d H:i:s').'] IMAP folder ('.$folder_name.') not found on the mail server: '.$e->getMessage());
            }

            if ($folder) {
                $folders[] = $folder;
            } else {
                $this->line('['.date('Y-m-d H:i:s').'] IMAP folder not found on the mail server: '.$folder_name);
            }
        }
        // try {
        //     //$folders = $client->getFolders();
        // } catch (\Exception $e) {
        //     // Do nothing
        // }

        $unseen = \Eventy::filter('fetch_emails.unseen', $this->option('unseen'), $mailbox);
        if ($unseen != $this->option('unseen')) {
            $this->line('['.date('Y-m-d H:i:s').'] Fetching: '.($unseen ? 'UNREAD' : 'ALL'));
        }

        $page_size = (int)config('app.fetching_bunch_size');
        foreach ($folders as $folder) {
            $this->line('['.date('Y-m-d H:i:s').'] Folder: '.($folder->full_name ?? $folder->name));

            // Requesting emails by bunches allows to fetch large amounts of emails
            // without problems with memory.
            //
            // Compute how many bunches to fetch from a plain IMAP SEARCH count up
            // front, instead of driving the loop off the per-bunch materialized count.
            // That avoids two bugs:
            //  (1) Silent loss of the NEWEST emails (#4624): a single message that fails
            //      to materialize in a batch fetch makes a bunch come back short; the old
            //      `while (count($messages) == $page_size)` then stopped before fetching
            //      the later bunches. With fetch_order='asc' those later bunches hold the
            //      newest emails, so they were dropped silently.
            //  (2) Looping "until an empty page" instead would fetch one page past the
            //      end, and the IMAP layer throws "Array to string conversion" when asked
            //      to fetch an empty UID list.
            // Webklex Query::limit()/forPage() are 1-indexed, so pages start at 1.
            //
            // NOTE: this assumes a stable search set across pages (fetch_unseen=0). With
            // fetch_unseen=1, processMessage() marks messages \Seen mid-loop, shrinking
            // the unseen set between pages and shifting forPage() — a separate,
            // pre-existing drift (#4047), not addressed here.
            try {
                $count_query = $folder->query()->since(now()->subDays($this->option('days')))->leaveUnread();
                if ($unseen) {
                    $count_query->unseen();
                }
                if ($no_charset) {
                    $count_query->setCharset(null);
                }
                $total_messages = $count_query->count();
            } catch (\Exception $e) {
                // If the SEARCH count fails (e.g. charset issues on some servers), fall
                // back to a single bunch so we never silently fetch nothing. The
                // per-bunch charset retry below still recovers the rest on such servers.
                $total_messages = $page_size;
                $this->logError('Folder: '.$folder->name.'; Count error: '.$e->getMessage());
            }
            $total_pages = ($page_size > 0) ? (int) ceil($total_messages / $page_size) : 1;

            for ($page = 1; $page <= $total_pages; $page++) {
                // Get messages.
                $last_error = '';
                $messages = collect([]);

                try {    
                    $messages_query = $folder->query()->since(now()->subDays($this->option('days')))->leaveUnread();
                    if ($unseen) {
                        $messages_query->unseen();
                    }
                    if ($no_charset) {
                        $messages_query->setCharset(null);
                    }
                    $messages_query->limit($page_size, $page);

                    $messages = $this->withFailedMessages($client, $messages_query, $folder, $messages_query->get());

                    $last_error = $client->getLastError();
                } catch (\Exception $e) {
                    $last_error = $e->getMessage().'; File: '.$e->getFile().' ('.$e->getLine().')'.')';
                }

                if ($last_error && stristr($last_error, 'The specified charset is not supported')) {
                    $errors_count = count($client->getErrors());
                    // Solution for MS mailboxes.
                    // https://github.com/freescout-helpdesk/freescout/issues/176
                    $messages_query = $folder->query()->since(now()->subDays($this->option('days')))->leaveUnread()->setCharset(null);
                    if ($unseen) {
                        $messages_query->unseen();
                    }
                    $messages = $this->withFailedMessages($client, $messages_query, $folder, $messages_query->get());

                    $no_charset = true;
                    $last_error = $client->getLastError();
                }

                if ($last_error && !\Str::startsWith($last_error, 'Mailbox is empty')) {
                    // Throw exception for INBOX only
                    if ($folder->name == 'INBOX' && !count($messages)) {
                        throw new \Exception($last_error, 1);
                    } else {
                        $this->error('['.date('Y-m-d H:i:s').'] '.$last_error);
                        $this->logError('Folder: '.$folder->name.'; Error: '.$last_error);
                    }
                }

                $this->line('['.date('Y-m-d H:i:s').'] Fetched: '.count($messages));

                $message_index = 1;

                // We have to sort messages manually, as they can be in non-chronological order
                $messages = $this->sortMessage($messages);
                foreach ($messages as $message_id => $message) {
                    $this->line('['.date('Y-m-d H:i:s').'] '.$message_index.') '.$message->getSubject());
                    $message_index++;

                    $dest_mailbox = \Eventy::filter('fetch_emails.mailbox_to_save_message', $mailbox, $folder);
                    $this->processMessage($message, $message_id, $dest_mailbox, $this->mailboxes);
                }
            }
        }

        $client->disconnect();
    }

    /**
     * With the webklex 6 client: add the messages webklex couldn't make,
     * fetched raw (Tallport reads them).
     */
    protected function withFailedMessages($client, $query, $folder, $messages)
    {
        if (!$client instanceof \App\Incoming\ImapClient || !$query->hasErrors()) {
            return $messages;
        }

        try {
            return $messages->merge(\App\Incoming\FetchedMessage::fetchFailed($query, $folder));
        } catch (\Exception $e) {
            $this->logError('Folder: '.$folder->name.'; Error fetching messages: '.$e->getMessage());

            return $messages;
        }
    }

    public function processMessage($message, $message_id, $mailbox, $mailboxes, $extra = false)
    {
        $this->last_message_failed = false;

        // Everything about the email is read through IncomingMessage; $message
        // stays the library's message (if any) for flags and modules.
        try {
            if ($message instanceof IncomingMessage) {
                $incoming = $message;
                $message = null;
            } elseif ($message instanceof \App\Incoming\FetchedMessage) {
                $incoming = \App\Incoming\Parser::parse($message->rawSource());
            } else {
                $incoming = \App\Incoming\Parser::parse(rtrim($message->getHeader()->raw, "\r\n")."\r\n\r\n".$message->getRawBody());
            }


            // From - $from is the plain text email.
            $from = $incoming->replyTo();

            if (!$from 
                // https://github.com/freescout-helpdesk/freescout/issues/3101
                || !($reply_to = $this->formatEmailList($from))
                || empty($reply_to[0])
                || preg_match('/^.+@unknown$/', $reply_to[0])
            ) {
                $from = $incoming->from();
            }
            // https://github.com/freescout-helpdesk/freescout/issues/2833
            /*else {
                // If this is an auto-responder do not use Reply-To as sender email.
                // https://github.com/freescout-helpdesk/freescout/issues/2826
                $headers = $this->headerToStr($incoming->headers());
                if (\MailHelper::isAutoResponder($headers)) {
                    $from = $incoming->from();
                }
            }*/

            if ($from) {
                // Also sanitizes email address.
                $from = $this->formatEmailList($from);
            }

            if (!$from) {
                $this->logError('From is empty');
                $this->setSeen($message, $mailbox);
                return;
            } else {
                $from = $from[0];
            }

            // Message-ID can be empty.
            // https://stackoverflow.com/questions/8513165/php-imap-do-emails-have-to-have-a-messageid
            if (!$message_id) {
                // Generate artificial Message-ID.
                $message_id = \MailHelper::generateMessageId($from, $incoming->rawBody());
                $this->line('['.date('Y-m-d H:i:s').'] Message-ID is empty, generated artificial Message-ID: '.$message_id);
            }

            $duplicate_message_id = false;

            // Special hack to allow threading into conversations Jira messages.
            // https://github.com/freescout-helpdesk/freescout/issues/2927
            // 
            // Jira does not properly populate Reference / In-Reply-To headers.
            // When Jira sends a reply the In-Reply-To header is set to:
            // JIRA.$\{issue-id}.$\{issue-created-date-millis}@$\{host}
            // 
            // If we see the first message of a ticket we change the Message-ID,
            // so all follow-ups in the ticket are nicely threaded.
            $jira_message_id = preg_replace('/^(JIRA\.\d+\.\d+)\..*(@Atlassian.JIRA)/', '\1\2', $message_id);
            if ($jira_message_id != $message_id) {
                if (!Thread::where('message_id', $jira_message_id)->exists()) {
                    $message_id = $jira_message_id;
                }
            }

            if (!$extra) {
                $duplicate_message_id = Thread::where('message_id', $message_id)->first();
            }

            // Mailbox has been mentioned in Bcc or email originates from within FreeScout.
            if (!$extra && $duplicate_message_id) {

                $recipients = array_merge(
                    $this->formatEmailList($incoming->to()),
                    $this->formatEmailList($incoming->cc())
                );

                // $is_outbound_from_fs is needed to fetch messages sent from one FreeScout mailbox to another.
                // https://github.com/freescout-help-desk/freescout/issues/5368#issuecomment-4309140388
                $is_outbound_from_fs = \MailHelper::isFsMessageId($duplicate_message_id->message_id);

                if ((!in_array(Email::sanitizeEmail($mailbox->email), $recipients) || $is_outbound_from_fs)
                    // Make sure that previous email has been imported into other mailbox.
                    && $duplicate_message_id->conversation
                    && $duplicate_message_id->conversation->mailbox_id != $mailbox->id
                ) {
                    $extra = true;
                    $duplicate_message_id = null;
                }
            }

            // Is this a new email having the same Message-ID.
            // https://github.com/freescout-help-desk/freescout/issues/5591
            $new_email_with_same_message_id = false;
            if (!$extra && $duplicate_message_id) {
                // Compare headers
                if ($duplicate_message_id->headers != $this->headerToStr($incoming->headers())) {
                    $new_email_with_same_message_id = true;
                }
            }

            // Gnerate artificial Message-ID if importing same email into several mailboxes
            // or this is a new email having the same Message-ID.
            if ($extra || $new_email_with_same_message_id) {
                // Generate artificial Message-ID.
                $message_id = \MailHelper::generateMessageId(strstr($message_id, '@') ? $message_id : $from, $mailbox->id.$message_id);

                $this->line('['.date('Y-m-d H:i:s').'] Generated artificial Message-ID: '.$message_id);

                // https://github.com/freescout-help-desk/freescout/issues/5434
                $duplicate_message_id = Thread::where('message_id', $message_id)->first();
            }

            // Check if message already fetched.
            if ($duplicate_message_id) {
                $this->line('['.date('Y-m-d H:i:s').'] Message with such Message-ID has been fetched before: '.$message_id);
                $this->setSeen($message, $mailbox);
                return;
            }

            // Detect prev thread
            $is_reply = false;
            $prev_thread = null;
            $user_id = null;
            $user = null; // for user reply only
            $message_from_customer = true;
            $in_reply_to = trim($incoming->inReplyTo(), '<>');
            $references = $incoming->references();
            $attachments = $incoming->attachments();
            $html_body = '';

            // Is it a bounce message
            $is_bounce = false;

            // Determine previous Message-ID
            $prev_message_ids = array();

            if ($references && !is_array($references)) {
                $references = array_filter(preg_split('/[, <>]/', $references));
            }

            if ($in_reply_to) {
                $prev_message_ids[] = $in_reply_to;
            }
            if ($references) {
                // Find non-empty references
                if (is_array($references)) {
                    foreach ($references as $reference) {
                        if (!empty(trim($reference))) {
                            $prev_message_ids[] = trim($reference);
                        }
                    }
                }
            }

            // Some mail service providers change Message-ID of the outgoing email,
            // so we are passing Message-ID in marker in body.
            // $reply_prefixes = [
            //     \MailHelper::MESSAGE_ID_PREFIX_NOTIFICATION,
            //     \MailHelper::MESSAGE_ID_PREFIX_REPLY_TO_CUSTOMER,
            //     \MailHelper::MESSAGE_ID_PREFIX_AUTO_REPLY,
            // ];

            // Try to get previous message ID from marker in body.
            $html_body = $incoming->htmlBody();
            $marker_message_id = \MailHelper::fetchMessageMarkerValue($html_body);
            if ($marker_message_id) {
                $prev_message_ids[] = $marker_message_id;
            }

            // Bounce detection.
            $bounced_message_id = null;
            if ((bool) $incoming->attachments()) {
                // Detect bounce by attachment.
                // Check all attachments.
                foreach ($attachments as $attachment) {
                    if (!empty(Attachment::$types[$attachment->getType()]) && Attachment::$types[$attachment->getType()] == Attachment::TYPE_MESSAGE
                    ) {
                        if (
                            // Checking the name will lead to mistakes if someone attaches a file with such name.
                            // Dashes are converted to space.
                            //in_array(strtoupper($attachment->getName()), ['RFC822', 'DELIVERY STATUS', 'DELIVERY STATUS NOTIFICATION', 'UNDELIVERED MESSAGE'])
                            preg_match('/delivery-status/', strtolower($attachment->content_type))
                            // 7.3.1 The Message/rfc822 (primary) subtype. A Content-Type of "message/rfc822" indicates that the body contains an encapsulated message, with the syntax of an RFC 822 message
                            //|| $attachment->content_type == 'message/rfc822'
                        ) {
                            $is_bounce = true;

                            $this->line('['.date('Y-m-d H:i:s').'] Bounce detected by attachment content-type: '.$attachment->content_type);

                            // Try to get Message-ID of the original email.
                            if (!$bounced_message_id) {
                                //print_r(\MailHelper::parseHeaders($attachment->getContent()));
                                $bounced_message_id = \MailHelper::getHeader($attachment->getContent(), 'message_id');
                            }
                        }
                    }
                }
            }
            $message_header = $this->headerToStr($incoming->headers());

            // Check Content-Type header.
            if (!$is_bounce && $message_header) {
                if (\MailHelper::detectBounceByHeaders($message_header)) {
                    $is_bounce = true;
                }
            }
            // Check message's From field.
            if (!$is_bounce) {
                if ($incoming->from()) {
                    $original_from = $this->formatEmailList($incoming->from());
                    $original_from = $original_from[0];
                    $is_bounce = preg_match('/^mailer\-daemon@/i', $original_from);
                    if ($is_bounce) {
                        $this->line('['.date('Y-m-d H:i:s').'] Bounce detected by From header: '.$original_from);
                    }
                }
            }
            // Check Return-Path header
            if (!$is_bounce && preg_match("/^Return\-Path: <>/i", $message_header)) {
                $this->line('['.date('Y-m-d H:i:s').'] Bounce detected by Return-Path header.');
                $is_bounce = true;
            }

            if ($is_bounce && !$bounced_message_id) {
                foreach ($attachments as $attachment_msg) {
                    // message/rfc822: 7.3.1 The Message/rfc822 (primary) subtype.
                    // A Content-Type of "message/rfc822" indicates that the body contains an encapsulated message,
                    // with the syntax of an RFC 822 message.
                    // 
                    // text/rfc822-headers: https://github.com/freescout-help-desk/freescout/issues/5583
                    if (in_array($attachment_msg->content_type, ['message/rfc822', 'text/rfc822-headers'])) {
                        $bounced_message_id = \MailHelper::getHeader($attachment_msg->getContent(), 'message_id');
                        if ($bounced_message_id) {
                            break;
                        }
                    }
                }
            }

            // Delivery reports (bounces, delays, complaints, suppression notices, delivery
            // notices): which email they are about, to whom and why. Their files are the
            // original email and its attachments.
            $delivery_report = \App\Incoming\DeliveryReport::read($incoming, $is_bounce);
            $is_delivery_notice = $delivery_report && $delivery_report->kind == \App\Incoming\DeliveryReport::DELIVERED;
            if ($delivery_report) {
                $this->line('['.date('Y-m-d H:i:s').'] Delivery report detected: '.$delivery_report->kind.' for '.implode(', ', $delivery_report->recipients));
                $is_bounce = !$is_delivery_notice;
                if (!$bounced_message_id) {
                    // An auto reply is about the email it replies to.
                    $bounced_message_id = $delivery_report->originalHeaders()['message_id'] ?? ($is_delivery_notice ? $in_reply_to : null);
                }
                $attachments = $delivery_report->attachments($attachments);

                // Recorded already, from the sending service's webhook (or another report): shown once.
                $bounced_reply = $this->findBouncedThread($bounced_message_id);
                if ($bounced_reply && !$delivery_report->recipients) {
                    $delivery_report->recipients = array_map('strtolower', $bounced_reply->getToArray());
                }
                if ($bounced_reply && \App\Misc\DeliveryReports::isRecorded($bounced_reply, $delivery_report->recipients, $delivery_report->kind)) {
                    $this->line('['.date('Y-m-d H:i:s').'] Delivery report recorded already for reply '.$bounced_reply->id.'. Skipping message.');
                    $this->setSeen($message, $mailbox);
                    return;
                }
            }

            // Webklex/php-imap returns object instead of a string.
            $subject = $incoming->subject();

            // Convert subject encoding
            if (preg_match('/=\?[a-z\d-]+\?[BQ]\?.*\?=/i', $subject)) {
                $subject = \Helper::iconvMimeDecode($subject);
            }

            // Add to prev messaged IDs auto-generated Message-IDs.
            foreach ($prev_message_ids as $prev_message_id) {
                $new_prev_message_id = \MailHelper::generateMessageId($prev_message_id, $mailbox->id.$prev_message_id);
                if (!in_array($new_prev_message_id, $prev_message_ids)) {
                    $prev_message_ids[] = $new_prev_message_id;
                }
            }

            $prev_message_ids = array_values(array_unique($prev_message_ids));

            # Try to get the thread traversing the possible prev_message_ids
            foreach ($prev_message_ids as $i => $prev_message_id) {

                $is_reply = false;
                if (!$prev_message_id) {
                    continue;
                }
                // Is it a message from Customer or User replied to the notification
                preg_match('/^'.$this->formatMessageIdPrefix(\MailHelper::MESSAGE_ID_PREFIX_NOTIFICATION)."\-(\d+)\-(\d+)\-([a-z0-9]+)/", $prev_message_id, $m);

                if (!$is_bounce && !empty($m[1]) && !empty($m[2])) {
                    // Reply from User to the notification.
                    $prev_thread_id = '';
                    // Check hash.
                    // https://github.com/freescout-help-desk/freescout/security/advisories/GHSA-6r38-6mcf-2ww3
                    if (!empty($m[1]) && !empty($m[3])) {
                        $message_id_hash = $m[3];
                        if (strlen($message_id_hash) == 16) {
                            if ($message_id_hash == \MailHelper::getMessageIdHash($m[1])) {
                                $prev_thread_id = $m[1];
                            }
                        } else {
                            // No backward compatibility for security reasons.
                            //$prev_thread_id = $m[1];
                        }
                    }

                    if (!$prev_thread_id) {
                        $this->logError('Invalid hash in the Message-ID: '.$prev_message_id);
                        $this->setSeen($message, $mailbox);
                        return;
                    }
                    $prev_thread = Thread::find($m[1]);

                    $user_id = $m[2];
                    $user = User::find($user_id);
                    $message_from_customer = false;
                    $is_reply = true;

                    if (!$user) {
                        $this->logError('User not found: '.$user_id);
                        $this->setSeen($message, $mailbox);
                        return;
                    }
                    // Skip auto-replies sent to the email notification on behalf of a user.
                    // https://github.com/freescout-helpdesk/freescout/issues/4035
                    if (\MailHelper::isAutoResponder($message_header)) {
                        $this->logError('Skipping an auto-reply to the email notification');
                        $this->setSeen($message, $mailbox);
                        return;
                    }
                    $this->line('['.date('Y-m-d H:i:s').'] Message from: User');
                } else {
                    // Message from Customer or User replied to his reply to notification
                    $this->line('['.date('Y-m-d H:i:s').'] Message from: Customer');

                    // Reports aren't replies: they start their own conversation.
                    if (!$is_bounce && !$is_delivery_notice) {
                        
                        $prev_thread_id = '';

                        // Customer replied to the email from user
                        preg_match('/^'.$this->formatMessageIdPrefix(\MailHelper::MESSAGE_ID_PREFIX_REPLY_TO_CUSTOMER)."\-(\d+)\-([a-z0-9]+)@/", $prev_message_id, $m);
                        // Simply checking thread_id from message_id was causing an issue when 
                        // customer was sending a message from FreeScout - the message was 
                        // connected to the wrong conversation.
                        if (!empty($m[1]) && !empty($m[2])) {
                            $message_id_hash = $m[2];
                            if (strlen($message_id_hash) == 16) {
                                if ($message_id_hash == \MailHelper::getMessageIdHash($m[1])) {
                                    $prev_thread_id = $m[1];
                                }
                            } else {
                                // Backward compatibility (deprecated).
                                //$prev_thread_id = $m[1];
                            }
                        }

                        // Customer replied to the auto reply
                        if (!$prev_thread_id) {
                            preg_match('/^'.$this->formatMessageIdPrefix(\MailHelper::MESSAGE_ID_PREFIX_AUTO_REPLY)."\-(\d+)\-([a-z0-9]+)@/", $prev_message_id, $m);
                            if (!empty($m[1]) && !empty($m[2])) {
                                $message_id_hash = $m[2];
                                if (strlen($message_id_hash) == 16) {
                                    if ($message_id_hash == \MailHelper::getMessageIdHash($m[1])) {
                                        $prev_thread_id = $m[1];
                                    }
                                } else {
                                    // Backward compatibility (deprecated).
                                    //$prev_thread_id = $m[1];
                                }
                            }
                        }

                        if ($prev_thread_id) {
                            $prev_thread = Thread::find($prev_thread_id);
                        } else {
                            // Customer replied to his own message
                            $prev_thread = Thread::where('message_id', $prev_message_id)->first();
                            // A reply or auto reply whose Message-ID the sending service replaced
                            // (Amazon SES, Postmark): the ID it gave is in the send log.
                            if (!$prev_thread) {
                                $prev_thread = SendLog::threadForProviderMessageId($prev_message_id);
                            }
                        }
                        // An agent emailing into this thread is saved as their note further below.
                    }
                }

                # If a thread is found, we keep it and check
                if (!empty($prev_thread)) {
                    $is_reply = true;

                    // Reply from customer.
                    //
                    // Make sure that prev_thread belongs to the current mailbox.
                    // Problems may arise when forwarding conversation for example.
                    if ($prev_thread && $message_from_customer) {

                        if ($prev_thread->conversation->mailbox_id != $mailbox->id) {

                            // Try to get thread by artificial message ID.
                            if ($in_reply_to) {

                                // If customer sends an email to multiple mailboxes:
                                // - A conversation is created for each mailbox.
                                // - An agent responds from each mailbox and includes other mailboxes in CC.
                                // - The customer replies to each email.
                                // https://github.com/freescout-help-desk/freescout/issues/5308

                                // Is this a reply to the message with artificial Message-ID.
                                $message_ids = [\MailHelper::generateMessageId($in_reply_to, $mailbox->id.$in_reply_to), $in_reply_to];
                                $prev_thread_tmp = Thread::whereIn('message_id', $message_ids)->whereHas('conversation', function ($q) use ($mailbox) {
                                        $q->where('mailbox_id', $mailbox->id);
                                })->first();

                                if ($prev_thread_tmp) {
                                    $prev_thread = $prev_thread_tmp;
                                } elseif (\MailHelper::isGeneratedMessageId($prev_thread->message_id)) {
                                    // Try to extract the original Message-ID from the mismatched thread's raw headers
                                    // https://github.com/freescout-help-desk/freescout/issues/5308#issuecomment-4218652527
                                    $original_id = trim(\MailHelper::getHeader($prev_thread->headers, 'Message-ID'));
                                    $correct_thread = null;

                                    // Search the current mailbox for BOTH the original ID and this mailbox's generated hash of the original ID
                                    if ($original_id) {
                                        $search_ids = [
                                            $original_id,
                                            \MailHelper::generateMessageId($original_id, $mailbox->id.$original_id),
                                        ];

                                        $correct_thread = Thread::whereIn('message_id', $search_ids)
                                            ->whereHas('conversation', function ($q) use ($mailbox) {
                                                $q->where('mailbox_id', $mailbox->id);
                                            })->first();
                                    }
                                    if ($correct_thread) {
                                        $prev_thread = $correct_thread;
                                    }
                                    if (!$correct_thread) {
                                        $prev_thread = null;
                                    }
                                } else {
                                    // Prev Thread SHOULD BE PRESERVED in the following case:
                                    // - Existing conversation is moved from Mailbox A to Mailbox B.
                                    // - Customer replies to some earlier received reply from an agent.
                                    // - The email is fetched into Mailbox A (as To in in the email points to Mailbox A).
                                    // - The reply creates a new conversation in Mailbox A instead of 
                                    //   being linked to the existing conversation in Mailbox B.
                                    // https://github.com/freescout-help-desk/freescout/issues/5590
                                    //
                                    // Search for LINE_ITEM threads and check if this conversations
                                    // was in Mailbox A at some point (action_data contains prev mailbox IDs).
                                    $prev_mailbox_ids = Thread::where('conversation_id', $prev_thread->conversation_id)
                                        //->where('state', Thread::STATE_PUBLISHED)
                                        ->where('action_type', Thread::ACTION_TYPE_MOVED_FROM_MAILBOX)
                                        ->pluck('action_data')
                                        ->toArray();

                                    if (!in_array($mailbox->id, $prev_mailbox_ids)) {
                                        // Prev Thread has to be reset in the following case:
                                        // - Customer sends an email to Mailbox A and B.
                                        // - Support agent replies in Mailbox A and CCs Mailbox B.
                                        // - Customer replies to this email keeping Mailbox B in copy.
                                        // - Mailbox B fetches customer reply and sees that In-Reply-To is linked to a thread from Mailbox A
                                        //   (as Message-ID of agent email contains -thread_id- in it and thread_id belongs to Mailbox A).
                                        // - FreeScout links this agent's reply to the conversation in Mailbox A instead of creating a new
                                        //   conversation in Mailbox B.
                                        // https://github.com/freescout-help-desk/freescout/issues/5350
                                        $prev_thread = null;
                                    }
                                }

                                if (!$prev_thread) {
                                    $prev_thread = null;
                                    $is_reply = false;
                                }
                            } else {
                                $prev_thread = null;
                                $is_reply = false;
                            }
                        }
                    }

                    // Agent's reply to the email notification.
                    // 
                    // If agent forwards email notification to another mailbox, create
                    // a new conversation instead of adding agent's reply to the existing conversation.
                    // https://github.com/freescout-help-desk/freescout/pull/5517
                    // https://github.com/freescout-help-desk/freescout/issues/4515
                    // 
                    // For user replies to email notifications it's allowed to have prev_thread in
                    // another mailbox as conversation can be moved.
                    // https://github.com/freescout-helpdesk/freescout/issues/3455
                    if ($prev_thread && !$message_from_customer) {
                        if (// Subject looks like FWD:
                            preg_match("/^[[:alpha:]]{1,3}\s*:(.*)/i", trim($subject ?? ''))
                            // And reply sent to another mailbox.
                            && $prev_thread->conversation->mailbox_id != $mailbox->id
                        ) {
                            $prev_thread = null;
                            $is_reply = false;
                            $message_from_customer = true;

                            $this->line('['.date('Y-m-d H:i:s').'] Forwarded email notification detected. Creating a new conversation.');
                            break;
                        }
                    }

                    if (!$prev_thread && $i < (count($prev_message_ids)-1)) {
                        // Try another prev_message_id.
                        continue;
                    } else {
                        break;
                    }
                }
            }

            // Get body
            if (!$html_body) {
                // Get body and do not replace :cid with images base64
                $html_body = $incoming->htmlBody();
            }
            
            $is_html = true;

            if ($html_body) {
                $body = $html_body;
            } else {
                $is_html = false;
                $body = $incoming->textBody() ?? '';
                $body = htmlspecialchars($body);
            }
            $body = \Helper::utf8Encode($body);

            // We have to fetch absolutely all emails, even with empty body.
            // if (!$body) {
            //     $this->logError('Message body is empty');
            //     $this->setSeen($message, $mailbox);
            //     continue;
            // }

            $to = $this->formatEmailList($incoming->to());

            $cc = $this->formatEmailList($incoming->cc());

            // It will always return an empty value as it's Bcc.
            $bcc = $this->formatEmailList($incoming->bcc());

            // If existing user forwarded customer's email to the mailbox
            // we are creating a new conversation as if it was sent by the customer.
            if (// Some mail clients to not add "In-Reply-To" header when forwarding emails.
                // https://github.com/freescout-help-desk/freescout/issues/4348
                //$in_reply_to
                // We should use body here, as entire HTML may contain
                // email looking things.
                //&& ($fwd_body = $html_body ?: $incoming->textBody())
                $body
                //&& preg_match("/^(".implode('|', \MailHelper::$fwd_prefixes)."):(.*)/i", $subject, $m) 
                // F:, FW:, FWD:, WG:, De:
                && preg_match("/^[[:alpha:]]{1,3}\s*:(.*)/i", $subject, $m)
                // It can be just "Fwd:"
                //&& !empty($m[1])
                && !$user_id && !$is_reply && !$prev_thread
                // Only if the email has been sent to one mailbox.
                && count($to) == 1 && count($cc) == 0
                // We need to replace also any potential <style></style> tags.
                && preg_match("/^[\s]*".self::FWD_AS_CUSTOMER_COMMAND."/su", strtolower(trim(\Helper::stripTags($body))))
            ) {
                // Try to get "From:" from body.
                $original_sender = $this->getOriginalSenderFromFwd($body);
                
                if ($original_sender) {
                    // Check if sender is the existing user.
                    $sender_is_user = User::nonDeleted()->where('email', $from)->exists();
                    // Check Alternate emails.
                    // https://github.com/freescout-help-desk/freescout/issues/5047
                    if (!$sender_is_user) {
                        $sender_is_user = User::findByAlternateEmail($from);
                    }
                    
                    if ($sender_is_user) {
                        // Substitute sender.
                        $from = $original_sender;
                        $subject = trim($m[1] ?? $subject);
                        $message_from_customer = true;

                        // Remove @fwd from body.
                        $body = trim(preg_replace("/".self::FWD_AS_CUSTOMER_COMMAND."([\s<]+)/su", '$1', $body));
                    }
                }
            }

            // separateReply() function may distort original HTML if email 
            // is mentioned as <test@example.org> and it will interpret it as a tag.
            // https://github.com/freescout-helpdesk/freescout/issues/4036

            $body = $this->separateReply($body, $is_html, $is_reply, !$message_from_customer, (($message_from_customer && $prev_thread) ? $prev_thread->getMessageId($mailbox) : ''));

            // Create customers
            $emails = array_merge(
                $this->attrToArray($incoming->from()), 
                $this->attrToArray($incoming->replyTo()),
                $this->attrToArray($incoming->to()),
                $this->attrToArray($incoming->cc()),
                // It will always return an empty value as it's Bcc.
                $this->attrToArray($incoming->bcc())
            );
            $this->createCustomers($emails, $mailbox->getEmails());

            $date = $incoming->date();

            if ($date) {
                $app_timezone = config('app.timezone');
                if ($app_timezone) {
                    $date->setTimezone($app_timezone);
                }
            }
            $now = now();
            if (!$date || $date->greaterThan($now)) {
                $date = $now;
            }
            // When the sender sent it (unknown without a Date header); kept apart from when it's received.
            $sent_at = $incoming->date() ? $date : null;

            $data = \Eventy::filter('fetch_emails.data_to_save', [
                'mailbox'     => $mailbox,
                'message_id'  => $message_id,
                'prev_thread' => $prev_thread,
                'from'        => $from,
                'to'          => $to,
                'cc'          => $cc,
                'bcc'         => $bcc,
                'subject'     => $subject,
                'body'        => $body,
                'attachments' => $attachments,
                'message'     => $message,
                'is_bounce'   => $is_bounce,
                'message_from_customer' => $message_from_customer,
                'user'        => $user,
                'date'        => $date,
            ]);

            $new_thread = null;
            if ($message_from_customer) {
                // SAVE CUSTOMER MESSAGE.

                // We should import the message into other mailboxes even if previous thread is set.
                // https://github.com/freescout-helpdesk/freescout/issues/3473
                //if (!$data['prev_thread']) {
                
                // Maybe this email need to be imported also into other mailbox.

                $recipient_emails = array_unique($this->formatEmailList(array_merge(
                    $this->attrToArray($incoming->to()), 
                    $this->attrToArray($incoming->cc()), 
                    // It will always return an empty value as it's Bcc.
                    $this->attrToArray($incoming->bcc())
                )));
                
                // Not from a copy for a mailbox in Bcc ($extra): the mailboxes
                // in To and Cc got theirs from the first import.
                if (!$extra && count($mailboxes) && count($recipient_emails) > 1) {
                    foreach ($mailboxes as $check_mailbox) {
                        if ($check_mailbox->id == $mailbox->id) {
                            continue;
                        }
                        if (!$check_mailbox->isInActive()) {
                            continue;
                        }
                        foreach ($recipient_emails as $recipient_email) {
                            // No need to check mailbox aliases.
                            if (\App\Email::sanitizeEmail($check_mailbox->email) == $recipient_email) {
                                $this->extra_import[] = [
                                    'mailbox'    => $check_mailbox,
                                    'message'    => $message ?: $incoming,
                                    'message_id' => $message_id,
                                ];
                                break;
                            }
                        }
                    }
                }
                //}

                // An agent emailing into a conversation's thread outside the notification
                // flow (e.g. replying to a copy of their own reply) adds a note.
                $note_user = null;
                if ($data['prev_thread'] && !$is_bounce) {
                    $note_user = $this->getUserEmailingIntoConversation($data['from'], $data['prev_thread']->conversation);
                }

                if (\Eventy::filter('fetch_emails.should_save_thread', true, $data) === false) {
                    $this->line('['.date('Y-m-d H:i:s').'] Hook fetch_emails.should_save_thread returned false. Skipping message.');
                    $this->setSeen($message, $mailbox);
                    return;
                } elseif ($note_user) {
                    $new_thread = $this->saveUserNote($data['message_id'], $data['prev_thread'], $note_user, $data['from'], $data['to'], $data['cc'], $data['bcc'], $data['body'], $data['attachments'], ($data['message'] ? $data['message']->getHeader() : $incoming->headers()), $sent_at);
                } else {
                    // SendAutoReply listener will check bounce flag and will not send an auto reply if this is an auto responder.
                    $this->saving_bounce = $message_from_customer && $is_bounce;
                    $this->saving_delivery_notice = $is_delivery_notice;
                    if ($delivery_report) {
                        $recipients = array_filter($delivery_report->recipientAddresses(), fn ($address) => !in_array($address->mail, $mailbox->getEmails()));
                        $this->createCustomers($recipients, []);
                        $this->saving_for_recipient = reset($recipients) ?: null;
                    }
                    $new_thread = $this->saveCustomerThread($mailbox, $data['message_id'], $data['prev_thread'], $data['from'], $data['to'], $data['cc'], $data['bcc'], $data['subject'], $data['body'], $data['attachments'], ($data['message'] ? $data['message']->getHeader() : $incoming->headers()), $sent_at);
                }
            } else {
                // SAVE SUPPORT AGENT MESSAGE.

                // Check if From is the same as user's email.
                // If not we send an email with information to the sender.
                if (!$user->hasEmail($from)) {
                    $this->logError("Sender address {$from} does not match ".$user->getFullName()." user email: ".$user->email.". Add ".$user->email." to user's Alternate Emails in the users's profile to allow the user reply from this address.");
                    $this->setSeen($message, $mailbox);

                    // Send "Unable to process your update email" to user
                    SendEmailReplyError::dispatch($from, $user, $mailbox)->onQueue('emails');

                    return;
                }

                // Save user thread only if there is prev_thread set.
                // https://github.com/freescout-helpdesk/freescout/issues/3455
                if (!$prev_thread) {
                    $this->logError("Support agent's reply to the email notification could not be processed as previous thread could not be determined.");
                    $this->setSeen($message, $mailbox);
                    SendEmailReplyError::dispatch($from, $user, $mailbox, __("The conversation you replied to could not be found."))->onQueue('emails');
                    return;
                }

                // Check user access to the mailbox and conversation.
                if (!$user->can('view', $prev_thread->conversation)) {
                    $this->logError("Support agent (ID: ".$user->id.") has no accesss to the conversation #".$prev_thread->conversation->number." anymore and can not reply to the conversation.");
                    $this->setSeen($message, $mailbox);
                    SendEmailReplyError::dispatch($from, $user, $mailbox, __("You no longer have access to the conversation you replied to. Please contact your administrator."))->onQueue('emails');
                    return;
                }

                if (\Eventy::filter('fetch_emails.should_save_thread', true, $data) !== false) {
                    $new_thread = $this->saveUserThread($data['mailbox'], $data['message_id'], $data['prev_thread'], $data['user'], $data['from'], $data['to'], $data['cc'], $data['bcc'], $data['body'], $data['attachments'], ($data['message'] ? $data['message']->getHeader() : $incoming->headers()), $sent_at);
                } else {
                    $this->line('['.date('Y-m-d H:i:s').'] Hook fetch_emails.should_save_thread returned false. Skipping message.');
                    $this->setSeen($message, $mailbox);
                    return;
                }
            }

            if ($new_thread) {
                $this->setSeen($message, $mailbox);
                $this->line('['.date('Y-m-d H:i:s').'] Thread successfully created: '.$new_thread->id);
                \App\Incoming\RawSources::store($new_thread, $incoming);

                // If it was a bounce message (or a delivery notice), save bounce data.
                if ($message_from_customer && ($is_bounce || $is_delivery_notice)) {
                    $this->saveBounceData($new_thread, $bounced_message_id, $from, $delivery_report);
                }
            } else {
                $this->last_message_failed = true;
                $this->logError('Error occurred processing message');
            }
        } catch (\Exception $e) {
            $this->last_message_failed = true;
            $this->setSeen($message, $mailbox);
            $this->logError(\Helper::formatException($e));
        }
    }

    // Get prefix as regex (for backward compatibility): Tallport's, FreeScout's (FS_), or none.
    public function formatMessageIdPrefix($prefix)
    {
        return str_replace('TP_', '(?:TP_|'.\MailHelper::LEGACY_MESSAGE_ID_PREFIX.')?', $prefix);
    }

    // Try to get "From:" from body.
    public function getOriginalSenderFromFwd($body)
    {
        // https://github.com/freescout-helpdesk/freescout/issues/2672
        $body = preg_replace("/[\"']cid:/", '!', $body);
        // Cut out the command, otherwise it will be recognized as an email.
        $body = preg_replace("/".self::FWD_AS_CUSTOMER_COMMAND."([\s<]+)/isu", '$1', $body);

        // https://github.com/freescout-help-desk/freescout/issues/5480
        // Strip mailto: prefix to avoid false positive match
        $body = preg_replace("/mailto:/i", "", $body);
        // Decode HTML entities so &lt;email&gt; becomes <email>
        $body = html_entity_decode($body, ENT_QUOTES | ENT_HTML5, "UTF-8");
        // Strip \@ prefix used in CSS CJK font names (e.g. \@DengXian) to avoid false positive match
        $body = preg_replace("/\\\@/", "", $body);

        // Looks like email texts may appear in attributes:
        // https://github.com/freescout-helpdesk/freescout/issues/276
        // - :test@example.org
        // - <test@example.org>
        // - &lt;test@example.org&gt;
        preg_match("/[\"'<:;]([^\"'<:;!@\s]+@[^\"'>:&@\s]+)[\"'>:&]/", $body, $b);

        $email = $b[1] ?? '';
        // https://github.com/freescout-helpdesk/freescout/issues/2517
        $email = preg_replace("#.*&lt(.*)&gt.*#", "$1", $email);

        return Email::sanitizeEmail($email);
    }

    /**
     * The sent reply (or auto reply) a bounce is about, by its Message-ID, or null.
     */
    public function findBouncedThread($bounced_message_id)
    {
        return \App\Misc\DeliveryReports::sentThread($bounced_message_id);
    }

    public function saveBounceData($new_thread, $bounced_message_id, $from, $delivery_report = null)
    {
        // Try to find bounced thread by Message-ID.
        $bounced_thread = $this->findBouncedThread($bounced_message_id);

        $status_data = [
            'is_bounce' => !$delivery_report || $delivery_report->kind != \App\Incoming\DeliveryReport::DELIVERED,
        ];
        if ($bounced_thread) {
            $status_data['bounce_for_thread'] = $bounced_thread->id;
            $status_data['bounce_for_conversation'] = $bounced_thread->conversation_id;
        }
        if ($delivery_report) {
            $status_data['delivery_report'] = $delivery_report->toArray();
            $status_data['status_code'] = $delivery_report->status;
            $status_data['diagnostic_code'] = $status_data['delivery_report']['diagnostic'];
        }

        $new_thread->updateSendStatusData($status_data);
        $new_thread->save();

        // The addresses emails couldn't reach.
        if ($delivery_report) {
            \App\Misc\DeliveryReports::flag($status_data['delivery_report'], $new_thread);
        }

        // Update status of the original message and create log records.
        if ($bounced_thread) {
            \App\Misc\DeliveryReports::markReply(
                $bounced_thread,
                $delivery_report ? $status_data['delivery_report'] : ['kind' => \App\Incoming\DeliveryReport::BOUNCE, 'recipients' => [$from]],
                SendLog::MAIL_TYPE_EMAIL_TO_CUSTOMER,
                $new_thread
            );
        }
    }

    public function logError($message)
    {
        $this->error('['.date('Y-m-d H:i:s').'] '.$message);

        $mailbox_name = '';
        if ($this->mailbox) {
            $mailbox_name = $this->mailbox->name;
        }

        try {
            activity()
                ->withProperties([
                    'error'   => $message,
                    'mailbox' => $mailbox_name,
                ])
                ->useLog(\App\ActivityLog::NAME_EMAILS_FETCHING)
                ->log(\App\ActivityLog::DESCRIPTION_EMAILS_FETCHING_ERROR);
        } catch (\Exception $e) {
            // Do nothing
        }
    }

    /**
     * Save email from customer as thread.
     * $sent_at: its Date header, or null; it's received now.
     */
    public function saveCustomerThread($mailbox, $message_id, $prev_thread, $from, $to, $cc, $bcc, $subject, $body, $attachments, $headers, $sent_at = null)
    {
        // Find conversation.
        $new = false;
        $conversation = null;
        $prev_customer_id = null;
        // The app's clock, as the date sent's (a test's frozen time too).
        $now = now()->format('Y-m-d H:i:s');
        $conv_cc = $cc;
        //$prev_conv_cc = $conv_cc;

        // Customers are created before with email and name
        $customer = Customer::create($from);
        // A delivery report's new conversation is about its recipient.
        $conversation_customer = $customer;
        $conversation_customer_email = $from;
        if ($this->saving_for_recipient && !$prev_thread && ($recipient_customer = Customer::create($this->saving_for_recipient->mail))) {
            $conversation_customer = $recipient_customer;
            $conversation_customer_email = $this->saving_for_recipient->mail;
        }
        $this->saving_for_recipient = null;
        if ($prev_thread) {
            $conversation = $prev_thread->conversation;

            // If reply came from another customer: change customer, add original as CC.
            // If FreeScout will not change the customer, the reply will be shown 
            // as coming from the original customer (not the real sender) and cause confusion.
            // Below after events are fired we roll customer back.
            if ($conversation->customer_id != $customer->id) {
                $prev_customer_id = $conversation->customer_id;
                $prev_customer_email = $conversation->customer_email;

                // Do not add to CC emails from the original's BCC
                if (!in_array($conversation->customer_email, $conversation->getBccArray())) {
                    $conv_cc[] = $conversation->customer_email;
                }
                $conversation->customer_id = $customer->id;
            }
        } else {
            // Create conversation
            $new = true;

            $conversation = new Conversation();
            $conversation->type = Conversation::TYPE_EMAIL;
            $conversation->state = Conversation::STATE_PUBLISHED;
            $conversation->subject = $subject;
            $conversation->setPreview($body);
            $conversation->mailbox_id = $mailbox->id;
            $conversation->customer_id = $conversation_customer->id;
            $conversation->created_by_customer_id = $customer->id;
            $conversation->source_via = Conversation::PERSON_CUSTOMER;
            $conversation->source_type = Conversation::SOURCE_TYPE_EMAIL;
            $conversation->created_at = $now;
        }

        $prev_has_attachments = $conversation->has_attachments;
        // Update has_attachments only if email has attachments AND conversation hasn't has_attachments already set
        // Prevent to set has_attachments value back to 0 if the new reply doesn't have any attachment
        if (!$conversation->has_attachments && count($attachments)) {
            // Later we will check which attachments are embedded.
            $conversation->has_attachments = true;
        }

        // Save extra recipients to CC, but do not add the mailbox itself as a CC.
        $conversation->setCc(array_merge($conv_cc, array_diff($to, $mailbox->getEmails())));
        // BCC should keep BCC of the first email,
        // so we change BCC only if it contains emails.
        if ($bcc) {
            $conversation->setBcc($bcc);
        }
        $conversation->customer_email = $conversation_customer_email;
        // Reply from customer makes conversation active.
        // If conversation is marked as Spam the status does not change.
        // https://github.com/freescout-help-desk/freescout/issues/5005
        if ($this->saving_delivery_notice) {
            $conversation->status = Conversation::STATUS_CLOSED;
        } elseif (!$conversation->isActive() && !$conversation->isSpam()) {
            $conversation->status = \Eventy::filter('conversation.status_changing', Conversation::STATUS_ACTIVE, $conversation);
        }

        $conversation->setLastReplyAt($now, Conversation::PERSON_CUSTOMER);
        $conversation->last_sent_at = $sent_at ?: $now;
        $conversation->last_reply_from = Conversation::PERSON_CUSTOMER;
        // Reply from customer to deleted conversation should undelete it.
        if ($conversation->state == Conversation::STATE_DELETED) {
            $conversation->state = Conversation::STATE_PUBLISHED;
        }
        // Set folder id
        $conversation->updateFolder();
        $conversation->save();

        // Thread
        $thread = new Thread();
        $thread->conversation_id = $conversation->id;
        $thread->user_id = $conversation->user_id;
        $thread->type = Thread::TYPE_CUSTOMER;
        $thread->status = $conversation->status;
        $thread->state = Thread::STATE_PUBLISHED;
        $thread->message_id = $message_id;
        $thread->headers = $this->headerToStr($headers);
        $thread->body = $body;
        $thread->from = $from;
        $thread->setTo($to);
        $thread->setCc($cc);
        $thread->setBcc($bcc);
        $thread->source_via = Thread::PERSON_CUSTOMER;
        $thread->source_type = Thread::SOURCE_TYPE_EMAIL;
        $thread->customer_id = $customer->id;
        $thread->created_by_customer_id = $customer->id;
        $thread->created_at = $now;
        $thread->updated_at = $now;
        $thread->sent_at = $sent_at;
        if ($new) {
            $thread->first = true;
        }
        if ($this->saving_bounce) {
            $thread->updateSendStatusData(['is_bounce' => true]);
            $this->saving_bounce = false;
        }
        try {
            $thread->save();
        } catch (\Exception $e) {
            // Could not save thread.
            // https://github.com/freescout-helpdesk/freescout/issues/3186
            if ($new) {
                $conversation->deleteForever();
            }
            throw $e;
        }

        $body_changed = false;
        $saved_attachments = $this->saveAttachments($attachments, $thread->id);
        if ($saved_attachments) {

            // After attachments saved to the disk we can replace cids in body (for PLAIN and HTML body)
            $thread->body = $this->replaceCidsWithAttachmentUrls($thread->body, $saved_attachments, $conversation, $prev_has_attachments);
            $body_changed = true;
            
            foreach ($saved_attachments as $saved_attachment) {
                if (!$saved_attachment['attachment']->embedded) {
                    $thread->has_attachments = true;
                    break;
                }
            }
        }

        $new_body = $this->replaceBase64Images($thread);
        if ($new_body != $thread->body) {
            $thread->body = $new_body;
            $body_changed = true;
        }

        if ($body_changed) {
            $thread->save();
        }

        // Update conversation here if needed.
        if ($new) {
            $conversation = \Eventy::filter('conversation.created_by_customer', $conversation, $thread, $customer);
        } else {
            $conversation = \Eventy::filter('conversation.customer_replied', $conversation, $thread, $customer);
        }
        // save() will check if something in the model has changed. If it hasn't it won't run a db query.
        $conversation->save();

        // Update folders counters
        $conversation->mailbox->updateFoldersCounters();

        // A delivery notice is a conversation of its own, closed: read too, for everyone.
        if ($this->saving_delivery_notice) {
            foreach ($conversation->mailbox->usersHavingAccess() as $reader) {
                \App\ConversationRead::markRead([$conversation->id], $reader);
            }
        }

        // A delivery notice notifies nobody and gets no auto reply (the events' listeners).
        $quiet = $this->saving_delivery_notice;
        $this->saving_delivery_notice = false;
        if ($new) {
            if (!$quiet) {
                event(new CustomerCreatedConversation($conversation, $thread));
            }
            \Eventy::action('conversation.created_by_customer', $conversation, $thread, $customer);
        } else {
            if (!$quiet) {
                event(new CustomerReplied($conversation, $thread));
            }
            \Eventy::action('conversation.customer_replied', $conversation, $thread, $customer);
        }

        // Conversation customer changed
        if ($prev_customer_id) {
            event(new ConversationCustomerChanged($conversation, $prev_customer_id, $prev_customer_email, null, $customer));
        }

        // Returning original customer is disabled for better security:
        // https://github.com/freescout-help-desk/freescout/security/advisories/GHSA-j49f-9g94-3wh4
        // 
        // Return original customer back.
        /*if ($prev_customer_id) {
            $conversation->customer_id = $prev_customer_id;
            $conversation->customer_email = $prev_customer_email;
            $conversation->setCc(array_merge($prev_conv_cc, array_diff($to, $mailbox->getEmails())));
            $conversation->save();
        }*/

        return $thread;
    }

    /**
     * Save email reply from user as thread.
     * $sent_at: its Date header, or null; it's received now.
     */
    public function saveUserThread($mailbox, $message_id, $prev_thread, $user, $from, $to, $cc, $bcc, $body, $attachments, $headers, $sent_at = null)
    {
        $conversation = null;
        $now = date('Y-m-d H:i:s');
        $user_id = $user->id;

        $conversation = $prev_thread->conversation;
        // Determine assignee.
        switch ($mailbox->ticket_assignee) {
            case Mailbox::TICKET_ASSIGNEE_ANYONE:
                $conversation->user_id = null;
                break;
            case Mailbox::TICKET_ASSIGNEE_REPLYING_UNASSIGNED:
                if (!$conversation->user_id) {
                    $conversation->user_id = $user_id;
                }
                break;
            case Mailbox::TICKET_ASSIGNEE_REPLYING:
                $conversation->user_id = $user_id;
                break;
            case Mailbox::TICKET_ASSIGNEE_KEEP_CURRENT:
                // Do nothing.
                break;
        }

        $prev_has_attachments = $conversation->has_attachments;
        if (!$conversation->has_attachments && count($attachments)) {
            // Later we will check which attachments are embedded.
            $conversation->has_attachments = true;
        }

        // Save extra recipients to CC
        $conv_cc = $conversation->getCcArray();
        $conversation->setCc(array_merge($cc, $to));
        $conversation->setBcc($bcc);

        // The replying user's status after a reply (users/preferences).
        $prev_status = $conversation->status;
        $new_status = $user->replyStatus();
        if ($new_status != $prev_status) {
            $conversation->setStatus($new_status, $user, $update_folder = false);
            \Eventy::action('conversation.status_changed', $conversation, $user, true, $prev_status);
        }
        $conversation->last_reply_at = $now;
        $conversation->last_sent_at = $sent_at ?: $now;
        $conversation->last_reply_from = Conversation::PERSON_USER;
        $conversation->user_updated_at = $now;
        // Set folder id
        $conversation->updateFolder();
        $conversation->save();

        // Update folders counters
        $conversation->mailbox->updateFoldersCounters();

        // Set CC for the thread to send user reply to CCed emails also.
        if ($conv_cc) {
            $cc = array_merge($cc, $conv_cc);
        }

        // Thread
        $thread = new Thread();
        $thread->conversation_id = $conversation->id;
        $thread->user_id = $conversation->user_id;
        $thread->type = Thread::TYPE_MESSAGE;
        $thread->status = $conversation->status;
        $thread->state = Thread::STATE_PUBLISHED;
        $thread->message_id = $message_id;
        $thread->headers = $this->headerToStr($headers);
        $thread->body = $body;
        $thread->from = $from;
        // To must be customer's email
        $thread->setTo([$conversation->customer_email]);
        $thread->setCc($cc);
        $thread->setBcc($bcc);
        $thread->source_via = Thread::PERSON_USER;
        $thread->source_type = Thread::SOURCE_TYPE_EMAIL;
        $thread->customer_id = $conversation->customer_id;
        $thread->created_by_user_id = $user_id;
        $thread->created_at = $now;
        $thread->updated_at = $now;
        $thread->sent_at = $sent_at;
        $thread->save();

        $body_changed = false;
        $saved_attachments = $this->saveAttachments($attachments, $thread->id);
        if ($saved_attachments) {
            // After attachments saved to the disk we can replace cids in body (for PLAIN and HTML body)
            $thread->body = $this->replaceCidsWithAttachmentUrls($thread->body, $saved_attachments, $conversation, $prev_has_attachments);
            $body_changed = true;

            foreach ($saved_attachments as $saved_attachment) {
                if (!$saved_attachment['attachment']->embedded) {
                    $thread->has_attachments = true;
                    break;
                }
            }
        }

        $new_body = $this->replaceBase64Images($thread);
        if ($new_body != $thread->body) {
            $thread->body = $new_body;
            $body_changed = true;
        }

        if ($body_changed) {
            $thread->save();
        }

        event(new UserReplied($conversation, $thread));
        \Eventy::action('conversation.user_replied', $conversation, $thread);

        return $thread;
    }

    /**
     * Active user who sent an email into a conversation they can view, unless
     * they are that conversation's customer.
     */
    public function getUserEmailingIntoConversation($from, $conversation)
    {
        if (!$from || !$conversation) {
            return null;
        }

        $user = User::nonDeleted()->where('email', $from)->first() ?: User::findByAlternateEmail($from);
        if (!$user || $user->status != User::STATUS_ACTIVE || !$user->can('view', $conversation)) {
            return null;
        }

        $customer = Customer::getByEmail($from);
        if ($customer && $customer->id == $conversation->customer_id) {
            return null;
        }

        return $user;
    }

    /**
     * Save an email from a user as their note in the conversation.
     * Nothing is sent to the customer.
     * $sent_at: its Date header, or null; it's received now.
     */
    public function saveUserNote($message_id, $prev_thread, $user, $from, $to, $cc, $bcc, $body, $attachments, $headers, $sent_at = null)
    {
        $now = date('Y-m-d H:i:s');

        $conversation = $prev_thread->conversation;

        $prev_has_attachments = $conversation->has_attachments;
        if (!$conversation->has_attachments && count($attachments)) {
            $conversation->has_attachments = true;
            $conversation->save();
        }

        $thread = new Thread();
        $thread->conversation_id = $conversation->id;
        $thread->user_id = $conversation->user_id;
        $thread->type = Thread::TYPE_NOTE;
        $thread->status = $conversation->status;
        $thread->state = Thread::STATE_PUBLISHED;
        $thread->message_id = $message_id;
        $thread->headers = $this->headerToStr($headers);
        $thread->body = $body;
        $thread->from = $from;
        $thread->setTo($to);
        $thread->setCc($cc);
        $thread->setBcc($bcc);
        $thread->source_via = Thread::PERSON_USER;
        $thread->source_type = Thread::SOURCE_TYPE_EMAIL;
        $thread->customer_id = $conversation->customer_id;
        $thread->created_by_user_id = $user->id;
        $thread->created_at = $now;
        $thread->updated_at = $now;
        $thread->sent_at = $sent_at;
        $thread->save();

        $body_changed = false;
        $saved_attachments = $this->saveAttachments($attachments, $thread->id);
        if ($saved_attachments) {
            $thread->body = $this->replaceCidsWithAttachmentUrls($thread->body, $saved_attachments, $conversation, $prev_has_attachments);
            $body_changed = true;

            foreach ($saved_attachments as $saved_attachment) {
                if (!$saved_attachment['attachment']->embedded) {
                    $thread->has_attachments = true;
                    break;
                }
            }
        }

        $new_body = $this->replaceBase64Images($thread);
        if ($new_body != $thread->body) {
            $thread->body = $new_body;
            $body_changed = true;
        }

        if ($body_changed) {
            $thread->save();
        }

        event(new UserAddedNote($conversation, $thread));
        \Eventy::action('conversation.note_added', $conversation, $thread);

        return $thread;
    }

    /**
     * Save attachments from email.
     *
     * @param array $attachments
     * @param int   $thread_id
     *
     * @return bool
     */
    public function saveAttachments($email_attachments, $thread_id)
    {
        $created_attachments = [];
        foreach ($email_attachments as $email_attachment) {
            $created_attachment = Attachment::create(
                $this->processAttachmentName($email_attachment->getName()),
                $email_attachment->getMimeType(),
                Attachment::typeNameToInt($email_attachment->getType()),
                $email_attachment->getContent(),
                $uploaded_file = '',
                $embedded = false,
                $thread_id
            );
            if ($created_attachment) {
                $created_attachments[] = [
                    'imap_attachment' => $email_attachment,
                    'attachment'      => $created_attachment,
                ];
            }
        }

        return $created_attachments;
    }

    public function processAttachmentName($name)
    {
        // Fix for Webklex/laravel-imap.
        // https://github.com/freescout-helpdesk/freescout/issues/2782
        if (\Str::startsWith($name, '=?')) {
            $name_decoded = \MailHelper::imapUtf8($name);

            if ($name_decoded) {
                return $name_decoded;
            }
        }

        return $name;
    }

    /**
     * Separate reply in the body.
     *
     * @param string $body
     *
     * @return string
     */
    public function separateReply($body, $is_html, $is_reply, $user_reply_to_notification = false, $prev_message_id = '')
    {
        $cmp_reply_length_desc = function ($a, $b) {
            if (mb_strlen($a) == mb_strlen($b)) {
                return 0;
            }

            return (mb_strlen($a) < mb_strlen($b)) ? -1 : 1;
        };

        $result = '';

        // Can fix broken HTML, remove sensitive parts and etc.
        $body = \Eventy::filter('fetch_emails.separate_reply.preprocess_body', $body ?? '');

        if ($is_html) {
            // Extract body content from HTML
            
            // Proton has it's own unique way of placing replies:
            // https://github.com/freescout-help-desk/freescout/issues/4537#issuecomment-2629836738
            if ($is_reply
                && ($protonmail_quote_pos = mb_strpos($body, '<div class="protonmail_quote">'))
                && ($html_pos = mb_strpos($body, '<html'))
                && $protonmail_quote_pos < $html_pos
            ) {
                $body = mb_substr($body, 0, $protonmail_quote_pos);
            }

            // Split by <html>
            $htmls = [];
            preg_match_all("/<html[^>]*>(.*?)<\/html>/is", $body, $htmls);

            // Some clients (e.g. Yahoo Android) top-post the customer's new reply as plain
            // HTML fragments before the first <html> block, which wraps only the quoted
            // prior message. Here we prepend that pre-<html> content so it enters $result and the
            // reply-separator logic can extract it correctly.
            // https://github.com/freescout-help-desk/freescout/issues/5409
            if (!empty($htmls[0])) {
                $first_html_pos = mb_strpos($body, '<html');
                if ($first_html_pos > 0) {
                    $pre_html = mb_substr($body, 0, $first_html_pos);
                    if (trim(strip_tags($pre_html))) {
                        $result .= $pre_html;
                    }
                }
            }

            if (empty($htmls[0])) {
                $htmls[0] = [$body];
            }
            foreach ($htmls[0] as $html) {
                // One body.
                $dom = new \DOMDocument();
                libxml_use_internal_errors(true);
                //$dom->loadHTML(mb_convert_encoding($html, 'HTML-ENTITIES', 'UTF-8'));
                //$dom->loadHTML(\Helper::mbConvertEncodingHtmlEntities($html));
                // LIBXML_PARSEHUGE - https://github.com/freescout-help-desk/freescout/issues/5304
                $dom->loadHTML(\Symfony\Polyfill\Mbstring\Mbstring::mb_convert_encoding($html, 'HTML-ENTITIES', 'UTF-8') ?: $html, LIBXML_PARSEHUGE);
                libxml_use_internal_errors(false);
                $bodies = $dom->getElementsByTagName('body');
                if ($bodies->length == 1) {
                    $body_el = $bodies->item(0);
                    $html = $dom->saveHTML($body_el);
                }
                preg_match("/<body[^>]*>(.*?)<\/body>/is", $html, $matches);
                if (count($matches)) {
                    $result .= $matches[1];
                }
            }
            if (!$result) {
                $result = $body;
            }
        } else {
            $result = nl2br($body ?? '');
        }

        // Not a reply to anything Tallport sent, but quoting an email from this mailbox
        // (another system sent it from the mailbox's address: a reply all the same).
        $quotes_mailbox = !$is_reply && $this->mailbox && !$user_reply_to_notification;

        // This is reply, we need to separate reply text from old text
        if ($is_reply || $quotes_mailbox) {
            // Check all separators and choose the shortest reply
            $reply_bodies = [];

            $reply_separators = Mail::$alternative_reply_separators;

            if (!empty($this->mailbox->before_reply)) {
                $reply_separators[] = $this->mailbox->before_reply;
            }

            // If user replied to the email notification use only predefined reply separator.
            // https://github.com/freescout-helpdesk/freescout/issues/3580
            if ($user_reply_to_notification && strstr($result, \MailHelper::REPLY_SEPARATOR_NOTIFICATION)) {
                $reply_separators = [\MailHelper::REPLY_SEPARATOR_NOTIFICATION];
            }

            // Try to separate customer reply using hashed reply separator.
            // No other reply separators are used in this case.
            // In this case some extra text may appear below customer's reply:
            //     On Thu, Jan 4, 2024 at 8:41 AM John Doe | Demo <test@example.org> wrote:
            if (config('app.alternative_reply_separation')) {
                if (!$user_reply_to_notification && $prev_message_id) {
                    $hashed_reply_separator = \MailHelper::getHashedReplySeparator($prev_message_id);
                    if (strstr($result, $hashed_reply_separator)) {
                        $reply_separators = [$hashed_reply_separator];
                    }
                }
            }

            foreach ($reply_separators as $reply_separator) {
                if (\Str::startsWith($reply_separator, 'regex:')) {
                    $regex = preg_replace("/^regex:/", '', $reply_separator);
                    $parts = preg_split($regex, $result);
                    // A separator PCRE can't run (backtracking, the body's encoding) is skipped: the email is still saved.
                    if ($parts === false) {
                        continue;
                    }
                } else {
                    $parts = explode($reply_separator, $result);
                }
                if (count($parts) > 1 && $quotes_mailbox && !self::quotesAddress($parts, $this->mailbox->getEmails())) {
                    continue;
                }
                if (count($parts) > 1) {
                    // When replying to an email notification Outlook places its reply header
                    // (<hr> + div#divRplyFwdMsg containing From/Sent/To/Subject) above the
                    // quoted notification, i.e. above the separator, so it has to be removed
                    // from the extracted reply separately.
                    // https://github.com/freescout-help-desk/freescout/issues/5545
                    if ($user_reply_to_notification) {
                        $parts[0] = preg_replace('/<hr[^>]*>\s*<div[^>]+id="(?:x_)?divRplyFwdMsg".*$/is', '', $parts[0]) ?: $parts[0];
                    }
                    // Check if part contains any real text.
                    $text = \Helper::htmlToText($parts[0]);
                    $text = trim($text);
                    $text = preg_replace('/^\s+/mu', '', $text);

                    if ($text) {
                        $reply_bodies[] = $parts[0];
                    }
                }
            }
            if (count($reply_bodies)) {
                usort($reply_bodies, $cmp_reply_length_desc);

                // The blank lines left above the quote that was cut off.
                return preg_replace('/(?:\s|&nbsp;|<br\s*\/?>)+$/iu', '', $reply_bodies[0]) ?? $reply_bodies[0];
            }
        }

        return $result;
    }

    /**
     * Whether the quote after a separator is of an email from one of these addresses: its
     * attribution ("On … <support@…> wrote:", "Le … a écrit :") names one, just before the
     * separator (Apple Mail) or at the start of the quote (Gmail, Outlook).
     */
    public static function quotesAddress(array $parts, array $addresses)
    {
        $before = mb_substr(\Helper::htmlToText($parts[0]), -400);
        $after = mb_substr(\Helper::htmlToText($parts[1]), 0, 600);
        foreach (array_filter($addresses) as $address) {
            if (mb_stripos($before, $address) !== false || mb_stripos($after, $address) !== false) {
                return true;
            }
        }

        return false;
    }

    public function replaceCidsWithAttachmentUrls($body, $attachments, $conversation, $prev_has_attachments)
    {
        $only_embedded_attachments = true;

        foreach ($attachments as $attachment) {
            // webklex:
            // [type] => image
            // [content_type] => image/png
            // [id] => ii_l0krlfiu0
            // [name] => 2.png
            // [disposition] => inline
            // [img_src] => ...
            // 
            // php-imap:
            // [content] => ...
            // [type] => text
            // [part_number] => 3
            // [content_type] => image/png
            // [id] => ii_l0krolw00
            // [name] => 2.png
            // [disposition] => App\LegacyImap\Attribute Object
            //     (
            //         [name:protected] => content_disposition
            //         [values:protected] => Array
            //             (
            //                 [0] => inline
            //             )

            //     )
            // [img_src] =>
            // [size] => 2326
            if ($attachment['imap_attachment']->id && (isset($attachment['imap_attachment']->img_src) || strlen($attachment['imap_attachment']->content ?? ''))) {
                $cid = 'cid:'.$attachment['imap_attachment']->id;
                if (strstr($body, $cid)) {
                    $body = str_replace($cid, $attachment['attachment']->url(), $body);
                    // Set embedded flag for the attachment.
                    $attachment['attachment']->embedded = true;
                    $attachment['attachment']->save();
                } else {
                    $only_embedded_attachments = false;
                }
            } else {
                $only_embedded_attachments = false;
            }
        }

        if ($only_embedded_attachments 
            && $conversation 
            && $conversation->has_attachments
            && !$prev_has_attachments
        ) {
            $conversation->has_attachments = false;
            $conversation->save();
        }

        return $body;
    }

    /**
     * Replace base64 images in the thread's body with embedded attachments,
     * which belong to the thread (so they are deleted with it).
     *
     * @return string
     */
    public function replaceBase64Images($thread)
    {
        $new_body = Thread::replaceBase64ImagesWithAttachments($thread->body);

        if ($new_body != $thread->body) {
            preg_match_all('#\?id=(\d+)&token=#', $thread->body ?? '', $old_ids);
            preg_match_all('#\?id=(\d+)&token=#', $new_body, $new_ids);
            $attachment_ids = array_diff($new_ids[1], $old_ids[1]);
            if ($attachment_ids) {
                Attachment::whereIn('id', $attachment_ids)->whereNull('thread_id')->update(['thread_id' => $thread->id]);
            }
        }

        return $new_body;
    }

    /**
     * Convert email object to plain emails.
     *
     * @param array $obj_list
     *
     * @return array
     */
    public function formatEmailList($obj_list)
    {
        $plain_list = [];

        if (!$obj_list) {
            return $plain_list;
        }

        $obj_list = $this->attrToArray($obj_list);

        foreach ($obj_list as $item) {
            $item->mail = Email::sanitizeEmail($item->mail);
            if ($item->mail) {
                $plain_list[] = $item->mail;
            }
        }

        return $plain_list;
    }

    public function attrToArray($attr)
    {
        if (!$attr) {
            return [];
        }

        if ($attr instanceof \Webklex\PHPIMAP\Attribute) {
            $attr = $attr->get();
        }

        return $attr;
    }

    public function attrToDate($attr)
    {
        if (!$attr) {
            return null;
        }

        if ($attr instanceof \Webklex\PHPIMAP\Attribute) {
            $attr = $attr->toDate();
        }

        return $attr;
    }

    public function headerToStr($header)
    {
        if (!is_string($header)) {
            $header = $header->raw;
        }
        return \Helper::utf8Encode($header);
    }

    /**
     * We have to sort messages manually, as they can be in non-chronological order.
     *
     * @param Collection $messages
     *
     * @return Collection
     */
    public function sortMessage($messages)
    {
        $messages = $messages->sortBy(function ($message, $key) {
            $date = $this->attrToDate($message->getDate());
            if ($date) {
                if (isset($date->timestamp)) {
                    return $date->timestamp;
                } else {
                    return (string)$date;
                }
            } else {
                return 0;
            }
        });

        return $messages;
    }

    /**
     * Create customers from emails.
     *
     * @param array $emails_data
     */
    public function createCustomers($emails, $exclude_emails)
    {
        foreach ($emails as $item) {
            // Email belongs to mailbox
            // if (in_array(Email::sanitizeEmail($item->mail), $exclude_emails)) {
            //     continue;
            // }
            $data = [];
            if (!empty($item->personal)) {
                $name_parts = Customer::parseName($item->personal);
                if (!empty($name_parts['first_name'])) {
                    $data['first_name'] = $name_parts['first_name'];
                }
                if (!empty($name_parts['last_name'])) {
                    $data['last_name'] = $name_parts['last_name'];
                }
            }
            Customer::create($item->mail, $data);
        }
    }

    public function setSeen($message, $mailbox)
    {
        // Messages that didn't come from a mail server have no flags.
        if (!$message || !$message->getClient()) {
            return;
        }

        $flag = \Eventy::filter('fetch_emails.set_seen_flag', ['Seen'], $message, $mailbox);
        $message->setFlag($flag);
        \Eventy::action('fetch_emails.after_set_seen', $message, $mailbox, $this);

        // Removed or moved on the server, if the mailbox says so.
        $error = \App\Incoming\AfterFetch::apply($message, $mailbox);
        if ($error) {
            $this->logError('After fetching ('.\App\Incoming\AfterFetch::settings($mailbox)['action'].'): '.$error);
        }
    }
}
