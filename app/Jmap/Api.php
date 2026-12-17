<?php

namespace App\Jmap;

use App\Http\Middleware\RequireTwoFactor;
use App\User;

/**
 * A JMAP API request (RFC 8620 3): its method calls, in order, each able to use an earlier one's
 * result (a result reference, 3.7). A request that can't be processed at all is answered with a
 * problem (RFC 7807, status 400); a call that fails, with its error, and the rest go on.
 */
class Api
{
    /**
     * Methods: [class, method, capability]. A class is made for the user (App\Jmap\Types\*).
     */
    const METHODS = [
        'Core/echo'            => [null, 'echo', Session::CORE],
        'Conversation/get'     => [Types\Conversations::class, 'get', Session::TALLPORT],
        'Conversation/changes' => [Types\Conversations::class, 'changes', Session::TALLPORT],
        'Conversation/query'   => [Types\Conversations::class, 'query', Session::TALLPORT],
        'Conversation/set'     => [Types\Conversations::class, 'set', Session::TALLPORT],
        'Conversation/open'    => [Types\Conversations::class, 'open', Session::TALLPORT],
        'Conversation/move'    => [Types\Conversations::class, 'move', Session::TALLPORT],
        'Conversation/merge'   => [Types\Conversations::class, 'merge', Session::TALLPORT],
        'Conversation/changeCustomer' => [Types\Conversations::class, 'changeCustomer', Session::TALLPORT],
        'Conversation/clone'   => [Types\Conversations::class, 'cloneMessage', Session::TALLPORT],
        'Folder/get'           => [Types\Folders::class, 'get', Session::TALLPORT],
        'Folder/set'           => [Types\Folders::class, 'set', Session::TALLPORT],
        'Folder/select'        => [Types\Folders::class, 'select', Session::TALLPORT],
        'Folder/empty'         => [Types\Folders::class, 'emptyFolder', Session::TALLPORT],
        'Mailbox/get'          => [Types\Mailboxes::class, 'get', Session::TALLPORT],
        'Mailbox/set'          => [Types\Mailboxes::class, 'set', Session::TALLPORT],
        'MailboxSettings/get'  => [Types\MailboxSettings::class, 'get', Session::TALLPORT],
        'MailboxSettings/set'  => [Types\MailboxSettings::class, 'set', Session::TALLPORT],
        'MailboxEmail/get'     => [Types\MailboxEmail::class, 'get', Session::TALLPORT],
        'MailboxEmail/set'     => [Types\MailboxEmail::class, 'set', Session::TALLPORT],
        'MailboxEmail/testSending'   => [Types\MailboxEmail::class, 'testSending', Session::TALLPORT],
        'MailboxEmail/testFetching'  => [Types\MailboxEmail::class, 'testFetching', Session::TALLPORT],
        'MailboxEmail/imapFolders'   => [Types\MailboxEmail::class, 'imapFolders', Session::TALLPORT],
        'MailboxEmail/newWebhookUrls' => [Types\MailboxEmail::class, 'newWebhookUrls', Session::TALLPORT],
        'MailboxEmail/disconnect'    => [Types\MailboxEmail::class, 'disconnect', Session::TALLPORT],
        'MailboxWebChat/get'       => [Types\MailboxWebChat::class, 'get', Session::TALLPORT],
        'MailboxWebChat/set'       => [Types\MailboxWebChat::class, 'set', Session::TALLPORT],
        'MailboxWebChat/newSecret' => [Types\MailboxWebChat::class, 'newSecret', Session::TALLPORT],
        'MailboxTelegram/get'      => [Types\MailboxTelegram::class, 'get', Session::TALLPORT],
        'MailboxTelegram/set'      => [Types\MailboxTelegram::class, 'set', Session::TALLPORT],
        'MailboxMatrix/get'        => [Types\MailboxMatrix::class, 'get', Session::TALLPORT],
        'MailboxMatrix/set'        => [Types\MailboxMatrix::class, 'set', Session::TALLPORT],
        'MailboxMatrix/checkHomeserver' => [Types\MailboxMatrix::class, 'checkHomeserver', Session::TALLPORT],
        'MailboxMatrix/connect'    => [Types\MailboxMatrix::class, 'connect', Session::TALLPORT],
        'MailboxMatrix/poll'       => [Types\MailboxMatrix::class, 'poll', Session::TALLPORT],
        'MailboxMatrix/verify'     => [Types\MailboxMatrix::class, 'verify', Session::TALLPORT],
        'MailboxMatrix/approveDevices' => [Types\MailboxMatrix::class, 'approveDevices', Session::TALLPORT],
        'MailboxMatrix/disconnect' => [Types\MailboxMatrix::class, 'disconnect', Session::TALLPORT],
        'MailboxMatrix/resetDevice' => [Types\MailboxMatrix::class, 'resetDevice', Session::TALLPORT],
        'MailboxNostr/get'         => [Types\MailboxNostr::class, 'get', Session::TALLPORT],
        'MailboxNostr/set'         => [Types\MailboxNostr::class, 'set', Session::TALLPORT],
        'MailboxNostr/generateKey' => [Types\MailboxNostr::class, 'generateKey', Session::TALLPORT],
        'MailboxNostr/importKey'   => [Types\MailboxNostr::class, 'importKey', Session::TALLPORT],
        'MailboxNostr/replaceKey'  => [Types\MailboxNostr::class, 'replaceKey', Session::TALLPORT],
        'MailboxNostr/revealKey'   => [Types\MailboxNostr::class, 'revealKey', Session::TALLPORT],
        'MailboxNostr/deleteRetiredKey' => [Types\MailboxNostr::class, 'deleteRetiredKey', Session::TALLPORT],
        'MailboxNostr/checkRelays' => [Types\MailboxNostr::class, 'checkRelays', Session::TALLPORT],
        'MailboxNostr/announce'    => [Types\MailboxNostr::class, 'announce', Session::TALLPORT],
        'AutomaticMessages/get'       => [Types\AutomaticMessages::class, 'get', Session::TALLPORT],
        'AutomaticMessages/set'       => [Types\AutomaticMessages::class, 'set', Session::TALLPORT],
        'AutomaticMessages/translate' => [Types\AutomaticMessages::class, 'translate', Session::TALLPORT],
        'MailboxAi/get'               => [Types\MailboxAi::class, 'get', Session::TALLPORT],
        'MailboxAi/set'               => [Types\MailboxAi::class, 'set', Session::TALLPORT],
        'MailboxAi/testContext'       => [Types\MailboxAi::class, 'testContext', Session::TALLPORT],
        'MailboxDocumentation/get'    => [Types\MailboxDocumentation::class, 'get', Session::TALLPORT],
        'MailboxDocumentation/addPages' => [Types\MailboxDocumentation::class, 'addPages', Session::TALLPORT],
        'MailboxDocumentation/index'  => [Types\MailboxDocumentation::class, 'index', Session::TALLPORT],
        'MailboxDocumentation/enable' => [Types\MailboxDocumentation::class, 'enable', Session::TALLPORT],
        'MailboxDocumentation/delete' => [Types\MailboxDocumentation::class, 'delete', Session::TALLPORT],
        'MailboxDocumentation/addGithubToken' => [Types\MailboxDocumentation::class, 'addGithubToken', Session::TALLPORT],
        'MailboxDocumentation/removeGithubToken' => [Types\MailboxDocumentation::class, 'removeGithubToken', Session::TALLPORT],
        'MailboxDocumentation/newApiKey' => [Types\MailboxDocumentation::class, 'newApiKey', Session::TALLPORT],
        'MailboxDocumentation/revokeApiKey' => [Types\MailboxDocumentation::class, 'revokeApiKey', Session::TALLPORT],
        'SavedReply/get'              => [Types\SavedReplies::class, 'get', Session::TALLPORT],
        'SavedReply/set'              => [Types\SavedReplies::class, 'set', Session::TALLPORT],
        'SavedReply/sort'             => [Types\SavedReplies::class, 'sort', Session::TALLPORT],
        'SavedReply/render'           => [Types\SavedReplies::class, 'render', Session::TALLPORT],
        'AppSettings/get'             => [Types\AppSettings::class, 'get', Session::TALLPORT],
        'AppSettings/set'             => [Types\AppSettings::class, 'set', Session::TALLPORT],
        'AppSettings/testSending'     => [Types\AppSettings::class, 'testSending', Session::TALLPORT],
        'AppSettings/previewRetention' => [Types\AppSettings::class, 'previewRetention', Session::TALLPORT],
        'AiSettings/get'              => [Types\AiSettings::class, 'get', Session::TALLPORT],
        'AiSettings/set'              => [Types\AiSettings::class, 'set', Session::TALLPORT],
        'ApiSettings/get'             => [Types\ApiSettings::class, 'get', Session::TALLPORT],
        'ApiSettings/set'             => [Types\ApiSettings::class, 'set', Session::TALLPORT],
        'ApiSettings/newKey'          => [Types\ApiSettings::class, 'newKey', Session::TALLPORT],
        'ApiSettings/revokeKey'       => [Types\ApiSettings::class, 'revokeKey', Session::TALLPORT],
        'Webhook/get'                 => [Types\Webhooks::class, 'get', Session::TALLPORT],
        'Webhook/set'                 => [Types\Webhooks::class, 'set', Session::TALLPORT],
        'KbArticle/query'             => [Types\KbArticles::class, 'query', Session::TALLPORT],
        'KbArticle/get'               => [Types\KbArticles::class, 'get', Session::TALLPORT],
        'KbArticle/set'               => [Types\KbArticles::class, 'set', Session::TALLPORT],
        'Workflow/get'                => [Types\Workflows::class, 'get', Session::TALLPORT],
        'Workflow/set'                => [Types\Workflows::class, 'set', Session::TALLPORT],
        'Workflow/sort'               => [Types\Workflows::class, 'sort', Session::TALLPORT],
        'Workflow/run'                => [Types\Workflows::class, 'run', Session::TALLPORT],
        'Workflow/editor'             => [Types\Workflows::class, 'editor', Session::TALLPORT],
        'Composer/get'         => [Types\Composers::class, 'get', Session::TALLPORT],
        'Composer/prefill'     => [Types\Composers::class, 'prefill', Session::TALLPORT],
        'Details/get'          => [Types\Details::class, 'get', Session::TALLPORT],
        'Details/set'          => [Types\Details::class, 'set', Session::TALLPORT],
        'Customer/get'         => [Types\Customers::class, 'get', Session::TALLPORT],
        'Customer/query'       => [Types\Customers::class, 'query', Session::TALLPORT],
        'Customer/set'         => [Types\Customers::class, 'set', Session::TALLPORT],
        'Customer/merge'       => [Types\Customers::class, 'merge', Session::TALLPORT],
        'Customer/choices'     => [Types\Customers::class, 'choices', Session::TALLPORT],
        'Customer/clearDeliveryProblem' => [Types\Customers::class, 'clearDeliveryProblem', Session::TALLPORT],
        'NostrKey/get'         => [Types\NostrKeys::class, 'get', Session::TALLPORT],
        'NostrKey/query'       => [Types\NostrKeys::class, 'query', Session::TALLPORT],
        'NostrKey/set'         => [Types\NostrKeys::class, 'set', Session::TALLPORT],
        'SearchSnippet/get'    => [Types\SearchSnippets::class, 'get', Session::TALLPORT],
        'Notification/get'     => [Types\Notifications::class, 'get', Session::TALLPORT],
        'Notification/query'   => [Types\Notifications::class, 'query', Session::TALLPORT],
        'Notification/set'     => [Types\Notifications::class, 'set', Session::TALLPORT],
        'Notification/readAll' => [Types\Notifications::class, 'readAll', Session::TALLPORT],
        'TeamRoom/get'         => [Types\TeamRooms::class, 'get', Session::TALLPORT],
        'TeamRoom/set'         => [Types\TeamRooms::class, 'set', Session::TALLPORT],
        'TeamMessage/get'      => [Types\TeamMessages::class, 'get', Session::TALLPORT],
        'TeamMessage/query'    => [Types\TeamMessages::class, 'query', Session::TALLPORT],
        'TeamMessage/set'      => [Types\TeamMessages::class, 'set', Session::TALLPORT],
        'Address/get'          => [Types\Addresses::class, 'get', Session::TALLPORT],
        'Address/query'        => [Types\Addresses::class, 'query', Session::TALLPORT],
        'Message/get'          => [Types\Messages::class, 'get', Session::TALLPORT],
        'Message/query'        => [Types\Messages::class, 'query', Session::TALLPORT],
        'Message/set'          => [Types\Messages::class, 'set', Session::TALLPORT],
        'Message/send'         => [Types\Messages::class, 'send', Session::TALLPORT],
        'Message/retry'        => [Types\Messages::class, 'retry', Session::TALLPORT],
        'Message/translate'    => [Types\Messages::class, 'translate', Session::TALLPORT],
        'Message/sendLog'      => [Types\Messages::class, 'sendLog', Session::TALLPORT],
        'Message/original'     => [Types\Messages::class, 'original', Session::TALLPORT],
        'Message/showImages'   => [Types\Messages::class, 'showImages', Session::TALLPORT],
        'Message/deleteAttachment' => [Types\Messages::class, 'deleteAttachment', Session::TALLPORT],
        'Message/copyAttachments' => [Types\Messages::class, 'copyAttachments', Session::TALLPORT],
        'Message/upload'       => [Types\Messages::class, 'upload', Session::TALLPORT],
        'Message/undo'         => [Types\Messages::class, 'undo', Session::TALLPORT],
        'EditorImage/upload'   => [Types\EditorImages::class, 'upload', Session::TALLPORT],
        'User/get'             => [Types\Users::class, 'get', Session::TALLPORT],
        'Presence/get'         => [Types\Presence::class, 'get', Session::TALLPORT],
        'Presence/report'      => [Types\Presence::class, 'report', Session::TALLPORT],
        'Report/run'           => [Types\Reports::class, 'run', Session::TALLPORT],
        'Sidebar/get'          => [Types\Sidebars::class, 'get', Session::TALLPORT],
        'Dashboard/get'        => [Types\Dashboards::class, 'get', Session::TALLPORT],
        'Log/get'              => [Types\Logs::class, 'get', Session::TALLPORT],
        'Log/query'            => [Types\Logs::class, 'query', Session::TALLPORT],
        'Log/clear'            => [Types\Logs::class, 'clear', Session::TALLPORT],
        'System/updates'       => [Types\SystemStatus::class, 'updates', Session::TALLPORT],
        'System/status'        => [Types\SystemStatus::class, 'status', Session::TALLPORT],
        'System/run'           => [Types\SystemStatus::class, 'run', Session::TALLPORT],
        'Module/get'           => [Types\Modules::class, 'get', Session::TALLPORT],
        'Module/checkUpdates'  => [Types\Modules::class, 'checkUpdates', Session::TALLPORT],
        'Module/set'           => [Types\Modules::class, 'set', Session::TALLPORT],
        'Module/upgrade'       => [Types\Modules::class, 'upgrade', Session::TALLPORT],
        'UserAccount/get'      => [Types\UserAccounts::class, 'get', Session::TALLPORT],
        'UserAccount/set'      => [Types\UserAccounts::class, 'set', Session::TALLPORT],
        'UserAccount/sendInvite'    => [Types\UserAccounts::class, 'sendInvite', Session::TALLPORT],
        'UserAccount/resetPassword' => [Types\UserAccounts::class, 'resetPassword', Session::TALLPORT],
        'UserAccount/changePassword' => [Types\UserAccounts::class, 'changePassword', Session::TALLPORT],
        'UserAccount/confirmPassword' => [Types\UserAccounts::class, 'confirmPassword', Session::TALLPORT],
        'Security/get'               => [Types\Security::class, 'get', Session::TALLPORT],
        'Security/turnOnTwoFactor'   => [Types\Security::class, 'turnOnTwoFactor', Session::TALLPORT],
        'Security/confirmTwoFactor'  => [Types\Security::class, 'confirmTwoFactor', Session::TALLPORT],
        'Security/turnOffTwoFactor'  => [Types\Security::class, 'turnOffTwoFactor', Session::TALLPORT],
        'Security/recoveryCodes'     => [Types\Security::class, 'recoveryCodes', Session::TALLPORT],
        'Security/forgetDevices'     => [Types\Security::class, 'forgetDevices', Session::TALLPORT],
        'Security/reset'             => [Types\Security::class, 'reset', Session::TALLPORT],
        'Security/passkeyOptions'    => [Types\Security::class, 'passkeyOptions', Session::TALLPORT],
        'Security/addPasskey'        => [Types\Security::class, 'addPasskey', Session::TALLPORT],
        'Security/removePasskey'     => [Types\Security::class, 'removePasskey', Session::TALLPORT],
        'ApiKey/get'                 => [Types\ApiKeys::class, 'get', Session::TALLPORT],
        'ApiKey/set'                 => [Types\ApiKeys::class, 'set', Session::TALLPORT],
        'Preferences/get'      => [Types\Preferences::class, 'get', Session::TALLPORT],
        'Preferences/set'      => [Types\Preferences::class, 'set', Session::TALLPORT],
    ];

