<?php

namespace Tests\Feature;

use App\Conversation;
use App\Thread;
use App\User;
use App\Workflow;
use App\Workflows\Conditions;
use App\Workflows\Runner;
use Tests\FeatureTestCase;

/**
 * Workflows: automatic ones when something happens and as time passes,
 * manual ones when a user runs them.
 */
class WorkflowsTest extends FeatureTestCase
{
    protected $agent;
    protected $mailbox;

    protected function setUp(): void
    {
        parent::setUp();

        $this->agent = $this->createUser(['first_name' => 'Robin', 'last_name' => 'Reply']);
        $this->mailbox = $this->createMailbox([$this->agent], ['name' => 'Support']);
    }

    protected function workflow(array $conditions, $actions, array $attributes = [])
    {
        $workflow = new Workflow();
        $workflow->mailbox_id = array_key_exists('mailbox_id', $attributes) ? $attributes['mailbox_id'] : $this->mailbox->id;
        $workflow->name = $attributes['name'] ?? 'Test';
        $workflow->type = $attributes['type'] ?? Workflow::TYPE_AUTOMATIC;
        $workflow->active = true;
        $workflow->complete = true;
        $workflow->max_executions = $attributes['max_executions'] ?? 1;
        $workflow->apply_to_prev = $attributes['apply_to_prev'] ?? false;
        $workflow->sort_order = $attributes['sort_order'] ?? 1;
        $workflow->conditions = json_encode($conditions);
        $workflow->actions = is_string($actions) ? $actions : json_encode($actions);
        $workflow->save();

        return $workflow;
    }

    protected function conversation($subject = 'Question', $from = 'casey@customer.example.org')
    {
        $this->receiveEmail($this->mailbox, $this->makeEmail(['from' => $from, 'to' => $this->mailbox->email, 'subject' => $subject]));

        return Conversation::where('mailbox_id', $this->mailbox->id)->orderBy('id', 'desc')->first();
    }

    public function testNewConversation()
    {
        $workflow = $this->workflow(
            [[['type' => 'subject', 'operator' => 'contains', 'value' => 'invoice']], [['type' => 'new_or_reply', 'operator' => 'new']]],
            [
                [['type' => 'assign', 'value' => (string) $this->agent->id]],
                [['type' => 'status', 'value' => (string) Conversation::STATUS_PENDING]],
                [['type' => 'note', 'value' => json_encode(['body' => '<p>For {%customer.email%}</p>'])]],
            ]
        );

        $conversation = $this->conversation('Invoice 12');
        $other = $this->conversation('Question');

        $this->assertSame($this->agent->id, $conversation->user_id);
        $this->assertSame(Conversation::STATUS_PENDING, $conversation->status);
        $note = $conversation->threads()->where('type', Thread::TYPE_NOTE)->first();
        $this->assertStringContainsString('For casey@customer.example.org', $note->body);
        $this->assertSame($workflow->id, (int) $note->getMeta('workflow_id'));
        $this->assertSame(Runner::robot()->id, $note->created_by_user_id);
        $line = $conversation->threads()->where('action_type', Thread::ACTION_TYPE_WORKFLOW_AUTOMATIC)->first();
        $this->assertStringContainsString('Workflow Test was triggered', strip_tags($line->getActionText('', true, false, null, '', $this->agent)));
        $this->assertNull($other->user_id, 'Not invoices.');
        $this->assertSame(1, $workflow->conversationsCount());

        // Once.
        $conversation->changeStatus(Conversation::STATUS_ACTIVE, $this->agent);
        $this->assertSame(1, $conversation->threads()->where('action_type', Thread::ACTION_TYPE_WORKFLOW_AUTOMATIC)->count());

        // Its note: "Triggered by the Test workflow".
        $message = $this->paneMessage($this->actingAs($this->agent)->followingRedirects()->get('/conversation/'.$conversation->id)->assertOk(), $note->id);
        $this->assertSame(['id' => (string) $workflow->id, 'name' => 'Test'], $message['workflow']);
    }

    public function testEmailActions()
    {
        $this->workflow(
            [[['type' => 'customer_email', 'operator' => 'ends', 'value' => '@customer.example.org']]],
            [
                [['type' => 'email_customer', 'value' => json_encode([
                    'subject' => 'About #{%conversation.number%}', 'body' => '<p>Thanks!</p>', 'no_signature' => '1', 'cc' => 'boss@customer.example.org',
                ])]],
                [['type' => 'no_autoreply']],
            ]
        );

        $conversation = $this->conversation('Question');

        $thread = $conversation->threads()->where('type', Thread::TYPE_MESSAGE)->first();
        $this->assertStringContainsString('Thanks!', $thread->body);
        $this->assertSame(['boss@customer.example.org'], $thread->getCcArray());
        $this->assertSame('none', $thread->getMeta(Thread::META_CONVERSATION_HISTORY));
        $this->assertTrue(!empty($conversation->fresh()->meta['ar_off']));
        $email = $this->sentEmailsTo('casey@customer.example.org');
        $this->assertNotEmpty($email);
        $this->assertSame('About #'.$conversation->number, end($email)->getSubject());
    }

