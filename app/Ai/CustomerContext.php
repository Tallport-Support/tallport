<?php

namespace App\Ai;

use App\AutoReply\ChannelMessages;
use App\Conversation;
use App\Customer;
use App\Email;
use App\Mailbox;
use App\Nostr\NostrEvent;
use Illuminate\Support\Facades\Http;

/**
 * Per mailbox: a URL that is sent the customer's email addresses when a
 * conversation's AI context is built and returns JSON about the customer (signed with a
 * secret, like Help Scout's dynamic apps), and guidance for the support team. Of a Nostr chat it
 * gets the customer's public key too ("conversation": {"nostr_pubkey"}).
 *
 * The JSON may offer small tasks the AI agent can do for this customer (ChatAgent), each only
 * something they may do on the website themselves:
 *
 *     "tasks": [{"id": "restore-service:abc",
 *                "title": "Restore the suspended account abc",
 *                "instructions": "What the customer must agree to first, and what happens."}]
 *
 * To do one, the same URL gets the same signed request with "event": "perform_task" and "task":
 * its ID. It checks again whether the customer may, does it, and answers {"done": true, "note":
 * "What was done, for the team."}, or {"done": false, "note": "Why not."}.
 */
class CustomerContext
{
    const HEADERS = ['X-FREESCOUT-SIGNATURE', 'X-HELPSCOUT-SIGNATURE'];

    const MAX_RESPONSE_BYTES = 131072;

    /**
     * What goes in the prompt of the customer's details (fit()).
     */
    const MAX_PROMPT_CHARS = 24000;

    const MAX_GUIDANCE_CHARS = 6000;

    /**
     * Tasks the customer's details may offer (more are left out), and their texts' lengths.
     */
    const MAX_TASKS = 5;

    const MAX_TASK_ID_CHARS = 191;

    const MAX_TASK_TITLE_CHARS = 200;

    const MAX_TASK_CHARS = 2000;

    /**
     * A mailbox's settings: url, secret_key, signature_header, guidance.
     */
    public static function settings(Mailbox $mailbox)
    {
        $get = function ($name) use ($mailbox) {
            return ((array) \Option::get('aiassistant.customer_context_'.$name, []))[$mailbox->id] ?? '';
        };
        $header = $get('signature_header');

        return [
            'url'              => trim((string) $get('url')),
            'secret_key'       => (string) \Helper::decrypt($get('secret_key')),
            'signature_header' => in_array($header, self::HEADERS) ? $header : self::HEADERS[0],
            'guidance'         => trim((string) $get('guidance')),
        ];
    }

    /**
     * Shared conversation context: [status, data, guidance, tasks].
     */
    public static function forConversation(Conversation $conversation, ?float $deadline = null)
    {
        $settings = self::settings($conversation->mailbox);
        $result = [
            'status'   => 'disabled',
            'data'     => null,
            'guidance' => mb_substr($settings['guidance'], 0, self::MAX_GUIDANCE_CHARS),
            'tasks'    => [],
        ];
        if ($settings['url'] === '') {
            return $result;
        }

        try {
            $data = self::ask($settings, $conversation, [], $deadline);
        } catch (\Throwable $e) {
            $result['status'] = 'failed: '.Errors::message($e, 'Customer context for conversation '.$conversation->id.':');

            return $result;
        }

        // Only the agent that can do them is told (ChatAgent).
        $result['tasks'] = self::tasks($data['tasks'] ?? null);
        unset($data['tasks']);
        $result['status'] = 'available';
        $result['data'] = self::fit($data);

        return $result;
    }

    /**
     * The customer's details, or of long ones what fits: the short fields whole, wherever they
     * are, and the start of the long ones' JSON. "truncated" names those.
     */
    protected static function fit(array $data)
    {
        $json = fn ($value) => json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (mb_strlen($json($data)) <= self::MAX_PROMPT_CHARS) {
            return $data;
        }
        // Not fields, or too many to give each a part.
        if (array_is_list($data) || count($data) > 100) {
            $data = ['json_excerpt' => $data];
        }
        $lengths = array_map(fn ($value) => mb_strlen($json($value)), $data);
        asort($lengths);
        $left = self::MAX_PROMPT_CHARS - mb_strlen($json(array_fill_keys(array_keys($data), 0)));
        $fields = count($data);
        $truncated = [];
        // The shortest first: what they leave of their part is for the longer ones.
        foreach ($lengths as $name => $length) {
            $part = max(0, intdiv($left, $fields--));
            if ($length > $part) {
                $data[$name] = mb_substr($json($data[$name]), 0, $part);
                $truncated[] = $name;
            }
            $left -= min($length, $part);
        }

        return ['truncated' => $truncated] + $data;
    }

    /**
     * The tasks offered: id => [id, title, instructions].
     */
    protected static function tasks($offered)
    {
        $tasks = [];
        foreach (is_array($offered) ? $offered : [] as $task) {
            $text = fn ($name) => is_array($task) && is_string($task[$name] ?? null) ? trim($task[$name]) : '';
            if ($text('id') === '' || mb_strlen($text('id')) > self::MAX_TASK_ID_CHARS || $text('title') === '' || count($tasks) >= self::MAX_TASKS) {
                continue;
            }
            $tasks[$text('id')] = [
                'id'           => $text('id'),
                'title'        => mb_substr($text('title'), 0, self::MAX_TASK_TITLE_CHARS),
                'instructions' => mb_substr($text('instructions'), 0, self::MAX_TASK_CHARS),
            ];
        }

        return $tasks;
    }

