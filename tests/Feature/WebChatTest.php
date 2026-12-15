<?php

namespace Tests\Feature;

use App\Conversation;
use App\Customer;
use App\Thread;
use App\WebChat\Visitor;
use App\WebChat\WebChat;
use Illuminate\Http\UploadedFile;
use Tests\Concerns\CallsJmap;
use Tests\FeatureTestCase;

/**
 * Website chat (App\WebChat): the window a website frames, its API (a visitor token, no cookies),
 * the mailbox's settings, and the conversation it makes.
 */
class WebChatTest extends FeatureTestCase
{
    use CallsJmap;

    const SITE = 'https://www.forma.example';

    protected $admin;
    protected $agent;
    protected $mailbox;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->createAdmin();
        $this->agent = $this->createUser(['first_name' => 'Alex']);
        $this->mailbox = $this->createMailbox([$this->agent], ['name' => 'Forma']);
        WebChat::saveSettings($this->mailbox, [
            'enabled' => true, 'widget' => 'forma', 'origins' => [self::SITE], 'greeting' => 'Hi there.', 'reply_time' => 'We usually reply within an hour', 'accent' => 'green',
        ]);
        \Illuminate\Support\Facades\RateLimiter::clear('web-chat:start:127.0.0.1');
    }

    /**
     * A solved proof of work for a new chat (App\WebChat\Spam), as the window's worker finds it.
     */
    protected function proof($at_least = 0)
    {
        $challenge = \App\WebChat\Spam::challenge($this->mailbox, $at_least);
        $salt = explode('.', $challenge['challenge'])[1];
        for ($nonce = 0; ; $nonce++) {
            $hash = hash('sha256', $salt.':'.$nonce, true);
            $bits = 0;
            foreach (str_split($hash) as $byte) {
                $byte = ord($byte);
                if ($byte == 0) {
                    $bits += 8;
                    continue;
                }
                while (($byte & 0x80) == 0) {
                    $bits++;
                    $byte <<= 1;
                }
                break;
            }
            if ($bits >= $challenge['difficulty']) {
                return $challenge['challenge'].':'.$nonce;
            }
        }
    }

    protected function api($method, $uri, array $data = [], $token = null, array $headers = [])
    {
        // Messages carry the proof a new chat needs (ignored after).
        if ($method == 'POST' && str_starts_with($uri, '/t/m') && !array_key_exists('proof', $data)) {
            $data['proof'] = $this->proof();
        }
        $headers = array_merge(['Accept' => 'application/json'], $token ? ['Authorization' => 'Bearer '.$token] : [], $headers);
        $uri .= (str_contains($uri, '?') ? '&' : '?').'widget=forma';

        return $method == 'GET' ? $this->getJson($uri, $headers) : $this->post($uri, $data, $headers);
    }

    /**
     * What the window is drawn from (WebChat::windowConfig()), as its page has it.
     */
    protected function windowConfig($response)
    {
        $this->assertSame(1, preg_match('#<script type="application/json" id="chat-config">(.+?)</script>#s', $response->getContent(), $matches));

        return json_decode($matches[1], true);
    }

    protected function visitorToken()
    {
        return $this->api('POST', '/t/v')->assertOk()->json('token');
    }

    protected function reply(Conversation $conversation, $body = 'Alex here, looking into it.', array $fields = [])
    {
        $this->sendReply($this->agent, array_merge(['mailbox_id' => $this->mailbox->id, 'conversation_id' => $conversation->id, 'body' => $body], $fields));

        return $conversation->threads()->orderBy('id', 'desc')->first();
    }

    public function testTheWindowIsOnlyForItsWebsites()
    {
        $response = $this->get('/t/w?widget=forma&origin='.urlencode(self::SITE.'/'), ['Accept-Language' => 'nl-NL,nl;q=0.9']);
        $response->assertOk()->assertSee('data-fruit-accent="green"', false)->assertSee('<title>Chat met Forma</title>', false)->assertHeaderMissing('X-Frame-Options')->assertHeaderMissing('Set-Cookie');
        $policy = $response->headers->get('Content-Security-Policy');
        $this->assertStringContainsString("frame-ancestors 'self' ".self::SITE, $policy);
        // Only its own script file runs, and no text as code.
        $this->assertStringContainsString("script-src 'self';", $policy);

        // What the browser draws (public/js/webchat.js), in the visitor's language: also the words for the
        // launcher about an answer they may miss (the tab's title, the card).
        $config = $this->windowConfig($response);
        $this->assertSame(['forma', self::SITE, 'Forma', 'We usually reply within an hour', true], [$config['widget'], $config['origin'], $config['team'], $config['replyTime'], $config['available']]);
        $this->assertSame([':name heeft geantwoord', 'Verbergen', 'Geluid Aan', 'Chat Beëindigen'], [$config['text']['replied'], $config['text']['dismiss'], $config['text']['soundOn'], $config['text']['end']]);
        // Asked often enough for the card while closed, slowly from a tab in the background.
        $this->assertSame(['active' => 3, 'idle' => 20, 'closed' => 15, 'hidden' => 60], $config['poll']);

        // Opened on its own (the website's link).
        $this->assertSame('', $this->windowConfig($this->get('/t/w?widget=forma')->assertOk())['origin']);

        $this->get('/t/w?widget=forma&origin='.urlencode('https://elsewhere.example'))->assertNotFound()->assertHeader('Content-Security-Policy', "frame-ancestors 'none'");
        $this->get('/t/w?widget=unknown')->assertNotFound();
        WebChat::saveSettings($this->mailbox, ['enabled' => false]);
        $this->get('/t/w?widget=forma')->assertNotFound();
    }

    public function testTheWindowsFilesAreBesideIt()
    {
        $this->get('/t/s')->assertOk()->assertHeader('Content-Type', 'text/css; charset=utf-8')->assertSee('.widget-bubble', false);
        // One script, without a framework of its own beside it or an import map: FruitUI with Preact, the icons, the window.
        $this->get('/t/j')->assertOk()->assertHeader('Content-Type', 'text/javascript; charset=utf-8')
            ->assertSeeInOrder(['var FruitUI=', 'window.TallportIcons = ', "document.getElementById('chat-config')"], false);
        $this->assertFileExists(public_path('t/t.js'));

        // The PHP proxy example passes on every one of them (a path it drops breaks the chat there).
        $this->assertSame(1, preg_match("#preg_match\\('(.+?)', \\\$path\\)#", file_get_contents(base_path('examples/website-chat/proxy/php/index.php')), $example));
        $paths = ['t.js'];
        foreach (\Route::getRoutes() as $route) {
            if (str_starts_with($route->uri(), 't/')) {
                $paths = array_merge($paths, $route->uri() == 't/{name}' ? explode('|', $route->wheres['name']) : [substr($route->uri(), 2)]);
            }
        }
        foreach ($paths as $path) {
            $this->assertSame(1, preg_match($example[1], $path), '/t/'.$path);
        }
    }

    /**
     * The words and icons the window's script uses are those it's given, and all of them are used.
     */
    public function testTheWindowHasItsWordsAndIcons()
    {
        $script = file_get_contents(public_path('js/webchat.js'));
        $given = array_keys($this->windowConfig($this->get('/t/w?widget=forma'))['text']);
        preg_match_all('/\btext\.(\w+)/', $script, $matches);
        // A message's state names its word.
        $this->assertEqualsCanonicalizing($given, array_values(array_unique(array_merge($matches[1], ['sending', 'waiting']))));

        preg_match('/window\.TallportIcons = (\{.*\});/s', file_get_contents(public_path('js/webchat-icons.js')), $icons);
        preg_match_all('/<\$\{Icon\} name=(?:"([a-z0-9-]+)"|\$\{[^}]*\? \'([a-z0-9-]+)\' : \'([a-z0-9-]+)\'\})/', $script, $matches);
        $this->assertEqualsCanonicalizing(array_keys(json_decode($icons[1], true)), array_values(array_unique(array_filter(array_merge($matches[1], $matches[2], $matches[3])))));
    }

    public function testAVisitorWritesAndTheTeamAnswers()
    {
        $token = $this->visitorToken();
        $this->assertSame(0, Visitor::count(), 'Nothing stored before they write.');

        $first = $this->api('POST', '/t/m', ['body' => "Where is my order?\n#1042", 'page' => self::SITE.'/orders#top'], $token)->assertOk()->json('message');
        $this->assertSame('visitor', $first['kind']);
        $this->assertSame("Where is my order?\n#1042", $first['body']);

        $visitor = Visitor::firstOrFail();
        $conversation = $visitor->conversation;
        $this->assertSame(WebChat::CHANNEL, (int) $conversation->channel);
        $this->assertSame('Website', $conversation->getChannelName());
        $this->assertSame('Where is my order? #1042', $conversation->subject);
        $this->assertSame(self::SITE.'/orders', $visitor->page);
        $this->assertSame($conversation->customer_id, Customer::getCustomerByChannel(WebChat::CHANNEL, 'v'.$visitor->id)->id);

        // The next message continues it, with a file.
        $this->api('POST', '/t/m', ['files' => [UploadedFile::fake()->createWithContent('receipt.pdf', '%PDF-1.4 receipt')]], $token)->assertOk();
        $this->assertSame(2, $conversation->threads()->where('type', Thread::TYPE_CUSTOMER)->count());
        $this->assertTrue((bool) $conversation->fresh()->has_attachments);

        // The team's reply: no email, and shown once it can't be undone; notes never.
        $reply = $this->reply($conversation);
        $this->reply($conversation, 'Internal: check the warehouse', ['is_note' => true]);
        $this->assertCount(0, $this->sentEmails());
        $this->assertEquals(\App\SendLog::STATUS_ACCEPTED, $reply->fresh()->send_status);
        $poll = $this->api('GET', '/t/m?after=0', [], $token)->assertOk();
        $this->assertSame(['visitor', 'visitor'], array_column($poll->json('messages'), 'kind'));
        $this->assertLessThan($reply->id, $poll->json('cursor'), 'The reply that can still be undone comes later.');

        $this->travel(Conversation::UNDO_TIMOUT + 1)->seconds();
        $poll = $this->api('GET', '/t/m?after='.$first['id'], [], $token)->assertOk();
        $messages = $poll->json('messages');
        $this->assertSame(['visitor', 'team'], array_column($messages, 'kind'));
        $this->assertSame(['Alex', 'A', 'Alex here, looking into it.'], [$messages[1]['author'], $messages[1]['initials'], $messages[1]['body']]);
        $this->assertSame('receipt.pdf', $messages[0]['files'][0]['name']);
        // Shown at when the visitor could see it: once Undo had passed.
        $this->assertSame($reply->created_at->copy()->addSeconds(Conversation::UNDO_TIMOUT)->toIso8601String(), $messages[1]['time']);
        $this->assertSame(1, $poll->json('unread'));
        $this->assertSame('Chat with Forma, 1 unread message', $poll->json('unread_label'));

        // Read: the unread count goes, and how far they read comes along (older answers are never news to
        // announce again: a new page, a sign-in).
        $this->assertSame(0, $poll->json('read'));
        $this->api('POST', '/t/r', ['thread_id' => $reply->id], $token)->assertOk();
        $poll = $this->api('GET', '/t/m?after=0', [], $token);
        $this->assertSame([0, $reply->id], [$poll->json('unread'), $poll->json('read')]);

        // Its file, by the link's own token (a link can't carry the visitor's).
        $file = $messages[0]['files'][0];
        $this->get('/t/'.$file['url'])->assertOk();
        $this->get('/t/f?id='.$file['id'].'&token=wrong')->assertNotFound();

        // The agent sees the page in the customer panel.
        $this->assertStringContainsString('www.forma.example/orders', json_encode($this->paneData($this->actingAs($this->agent)->get('/conversation/'.$conversation->id)), JSON_UNESCAPED_SLASHES));
    }

    /**
     * The team's reply shows once the mailbox's Undo Send is over: at once when it's Off.
     */
    public function testRepliesWaitForTheMailboxsUndoSend()
    {
        // The reply's time is in whole seconds: the travels below start from one.
        $this->freezeSecond();
        $token = $this->visitorToken();
        $this->api('POST', '/t/m', ['body' => 'Hello'], $token)->assertOk();
        $conversation = Visitor::firstOrFail()->conversation;
        $this->mailbox->setMetaParam('undo_seconds', 5, true);
        $reply = $this->reply($conversation);
        $this->travel(4)->seconds();
        $this->assertSame(['visitor'], array_column($this->api('GET', '/t/m?after=0', [], $token)->json('messages'), 'kind'));
        $this->travel(2)->seconds();
        $messages = $this->api('GET', '/t/m?after=0', [], $token)->json('messages');
        $this->assertSame(['visitor', 'team'], array_column($messages, 'kind'));
        $this->assertSame($reply->created_at->copy()->addSeconds(5)->toIso8601String(), $messages[1]['time']);

        $this->mailbox->setMetaParam('undo_seconds', 0, true);
        $now = $this->reply($conversation, 'Found it.');
        $messages = $this->api('GET', '/t/m?after='.$reply->id, [], $token)->json('messages');
        $this->assertSame([$now->id], array_column($messages, 'id'));
        $this->assertSame($now->created_at->toIso8601String(), $messages[0]['time']);

        // The AI agent's at once, whatever Undo Send is (it doesn't undo).
        $this->mailbox->setMetaParam('undo_seconds', 30, true);
        $conversation->createUserThread(\App\Ai\ChatAgent::user(), '<p>Before I hand this issue off to my human colleagues, please tell me your order number.</p>');
        $ai = $conversation->threads()->orderBy('id', 'desc')->first();
        $poll = $this->api('GET', '/t/m?after='.$now->id, [], $token);
        $this->assertSame([[$ai->id, 'AI', $ai->created_at->toIso8601String()]], array_map(fn ($message) => [$message['id'], $message['author'], $message['time']], $poll->json('messages')));
    }

    /**
     * The AI agent writing its next message (App\Ai\ChatAgent): the window says who, until it's done.
     */
    public function testTheWindowShowsTheAiWriting()
    {
        $token = $this->visitorToken();
        $this->api('POST', '/t/m', ['body' => 'Hello'], $token)->assertOk();
        $conversation = Visitor::firstOrFail()->conversation;
        $this->assertNull($this->api('GET', '/t/m?after=0', [], $token)->json('typing'));

        \App\Ai\ChatAgent::typing($conversation);
        $this->assertSame('AI', $this->api('GET', '/t/m?after=0', [], $token)->json('typing'));
        \App\Ai\ChatAgent::typing($conversation, false);
        $this->assertNull($this->api('GET', '/t/m?after=0', [], $token)->json('typing'));
    }

    public function testOnlyTheVisitorsOwnConversation()
    {
        $token = $this->visitorToken();
        $this->api('POST', '/t/m', ['body' => 'Hello'], $token)->assertOk();

        $this->api('GET', '/t/m', [], 'not-a-token-'.str_repeat('x', 40))->assertUnauthorized();
        $this->api('GET', '/t/m')->assertUnauthorized();
        $other = $this->visitorToken();
        $this->assertSame([], $this->api('GET', '/t/m?after=0', [], $other)->json('messages'));

        // Another mailbox's widget doesn't know the token.
        $mailbox = $this->createMailbox();
        WebChat::saveSettings($mailbox, ['enabled' => true, 'widget' => 'other', 'origins' => []]);
        $this->getJson('/t/m?widget=other', ['Authorization' => 'Bearer '.$token])->assertUnauthorized();

        // Only from the window: Tallport's own origin or an allowed website serving /t/ itself.
        $this->api('POST', '/t/v', [], null, ['Origin' => 'https://elsewhere.example'])->assertForbidden();
        $this->api('POST', '/t/v', [], null, ['Origin' => self::SITE])->assertOk();
    }

    public function testMessagesAreChecked()
    {
        $token = $this->visitorToken();
        $this->api('POST', '/t/m', ['body' => '  '], $token)->assertStatus(422);
        $this->api('POST', '/t/m', ['body' => str_repeat('a', WebChat::MAX_LENGTH + 1)], $token)->assertStatus(422);
        $this->api('POST', '/t/m', ['files' => array_fill(0, WebChat::MAX_FILES + 1, UploadedFile::fake()->create('a.pdf', 1))], $token)->assertStatus(422);
        $this->assertSame(0, Conversation::count());
    }

    /**
     * A conversation continues within the mailbox's Reopen Window; after it, a new one starts.
     */
    /**
     * End Chat: the conversation closes as the visitor's (the team sees who), the window says so,
     * and writing again continues it.
     */
    public function testTheVisitorEndsTheChat()
    {
        $token = $this->visitorToken();
        $this->api('POST', '/t/d', [], $token)->assertOk();
        $this->assertSame(0, Visitor::count(), 'Nothing to end before they write.');
        $this->api('POST', '/t/m', ['body' => 'Where is my order?'], $token)->assertOk();
        $conversation = Visitor::firstOrFail()->conversation;
        $this->assertTrue($this->api('GET', '/t/m?after=0', [], $token)->json('open'));

        $this->api('POST', '/t/d', [], $token)->assertOk();
        $conversation->refresh();
        $this->assertTrue($conversation->isClosed());
        $this->assertNull($conversation->closed_by_user_id);
        $line = $conversation->threads()->where('action_type', Thread::ACTION_TYPE_STATUS_CHANGED)->firstOrFail();
        $this->assertSame($conversation->customer_id, (int) $line->created_by_customer_id);
        // A visitor without a name yet.
        $this->assertSame('Customer marked as Closed', trim(strip_tags($line->getActionText('', false, true, null, $line->getActionPerson()))));
        $event = $this->paneMessage($this->actingAs($this->agent)->get('/conversation/'.$conversation->id), $line->id);
        $this->assertMatchesRegularExpression('/Customer\s*marked as Closed/', strip_tags(json_encode($event)));
        $poll = $this->api('GET', '/t/m?after=0', [], $token)->json();
        $this->assertFalse($poll['open']);
        $this->assertSame(['visitor', 'event'], array_column($poll['messages'], 'kind'));
        $this->assertSame(['ended', 'You ended the chat.'], [$poll['messages'][1]['event'], $poll['messages'][1]['body']]);
        // Once.
        $this->api('POST', '/t/d', [], $token)->assertOk();
        $this->assertSame(1, $conversation->threads()->where('action_type', Thread::ACTION_TYPE_STATUS_CHANGED)->count());

        $this->api('POST', '/t/m', ['body' => 'One more thing'], $token)->assertOk();
        $this->assertTrue($conversation->fresh()->isActive());
        $this->assertTrue($this->api('GET', '/t/m?after=0', [], $token)->json('open'));
        $this->api('POST', '/t/d', [], 'not-a-visitor-token-but-long-enough-to-check')->assertUnauthorized();
    }

    public function testANewConversationAfterTheReopenWindow()
    {
        $token = $this->visitorToken();
        $this->api('POST', '/t/m', ['body' => 'First'], $token)->assertOk();
        Conversation::query()->update(['created_at' => now()->subDays(31), 'last_reply_at' => now()->subDays(31)]);
        $this->api('POST', '/t/m', ['body' => 'Much later'], $token)->assertOk();

        $this->assertSame(2, Conversation::where('channel', WebChat::CHANNEL)->count());
        $this->assertSame(1, Conversation::where('channel', WebChat::CHANNEL)->distinct()->count('customer_id'), 'The same customer.');
        $this->assertSame(['Much later'], array_column($this->api('GET', '/t/m?after=0', [], $token)->json('messages'), 'body'));
    }

    public function testStartingVisitorsIsLimited()
    {
        for ($i = 0; $i < 30; $i++) {
            $this->api('POST', '/t/v')->assertOk();
        }
        $this->api('POST', '/t/v')->assertStatus(429);
    }

    /**
     * A website's proxy for /t/: the visitor's address it passes on counts only with the proxy secret.
     */
    public function testAProxyWithItsSecret()
    {
        $secret = WebChat::secret($this->mailbox, 'proxy_secret');
        $ip = fn (array $headers) => WebChat::clientIp(\Illuminate\Http\Request::create('/t/v', 'POST', [], [], [], $headers), $this->mailbox);

        $this->assertSame('203.0.113.7', $ip(['HTTP_X_FORWARDED_FOR' => '203.0.113.7, 10.0.0.2', 'HTTP_X_TALLPORT_PROXY' => $secret, 'REMOTE_ADDR' => '198.51.100.1']));
        $this->assertSame('198.51.100.1', $ip(['HTTP_X_FORWARDED_FOR' => '203.0.113.7', 'HTTP_X_TALLPORT_PROXY' => 'wrong', 'REMOTE_ADDR' => '198.51.100.1']));
        $this->assertSame('198.51.100.1', $ip(['HTTP_X_FORWARDED_FOR' => '203.0.113.7', 'REMOTE_ADDR' => '198.51.100.1']));
        $this->assertSame('198.51.100.1', $ip(['HTTP_X_FORWARDED_FOR' => 'not-an-ip', 'HTTP_X_TALLPORT_PROXY' => $secret, 'REMOTE_ADDR' => '198.51.100.1']));

        // Each proxied visitor has their own limit.
        for ($i = 0; $i < 30; $i++) {
            $this->api('POST', '/t/v', [], null, ['X-Tallport-Proxy' => $secret, 'X-Forwarded-For' => '203.0.113.7'])->assertOk();
        }
        $this->api('POST', '/t/v', [], null, ['X-Tallport-Proxy' => $secret, 'X-Forwarded-For' => '203.0.113.7'])->assertStatus(429);
        $this->api('POST', '/t/v', [], null, ['X-Tallport-Proxy' => $secret, 'X-Forwarded-For' => '203.0.113.8'])->assertOk();

        // Shown and rotated on the settings page.
        $this->assertSame($secret, $this->webChatPage()['channel']['proxySecret']);
        $rotated = $this->mailboxApi($this->admin, 'MailboxWebChat/newSecret', ['mailboxId' => (string) $this->mailbox->id, 'secret' => 'proxy'])['secret'];
        $this->assertNotSame($secret, $rotated);
        $this->assertSame($rotated, WebChat::secret($this->mailbox->fresh(), 'proxy_secret'));
    }

    /**
     * The greeting: the mailbox's (Tallport's, in the visitor's language and by name once signed
     * in; its own, by language, with its variables; or none), or the website chat's own or none.
     */
    public function testGreetings()
    {
        $this->get('/t/w?widget=forma')->assertSee('Hi, how can we help?');
        $token = $this->visitorToken();
        $this->api('POST', '/t/i', ['identity' => $this->signed(['sub' => 'acct-42', 'name' => 'Lena Novak'])], $token)->assertOk();
        $this->assertSame('Hi Lena, how can we help?', $this->api('GET', '/t/m', [], $token)->json('greeting'));

        // The mailbox's own (App\AutoReply\ChannelMessages), in languages.
        $greeting = fn (array $mailbox, array $webchat = ['mode' => 'mailbox', 'texts' => []]) => \App\AutoReply\ChannelMessages::saveSettings($this->mailbox, ['greeting' => $mailbox, 'channels' => ['webchat' => ['greeting' => $webchat]]]);
        $greeting(['mode' => 'own', 'texts' => ['' => 'Hello {%customer.firstName,fallback=there%}, welcome to {%mailbox.name%}.', 'nl' => 'Hallo {%customer.firstName,fallback=daar%}!']]);
        $this->assertSame('Hello Lena, welcome to Forma.', $this->api('GET', '/t/m', [], $token)->json('greeting'));
        $this->assertSame('Hallo Lena!', $this->api('GET', '/t/m', [], $token, ['Accept-Language' => 'nl-NL'])->json('greeting'));
        $this->get('/t/w?widget=forma')->assertSee('Hello there, welcome to Forma.');
        $this->get('/t/w?widget=forma', ['Accept-Language' => 'nl'])->assertSee('Hallo daar!');

        // The website chat's own.
        $greeting(['mode' => 'tallport', 'texts' => []], ['mode' => 'own', 'texts' => ['' => 'Welcome to the shop.']]);
        $this->assertSame('Welcome to the shop.', $this->api('GET', '/t/m', [], $token)->json('greeting'));

        // None: the mailbox has none, or the chat doesn't take it.
        $greeting(['mode' => 'off', 'texts' => []]);
        $this->assertSame('', $this->api('GET', '/t/m', [], $token)->json('greeting'));
        $greeting(['mode' => 'tallport', 'texts' => []], ['mode' => 'off', 'texts' => []]);
        $this->assertSame('', $this->api('GET', '/t/m', [], $token)->json('greeting'));

        // Its page links to its part of the Greeting page.
        $this->assertContains(
            ['label' => 'Greeting', 'value' => 'None', 'url' => route('mailboxes.greeting', ['id' => $this->mailbox->getSlug()]).'#greeting-webchat'],
            $this->webChatPage()['channel']['automaticMessages']
        );
    }

    /**
     * The mailbox's auto reply on the website chat (when the chat takes it): after the visitor's
     * first message, the window shows it as the team's, once.
     */
    public function testAutoReply()
    {
        $this->mailbox->auto_reply_enabled = true;
        $this->mailbox->auto_reply_subject = 'Thanks';
        $this->mailbox->auto_reply_message = '<p>We got it.</p>';
        $this->mailbox->save();
        $token = $this->visitorToken();
        $this->api('POST', '/t/m', ['body' => 'Hello'], $token)->assertOk();
        $this->api('POST', '/t/m', ['body' => 'Are you there?'], $token)->assertOk();

        $team = collect($this->api('GET', '/t/m', [], $token)->json('messages'))->where('kind', 'team')->values();
        $this->assertCount(1, $team);
        $this->assertSame('We got it.', $team[0]['body']);
        $this->assertSame('Forma', $team[0]['author']);
    }

    /**
     * The browser's first language is the customer's, until detected in what they write; an
     * agent's choice stands.
     */
    public function testTheBrowsersLanguage()
    {
        $token = $this->visitorToken();
        $this->api('POST', '/t/m', ['body' => 'Hello', 'language' => 'en-GB'], $token)->assertOk();
        $customer = Visitor::firstOrFail()->customer;
        $this->assertSame('en', $customer->language);
        $this->assertTrue((bool) $customer->getMeta(\App\Ai\ChatTranslation::FROM_BROWSER));

        // Detected in their message: that one.
        \App\Ai\ChatTranslation::setCustomerLanguage($customer, 'nl');
        $customer->refresh();
        $this->assertSame('nl', $customer->language);
        $this->assertNull($customer->getMeta(\App\Ai\ChatTranslation::FROM_BROWSER));
        // And then no detection replaces it.
        \App\Ai\ChatTranslation::setCustomerLanguage($customer, 'de');
        $this->assertSame('nl', $customer->fresh()->language);

        // An agent's choice: the browser doesn't change it.
        $other = $this->createCustomer('casey@customer.example.org');
        \App\Ai\ChatTranslation::setCustomerLanguage($other, 'fr', true);
        \App\Ai\ChatTranslation::setCustomerLanguageFromBrowser($other, 'de-DE');
        $this->assertSame('fr', $other->fresh()->language);

        // Signing in, for a customer without one; regions map to Tallport's languages.
        $this->api('POST', '/t/i', ['identity' => $this->signed(['sub' => 'acct-9']), 'language' => 'zh-TW'])->assertOk();
        $this->assertSame('zh-Hant', Customer::getCustomerByChannel(WebChat::CHANNEL, 's:acct-9')->language);
    }

    /**
     * Images, by their contents, show as thumbnails and open in the browser; anything else downloads.
     */
    public function testImagesAsThumbnails()
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
        $token = $this->visitorToken();
        $this->api('POST', '/t/m', ['files' => [
            UploadedFile::fake()->createWithContent('photo.png', $png),
            UploadedFile::fake()->createWithContent('drawing.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'),
            UploadedFile::fake()->createWithContent('fake.png', '<html><script>alert(1)</script></html>'),
        ]], $token)->assertOk();
        $files = collect($this->api('GET', '/t/m?after=0', [], $token)->json('messages.0.files'))->keyBy('name');

        $this->assertNotNull($files['photo.png']['thumbnail']);
        $this->get('/t/'.$files['photo.png']['url'])->assertOk()->assertHeader('Content-Type', 'image/png')->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Content-Disposition', 'inline; filename=photo.png');
        $this->get('/t/'.$files['photo.png']['thumbnail'])->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');

        foreach ($files->except('photo.png') as $name => $file) {
            $this->assertNull($file['thumbnail'], $name);
            $this->assertStringStartsWith('attachment', $this->get('/t/'.$file['url'])->assertOk()->headers->get('Content-Disposition'), $name);
        }
    }

    /**
     * The mailbox's image beside its name and on its own messages (the greeting too), an agent's
     * photo on theirs, both from beside the window; their initials without them.
     */
    public function testTeamImages()
    {
        $token = $this->visitorToken();
        $this->api('POST', '/t/m', ['body' => 'Is the shop open today?'], $token)->assertOk();
        $conversation = Visitor::firstOrFail()->conversation;
        $this->reply($conversation);
        // Without an agent (a workflow's, say): the mailbox's own.
        \DB::table('threads')->where('id', $this->reply($conversation, 'Closed on Sundays.')->id)->update(['created_by_user_id' => null]);
        $this->travel(Conversation::UNDO_TIMOUT + 1)->seconds();
        $team = function () use ($token) {
            return array_map(fn ($message) => [$message['team'], $message['author'], $message['initials'], $message['photo']], array_slice($this->api('GET', '/t/m?after=0', [], $token)->json('messages'), 1));
        };

        $this->assertNull($this->windowConfig($this->get('/t/w?widget=forma'))['teamPhoto']);
        $this->assertSame([[false, 'Alex', 'A', null], [true, 'Forma', 'F', null]], $team());

        $this->mailbox->savePhoto(UploadedFile::fake()->image('forma.png', 300, 300));
        $this->mailbox->save();
        $this->agent->photo_url = $this->agent->savePhoto(UploadedFile::fake()->image('alex.jpg', 100, 100));
        $this->agent->save();
        $mailbox_photo = 'a?m='.$this->mailbox->photo_url;
        $agent_photo = 'a?u='.$this->agent->photo_url;

        $this->assertSame($mailbox_photo, $this->windowConfig($this->get('/t/w?widget=forma'))['teamPhoto']);
        $this->assertSame([[false, 'Alex', 'A', $agent_photo], [true, 'Forma', 'F', $mailbox_photo]], $team());
        foreach ([$mailbox_photo, $agent_photo] as $photo) {
            $this->get('/t/'.$photo)->assertOk()->assertHeader('Content-Type', 'image/jpeg')->assertHeader('X-Content-Type-Options', 'nosniff')
                ->assertHeader('Cache-Control', 'immutable, max-age=31536000, public');
        }
        $this->get('/t/a?m=../users/'.$this->agent->photo_url)->assertNotFound();
        $this->get('/t/a?u=missing.jpg')->assertNotFound();
        $this->get('/t/a')->assertNotFound();

        // Set with the mailbox, for every channel: the Website Chat settings have no image of their own.
        $this->actingAs($this->admin)->get(route('mailboxes.web_chat', ['id' => $this->mailbox->id]))->assertOk()
            ->assertDontSee($this->mailbox->getPhotoUrl());
        $this->assertNotContains('photoUrl', array_keys($this->webChatPage()['channel']));
    }

    /**
     * Nothing is stored until someone writes, and a new chat needs its proof of work.
     */
    public function testNothingStoredUntilAProvenFirstMessage()
    {
        $token = $this->visitorToken();
        $this->api('GET', '/t/m?after=0', [], $token)->assertOk()->assertJson(['messages' => []]);
        $this->api('POST', '/t/r', ['thread_id' => 1], $token)->assertOk();
        $this->assertSame(0, Visitor::count());

        $this->api('POST', '/t/m', ['body' => 'Hello', 'proof' => ''], $token)->assertStatus(428)->assertJsonStructure(['challenge' => ['challenge', 'difficulty']]);
        $proof = $this->proof();
        $this->api('POST', '/t/m', ['body' => 'Hello', 'proof' => $proof], $token)->assertOk();
        $this->assertSame(1, Visitor::count());

        // A proof works once; a first message the moment the window loaded needs a harder one.
        $other = $this->visitorToken();
        $this->api('POST', '/t/m', ['body' => 'Hi', 'proof' => $proof], $other)->assertStatus(428);
        $harder = $this->api('POST', '/t/m', ['body' => 'Hi', 'elapsed' => 300], $other)->assertStatus(428)->json('challenge.difficulty');
        $this->assertSame(\App\WebChat\Spam::DIFFICULTY + 4, $harder);
        $this->api('POST', '/t/m', ['body' => 'Hi', 'elapsed' => 300, 'proof' => $this->proof($harder)], $other)->assertOk();
        $this->getJson('/t/p?widget=forma')->assertOk()->assertJson(['difficulty' => \App\WebChat\Spam::DIFFICULTY]);

        // A field only bots fill in (a password manager might): a harder proof, so a person still gets through.
        $filled = $this->visitorToken();
        $this->assertSame(\App\WebChat\Spam::DIFFICULTY + 4, $this->api('POST', '/t/m', ['body' => 'Hi', 'website' => 'https://lena.example'], $filled)->assertStatus(428)->json('challenge.difficulty'));
        $this->api('POST', '/t/m', ['body' => 'Hi', 'website' => 'https://lena.example', 'proof' => $this->proof(\App\WebChat\Spam::DIFFICULTY + 4)], $filled)->assertOk();
        $this->assertSame(3, Conversation::count());
    }

    /**
     * The widget's hourly limit on new chats: the button goes for new visitors; those who write keep their chat.
     */
    public function testNewChatsLimit()
    {
        WebChat::saveSettings($this->mailbox, ['limit_new_chats' => 2]);
        $first = $this->visitorToken();
        $this->api('POST', '/t/m', ['body' => 'One'], $first)->assertOk();
        $this->api('POST', '/t/m', ['body' => 'Two'], $this->visitorToken())->assertOk();

        $this->api('POST', '/t/m', ['body' => 'Three'], $this->visitorToken())->assertStatus(503)->assertJson(['unavailable' => true]);
        $this->assertFalse(\App\WebChat\Spam::available($this->mailbox));
        $this->assertFalse($this->windowConfig($this->get('/t/w?widget=forma'))['available']);
        $this->api('POST', '/t/m', ['body' => 'Still here'], $first)->assertOk();
        $this->assertSame(2, Conversation::count());
    }

    /**
     * Writing too fast, or too many files: how long to wait.
     */
    public function testWaitingOverALimit()
    {
        $token = $this->visitorToken();
        for ($i = 0; $i < \App\WebChat\Spam::VISITOR_PER_MINUTE; $i++) {
            $this->api('POST', '/t/m', ['body' => 'Message '.$i], $token)->assertOk();
        }
        $wait = $this->api('POST', '/t/m', ['body' => 'One more'], $token)->assertStatus(429)->json();
        $this->assertSame('messages', $wait['kind']);
        $this->assertGreaterThan(0, $wait['wait']);

        WebChat::saveSettings($this->mailbox, ['limit_uploads_mb' => 1]);
        $other = $this->visitorToken();
        $file = fn () => UploadedFile::fake()->createWithContent('notes.txt', str_repeat('a', 600 * 1024));
        $this->api('POST', '/t/m', ['files' => [$file()]], $other)->assertOk();
        $this->assertSame('files', $this->api('POST', '/t/m', ['files' => [$file()]], $other)->assertStatus(429)->json('kind'));
    }

    /**
     * Block Visitor (or marking as spam): their messages, and those from their address, are taken
     * and dropped; unblocked, they count again.
     */
    public function testBlockingAVisitor()
    {
        $token = $this->visitorToken();
        $this->api('POST', '/t/m', ['body' => 'Hello'], $token)->assertOk();
        $conversation = Visitor::firstOrFail()->conversation;

        // The toolbar's Block Visitor (Details/set).
        $block = fn ($on) => $this->result('Details/set', ['update' => [(string) $conversation->id => ['visitor/isBlocked' => $on]]]);
        $block(true);
        $this->assertTrue(\App\WebChat\Spam::isBlocked($conversation));
        $this->assertTrue($this->result('Details/get', ['ids' => [(string) $conversation->id], 'properties' => ['visitor']])['list'][0]['visitor']['isBlocked']);
        $this->api('POST', '/t/m', ['body' => 'Spam'], $token)->assertOk()->assertJson(['message' => ['id' => null]]);
        $this->api('POST', '/t/m', ['body' => 'Spam from a new visitor'], $this->visitorToken())->assertOk()->assertJson(['message' => ['id' => null]]);
        $this->assertSame(1, \App\Thread::where('type', Thread::TYPE_CUSTOMER)->count());

        $block(false);
        $this->api('POST', '/t/m', ['body' => 'Sorry'], $token)->assertOk()->assertJsonPath('message.body', 'Sorry');
        $this->assertNotNull($this->api('GET', '/t/m', [], $token)->json('messages.1.id'));

        // Marked as spam: blocked too.
        $conversation->fresh()->changeStatus(Conversation::STATUS_SPAM, $this->agent);
        $this->assertTrue(\App\WebChat\Spam::isBlocked($conversation));
    }

    public function testSettings()
    {
        $mailbox = $this->createMailbox([], ['name' => 'Studio']);
        $chat = $this->webChatPage($mailbox)['channel'];
        $this->assertSame([false, [], 'blue', ['newChats' => 30, 'messages' => 300, 'uploadsMb' => 200], null, null], [
            $chat['isEnabled'], $chat['origins'], $chat['accent'], $chat['limits'], $chat['snippet'], $chat['proxySecret'],
        ]);
        // Admins only.
        $this->actingAs($this->agent)->get(route('mailboxes.web_chat', ['id' => $mailbox->id]))->assertForbidden();
        $this->assertSame([(string) $mailbox->id], $this->mailboxApi($this->agent, 'MailboxWebChat/get', ['ids' => [(string) $mailbox->id]])['notFound']);
        $this->assertSame('notFound', $this->changeWebChat($this->agent, $mailbox, ['isEnabled' => true])['type']);
        $this->assertSame(['error' => 'forbidden'], $this->mailboxApi($this->agent, 'MailboxWebChat/newSecret', ['mailboxId' => (string) $mailbox->id, 'secret' => 'identity']));

        $this->assertNull($this->changeWebChat($this->admin, $mailbox, [
            'isEnabled' => true, 'origins' => ['studio.example', 'https://www.studio.example:443/shop', 'http://localhost:8080', ''], 'accent' => 'purple',
            'replyTime' => ' We usually reply within an hour ', 'limits' => ['newChats' => 5, 'messages' => null, 'uploadsMb' => 50],
        ]));
        $settings = WebChat::settings($mailbox->fresh());
        $this->assertTrue($settings['enabled']);
        $this->assertMatchesRegularExpression('/^[a-z0-9]{12}$/', $settings['widget']);
        $this->assertSame(['https://studio.example', 'https://www.studio.example', 'http://localhost:8080'], $settings['origins']);
        $this->assertSame(['purple', 'We usually reply within an hour'], [$settings['accent'], $settings['reply_time']]);
        $this->assertSame(['new_chats' => 5, 'messages' => 300, 'uploads_mb' => 50], \App\WebChat\Spam::limits($mailbox->fresh()), 'Empty: the default.');
        $chat = $this->webChatPage($mailbox)['channel'];
        $this->assertStringContainsString("tallport('init', { widget: '".$settings['widget']."' });", $chat['snippet']);
        $this->assertSame(url('/t/w').'?widget='.$settings['widget'], $chat['link']);

        // Refused as a whole, saying why on its row.
        $refused = $this->changeWebChat($this->admin, $mailbox, ['isEnabled' => false, 'origins' => ['not a website'], 'limits' => ['newChats' => 0]]);
        $this->assertSame(['origins', 'limits'], $refused['properties']);
        $this->assertSame('Not a website address: not a website', $refused['messages']['origins']);
        $this->assertSame('The New Chats must be at least 1.', $refused['messages']['limits/newChats']);
        $this->assertSame(['origins', 'accent'], $this->changeWebChat($this->admin, $mailbox, ['accent' => 'teal', 'origins' => 'studio.example'])['properties']);
        $this->assertSame(['accent'], $this->changeWebChat($this->admin, $mailbox, ['accent' => 'teal'])['properties']);
        $this->assertSame(['color'], $this->changeWebChat($this->admin, $mailbox, ['color' => 'teal'])['properties']);
        $this->assertTrue(WebChat::settings($mailbox->fresh())['enabled'], 'Nothing saved.');

        // A change on its own keeps the rest.
        $this->assertNull($this->changeWebChat($this->admin, $mailbox, ['isEnabled' => false]));
        $after = WebChat::settings($mailbox->fresh());
        $this->assertSame([false, $settings['widget'], $settings['origins'], 'purple'], [$after['enabled'], $after['widget'], $after['origins'], $after['accent']], 'The widget ID stays.');
    }

    /**
     * Its Website Chat page's data, its settings as 'channel'.
     */
    protected function webChatPage($mailbox = null)
    {
        $data = $this->mailboxesPage($this->actingAs($this->admin)->get(route('mailboxes.web_chat', ['id' => ($mailbox ?? $this->mailbox)->id])));
        $data['channel'] = $data['channel']['list'][0];

        return $data;
    }

    protected function changeWebChat($user, $mailbox, array $patch)
    {
        $result = $this->mailboxApi($user, 'MailboxWebChat/set', ['update' => [(string) $mailbox->id => $patch]]);
        $this->assertArrayNotHasKey('error', $result, json_encode($result));

        return $result['notUpdated'][(string) $mailbox->id] ?? null;
    }

    protected function signed(array $claims, $secret = null)
    {
        return \App\WebChat\Identity::sign($claims + ['exp' => time() + 600], $secret ?? \App\WebChat\Identity::secret($this->mailbox));
    }

    /**
     * Signed in on the website: what they wrote moves to their account, and on another browser
     * they get their chat back; someone else on the same browser starts afresh.
     */
    public function testSignedInVisitors()
    {
        $token = $this->visitorToken();
        $this->api('POST', '/t/m', ['body' => 'Hello, before signing in'], $token)->assertOk();
        $anonymous = Visitor::firstOrFail()->customer;

        $identity = $this->signed(['sub' => 'acct-42', 'email' => 'Lena@Example.org', 'name' => 'Lena Novak', 'data' => ['plan' => 'Pro', 'nested' => ['ignored']]]);
        $this->assertNull($this->api('POST', '/t/i', ['identity' => $identity], $token)->assertOk()->json('token'), 'The same visitor.');
        $visitor = Visitor::firstOrFail();
        $customer = $visitor->customer;
        $this->assertSame(['lena@example.org', 'Lena', 'Novak'], [$customer->getMainEmail(), $customer->first_name, $customer->last_name]);
        $this->assertNull(Customer::find($anonymous->id), 'Merged into their account.');
        $this->assertSame($customer->id, $visitor->conversation->customer_id);
        $this->assertSame($customer->id, Customer::getCustomerByChannel(WebChat::CHANNEL, 's:acct-42')->id);
        // What the website says about them, in the inspector (Details/get).
        $this->assertSame([['name' => 'Plan', 'value' => 'Pro']], $this->result('Details/get', ['ids' => [(string) $visitor->conversation_id]])['list'][0]['visitor']['data']);

        // Another browser: their chat back.
        $phone = $this->api('POST', '/t/i', ['identity' => $this->signed(['sub' => 'acct-42'])])->assertOk()->json('token');
        $this->assertSame(['Hello, before signing in'], array_column($this->api('GET', '/t/m?after=0', [], $phone)->json('messages'), 'body'));

        // Someone else on the first browser: a new visitor, nothing of Lena's.
        $other = $this->api('POST', '/t/i', ['identity' => $this->signed(['sub' => 'acct-7'])], $token)->assertOk()->json('token');
        $this->assertNotNull($other);
        $this->assertSame([], $this->api('GET', '/t/m?after=0', [], $other)->json('messages'));

        // An address the website vouches for finds the customer with it.
        $casey = $this->createCustomer('casey@customer.example.org');
        $this->api('POST', '/t/i', ['identity' => $this->signed(['sub' => 'acct-9', 'email' => 'casey@customer.example.org'])])->assertOk();
        $this->assertSame($casey->id, Customer::getCustomerByChannel(WebChat::CHANNEL, 's:acct-9')->id);
    }

    public function testOnlyValidSignaturesCount()
    {
        $secret = \App\WebChat\Identity::secret($this->mailbox);
        $customers = Customer::count();
        foreach ([
            'wrong secret' => $this->signed(['sub' => 'a'], 'another-secret'),
            'expired'      => $this->signed(['sub' => 'a', 'exp' => time() - 3600]),
            'too long'     => $this->signed(['sub' => 'a', 'exp' => time() + 3 * 86400]),
            'no exp'       => \App\WebChat\Identity::sign(['sub' => 'a'], $secret),
            'no sub'       => $this->signed(['email' => 'a@example.org']),
            'alg none'     => rtrim(strtr(base64_encode('{"alg":"none"}'), '+/', '-_'), '=').'.'.rtrim(strtr(base64_encode(json_encode(['sub' => 'a', 'exp' => time() + 60])), '+/', '-_'), '=').'.',
            'garbage'      => 'not.a.token',
        ] as $case => $identity) {
            $this->api('POST', '/t/i', ['identity' => $identity])->assertStatus(422);
        }
        $this->assertSame($customers, Customer::count(), 'Nobody matched or made.');

        // The PHP example in examples/website-chat signs tokens Tallport takes.
        require_once base_path('examples/website-chat/sign-in/sign.php');
        $this->assertSame('acct-1', \App\WebChat\Identity::verify(tallport_token(['sub' => 'acct-1'], $secret), $secret)['sub']);

        // Rotated: the old secret no longer signs.
        $old = $this->signed(['sub' => 'a']);
        $this->assertSame($secret, $this->webChatPage()['channel']['identitySecret']);
        $this->mailboxApi($this->admin, 'MailboxWebChat/newSecret', ['mailboxId' => (string) $this->mailbox->id, 'secret' => 'identity']);
        $this->assertNotSame($secret, \App\WebChat\Identity::secret($this->mailbox->fresh()));
        $this->api('POST', '/t/i', ['identity' => $old])->assertStatus(422);
        $this->assertTrue(WebChat::settings($this->mailbox->fresh())['enabled'], 'Rotating changes nothing else.');
    }

    protected function codeFrom($email)
    {
        $sent = collect($this->sentEmailsTo($email))->last();
        $this->assertNotNull($sent, 'A code was sent to '.$email);
        preg_match('/\b(\d{6})\b/', $sent->getSubject(), $match);

        return $match[1];
    }

    /**
     * "Get the reply by email": the address counts once the code from it is entered.
     */
    public function testEmailCodes()
    {
        $token = $this->visitorToken();
        $this->api('POST', '/t/e', ['email' => 'lena@example.org'], $token)->assertStatus(422)->assertJson(['message' => 'Write a message first.']);
        $this->api('POST', '/t/m', ['body' => 'My secret order details'], $token)->assertOk();

        $this->api('POST', '/t/e', ['email' => 'not an address'], $token)->assertStatus(422);
        $this->api('POST', '/t/e', ['email' => 'Lena@Example.org'], $token)->assertOk()->assertJson(['pending' => 'lena@example.org', 'codes_left' => 2, 'email' => null]);
        $sent = collect($this->sentEmailsTo('lena@example.org'))->last();
        $this->assertStringNotContainsString('secret order', $sent->getBody(), 'Only the code and the team.');
        $this->assertStringContainsString('Forma', $sent->getBody());
        $code = $this->codeFrom('lena@example.org');

        // Not yet: the address doesn't count, and a wrong code says so.
        $this->assertNull($this->api('GET', '/t/m', [], $token)->json('email'));
        $this->api('POST', '/t/c', ['code' => $code == '000000' ? '111111' : '000000'], $token)->assertStatus(422);

        // Send Again: three codes in all; the latest works.
        $this->api('POST', '/t/e', ['email' => 'lena@example.org'], $token)->assertOk()->assertJson(['codes_left' => 1]);
        $this->api('POST', '/t/e', ['email' => 'lena@example.org'], $token)->assertOk()->assertJson(['codes_left' => 0]);
        $this->api('POST', '/t/e', ['email' => 'lena@example.org'], $token)->assertStatus(422);
        $this->api('POST', '/t/c', ['code' => $code], $token)->assertStatus(422);
        $this->api('POST', '/t/c', ['code' => $this->codeFrom('lena@example.org')], $token)->assertOk()->assertJson(['email' => 'lena@example.org', 'pending' => null]);

        $visitor = Visitor::firstOrFail();
        $this->assertSame('lena@example.org', WebChat::email($visitor->customer));
        $this->assertSame('lena@example.org', $visitor->conversation->customer_email);
        $this->assertSame('lena@example.org', $this->api('GET', '/t/m', [], $token)->json('email'));
    }

    public function testAConfirmedAddressFindsItsCustomer()
    {
        $casey = $this->createCustomer('casey@customer.example.org');
        $token = $this->visitorToken();
        $this->api('POST', '/t/m', ['body' => 'Hello'], $token)->assertOk();
        $this->api('POST', '/t/e', ['email' => 'casey@customer.example.org'], $token)->assertOk();
        $this->api('POST', '/t/c', ['code' => $this->codeFrom('casey@customer.example.org')], $token)->assertOk();

        $this->assertSame($casey->id, Visitor::firstOrFail()->customer_id);
        $this->assertSame($casey->id, Visitor::firstOrFail()->conversation->customer_id);

        // An address row left without its customer is taken over.
        \DB::table('emails')->insert(['email' => 'left@example.org', 'customer_id' => 999999]);
        $left = $this->visitorToken();
        $this->api('POST', '/t/m', ['body' => 'Hi'], $left)->assertOk();
        $this->api('POST', '/t/e', ['email' => 'left@example.org'], $left)->assertOk();
        $this->api('POST', '/t/c', ['code' => $this->codeFrom('left@example.org')], $left)->assertOk()->assertJson(['email' => 'left@example.org']);

        // Unconfirmed addresses are forgotten when their code expires.
        $other = $this->visitorToken();
        $this->api('POST', '/t/m', ['body' => 'Hi'], $other)->assertOk();
        $this->api('POST', '/t/e', ['email' => 'someone@example.org'], $other)->assertOk();
        $this->travel(61)->minutes();
        $this->assertSame(1, \App\WebChat\EmailCode::forgetExpired());
        $this->assertNull(Visitor::whereNotNull('pending_email')->first());
    }

    /**
     * A reply the visitor doesn't see also goes by email; answering it moves the conversation to
     * email, and writing in the chat brings it back.
     */
    public function testUnseenRepliesGoByEmail()
    {
        $token = $this->visitorToken();
        $this->api('POST', '/t/i', ['identity' => $this->signed(['sub' => 'acct-42', 'email' => 'lena@example.org', 'name' => 'Lena Novak'])], $token)->assertOk();
        $this->api('POST', '/t/m', ['body' => 'Where is my order?'], $token)->assertOk();
        $visitor = Visitor::firstOrFail();
        $conversation = $visitor->conversation;

        // While they're around (the reply's own job ran at once here): no email.
        $reply = $this->reply($conversation, 'It ships tomorrow.');
        $this->assertCount(0, $this->sentEmailsTo('lena@example.org'));

        // Gone from the website: by email. Their tab in the background still asks, but that isn't being there.
        Visitor::query()->update(['last_seen_at' => now()->subMinutes(10)]);
        $this->api('GET', '/t/m?hidden=1', [], $token)->assertOk();
        $this->assertTrue(Visitor::firstOrFail()->last_seen_at->lt(now()->subMinutes(5)));
        (new \App\Jobs\EmailWebChatReply($reply->id))->handle();
        $emails = $this->sentEmailsTo('lena@example.org');
        $this->assertCount(1, $emails);
        $this->assertStringContainsString('It ships tomorrow.', $emails[0]->getBody());

        // Seen in the chat: not again.
        $visitor->refresh()->update(['read_thread_id' => $reply->id]);
        (new \App\Jobs\EmailWebChatReply($reply->id))->handle();
        $this->assertCount(1, $this->sentEmailsTo('lena@example.org'));

        // Answered by email: the conversation is an email conversation now, still in the chat.
        $message_id = trim((string) $emails[0]->getHeaders()->get('Message-ID')->getFieldBody(), '<>');
        $this->receiveEmail($this->mailbox, $this->makeEmail([
            'from' => 'Lena Novak <lena@example.org>', 'to' => $this->mailbox->email, 'subject' => 'Re: Where is my order?',
            'in_reply_to' => $message_id, 'body' => 'Thanks, tomorrow is fine.',
        ]));
        $conversation->refresh();
        $this->assertNull($conversation->channel);
        $this->assertSame(2, $conversation->threads()->where('type', Thread::TYPE_CUSTOMER)->count());
        $this->travel(Conversation::UNDO_TIMOUT + 1)->seconds();
        $this->assertContains('Thanks, tomorrow is fine.', array_column($this->api('GET', '/t/m', [], $token)->json('messages'), 'body'));

        // Back in the chat.
        $this->api('POST', '/t/m', ['body' => 'One more thing'], $token)->assertOk();
        $this->assertSame(WebChat::CHANNEL, (int) $conversation->fresh()->channel);
    }

    public function testRetentionAndMerging()
    {
        $token = $this->visitorToken();
        $this->api('POST', '/t/m', ['body' => 'Hello'], $token)->assertOk();
        $visitor = Visitor::firstOrFail();

        $other = $this->createCustomer('casey@customer.example.org');
        $other->mergeWith($visitor->customer, $this->admin);
        $this->assertSame($other->id, $visitor->fresh()->customer_id);

        \App\Option::set('retention_enabled', true);
        $this->travel(13)->months();
        \App\Retention\Retention::deleteVisitors();
        $this->assertNull($visitor->fresh());
    }
}
