<?php

namespace Tests\Feature;

use App\Conversation;
use App\Misc\Noreply;
use Tests\Concerns\ComposesReplies;
use Tests\FeatureTestCase;

/**
 * No-reply addresses: recognised, warned about, and no auto replies.
 */
class NoreplyTest extends FeatureTestCase
{
    use ComposesReplies;

    public function testAddresses()
    {
        foreach (['no-reply@example.com', 'NoReply@example.com', 'no_reply@example.com', 'support-noreply@example.com', 'do-not-reply@shop.example', 'auto-reply@example.com'] as $email) {
            $this->assertTrue(Noreply::isNoreply($email), $email);
        }
        foreach (['casey@example.com', 'reply@example.com', 'casey@no-reply.example.com', ''] as $email) {
            $this->assertFalse(Noreply::isNoreply($email), $email);
        }

        \Option::set(Noreply::OPTION, "notifications\nalerts*@monitor.example\n  \nBILLING@shop.example");
        $this->assertSame(['notifications', 'alerts*@monitor.example', 'billing@shop.example'], Noreply::customPatterns());
        $this->assertTrue(Noreply::isNoreply('team-notifications@example.com'));
        $this->assertTrue(Noreply::isNoreply('alerts-eu@monitor.example'));
        $this->assertFalse(Noreply::isNoreply('alerts@monitor.example.org'), 'A whole address matches the whole address.');
        $this->assertTrue(Noreply::isNoreply('billing@shop.example'));
        $this->assertFalse(Noreply::isNoreply('billing@shop.example.org'));
    }

    public function testNoAutoReplyToNoreplyAddresses()
    {
        $agent = $this->createUser();
        $mailbox = $this->createMailbox([$agent]);
        $mailbox->auto_reply_enabled = true;
        $mailbox->auto_reply_subject = 'We got your message';
        $mailbox->auto_reply_message = 'We will answer within a day.';
        $mailbox->save();

        $this->receiveEmail($mailbox, $this->makeEmail(['from' => 'Shop <no-reply@shop.example>', 'to' => $mailbox->email, 'subject' => 'Your order']));
        $this->receiveEmail($mailbox, $this->makeEmail(['from' => 'Casey <casey@customer.example.org>', 'to' => $mailbox->email, 'subject' => 'Question']));

        $this->assertCount(0, $this->sentEmailsTo('no-reply@shop.example'));
        $this->assertCount(1, $this->sentEmailsTo('casey@customer.example.org'));
    }

    public function testWarningsAndSettings()
    {
        $agent = $this->createUser();
        $mailbox = $this->createMailbox([$agent]);
        $this->receiveEmail($mailbox, $this->makeEmail(['from' => 'Shop <no-reply@shop.example>', 'to' => $mailbox->email, 'subject' => 'Your order']));
        $conversation = Conversation::where('mailbox_id', $mailbox->id)->first();

        // The composers warn about the address (public/js/app/composer.js and new.js, from Address/get).
        $this->assertSame([true, false], array_column($this->result('Address/get', ['ids' => ['no-reply@shop.example', 'casey@customer.example.org']], $agent)['list'], 'isNoreply'));

        // Settings › Mail Settings: one per line, with the defaults always included.
        $admin = $this->createAdmin();
        $this->assertSame(Noreply::DEFAULT_PATTERNS, $this->appSettings($admin)['choices']['noreplyDefaults']);
        $this->assertNull($this->changeAppSettings($admin, ['noreplyAddresses' => "alerts\nbounces"]));
        \Option::$cache = [];
        $this->assertSame(['alerts', 'bounces'], Noreply::customPatterns());
        $this->assertSame("alerts\nbounces", $this->appSettings($admin)['noreplyAddresses']);
    }
}
