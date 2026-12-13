<?php

namespace App\Jmap\Types;

use App\Jmap\MethodError;
use App\Jmap\Session;
use App\Jmap\SetError;
use App\Mailbox;
use App\Misc\MailboxSettings as Pages;
use App\Telegram\Telegram;
use App\Telegram\TelegramException;

/**
 * A mailbox's Telegram bot (App\Telegram, js/app/mailboxchannels.js), by the mailbox's ID, for
 * admins: on or off (isEnabled), its token (asterisks, which saved again keep it), whether the
 * /start message is left out of conversations (ignoreStart), how it is connected as Telegram tells
 * (connection: the bot, whether it receives messages, those waiting, its last error that day, or
 * why Telegram couldn't be asked; null without a token), and its automatic messages. Saved with its
 * button, which connects the bot again (or lets it go when turned off); when Telegram refuses, the
 * settings are kept and updated gives its connection with the error.
 */
class MailboxTelegram extends Type
{
    const PROPERTIES = ['id', 'isEnabled', 'token', 'ignoreStart', 'connection', 'automaticMessages'];

    const SETTINGS = ['isEnabled', 'token', 'ignoreStart'];

    public function get(array $arguments)
    {
        $ids = $this->ids($arguments, false);
        $properties = $this->properties($arguments);
        $objects = [];
        foreach (Mailbox::whereIn('id', array_filter($ids, 'ctype_digit') ?: [0])->get() as $mailbox) {
            if ($this->visible($mailbox)) {
                $objects[$mailbox->id] = $this->object($mailbox, $properties ?? self::PROPERTIES);
            }
        }

        return $this->found($objects, $ids, $properties, substr(sha1(json_encode($objects)), 0, 16));
    }

    public function set(array $arguments)
    {
        if (isset($arguments['update']) && (!is_array($arguments['update']) || ($arguments['update'] && array_is_list($arguments['update'])))) {
            throw new MethodError('invalidArguments', 'update is an object.');
        }
        $update = $arguments['update'] ?? [];
        if (count($update) > Session::MAX_OBJECTS_IN_SET) {
            throw new MethodError('requestTooLarge', 'At most '.Session::MAX_OBJECTS_IN_SET.' objects.');
        }
        $response = ['accountId' => Session::ACCOUNT_ID, 'created' => null, 'updated' => null, 'destroyed' => null, 'notCreated' => null, 'notUpdated' => null, 'notDestroyed' => null];
        foreach (array_keys($arguments['create'] ?? []) as $creation_id) {
            $response['notCreated'][$creation_id] = (new SetError('forbidden', 'A mailbox\'s Telegram bot comes with the mailbox.'))->toArray();
        }
        foreach ($arguments['destroy'] ?? [] as $id) {
            $response['notDestroyed'][(string) $id] = (new SetError('forbidden', 'Turn it off instead.'))->toArray();
        }
        foreach ($update as $id => $patch) {
            $id = (string) $id;
            try {
                $mailbox = ctype_digit($id) ? Mailbox::find($id) : null;
                if (!$mailbox || !$this->visible($mailbox)) {
                    throw new SetError('notFound');
                }
                if (!is_array($patch) || !$patch || array_is_list($patch) || array_diff(array_keys($patch), self::SETTINGS)) {
                    throw new SetError('invalidProperties', 'Unknown properties.', array_values(array_diff(array_keys((array) $patch), self::SETTINGS)));
                }
                $error = $this->save($mailbox, $patch);
                $response['updated'][$id] = $error === null ? null : ['connection' => ['error' => $error] + (array) $this->connection($mailbox)];
            } catch (SetError $e) {
                $response['notUpdated'][$id] = $e->toArray();
            }
        }

        return $response;
    }

    protected function visible(Mailbox $mailbox)
    {
        return $this->user->isAdmin();
    }

