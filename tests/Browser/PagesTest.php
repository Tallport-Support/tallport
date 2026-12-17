<?php

namespace Tests\Browser;

use App\Misc\BrowserApp;
use Tests\BrowserTestCase;
use Tests\Concerns\BrowsesInbox;

/**
 * Every page the app knows an address of (App\Misc\BrowserApp::config()'s urls) is drawn, without
 * an error: opened from another page, and by its address.
 */
class PagesTest extends BrowserTestCase
{
    use BrowsesInbox;

    /**
     * Addresses that aren't pages to open.
     */
    const NOT_PAGES = ['ai_draft', 'reply_translation', 'enable_push', 'web_chat_examples', 'system_ajax', 'module', 'webhook'];

    public function test_settings_and_inbox_share_the_same_sidebar_style()
    {
        $this->signIn($this->user, true);
        $measure = <<<'JS'
            (() => {
                const sidebar = document.querySelector('#app-sidebar');
                const item = sidebar.querySelector('a.f-sidebar__item:not([aria-current], .app-sidebar__account-card, [hidden])');
                const style = getComputedStyle(item);
                return [sidebar.offsetWidth, getComputedStyle(sidebar).paddingTop, item.offsetHeight, style.marginBottom, style.fontSize, style.color];
            })()
            JS;
        $this->open('/mailbox/support/unassigned');
        $this->waitForElement('.app-team-chat-link');
        $inbox = $this->js($measure);

        $this->open('/app-settings/emails');
        $this->waitForElement('.app-sidebar--column a[data-search]:not(.app-sidebar__account-card)');

        $this->assertSame($inbox, $this->js($measure));
    }

    public function test_account_menu_matches_the_sidebar()
    {
        $this->signIn($this->user, true);
        foreach (['/mailbox/support/unassigned', '/app-settings/emails'] as $path) {
            $this->open($path);
            $this->click('.app-sidebar__account-trigger');
            $this->waitForElement('#logout-link');
            $this->assertSame(
                $this->js('getComputedStyle(document.querySelector(".app-sidebar__account-name")).fontSize'),
                $this->js('getComputedStyle(document.querySelector("#logout-link")).fontSize')
            );
            $this->assertSame(
                $this->js('document.querySelector("#app-sidebar a.f-sidebar__item:not(.app-sidebar__account-card, [hidden])").offsetHeight'),
                $this->js('document.querySelector("#logout-link").offsetHeight')
            );
        }
    }

    public function test_desktop_settings_match_navigation_and_keep_messages_larger()
    {
        [$conversation] = $this->receiveEmails('Order');
        $this->signIn($this->user, true);
        $size = fn ($selector) => $this->js('getComputedStyle(document.querySelector('.json_encode($selector).')).fontSize');

        $this->open('/app-settings/emails');
        $this->waitForElement('#send_test');
        $navigation = $size('.f-sidebar__item');
        foreach (['.f-form-section .f-label', '#send_test', '#send-test-trigger'] as $selector) {
            $this->assertSame($navigation, $size($selector), $selector);
        }

        $this->assertSame($size('.f-form-section__footer'), $size('.f-form-section .f-help'));

        $this->open('/mailbox/support/unassigned/'.$conversation->number);
        $this->waitForElement('.thread-content');
        $this->assertSame($navigation, $size('.f-item-row__title'));
        $message = $size('.thread-content');
        $this->assertGreaterThan((float) $navigation, (float) $message);
        $this->click('.conv-reply');
        $this->waitForElement('.f-editor__surface [contenteditable=true]');
        $this->assertSame($message, $size('.f-editor__surface [contenteditable=true]'));
    }