    /**
     * What a user who has to turn on two-factor authentication first (RequireTwoFactor) can call:
     * their own security.
     */
    const BEFORE_TWO_FACTOR = [
        'UserAccount/confirmPassword', 'Security/get', 'Security/turnOnTwoFactor', 'Security/confirmTwoFactor',
        'Security/turnOffTwoFactor', 'Security/passkeyOptions', 'Security/addPasskey', 'Security/removePasskey',
    ];

    protected $user;

    /**
     * Methods that wait for the AI: a request with one is answered as a stream (JmapController),
     * kept open by spaces before its JSON.
     */
    const WAITING = ['Message/translate'];

    /**
     * The types made for this request, each once.
     */
    protected $types = [];

    /**
     * Sends something now and then while a method waits (WAITING).
     */
    protected $keep_alive = null;

    public function __construct(User $user)
    {
        $this->user = $user;
    }

    /**
     * The response to a request's body: [HTTP status, data]. The body may hold a password, so it
     * never shows in a logged trace.
     */
    public function handle(#[\SensitiveParameter] $body)
    {
        [$status, $request] = $this->request($body);

        return $status ? [$status, $request] : $this->run($request);
    }

    /**
     * A request's body checked: [null, the request], or a problem: [400, data].
     */
    public function request(#[\SensitiveParameter] $body)
    {
        if (strlen($body) > Session::MAX_SIZE_REQUEST) {
            return $this->problem('urn:ietf:params:jmap:error:limit', 'The request is too large.', ['limit' => 'maxSizeRequest']);
        }
        $request = json_decode($body, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return $this->problem('urn:ietf:params:jmap:error:notJSON', 'The request is not JSON.');
        }
        if (!is_array($request) || !isset($request['using'], $request['methodCalls'])
            || !is_array($request['using']) || !is_array($request['methodCalls']) || !array_is_list($request['methodCalls'])
            || (isset($request['createdIds']) && !is_array($request['createdIds']))
        ) {
            return $this->problem('urn:ietf:params:jmap:error:notRequest', 'The request is not a JMAP request.');
        }
        foreach ($request['methodCalls'] as $call) {
            if (!is_array($call) || !array_is_list($call) || count($call) != 3 || !is_string($call[0]) || !is_array($call[1]) || !is_string($call[2])) {
                return $this->problem('urn:ietf:params:jmap:error:notRequest', 'A method call is not [name, arguments, id].');
            }
        }
        $capabilities = Session::capabilities();
        foreach ($request['using'] as $capability) {
            if (!is_string($capability) || !isset($capabilities[$capability])) {
                return $this->problem('urn:ietf:params:jmap:error:unknownCapability', 'Unknown capability: '.(is_string($capability) ? $capability : '?'));
            }
        }
        if (count($request['methodCalls']) > Session::MAX_CALLS_IN_REQUEST) {
            return $this->problem('urn:ietf:params:jmap:error:limit', 'Too many method calls.', ['limit' => 'maxCallsInRequest']);
        }

        return [null, $request];
    }

    /**
     * Whether a checked request has a method that waits for the AI.
     */
    public static function waits(array $request)
    {
        return (bool) array_intersect(array_column($request['methodCalls'], 0), self::WAITING);
    }

    /**
     * A checked request's response, its calls in order: [200, data]. $keep_alive is called now
     * and then while a method waits.
     */
    public function run(#[\SensitiveParameter] array $request, ?callable $keep_alive = null)
    {
        $this->keep_alive = $keep_alive;
        $responses = [];
        foreach ($request['methodCalls'] as [$name, $arguments, $call_id]) {
            try {
                $responses[] = [$name, $this->call($name, $this->resolve($arguments, $responses), $request['using']), $call_id];
            } catch (MethodError $e) {
                $responses[] = ['error', $e->toArray(), $call_id];
            } catch (\Throwable $e) {
                \Helper::logException($e, '[JMAP] '.$name.': ');
                $responses[] = ['error', ['type' => 'serverFail'], $call_id];
            }
        }

        $response = ['methodResponses' => $responses, 'sessionState' => Session::state($this->user)];
        if (isset($request['createdIds'])) {
            $response['createdIds'] = (object) $request['createdIds'];
        }

        return [200, $response];
    }

    protected function call($name, #[\SensitiveParameter] array $arguments, array $using)
    {
        $method = self::METHODS[$name] ?? null;
        if (!$method || !in_array($method[2], $using, true)) {
            throw new MethodError('unknownMethod', $name);
        }
        if (!$method[0]) {
            return (object) $arguments;
        }
        if (!in_array($name, self::BEFORE_TWO_FACTOR) && RequireTwoFactor::mustTurnOn($this->user)) {
            throw new MethodError('forbidden', 'Turn on two-factor authentication first.');
        }
        if (!array_key_exists('accountId', $arguments) || !is_string($arguments['accountId'])) {
            throw new MethodError('invalidArguments', 'accountId is required.');
        }
        if ($arguments['accountId'] !== Session::ACCOUNT_ID) {
            throw new MethodError('accountNotFound');
        }
        if (!isset($this->types[$method[0]])) {
            $this->types[$method[0]] = new $method[0]($this->user);
        }
        if (in_array($name, self::WAITING)) {
            $this->types[$method[0]]->keepAlive($this->keep_alive);
        }

        return $this->types[$method[0]]->{$method[1]}($arguments);
    }

    /**
     * Arguments with a result reference ("#ids": {resultOf, name, path}) get the value it points
     * at in an earlier call's response.
     */
    protected function resolve(array $arguments, array $responses)
    {
        foreach ($arguments as $key => $reference) {
            if (!is_string($key) || !str_starts_with($key, '#')) {
                continue;
            }
            $name = substr($key, 1);
            if (array_key_exists($name, $arguments)) {
                throw new MethodError('invalidArguments', 'Both '.$name.' and #'.$name.' are given.');
            }
            if (!is_array($reference) || !is_string($reference['resultOf'] ?? null) || !is_string($reference['name'] ?? null) || !is_string($reference['path'] ?? null)) {
                throw new MethodError('invalidResultReference', 'A result reference is {resultOf, name, path}.');
            }
            $found = null;
            foreach ($responses as $response) {
                if ($response[2] === $reference['resultOf']) {
                    $found = $response;
                    break;
                }
            }
            if (!$found || $found[0] !== $reference['name']) {
                throw new MethodError('invalidResultReference', 'No '.$reference['name'].' response for '.$reference['resultOf'].'.');
            }
            $arguments[$name] = $this->pointer($found[1], $reference['path']);
            unset($arguments[$key]);
        }

        return $arguments;
    }

    /**
     * A JSON pointer (RFC 6901) in a response, where "*" in an array means each of its items,
     * their results flattened one level (RFC 8620 3.7).
     */
    protected function pointer($value, $path)
    {
        if ($path === '') {
            return $value;
        }
        if (!str_starts_with($path, '/')) {
            throw new MethodError('invalidResultReference', 'A path starts with /.');
        }
        $tokens = array_map(fn ($token) => str_replace(['~1', '~0'], ['/', '~'], $token), explode('/', substr($path, 1)));

        return $this->walk($value, $tokens);
    }

    protected function walk($value, array $tokens)
    {
        if (!$tokens) {
            return $value;
        }
        $token = array_shift($tokens);
        if (is_object($value)) {
            $value = (array) $value;
        }
        if (is_array($value) && array_is_list($value) && ($token === '*' || ctype_digit($token))) {
            if ($token !== '*') {
                if (!array_key_exists((int) $token, $value)) {
                    throw new MethodError('invalidResultReference', 'No item '.$token.'.');
                }

                return $this->walk($value[(int) $token], $tokens);
            }
            $results = [];
            foreach ($value as $item) {
                $result = $this->walk($item, $tokens);
                if (is_array($result) && array_is_list($result)) {
                    array_push($results, ...$result);
                } else {
                    $results[] = $result;
                }
            }

            return $results;
        }
        if (is_array($value) && array_key_exists($token, $value)) {
            return $this->walk($value[$token], $tokens);
        }

        throw new MethodError('invalidResultReference', 'Nothing at '.$token.'.');
    }

    /**
     * A request-level error (RFC 8620 3.6.1).
     */
    protected function problem($type, $detail, array $extra = [])
    {
        return [400, array_merge(['type' => $type, 'status' => 400, 'detail' => $detail], $extra)];
    }
}
