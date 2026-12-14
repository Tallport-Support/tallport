<?php

namespace Tests\Feature;

use App\Conversation;
use App\Misc\ExternalImages;
use App\Thread;
use Tests\FeatureTestCase;

/**
 * Images from other servers in customers' messages aren't loaded until an
 * agent shows them.
 */
class ExternalImagesTest extends FeatureTestCase
{
    public function testOriginalBodiesDoNotLoadBlockedRemoteImages()
    {
        $agent = $this->createUser();
        $mailbox = $this->createMailbox([$agent]);
        $this->receiveEmail($mailbox, $this->makeEmail([
            'from' => 'Casey <casey@customer.example.org>', 'to' => $mailbox->email, 'subject' => 'Remote image', 'html' => true,
            'body' => '<p>Hello <img src="https://tracker.example/p.gif"></p>',
        ]));
        $conversation = Conversation::where('mailbox_id', $mailbox->id)->first();
        $thread = $conversation->threads()->where('type', Thread::TYPE_CUSTOMER)->first();
        $thread->body_original = $thread->body;
        $thread->saveQuietly();

        $response = $this->actingAs($agent)->followingRedirects()->get('/conversation/'.$conversation->id)->assertOk()
            ->assertDontSee('<img src="https://tracker.example/p.gif"', false);
        $this->assertSame(1, $this->paneMessage($response, $thread->id)['externalImages']['count'], 'Images from other servers are not shown.');

        // Shown for the message: in the original too.
        $thread->setMeta(\App\Misc\ExternalImages::META_KEY, 1);
        $thread->saveQuietly();
        $this->assertStringContainsString('<img src="https://tracker.example/p.gif"', \App\Misc\ExternalImages::original($thread->fresh()));
    }

    public function testWhatIsBlocked()
    {
        $here = rtrim(config('app.url'), '/');
        [$html, $count] = ExternalImages::block(
            '<p><img src="https://tracker.example/p.gif" width="1" alt="x">'
            .'<img src="'.$here.'/storage/attachment/1/2/3/a.png?id=1&amp;token=t">'
            .'<img src="data:image/png;base64,AAAA"><img src="cid:logo"><img src="/img/logo.png">'
            .'<img src=http://unquoted.example/p.gif><img srcset="a.png 1x, //cdn.example/b.png 2x">'
            .'<table background="https://bg.example/x.png"><tr><td style="background:url(\'https://bg.example/y.png\')">x</td></tr></table>'
            .'<video poster="https://v.example/poster.jpg"></video></p>'
            .'<style>.a { background: url(https://css.example/z.png); } @import url("https://css.example/more.css");</style>'
        );

        $this->assertSame(8, $count);
        $this->assertStringContainsString('data-blocked-src="https://tracker.example/p.gif" width="1" alt="x"', $html);
        $this->assertStringContainsString('<img src="'.$here.'/storage/attachment/', $html);
        $this->assertStringContainsString('src="data:image/png', $html);
        $this->assertStringContainsString('src="cid:logo"', $html);
        $this->assertStringContainsString('src="/img/logo.png"', $html);
        $this->assertStringContainsString('data-blocked-src=http://unquoted.example', $html);
        $this->assertStringContainsString('data-blocked-srcset=', $html);
        $this->assertStringContainsString('data-blocked-background=', $html);
        $this->assertStringContainsString('data-blocked-poster=', $html);
        $this->assertStringNotContainsString('bg.example/y.png', $html);
        $this->assertStringNotContainsString('css.example', $html);
    }

    public function testShowingImages()
    {
        $agent = $this->createUser();
        $mailbox = $this->createMailbox([$agent]);
        $this->receiveEmail($mailbox, $this->makeEmail([
            'from' => 'Casey <casey@customer.example.org>', 'to' => $mailbox->email, 'subject' => 'Newsletter', 'html' => true,
            'body' => '<p>Hi <img src="https://tracker.example/p.gif"></p>',
        ]));
        $conversation = Conversation::where('mailbox_id', $mailbox->id)->first();
        $thread = $conversation->threads()->where('type', Thread::TYPE_CUSTOMER)->first();

        $message = fn () => $this->paneMessage($this->actingAs($agent)->followingRedirects()->get('/conversation/'.$conversation->id)->assertOk(), $thread->id);
        $this->assertSame(['count' => 1, 'customerName' => 'Casey', 'customerId' => (string) $conversation->customer_id], $message()['externalImages'], 'Images from other servers are not shown.');
        $this->assertStringContainsString('data-blocked-src="https://tracker.example/p.gif"', $message()['bodyHtml']);
        $this->assertStringNotContainsString('<img src="https://tracker.example/p.gif"', $message()['bodyHtml']);

        // This message.
        $this->assertSame(['accountId' => \App\Jmap\Session::ACCOUNT_ID, 'id' => (string) $thread->id], $this->mailboxApi($agent, 'Message/showImages', ['id' => (string) $thread->id]));
        $this->assertNull($message()['externalImages']);
        $this->assertStringContainsString('src="https://tracker.example/p.gif"', $message()['bodyHtml']);

        // Always for the customer, and hidden again.
        $set = fn ($value) => $this->mailboxApi($agent, 'Customer/set', ['update' => [(string) $conversation->customer_id => ['showsExternalImages' => $value]]]);
        $this->assertArrayHasKey((string) $conversation->customer_id, $set(true)['updated']);
        $this->assertSame(1, $conversation->customer->fresh()->getMeta(ExternalImages::META_KEY));
        // The models' query cache lasts for the request; this test makes several.
        \Cache::store('array')->flush();
        $this->assertTrue($this->mailboxApi($agent, 'Customer/get', ['ids' => [(string) $conversation->customer_id], 'properties' => ['showsExternalImages']])['list'][0]['showsExternalImages'], 'Hide images from other servers.');
        $set(false);
        $this->assertSame(0, $conversation->customer->fresh()->getMeta(ExternalImages::META_KEY));
        $this->assertSame(['showsExternalImages'], $set('yes')['notUpdated'][(string) $conversation->customer_id]['properties']);

        // Not someone else's conversation.
        $other = $this->createUser();
        $this->assertSame(['error' => 'notFound'], $this->mailboxApi($other, 'Message/showImages', ['id' => (string) $thread->id]));
    }
}
