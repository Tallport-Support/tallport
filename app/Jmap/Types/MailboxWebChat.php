<?php

namespace App\Jmap\Types;

use App\Jmap\MethodError;
use App\Jmap\Session;
use App\Jmap\SetError;
use App\Mailbox;
use App\Misc\MailboxSettings as Pages;
use App\WebChat\Spam;
use App\WebChat\WebChat;
use Illuminate\Support\Facades\Validator;

/**
 * A mailbox's Website Chat (App\WebChat, js/app/mailboxchannels.js), by the mailbox's ID, for
 * admins: on or off (isEnabled), the websites it may be on (origins), what visitors see (replyTime,
 * accent), its limits per hour, and once it has a widget the code for websites (snippet), its page
 * of its own (link) and its secrets (identitySecret for signed-in visitors, proxySecret for a
 * website's proxy; null until made); and its automatic messages. Saved with its button (what
 * visitors see); newSecret makes a secret, or a new one in its place.
 */
class MailboxWebChat extends Type
{
    const PROPERTIES = ['id', 'isEnabled', 'origins', 'replyTime', 'accent', 'limits', 'snippet', 'link', 'identitySecret', 'proxySecret', 'automaticMessages'];

    const SETTINGS = ['isEnabled', 'origins', 'replyTime', 'accent', 'limits'];

    const LIMITS = ['newChats' => 'new_chats', 'messages' => 'messages', 'uploadsMb' => 'uploads_mb'];

    const LIMIT_MAX = ['newChats' => 100000, 'messages' => 1000000, 'uploadsMb' => 1000000];

    const SECRETS = ['identity' => 'identity_secret', 'proxy' => 'proxy_secret'];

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
            $response['notCreated'][$creation_id] = (new SetError('forbidden', 'A mailbox\'s website chat comes with the mailbox.'))->toArray();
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
                $this->save($mailbox, $patch);
                $response['updated'][$id] = null;
            } catch (SetError $e) {
                $response['notUpdated'][$id] = $e->toArray();
            }
        }

        return $response;
    }

    /**
     * Makes one of its secrets (mailboxId, secret: identity or proxy), or a new one in its place:
     * what was signed or sent with the old one stops working. Answers the secret.
     */
    public function newSecret(array $arguments)
    {
        $id = $arguments['mailboxId'] ?? null;
        $mailbox = is_string($id) && ctype_digit($id) ? Mailbox::find($id) : null;
        if (!$mailbox) {
            throw new MethodError('invalidArguments', __('Mailbox not found'));
        }
        if (!$this->visible($mailbox)) {
            throw new MethodError('forbidden', __('Not enough permissions'));
        }
        $name = self::SECRETS[$arguments['secret'] ?? ''] ?? null;
        if (!$name) {
            throw new MethodError('invalidArguments', 'secret is identity or proxy.');
        }

        return ['secret' => WebChat::secret($mailbox, $name, true)];
    }

    protected function visible(Mailbox $mailbox)
    {
        return $this->user->isAdmin();
    }

    protected function object(Mailbox $mailbox, array $properties)
    {
        $settings = WebChat::settings($mailbox);
        $values = [
            'id'                => fn () => (string) $mailbox->id,
            'isEnabled'         => fn () => $settings['enabled'],
            'origins'           => fn () => $settings['origins'],
            'replyTime'         => fn () => $settings['reply_time'],
            'accent'            => fn () => $settings['accent'],
            'limits'            => fn () => array_map(fn ($name) => Spam::limits($mailbox)[$name], self::LIMITS),
            'snippet'           => fn () => $settings['widget'] === '' ? null : implode("\n", [
                '<script>',
                '  window.tallport = window.tallport || function () { (tallport.q = tallport.q || []).push(arguments); };',
                "  tallport('init', { widget: '".$settings['widget']."' });",
                '</script>',
                '<script src="'.url('/t/t.js').'" async></script>',
            ]),
            'link'              => fn () => $settings['widget'] === '' ? null : url('/t/w').'?widget='.$settings['widget'],
            'identitySecret'    => fn () => WebChat::hasSecret($mailbox, 'identity_secret') ? WebChat::secret($mailbox, 'identity_secret') : null,
            'proxySecret'       => fn () => WebChat::hasSecret($mailbox, 'proxy_secret') ? WebChat::secret($mailbox, 'proxy_secret') : null,
            'automaticMessages' => fn () => $this->user->can('updateAutoReply', $mailbox) ? Pages::automaticMessages($mailbox, 'webchat') : null,
        ];

        return array_map(fn ($value) => $value(), array_intersect_key($values, array_flip(array_merge(['id'], $properties))));
    }

    /**
     * Its settings as changed, checked as a whole; saved, it has a widget for websites from then on.
     */
    protected function save(Mailbox $mailbox, array $patch)
    {
        $settings = WebChat::settings($mailbox);
        $limits = $patch['limits'] ?? [];
        $validator = Validator::make($patch, [
            'isEnabled' => 'sometimes|boolean',
            'origins'   => 'sometimes|array|max:100',
            'origins.*' => 'string|max:255',
            'replyTime' => 'sometimes|nullable|string|max:100',
            'accent'    => 'sometimes|in:'.implode(',', \FruitUI\Fruit::ACCENTS),
            'limits'    => 'sometimes|array',
        ], [], ['origins' => __('Websites'), 'replyTime' => __('Reply Time'), 'accent' => __('Accent Color')]);
        $limit_validator = Validator::make(is_array($limits) ? $limits : [], array_map(fn ($max) => 'nullable|integer|min:1|max:'.$max, self::LIMIT_MAX), [], [
            'newChats' => __('New Chats'), 'messages' => __('Messages'), 'uploadsMb' => __('Files (MB)'),
        ]);
        $messages = [];
        foreach ($validator->errors()->messages() as $name => $errors) {
            $messages[explode('.', $name)[0]] = $errors[0];
        }
        $origins = $settings['origins'];
        if (!isset($messages['origins']) && array_key_exists('origins', $patch)) {
            $origins = [];
            foreach ($patch['origins'] as $address) {
                $address = trim($address);
                if ($address === '') {
                    continue;
                }
                $origin = WebChat::origin($address);
                if (!$origin) {
                    $messages['origins'] = __('Not a website address: :address', ['address' => $address]);
                    break;
                }
                $origins[] = $origin;
            }
        }
        foreach ($limit_validator->errors()->messages() as $name => $errors) {
            $messages['limits/'.$name] = $errors[0];
        }
        if ($messages) {
            throw new SetError('invalidProperties', reset($messages), array_values(array_unique(array_map(fn ($name) => explode('/', $name)[0], array_keys($messages)))), $messages);
        }
        $current = Spam::limits($mailbox);
        $new_limits = [];
        foreach (self::LIMITS as $name => $stored) {
            $value = array_key_exists('limits', $patch) && array_key_exists($name, $limits) ? $limits[$name] : $current[$stored];
            $new_limits['limit_'.$stored] = (int) ($value ?: Spam::LIMITS[$stored]);
        }
        WebChat::saveSettings($mailbox, $new_limits + [
            'enabled'    => array_key_exists('isEnabled', $patch) ? (bool) $patch['isEnabled'] : $settings['enabled'],
            'widget'     => $settings['widget'] !== '' ? $settings['widget'] : WebChat::newWidgetId(),
            'origins'    => array_values(array_unique($origins)),
            'reply_time' => array_key_exists('replyTime', $patch) ? trim((string) $patch['replyTime']) : $settings['reply_time'],
            'accent'     => $patch['accent'] ?? $settings['accent'],
        ]);
    }
}