    public function testTimePasses()
    {
        $workflow = $this->workflow(
            [[['type' => 'waiting', 'operator' => 'longer', 'value' => ['number' => '2', 'metric' => 'h']]]],
            [[['type' => 'status', 'value' => (string) Conversation::STATUS_CLOSED]]]
        );
        $old = $this->conversation('Old');
        $new = $this->conversation('New');
        Conversation::where('id', $old->id)->update(['last_reply_at' => now()->subHours(3)]);

        $this->artisan('tallport:workflows')->assertExitCode(0);

        $this->assertSame(Conversation::STATUS_CLOSED, $old->fresh()->status);
        $this->assertSame(Conversation::STATUS_ACTIVE, $new->fresh()->status);
        $this->assertSame(0, Runner::processDue(), 'Once.');

        // Not by events: no condition about them.
        $this->assertFalse(Conditions::check($workflow, $new->fresh(), 'conversation.customer_replied'));
    }

    public function testOrderAndStop()
    {
        $global = $this->workflow([[['type' => 'subject', 'operator' => 'contains', 'value' => 'spam']]], [
            [['type' => 'status', 'value' => (string) Conversation::STATUS_SPAM]],
            [['type' => 'stop']],
        ], ['mailbox_id' => null, 'name' => 'All mailboxes', 'sort_order' => 5]);
        $local = $this->workflow([[['type' => 'subject', 'operator' => 'contains', 'value' => 'spam']]], [
            [['type' => 'assign', 'value' => (string) $this->agent->id]],
        ], ['sort_order' => 1]);

        $conversation = $this->conversation('Cheap spam');

        $this->assertSame(Conversation::STATUS_SPAM, $conversation->status);
        $this->assertNull($conversation->user_id, 'All mailboxes first; it stopped the rest.');
        $this->assertSame(1, $global->conversationsCount());
        $this->assertSame(0, $local->conversationsCount());
    }

    public function testManualAndStoredShapes()
    {
        // As a module stored them: objects with numeric keys.
        $workflow = $this->workflow([], '{"0":[{"type":"assign","value":"-10"}],"2":{"0":{"type":"status","value":"3"}}}', ['type' => Workflow::TYPE_MANUAL]);
        $conversation = $this->conversation();
        $this->assertCount(2, $workflow->getActions());

        $this->assertSame(1, Runner::runManual($workflow, [$conversation], $this->agent));

        $conversation->refresh();
        $this->assertSame($this->agent->id, $conversation->user_id);
        $this->assertSame(Conversation::STATUS_CLOSED, $conversation->status);
        $line = $conversation->threads()->where('action_type', Thread::ACTION_TYPE_WORKFLOW_MANUAL)->first();
        $this->assertSame($this->agent->id, $line->created_by_user_id);
        $this->assertSame(0, $workflow->conversationsCount(), 'Manual runs are not counted.');
    }

