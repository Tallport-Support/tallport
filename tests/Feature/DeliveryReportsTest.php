<?php

namespace Tests\Feature;

use App\Conversation;
use App\Email;
use App\SendLog;
use App\Thread;
use Tests\Concerns\ComposesReplies;
use Tests\FeatureTestCase;

/**
 * Delivery reports (bounces, delays, complaints, suppression notices): the
 * conversation is about the address that wasn't reached, the message shows
 * what failed and why with the original email, the address is flagged on the
 * customer's profile and in the composer until cleared.
 */
class DeliveryReportsTest extends FeatureTestCase
{
    use ComposesReplies;

    protected $agent;
    protected $mailbox;

    protected function setUp(): void
    {
        parent::setUp();

        $this->agent = $this->createUser(['email' => 'agent@example.org']);
        $this->mailbox = $this->createMailbox([$this->agent], ['email' => 'support@help.example.net']);
        $this->mailbox->auto_reply_enabled = true;
        $this->mailbox->auto_reply_subject = 'We got your message';
        $this->mailbox->auto_reply_message = 'We will answer within a day.';
        $this->mailbox->save();
    }

    protected function receiveSample($file)
    {
        $this->receiveEmail($this->mailbox, file_get_contents(__DIR__.'/../Messages/'.$file));

        return Conversation::where('mailbox_id', $this->mailbox->id)->orderBy('id', 'desc')->first();
    }

    protected function viewConversation(Conversation $conversation)
    {
        return $this->actingAs($this->agent)->followingRedirects()->get($conversation->url())->assertOk();
    }

    /**
     * What the conversation shows for its first message, a delivery report.
     */
    protected function deliveryReport(Conversation $conversation)
    {
        return $this->paneData($this->viewConversation($conversation))['messages'][0]['deliveryReport'];
    }

    /**
     * Amazon SES's notice about an email another system sent: the conversation is the
     * customer's, the message says what happened, and the original is there to read.
     */
    public function testSuppressionNotice()
    {
        $other = $this->receiveEmail($this->mailbox, $this->makeEmail(['from' => 'Jamie Doe <jamie.doe@customer.example.org>', 'to' => $this->mailbox->email, 'subject' => 'Earlier question']));
        $this->captured_mail->flush();

        $conversation = $this->receiveSample('delivery-report-ses-suppressed.eml');

        $this->assertSame('jamie.doe@customer.example.org', $conversation->customer_email);
        $this->assertSame('jamie.doe@customer.example.org', $conversation->customer->getMainEmail());
        $thread = $conversation->threads()->where('type', Thread::TYPE_CUSTOMER)->first();
        $this->assertSame('complaints@email-abuse.amazonses.com', $thread->from, 'The report\'s sender stays on the message.');
        $this->assertTrue($thread->isBounce());
        $this->assertSame('suppressed', $thread->getSendStatusData()['delivery_report']['kind']);
        $this->assertSame(['Payment_Confirmation_for_Your_Example_Shop_Service.eml', 'Invoice-100001.pdf'], $thread->attachments()->orderBy('id')->pluck('file_name')->all());
        $this->assertCount(0, $this->sentEmails(), 'No auto reply, to the service or the customer.');

        $email = Email::where('email', 'jamie.doe@customer.example.org')->first();
        $this->assertSame('suppressed', $email->delivery_problem['kind']);
        $this->assertSame($thread->id, $email->delivery_problem['thread_id']);

        $page = $this->viewConversation($conversation);
        $report = $this->paneMessage($page, $thread->id)['deliveryReport'];
        $this->assertStringContainsString('Not sent to <a href="'.e($conversation->customer->url()).'" class="delivery-report__recipient">jamie.doe@customer.example.org</a>', $report['headlineHtml']);
        $this->assertSame('Suppressed by Amazon SES', $report['reporter']);
        $this->assertStringContainsString("The address is on the sending service's suppression list", $report['reason']);
        $this->assertSame(1, $report['otherConversations']['count']);
        // The original, to read in place.
        $this->assertSame('Payment Confirmation for Your Example Shop Service', $report['original']['subject']);
        $this->assertStringContainsString('Invoice Number: 100001', $report['originalBodyHtml']);
        $this->assertSame(['Invoice-100001.pdf'], array_column($report['originalAttachments'], 'name'));
        // The report itself, collapsed.
        $this->assertStringContainsString('Feedback-Type: abuse', $report['details']);
        // The customer's profile.
        $this->assertSame('Bounced '.date('M j, Y').' (Suppressed)', $this->paneData($page)['customer']['emails'][0]['deliveryProblem']['text']);
    }