    protected function object(Mailbox $mailbox, array $properties)
    {
        $settings = Telegram::settings($mailbox);
        $values = [
            'id'                => fn () => (string) $mailbox->id,
            'isEnabled'         => fn () => $settings['enabled'],
            'token'             => fn () => (string) \Helper::safePassword($settings['token']),
            'ignoreStart'       => fn () => $settings['ignore_start'],
            'connection'        => fn () => $this->connection($mailbox),
            'automaticMessages' => fn () => $this->user->can('updateAutoReply', $mailbox) ? Pages::automaticMessages($mailbox, 'telegram') : null,
        ];

        return array_map(fn ($value) => $value(), array_intersect_key($values, array_flip(array_merge(['id'], $properties))));
    }

    /**
     * How the bot is connected, as Telegram tells: the bot (username, url), whether its messages
     * come here (receiving), how many wait (pendingMessages), Telegram's last error delivering them
     * that day (lastError, lastErrorAt), or why Telegram couldn't be asked (error). Null without a token.
     */
    protected function connection(Mailbox $mailbox)
    {
        if (Telegram::settings($mailbox)['token'] === '') {
            return null;
        }
        try {
            $client = Telegram::client($mailbox);
            $bot = $client->getMe();
            $webhook = $client->getWebhookInfo();
        } catch (TelegramException $e) {
            \App\Misc\ChatLog::failure('telegram', $mailbox->id, 'connection', $e);

            return ['bot' => null, 'receiving' => false, 'pendingMessages' => 0, 'lastError' => null, 'lastErrorAt' => null, 'error' => __('Telegram').': '.$e->getMessage()];
        }
        $recent = !empty($webhook['last_error_message']) && !empty($webhook['last_error_date']) && $webhook['last_error_date'] > time() - 86400;

        return [
            'bot'             => ['username' => (string) ($bot['username'] ?? ''), 'url' => 'https://t.me/'.($bot['username'] ?? '')],
            'receiving'       => ($webhook['url'] ?? '') == Telegram::webhookUrl($mailbox),
            'pendingMessages' => (int) ($webhook['pending_update_count'] ?? 0),
            'lastError'       => $recent ? (string) $webhook['last_error_message'] : null,
            'lastErrorAt'     => $recent ? self::date(\Carbon\Carbon::createFromTimestamp($webhook['last_error_date'])) : null,
            'error'           => null,
        ];
    }

    /**
     * Saves its settings, then connects the bot again or, turned off, lets it go: null, or why
     * Telegram refused (the settings are kept, as written).
     */
    protected function save(Mailbox $mailbox, array $patch)
    {
        $before = Telegram::settings($mailbox);
        foreach (['isEnabled', 'ignoreStart'] as $name) {
            if (array_key_exists($name, $patch) && !is_bool($patch[$name])) {
                throw new SetError('invalidProperties', 'A boolean.', [$name]);
            }
        }
        if (array_key_exists('token', $patch) && (!is_string($patch['token']) || strlen($patch['token']) > 255)) {
            throw new SetError('invalidProperties', 'A string.', ['token']);
        }
        $token = array_key_exists('token', $patch) ? trim($patch['token']) : $before['token'];
        if (\Helper::isSafePassword($token)) {
            $token = $before['token'];
        }
        $settings = [
            'enabled'      => $patch['isEnabled'] ?? $before['enabled'],
            'token'        => $token,
            'ignore_start' => $patch['ignoreStart'] ?? $before['ignore_start'],
        ];
        if ($settings['enabled'] && $token === '') {
            $message = __('Enter the bot token from @BotFather.');
            throw new SetError('invalidProperties', $message, ['token'], ['token' => $message]);
        }
        Telegram::saveSettings($mailbox, $settings);
        try {
            if ($settings['enabled']) {
                Telegram::client($mailbox)->getMe();
                Telegram::registerWebhook($mailbox);
                // Its description: the greeting.
                Telegram::syncDescriptionLater($mailbox);
            } elseif ($before['enabled'] && $before['token'] !== '') {
                (new \App\Telegram\Client($before['token']))->deleteWebhook();
            }
        } catch (TelegramException $e) {
            \App\Misc\ChatLog::failure('telegram', $mailbox->id, 'connection', $e);

            return __('Telegram').': '.$e->getMessage();
        }

        return null;
    }
}