    public function testPages()
    {
        $admin = $this->createAdmin();

        // Drawn in the browser (js/app/workflows.js): the list, a new one.
        $page = $this->mailboxesPage($this->actingAs($admin)->get(route('mailboxes.workflows', ['mailbox_id' => $this->mailbox->id])));
        $this->assertSame([[], 'New Workflow'], [$page['workflows']['list'], $this->words('workflows')['new_workflow']]);
        $page = $this->mailboxesPage($this->get(route('mailboxes.workflows.create', ['mailbox_id' => $this->mailbox->id])));
        // What the editor offers (Workflow/editor): the mailbox's people to assign.
        $this->assertArrayHasKey('subject', $page['editor']['conditions']['conversation']['items']);
        $this->assertContains([(string) $this->agent->id, 'Robin Reply'], $page['editor']['actions']['dummy']['items']['assign']['values']);
        $this->assertNotEmpty($page['editor']['editorVars']);
        $page = $this->asks($this->get(route('workflows')), [['Workflow/get', ['mailboxId' => null], 'workflows'], ['Mailbox/get', ['ids' => null, 'properties' => ['name', 'slug']], 'mailboxes']]);
        $this->assertSame([[], 'All Mailboxes'], [$page['workflows']['list'], $this->words('workflows')['all_mailboxes']]);
        // A tab for each mailbox (its Workflows), drawn by the router at the server's addresses.
        $this->assertContains(['id' => (string) $this->mailbox->id, 'name' => $this->mailbox->name, 'slug' => $this->mailbox->getSlug()], $page['mailboxes']['list']);
        $urls = \App\Misc\BrowserApp::config($admin)['urls'];
        $this->assertSame([route('workflows.create'), route('workflows.update', ['id' => 7])], [$urls['workflow_new'], str_replace(':workflow', '7', $urls['workflow'])]);
        $this->assertArrayHasKey('conditions', $this->asks($this->get(route('workflows.create')), [['Workflow/editor', ['mailboxId' => null], 'editor']])['editor']);

        // Incomplete: not saved.
        $vip = ['name' => 'VIP', 'type' => 'automatic', 'isActive' => true, 'maxExecutions' => 1, 'conditions' => [[['type' => 'subject', 'operator' => 'contains', 'value' => 'vip']]]];
        $refused = $this->saveWorkflow($admin, $this->mailbox, ['conditions' => [[['type' => 'subject', 'operator' => 'contains', 'value' => '']]], 'actions' => [[['type' => 'status', 'value' => '3']]]] + $vip);
        $this->assertSame(['conditions' => 'Complete or remove the incomplete conditions.'], $refused['messages']);
        $refused = $this->saveWorkflow($admin, $this->mailbox, ['actions' => [[['type' => 'reply', 'value' => ['body' => '']]]]] + $vip);
        $this->assertSame(['actions' => 'Write the text of the emails and notes.'], $refused['messages']);

        $this->assertNull($this->saveWorkflow($admin, $this->mailbox, ['actions' => [[['type' => 'assign', 'value' => (string) $this->agent->id]]]] + $vip));
        $workflow = Workflow::where('name', 'VIP')->first();
        $this->assertSame($this->mailbox->id, $workflow->mailbox_id);
        $this->assertTrue($workflow->active && $workflow->complete);
        $page = $this->mailboxesPage($this->get($workflow->url()));
        // Drawn in the browser at the same addresses (js/app/workflows.js).
        $urls = \App\Misc\BrowserApp::config($admin)['urls'];
        $this->assertSame($workflow->url(), str_replace([':id', ':workflow'], [$this->mailbox->id, $workflow->id], $urls['mailbox_workflow']));
        $this->assertSame(route('mailboxes.workflows.create', ['mailbox_id' => $this->mailbox->id]), str_replace(':id', $this->mailbox->id, $urls['mailbox_workflow_new']));
        $this->assertSame(['VIP', [[['type' => 'subject', 'operator' => 'contains', 'value' => 'vip']]]], [$page['workflow']['list'][0]['name'], $page['workflow']['list'][0]['conditions']]);
        $this->assertSame($this->agent->id, $this->conversation('VIP order')->user_id);

        $this->assertNull($this->saveWorkflow($admin, null, ['name' => 'Everywhere', 'type' => 'manual', 'actions' => [[['type' => 'status', 'value' => (string) Conversation::STATUS_CLOSED]]]]));
        $everywhere = Workflow::where('name', 'Everywhere')->first();
        $this->assertNull($everywhere->mailbox_id);
        $this->assertSame('Everywhere', $this->asks($this->get($everywhere->url()), [['Workflow/get', ['mailboxId' => null, 'ids' => [(string) $everywhere->id]], 'workflow']])['workflow']['list'][0]['name']);
        $this->get(route('workflows.update', ['id' => $workflow->id]))->assertNotFound();
        // The mailbox's list says how many of all mailboxes' run first.
        $page = $this->mailboxesPage($this->get(route('mailboxes.workflows', ['mailbox_id' => $this->mailbox->id])));
        $this->assertSame(1, $page['workflows']['globalCount']);
        // Where they are, for admins (js/app/workflows.js).
        $this->assertSame(route('workflows'), \App\Misc\BrowserApp::config($admin)['urls']['workflows']);
        $this->assertSame([['id' => (string) $workflow->id, 'name' => 'VIP', 'type' => 'automatic', 'isActive' => true, 'isComplete' => true, 'ranOn' => 1]], $page['workflows']['list']);

        // Also on existing conversations: in the background.
        $existing = $this->conversation('Old question');
        $this->assertNull($this->saveWorkflow($admin, $this->mailbox, [
            'name' => 'Close old', 'applyToPrevious' => true, 'conditions' => [[['type' => 'subject', 'operator' => 'contains', 'value' => 'old']]],
            'actions' => [[['type' => 'status', 'value' => (string) Conversation::STATUS_CLOSED]]],
        ]));
        $this->assertSame(Conversation::STATUS_CLOSED, $existing->fresh()->status);

        // Order, menus, run, delete.
        $close_old = Workflow::where('name', 'Close old')->first();
        $this->assertArrayHasKey('newState', $this->workflows($admin, $this->mailbox, 'sort', ['ids' => [(string) $close_old->id, (string) $workflow->id]]));
        $this->assertSame(['Close old', 'VIP'], array_column($this->workflows($admin, $this->mailbox, 'get', ['properties' => ['name']])['list'], 'name'));
        $conversation = $this->conversation('Question');
        // The toolbar's Run Workflow (public/js/app/toolbar.js, from Details/get): the manual ones.
        $page = $this->actingAs($this->agent)->followingRedirects()->get('/conversation/'.$conversation->id)
            ->assertDontSee(route('mailboxes.workflows', ['mailbox_id' => $this->mailbox->id]), false);
        $this->assertSame([['id' => (string) $everywhere->id, 'name' => 'Everywhere']], $this->paneData($page)['details']['workflows']);
        $run = fn ($workflow) => $this->mailboxApi($this->agent, 'Workflow/run', ['workflowId' => (string) $workflow->id, 'conversationId' => (string) $conversation->id]);
        $this->assertSame(['error' => 'forbidden'], $run($workflow), 'Not a manual one.');
        $this->assertSame(['accountId' => \App\Jmap\Session::ACCOUNT_ID, 'message' => 'Workflow Everywhere has run', 'visible' => true], $run($everywhere));
        $this->assertSame(Conversation::STATUS_CLOSED, $conversation->fresh()->status);
        $this->assertSame(['error' => 'forbidden'], $this->workflows($this->agent, $this->mailbox, 'set', ['destroy' => [(string) $workflow->id]]));
        $this->assertSame([(string) $workflow->id], $this->workflows($admin, $this->mailbox, 'set', ['destroy' => [(string) $workflow->id]])['destroyed']);
        $this->assertNull(Workflow::find($workflow->id));
        $this->assertSame(0, \DB::table(Workflow::CONVERSATIONS_TABLE)->where('workflow_id', $workflow->id)->count(), 'Where it ran goes too.');

        // Users allowed to manage workflows: their mailboxes'.
        $this->actingAs($this->agent)->get(route('mailboxes.workflows', ['mailbox_id' => $this->mailbox->id]))->assertForbidden();
        $this->agent->permissions = [User::PERM_EDIT_WORKFLOWS => true];
        $this->agent->save();
        $this->actingAs($this->agent->fresh())->get(route('mailboxes.workflows', ['mailbox_id' => $this->mailbox->id]))->assertOk();
        $this->assertSame(1, $this->mailboxesPage($this->get(route('mailboxes.workflows', ['mailbox_id' => $this->mailbox->id])))['workflows']['globalCount']);
        $this->assertFalse(\App\Misc\BrowserApp::config($this->agent->fresh())['is_admin']);
        $this->assertArrayHasKey('conditions', $this->workflows($this->agent->fresh(), $this->mailbox, 'editor'));
        $this->get(route('workflows'))->assertForbidden();
        $this->assertSame(['error' => 'forbidden'], $this->workflows($this->agent->fresh(), null, 'get'));
        $this->assertSame(['error' => 'forbidden'], $this->workflows($this->agent->fresh(), null, 'editor'));
    }