    public function test_shortcuts_stack_the_short_groups_beside_the_conversation_on_wide_screens()
    {
        $this->signIn($this->user, true);
        $this->open('/app-settings/emails');
        $this->waitForElement('#send_test');
        $this->press('?');
        $this->waitForElement('#keyboard-shortcuts[open]');
        $positions = 'Array.from(document.querySelectorAll(".keyboard-shortcuts__group"), group => group.getBoundingClientRect().left)';
        [$conversation, $writing, $list, $everywhere] = $this->js($positions);
        $this->assertGreaterThan($conversation, $writing);
        $this->assertSame([$writing, $writing], [$list, $everywhere]);
        $this->assertTrue($this->js(<<<'JS'
            Array.from(document.querySelectorAll('.keyboard-shortcuts__list dd > * + *')).every(key =>
                key.getBoundingClientRect().left > key.previousElementSibling.getBoundingClientRect().right)
            JS));

        $this->devtools('Emulation.setDeviceMetricsOverride', ['width' => 375, 'height' => 740, 'deviceScaleFactor' => 1, 'mobile' => true]);
        $this->settle();
        $this->assertCount(1, array_unique($this->js($positions)));
        $this->assertTrue($this->js('(() => { const body = document.querySelector(".keyboard-shortcuts"); return body.scrollWidth <= body.clientWidth; })()'));
    }

    public function test_desktop_empty_state_and_dialog_titles_match_the_inbox_heading()
    {
        $this->signIn($this->user);
        $this->open('/mailbox/support/unassigned');
        $this->waitForElement('.split-view__empty .f-empty-state__title');
        $size = fn ($selector) => $this->js('getComputedStyle(document.querySelector('.json_encode($selector).')).fontSize');
        $heading = $size('.app-list-title h1');
        $this->assertSame($heading, $size('.split-view__empty .f-empty-state__title'));

        $this->press('?');
        $this->waitForElement('#keyboard-shortcuts[open]');
        $this->assertSame($heading, $size('#keyboard-shortcuts-title'));
    }

    public function test_software_update_is_in_settings_and_confirms_before_installing()
    {
        $this->signIn($this->user, true);
        \Cache::put('latest_version', '99.0.0', 60);
        $this->open('/app-settings/general');
        $this->click('#app-sidebar a[href$="/system/updates"]');
        $this->waitForElement('#software-update .update-trigger');
        $this->assertStringContainsString('99.0.0', $this->js('document.querySelector("#software-update").innerText'));
        $this->settle();
        $this->click('.update-trigger');
        $this->waitForElement('dialog[open]');
        $this->press('Escape');
        $this->waitForNoElement('dialog[open]');

        \Cache::put('latest_version', config('app.version'), 60);
        $this->open('/system/updates');
        $this->waitForElement('#software-update .check-updates-trigger');
        $this->waitForElement('#software-update span', 'You have the latest version installed');
    }

    public function test_status_shows_restarting_workers_without_a_failure_badge()
    {
        $this->signIn($this->user, true);
        \Cache::put('latest_version', config('app.version'), 60);
        \App\Option::set('app_updated_at', time());
        $this->open('/system/status');
        $this->waitForElement('#cron .system-status__task-state span', 'Restarting');
        $this->assertStringNotContainsString("Queue Worker isn't running", $this->js('document.body.innerText'));
        $this->assertFalse($this->js('Array.from(document.querySelectorAll("#cron .system-status__task-state")).some(row => row.innerText.includes("Restarting") && row.querySelector(".f-badge--danger"))'));
        $this->click('#version a');
        $this->waitForElement('#software-update .check-updates-trigger');
    }

    public function test_every_page_is_drawn()
    {
        [$conversation] = $this->receiveEmails('Order');
        $this->createMailbox([$this->user], ['name' => 'Sales']);
        $this->signIn($this->user, true);
        $addresses = $this->addresses($conversation);
        $this->assertGreaterThan(60, count($addresses));

        // In place, from page to page.
        $this->open('/');
        foreach ($addresses as $name => $address) {
            $this->js('(() => { window.sameWindow = true; const link = document.createElement("a"); link.href = '.json_encode($address).'; document.body.append(link); link.click(); link.remove(); })()');
            $this->waitForPage($name, $address);
            $this->assertTrue($this->js('window.sameWindow === true'), $name.' is drawn in place.');
        }
        // And by their addresses, as from a bookmark.
        foreach ($addresses as $name => $address) {
            $this->open($address);
            $this->waitForPage($name, $address);
        }
    }

