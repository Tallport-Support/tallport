<?php

namespace Tests\Browser;

use Tests\BrowserTestCase;
use Tests\Concerns\BrowsesInbox;

/**
 * Searching from the list, and opening what's found.
 */
class SearchTest extends BrowserTestCase
{
    use BrowsesInbox;

    public function test_a_search_finds_conversations()
    {
        [$refund, $invoice] = $this->receiveEmails('Refund', 'Invoice');
        $this->signIn($this->user);
        $this->open('/mailbox/support/unassigned');
        $this->waitForRows([$refund, $invoice]);

        $this->fill('input[type=search]', 'refund');
        $this->press('Enter');
        $this->waitForPath('/search');
        $this->waitForFound([$refund]);

        // Another search, from the page itself.
        $this->fill('.section-search input[name=q]', 'invoice@customer.example.org');
        $this->press('Enter');
        $this->waitForFound([$invoice]);
        $this->fill('.section-search input[name=q]', 'nothing like it');
        $this->press('Enter');
        $this->waitForFound([]);

        $this->js('history.go(-2)');
        $this->waitForFound([$refund]);
        $this->click('.search-results a[data-conversation_id="'.$refund->id.'"]');
        $this->waitForTab('/mailbox/support/unassigned/'.$refund->number);
        $this->waitForElement('#conv-subject h2', 'Refund');
    }

    public function test_search_actions_wrap_together_to_leave_room_for_the_query()
    {
        $this->signIn($this->user);
        $this->open('/search');
        $this->waitForElement('.section-search input[name=q]');
        $layout = <<<'JS'
            (() => {
                const row = document.querySelector('.search-field');
                const query = row.querySelector('input[name=q]').getBoundingClientRect();
                const filters = row.querySelector('summary').getBoundingClientRect();
                const submit = row.querySelector('button[type=submit]').getBoundingClientRect();
                return [query.width, row.clientWidth, query.top, filters.top, submit.top];
            })()
            JS;
        [, , $query, $filters, $submit] = $this->js($layout);
        $this->assertSame([$query, $query], [$filters, $submit]);

        $this->devtools('Emulation.setDeviceMetricsOverride', ['width' => 375, 'height' => 740, 'deviceScaleFactor' => 1, 'mobile' => true]);
        $this->settle();
        [$width, $available, $query, $filters, $submit] = $this->js($layout);
        $this->assertSame($available, $width);
        $this->assertGreaterThan($query, $filters);
        $this->assertSame($filters, $submit);
    }

    private function waitForFound(array $conversations)
    {
        $ids = json_encode(array_map(fn ($conversation) => (string) $conversation->id, $conversations));
        $this->waitFor('(results => results && !results.querySelector("[aria-busy=true]") && JSON.stringify([...results.querySelectorAll("a[data-conversation_id]")].map(link => link.dataset.conversation_id)) === '.json_encode($ids).')(document.querySelector(".search-results"))', 'The search finds '.$ids.'.');
    }
}
