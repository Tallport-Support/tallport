<?php

namespace Tests\Feature;

use App\Conversation;
use App\Option;
use Tests\FeatureTestCase;

/**
 * Users see Tallport, with credit to FreeScout where the product is named.
 */
class BrandingTest extends FeatureTestCase
{
    public function testPagesShowTallportAndCreditFreeScout()
    {
        $response = $this->actingAs($this->createUser())->get('/');

        $response->assertStatus(200);
        $html = $response->getContent();
        $this->assertMatchesRegularExpression('#<title>[^<]*Tallport\s*</title>#', $html);
        $this->assertStringContainsString('<a href="'.config('app.tallport_url').'" target="_blank">Tallport</a>, based on <a href="https://freescout.net" target="_blank">FreeScout</a>', $this->appConfig($response)['frame']['footer']);
        $this->assertStringContainsString('class="app-sidebar__logo"', $html);
    }

    /**
     * Languages can put the names in their own order.
     */
    public function testCreditIsTranslatedAsOneSentence()
    {
        app()->setLocale('tr');

        $this->assertSame(
            '<a href="'.config('app.tallport_url').'" target="_blank">Tallport</a>, <a href="https://freescout.net" target="_blank">FreeScout</a> tabanlı',
            \Helper::productCreditHtml()
        );
    }

    public function testCustomerEmailsCreditTallport()
    {
        Option::set('email_branding', true);
        Option::$cache = [];
        $agent = $this->createUser();
        $mailbox = $this->createMailbox([$agent]);
        $this->receiveEmail($mailbox, $this->makeEmail(['from' => 'casey@customer.example.org', 'to' => $mailbox->email]));
        $conversation = Conversation::where('mailbox_id', $mailbox->id)->first();

        $this->sendReply($agent, [
            'mailbox_id' => $mailbox->id, 'conversation_id' => $conversation->id, 'body' => '<p>Hi</p>',
        ]);

        $body = $this->sentEmailsTo('casey@customer.example.org')[0]->getBody();
        $this->assertStringContainsString('Support powered by <a href="'.config('app.tallport_url').'"', $body);
        $this->assertStringContainsString('based on <a href="https://freescout.net"', $body);
        $this->assertStringNotContainsString('landing.freescout.net', $body);
    }

    public function testNewVersionLinksToTallportReleases()
    {
        // The status page caches the latest version under this key.
        \Cache::put('latest_version', '99.0.0', 15);

        $admin = $this->createAdmin();
        $this->actingAs($admin)->get('/system/status')->assertOk();
        $this->assertContains('A new version is available', $this->words('system'));

        $this->assertSame(['available' => '99.0.0', 'url' => config('app.tallport_url').'/releases', 'error' => null], $this->systemStatus($admin)['updates']);
        $this->assertStringNotContainsString('freescout.net/github/releases', $this->systemStatusText($admin));
    }

    public function testSystemEmailsAreFromTallport()
    {
        $admin = $this->createAdmin();

        $this->assertTrue($this->appSettingsApi($admin, 'testSending', ['to' => 'me@example.org'])['sent']);

        $email = $this->sentEmailsTo('me@example.org')[0];
        $this->assertSame('Tallport Test Email', $email->getSubject());
        $this->assertStringContainsString('Tallport', $email->getBody());
    }
}