    public function testDeletedMailboxOrUser()
    {
        $colleague = $this->createUser();
        $assigning = $this->workflow([[['type' => 'subject', 'operator' => 'contains', 'value' => 'x']]], [[['type' => 'assign', 'value' => (string) $colleague->id]]]);
        $other = $this->workflow([[['type' => 'subject', 'operator' => 'contains', 'value' => 'x']]], [[['type' => 'status', 'value' => '3']]], ['name' => 'Other']);

        \Eventy::action('user.deleted', $colleague, $this->createAdmin());
        $this->assertFalse($assigning->fresh()->active);
        $this->assertTrue($other->fresh()->active);

        \Eventy::action('mailbox.before_delete', $this->mailbox);
        $this->assertSame(0, Workflow::where('mailbox_id', $this->mailbox->id)->count());
    }

    public function testComparisons()
    {
        $this->assertTrue(Conditions::compareList(['a@x.org', 'b@x.org'], 'not_equal', 'c@x.org'));
        $this->assertFalse(Conditions::compareList(['a@x.org', 'b@x.org'], 'not_equal', 'a@x.org'));
        $this->assertTrue(Conditions::compareList(['a@x.org', 'b@y.org'], 'ends', '@y.org'));
        $this->assertTrue(Conditions::compareText('Invoice', 'regex', '/^inv/i'));
        $this->assertFalse(Conditions::compareText('Invoice', 'regex', '/[/'));
        $this->assertFalse(Conditions::compareText('', 'contains', ''));
        $this->assertSame(7200, Conditions::seconds(['number' => '2', 'metric' => 'h']));
        $this->assertNull(Conditions::seconds(['number' => '', 'metric' => 'h']));
        $this->assertSame(User::TYPE_ROBOT, Runner::robot()->type);
    }
}