    private function waitForPage($name, $address)
    {
        // Some lead on to another: the first log, the room opened last, the start.
        $moves = in_array($name, ['start', 'chat', 'conversation', 'customer', 'logs', 'settings', 'mailbox', 'mailbox_settings', 'mailbox_email', 'dashboard']);
        if (!$moves) {
            // A mailbox's address says its short name.
            $short = str_replace('/mailbox/'.$this->mailbox->id.'/', '/mailbox/support/', $address);
            $this->waitFor(json_encode([$address, $short]).'.includes(location.origin + location.pathname)', $name.': the address is '.$address.'.');
        }
        $this->waitFor('document.readyState === "complete" && !document.querySelector(".app-loading, .f-page[aria-busy=true], main [aria-busy=true]") && document.querySelector("h1")?.textContent.trim() !== ""', $name.' ('.$address.') is drawn.');
        $this->assertFalse($this->js('document.body.innerText.includes("Could not load this content.") || !!document.querySelector(".f-toast[data-tone=danger]:popover-open")'), $name.' ('.$address.') shows without an error.');
        $this->assertSame([], $this->page_errors, $name.' ('.$address.') runs without errors.');
    }

    /**
     * The pages' addresses, filled in with what there is.
     */
    private function addresses($conversation)
    {
        $workflow = fn ($mailbox_id) => tap(new \App\Workflow(), fn ($workflow) => $workflow->forceFill(['name' => 'Escalate', 'mailbox_id' => $mailbox_id, 'type' => \App\Workflow::TYPE_MANUAL, 'active' => true, 'complete' => true, 'max_executions' => 1, 'sort_order' => 1, 'conditions' => '[]', 'actions' => '[]'])->save())->id;
        $article = tap(new \App\KbArticle(), fn ($article) => $article->forceFill(['title' => 'Returns', 'body' => '<p>Within 30 days.</p>', 'created_by_user_id' => $this->user->id, 'updated_by_user_id' => $this->user->id])->save());
        $reply = tap(new \App\SavedReply(), fn ($reply) => $reply->forceFill(['name' => 'Thanks', 'text' => '<p>Thank you!</p>', 'mailbox_id' => $this->mailbox->id])->save());
        $colleague = $this->createUser();
        $this->be($this->user);
        $urls = array_diff_key(BrowserApp::config($this->user)['urls'], array_flip(self::NOT_PAGES));
        $ids = fn ($name) => match (true) {
            $name == 'conversation'              => $conversation->id,
            str_starts_with($name, 'customer')   => $conversation->customer_id,
            str_starts_with($name, 'user')       => $colleague->id,
            str_starts_with($name, 'kb')         => $article->id,
            default                              => $this->mailbox->id,
        };
        $addresses = [];
        foreach ($urls as $name => $url) {
            $url = strtr($url, [':id' => $ids($name), ':mailbox' => $this->mailbox->id, ':reply' => $reply->id]);
            if (str_contains($url, ':workflow')) {
                $url = str_replace(':workflow', $workflow($name == 'workflow' ? null : $this->mailbox->id), $url);
            }
            $values = match (true) {
                str_contains($url, ':section') => [':section', ['emails', 'alerts', 'ai', 'api', 'retention', 'branding']],
                str_contains($url, ':name')    => [':name', ['send_errors', 'fetch_errors', 'system', 'users', 'app', 'ai', 'out_telegram', 'out_nostr', 'out_matrix']],
                default                        => ['', ['']],
            };
            foreach ($values[1] as $value) {
                $addresses[trim($name.' '.$value)] = $value ? str_replace($values[0], $value, $url) : $url;
            }
        }

        return $addresses;
    }
}