    /**
     * A bounce of Tallport's own reply: it is marked Not delivered and linked.
     */
    public function testBounceOfAReply()
    {
        $this->mailbox->auto_reply_enabled = false;
        $this->mailbox->save();
        $this->receiveEmail($this->mailbox, $this->makeEmail(['from' => 'Robin Lee <robin.lee@gmail.example.org>', 'to' => $this->mailbox->email]));
        $conversation = Conversation::where('mailbox_id', $this->mailbox->id)->first();
        $this->sendReply($this->agent, [
            'mailbox_id' => $this->mailbox->id, 'conversation_id' => $conversation->id, 'body' => '<p>We sent you a new link.</p>',
        ]);
        $reply = $conversation->threads()->where('type', Thread::TYPE_MESSAGE)->first();
        $reply_id = $this->sentEmailsTo('robin.lee@gmail.example.org')[0]->getId();
        $this->captured_mail->flush();

        $raw = str_replace('TP_reply-123-0123456789abcdef@help.example.net', $reply_id, file_get_contents(__DIR__.'/../Messages/delivery-report-tallport-reply.eml'));
        $this->receiveEmail($this->mailbox, $raw);
        $bounce = Conversation::where('mailbox_id', $this->mailbox->id)->orderBy('id', 'desc')->first();

        $this->assertNotEquals($conversation->id, $bounce->id);
        $this->assertSame($conversation->customer_id, $bounce->customer_id);
        $reply->refresh();
        $this->assertEquals(SendLog::STATUS_DELIVERY_ERROR, $reply->send_status);
        $bounce_thread = $bounce->threads()->first();
        $this->assertSame($reply->id, $bounce_thread->getSendStatusData()['bounce_for_thread']);
        $this->assertSame('5.1.1', $bounce_thread->getSendStatusData()['status_code']);

        $report = $this->paneMessage($this->viewConversation($bounce), $bounce_thread->id)['deliveryReport'];
        $this->assertStringContainsString('Not delivered to', $report['headlineHtml']);
        $this->assertSame(['The address does not exist.', 'Reported by Gmail', '5.1.1'], [$report['reason'], $report['reporter'], $report['status']]);
        $this->assertStringContainsString('550-5.1.1 The email account that you tried to reach does not exist.', $report['diagnostic']);
        $this->assertSame(['conversationId' => (string) $conversation->id, 'number' => (int) $conversation->number, 'messageId' => (string) $reply->id], $report['reportFor']);
        $this->assertStringContainsString('We sent you a new link.', $report['originalBodyHtml']);
        // Message not sent to customer (Message bounced (#…)).
        $error = $this->paneMessage($this->viewConversation($conversation), $reply->id)['sendError'];
        $this->assertSame(['conversationId' => (string) $bounce->id, 'number' => (int) $bounce->number, 'messageId' => (string) $bounce_thread->id], $error['bouncedBy']);
    }

    /**
     * A bounce naming a reply without the Message-ID's hash (made up) doesn't mark it.
     */
    public function testMadeUpBounceDoesNotMarkAReply()
    {
        $this->mailbox->auto_reply_enabled = false;
        $this->mailbox->save();
        $this->receiveEmail($this->mailbox, $this->makeEmail(['from' => 'Robin Lee <robin.lee@gmail.example.org>', 'to' => $this->mailbox->email]));
        $conversation = Conversation::where('mailbox_id', $this->mailbox->id)->first();
        $this->sendReply($this->agent, [
            'mailbox_id' => $this->mailbox->id, 'conversation_id' => $conversation->id, 'body' => '<p>We sent you a new link.</p>',
        ]);
        $reply = $conversation->threads()->where('type', Thread::TYPE_MESSAGE)->first();
        $raw = str_replace('TP_reply-123-0123456789abcdef@help.example.net', 'TP_reply-'.$reply->id.'-0123456789abcdef@help.example.net', file_get_contents(__DIR__.'/../Messages/delivery-report-tallport-reply.eml'));

        $this->receiveEmail($this->mailbox, $raw);

        $this->assertNotEquals(SendLog::STATUS_DELIVERY_ERROR, $reply->fresh()->send_status);
        $bounce = Conversation::where('mailbox_id', $this->mailbox->id)->orderBy('id', 'desc')->first();
        $this->assertArrayNotHasKey('bounce_for_thread', $bounce->threads()->first()->getSendStatusData());
    }