    /**
     * Have the website do a task it offered: [whether it's done, what it says about it, for the team].
     */
    public static function perform(Conversation $conversation, $task_id)
    {
        $answer = self::ask(self::settings($conversation->mailbox), $conversation, ['event' => 'perform_task', 'task' => $task_id]);

        return [($answer['done'] ?? null) === true, is_string($answer['note'] ?? null) ? mb_substr(trim($answer['note']), 0, self::MAX_TASK_CHARS) : ''];
    }

    /**
     * What the URL answers about a conversation's customer ($more: instead of the payload's own).
     */
    protected static function ask(array $settings, Conversation $conversation, array $more = [], ?float $deadline = null)
    {
        $payload = self::payload($conversation->mailbox, $conversation->customer, self::conversationEmails($conversation), [
            'id'             => (int) $conversation->id,
            'number'         => (int) $conversation->number,
            'subject'        => $conversation->subject,
            'customer_email' => $conversation->customer_email,
        ]);
        // A Nostr chat's customer may have no email address here: the key replies go to tells who they are.
        if (ChannelMessages::key($conversation) == 'nostr') {
            $payload['conversation']['nostr_pubkey'] = NostrEvent::chatKey($conversation->id);
        }
        $response = self::post($settings, array_merge($payload, $more), $deadline);
        if ($response['http_status'] < 200 || $response['http_status'] >= 300) {
            throw new \Exception('HTTP error: '.$response['http_status']);
        }
        $data = json_decode($response['body'], true);
        if (!is_array($data)) {
            throw new \Exception('Invalid JSON response');
        }

        return $data;
    }

    /**
     * Send a test request for an email address, with settings from the form.
     */
    public static function test(Mailbox $mailbox, $email, array $settings)
    {
        $customer = Customer::getByEmail($email);
        $emails = $customer ? $customer->emails->pluck('email')->push($email)->unique()->values()->all() : [$email];

        return self::post($settings, self::payload($mailbox, $customer, $emails, [
            'id'             => null,
            'number'         => null,
            'subject'        => 'Customer context test',
            'customer_email' => $email,
        ]) + ['test' => true]);
    }

    protected static function payload(Mailbox $mailbox, $customer, array $emails, array $conversation)
    {
        return [
            'event'        => 'draft_reply_context',
            'mailbox'      => ['id' => (int) $mailbox->id, 'name' => $mailbox->name, 'email' => $mailbox->email],
            'conversation' => $conversation,
            'customer'     => [
                'id'     => $customer ? (int) $customer->id : null,
                'name'   => $customer ? $customer->getFullName(true, true) : '',
                'emails' => $emails,
            ],
            'emails'       => $emails,
        ];
    }

    protected static function conversationEmails(Conversation $conversation)
    {
        $emails = $conversation->customer ? $conversation->customer->emails->pluck('email')->all() : [];
        foreach (explode(',', (string) $conversation->customer_email) as $email) {
            if ($email = Email::sanitizeEmail(trim($email))) {
                $emails[] = $email;
            }
        }

        return array_values(array_unique(array_filter($emails)));
    }

    /**
     * POST the payload as JSON, signed: base64 HMAC-SHA1 of the body.
     */
    protected static function post(array $settings, array $payload, ?float $deadline = null)
    {
        if (!Document::isHttpUrl($settings['url'] ?? '')) {
            throw new \Exception('The customer context URL must be an http or https URL');
        }
        $json = json_encode($payload);
        $header = in_array($settings['signature_header'] ?? '', self::HEADERS) ? $settings['signature_header'] : self::HEADERS[0];
        $signature = base64_encode(hash_hmac('sha1', $json, (string) ($settings['secret_key'] ?? ''), true));

        $remaining = $deadline === null ? 15 : (int) floor($deadline - microtime(true));
        if ($remaining < 1) {
            throw new \RuntimeException('AI draft deadline exceeded');
        }
        $limited = OutboundHttp::limitedResponseOptions(self::MAX_RESPONSE_BYTES, $too_large);
        try {
            $response = Http::withOptions(\Helper::setGuzzleDefaultOptions(array_merge([
                'timeout'         => min(15, $remaining),
                'connect_timeout' => min(5, $remaining),
                'allow_redirects' => false,
            ], $limited)))
                ->withUserAgent('Tallport-AI-Assistant')
                ->withHeaders([$header => $signature, 'Accept' => 'application/json', 'Accept-Encoding' => 'identity'])
                ->withBody($json, 'application/json')
                ->post($settings['url']);
        } catch (\Throwable $e) {
            if ($too_large) {
                throw new \RuntimeException('JSON response is too large', 0, $e);
            }
            throw $e;
        }

        $body = $response->body();
        if (strlen($body) > self::MAX_RESPONSE_BYTES) {
            throw new \RuntimeException('JSON response is too large');
        }

        return [
            'http_status'      => $response->status(),
            'body'             => $body,
            'payload'          => $json,
            'signature_header' => $header,
            'signature'        => $signature,
        ];
    }
}