    /**
     * A delay says so, but doesn't flag the address: the email may still arrive.
     */
    public function testDelay()
    {
        $conversation = $this->receiveSample('delivery-report-dsn-delayed.eml');

        $this->assertSame('alex.morgan@slow.example.org', $conversation->customer_email);
        $this->assertSame('Alex', $conversation->customer->first_name, 'Named as in the original.');
        $this->assertNull(Email::where('email', 'alex.morgan@slow.example.org')->first()->delivery_problem);
        $report = $this->deliveryReport($conversation);
        $this->assertStringContainsString('Delivery delayed to', $report['headlineHtml']);
        $this->assertSame(['The receiving server could not be reached.', 'Re: Invoice question'], [$report['reason'], $report['original']['subject']]);
    }

    /**
     * A reply to the customer's email: [conversation, reply, its Message-ID].
     */
    protected function sentReply($from)
    {
        $this->mailbox->auto_reply_enabled = false;
        $this->mailbox->save();
        $this->receiveEmail($this->mailbox, $this->makeEmail(['from' => $from, 'to' => $this->mailbox->email]));
        $conversation = Conversation::where('mailbox_id', $this->mailbox->id)->orderBy('id', 'desc')->first();
        $this->sendReply($this->agent, [
            'mailbox_id' => $this->mailbox->id, 'conversation_id' => $conversation->id, 'body' => '<p>We sent you a new link.</p>',
        ]);
        $reply = $conversation->threads()->where('type', Thread::TYPE_MESSAGE)->first();
        $message_id = $this->sentEmails()[count($this->sentEmails()) - 1]->getId();
        $this->captured_mail->flush();

        return [$conversation, $reply, $message_id];
    }

    /**
     * A complaint about Tallport's own reply: it was delivered, so it isn't
     * marked Not delivered (nor retried), but Reported as spam.
     */
    public function testComplaintAboutAReply()
    {
        [$conversation, $reply, $message_id] = $this->sentReply('Casey Jones <casey.jones@mail.example.org>');
        $status = $reply->send_status;

        $this->receiveEmail($this->mailbox, str_replace('cancel-account-reply@help.example.net', $message_id, file_get_contents(__DIR__.'/../Messages/delivery-report-arf-complaint.eml')));
        $report = Conversation::where('mailbox_id', $this->mailbox->id)->orderBy('id', 'desc')->first();

        $reply->refresh();
        $this->assertEquals($status, $reply->send_status);
        $this->assertSame('complaint', $reply->getSendStatusData()['complaint']['kind']);
        $this->assertSame($report->id, $reply->getSendStatusData()['complaint']['conversation_id']);
        $this->assertSame(1, SendLog::where('thread_id', $reply->id)->where('status', SendLog::STATUS_COMPLAINED)->where('email', 'casey.jones@mail.example.org')->count());
        $message = $this->paneMessage($this->viewConversation($conversation), $reply->id);
        $this->assertSame(['complaint', 'Reported as spam by the recipient'], [$message['deliveryNotice']['kind'], $message['deliveryNotice']['text']]);
        $this->assertStringContainsString('#thread-'.$report->threads()->first()->id.'"', $message['deliveryNotice']['detailsHtml']);
        $this->assertNull($message['sendError'], 'Not "Message not sent to customer", nor Retry.');
    }

    /**
     * A delay of Tallport's own reply shows on it without failing it; a later bounce fails it.
     */
    public function testDelayOfAReplyThenBounce()
    {
        [$conversation, $reply, $message_id] = $this->sentReply('Robin Lee <robin.lee@gmail.example.org>');
        $status = $reply->send_status;

        $this->receiveEmail($this->mailbox, str_replace(
            ['invoice-question-reply@help.example.net', 'alex.morgan@slow.example.org'],
            [$message_id, 'robin.lee@gmail.example.org'],
            file_get_contents(__DIR__.'/../Messages/delivery-report-dsn-delayed.eml')
        ));

        $reply->refresh();
        $this->assertEquals($status, $reply->send_status);
        $this->assertSame('delayed', $reply->getSendStatusData()['delivery_delayed']['kind']);
        $this->assertTrue(SendLog::where('thread_id', $reply->id)->where('status', SendLog::STATUS_ACCEPTED)->where('status_message', 'like', 'Delivery delayed%')->exists());
        $message = $this->paneMessage($this->viewConversation($conversation), $reply->id);
        $this->assertSame('Delivery delayed', $message['deliveryNotice']['text']);
        $this->assertNull($message['sendError']);

        $this->receiveEmail($this->mailbox, str_replace('TP_reply-123-0123456789abcdef@help.example.net', $message_id, file_get_contents(__DIR__.'/../Messages/delivery-report-tallport-reply.eml')));

        $this->assertEquals(SendLog::STATUS_DELIVERY_ERROR, $reply->fresh()->send_status);
        $message = $this->paneMessage($this->viewConversation($conversation), $reply->id);
        $this->assertNotNull($message['sendError'], 'Message not sent to customer.');
        $this->assertNull($message['deliveryNotice']);
    }

    /**
     * A plain-text notice from a mail server.
     */
    public function testPlainTextBounce()
    {
        $conversation = $this->receiveSample('delivery-report-plain-text.eml');

        $this->assertSame('lee.smith@customer.example.org', $conversation->customer_email);
        $this->assertSame('mailbox_full', Email::where('email', 'lee.smith@customer.example.org')->first()->delivery_problem['reason']);
        $this->assertCount(0, $this->sentEmails());
        $report = $this->deliveryReport($conversation);
        $this->assertSame('The mailbox is full.', $report['reason']);
        $this->assertStringContainsString('Your subscription has been renewed.', $report['originalBodyHtml']);
    }

    /**
     * The composer warns about a flagged recipient (sending still works); an agent clears the flag.
     */
    public function testWarningAndClearing()
    {
        $report = $this->receiveSample('delivery-report-dsn-bounce.eml');
        $this->receiveEmail($this->mailbox, $this->makeEmail(['from' => 'Sam Taylor <sam.taylor@customer.example.org>', 'to' => $this->mailbox->email, 'subject' => 'Where is my order?']));
        $conversation = Conversation::where('mailbox_id', $this->mailbox->id)->orderBy('id', 'desc')->first();
        $this->assertNotEquals($report->id, $conversation->id);
        $email = Email::where('email', 'sam.taylor@customer.example.org')->first();
        $this->captured_mail->flush();
        $warning = 'An email to sam.taylor@customer.example.org failed on '.date('M j, Y').': The address does not exist.';

        // The composers' recipients checked (public/js/app/composer.js and new.js, from Address/get).
        $warning_for = fn ($address) => $this->result('Address/get', ['ids' => [$address]])['list'][0]['deliveryWarning'];
        $this->assertSame($warning, $warning_for('sam.taylor@customer.example.org'));
        $this->assertNull($warning_for('casey@customer.example.org'));
        $this->sendFromComposer($conversation, ['bodyHtml' => '<p>It is on its way.</p>']);
        $this->assertCount(1, $this->sentEmailsTo('sam.taylor@customer.example.org'));

        // An agent without access to the customer can't clear it.
        config(['app.limit_user_customer_visibility' => true]);
        $outsider = $this->createUser();
        $this->assertSame('notFound', $this->failure('Customer/clearDeliveryProblem', ['emailId' => (string) $email->id], $outsider));
        $this->assertNotNull($email->fresh()->delivery_problem);

        $this->result('Customer/clearDeliveryProblem', ['emailId' => (string) $email->id]);
        $this->assertNull($email->fresh()->delivery_problem);
        $this->assertNull($this->result('Customer/get', ['ids' => [(string) $email->customer_id], 'properties' => ['emails']])['list'][0]['emails'][0]['deliveryProblem']);
        $this->assertNull($warning_for('sam.taylor@customer.example.org'));
    }

    /**
     * The customer's inspector shows the flag (public/js/app/inspector.js, with Clear).
     */
    public function testFlagOnTheProfile()
    {
        $conversation = $this->receiveSample('delivery-report-arf-complaint.eml');

        $this->assertSame('casey.jones@mail.example.org', $conversation->customer_email);
        $this->assertStringContainsString('Complaint from', $this->deliveryReport($conversation)['headlineHtml']);
        $emails = $this->result('Customer/get', ['ids' => [(string) $conversation->customer_id], 'properties' => ['emails']])['list'][0]['emails'];
        $this->assertSame(['text' => 'Bounced '.date('M j, Y').' (Complaint)', 'reason' => 'The recipient marked the email as spam.'], $emails[0]['deliveryProblem']);
        $this->actingAs($this->agent)->get(route('customers.update', ['id' => $conversation->customer_id]))->assertOk();
    }
}
