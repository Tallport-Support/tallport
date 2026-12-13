<?php

namespace Tests\Feature;

use App\Conversation;
use App\Jmap\Types\Workflows;
use App\User;
use App\Workflow;
use Tests\FeatureTestCase;

/**
 * Workflows (Workflow/*, App\Jmap\Types\Workflows; WorkflowsController):
 * what a workflow must have to be saved, how it's kept, the refusals, and
 * a manual one's run and redirects.
 */
class WorkflowsControllerTest extends FeatureTestCase
{
    protected $admin;
    protected $agent;
    protected $mailbox;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->createAdmin();
        $this->agent = $this->createUser();
        $this->mailbox = $this->createMailbox([$this->agent]);
    }

    protected function workflow($name, $type, array $actions, $mailbox_id)
    {
        $workflow = new Workflow();
        $workflow->mailbox_id = $mailbox_id;
        $workflow->name = $name;
        $workflow->type = $type;
        $workflow->active = true;
        $workflow->complete = true;
        $workflow->max_executions = 1;
        $workflow->sort_order = 1;
        $workflow->conditions = json_encode($type == Workflow::TYPE_AUTOMATIC ? [[['type' => 'subject', 'operator' => 'contains', 'value' => 'x']]] : []);
        $workflow->actions = json_encode($actions);
        $workflow->save();

        return $workflow;
    }

    protected function conversation()
    {
        $this->receiveEmail($this->mailbox, $this->makeEmail(['from' => 'casey@customer.example.org', 'to' => $this->mailbox->email, 'subject' => 'Question']));

        return Conversation::where('mailbox_id', $this->mailbox->id)->orderBy('id', 'desc')->first();
    }

    protected function errors($type, array $conditions, array $actions)
    {
        return Workflows::validate($type, $conditions, $actions, $this->mailbox);
    }

    public function testConditionsMustBeComplete()
    {
        $status = [[['type' => 'status', 'value' => (string) Conversation::STATUS_CLOSED]]];

        $this->assertSame(['conditions' => 'Add a condition.'], $this->errors(Workflow::TYPE_AUTOMATIC, [], $status));
        $this->assertSame([], $this->errors(Workflow::TYPE_MANUAL, [], $status), 'Manual workflows have no conditions.');
        $this->assertSame(
            ['conditions' => 'Complete or remove the incomplete conditions.'],
            $this->errors(Workflow::TYPE_AUTOMATIC, [[['type' => 'no_such_condition', 'operator' => 'contains', 'value' => 'x']]], $status)
        );
        $this->assertSame(
            ['conditions' => 'Enter a time for the date conditions.'],
            $this->errors(Workflow::TYPE_AUTOMATIC, [[['type' => 'waiting', 'operator' => 'longer', 'value' => ['number' => '', 'metric' => 'h']]]], $status)
        );
        $this->assertSame([], $this->errors(Workflow::TYPE_AUTOMATIC, [[['type' => 'waiting', 'operator' => 'longer', 'value' => ['number' => '2', 'metric' => 'h']]]], $status));
        $this->assertSame(
            ['conditions' => 'Not a valid regex pattern: /[/'],
            $this->errors(Workflow::TYPE_AUTOMATIC, [[['type' => 'subject', 'operator' => 'regex', 'value' => '/[/']]], $status)
        );

        // Modules can refuse a condition.
        $refuse = function ($refused, $row) {
            return $row['type'] == 'subject' && $row['value'] == 'refused' ? true : $refused;
        };
        \Eventy::addFilter('workflow.validate_condition', $refuse, 20, 2);
        $this->assertSame(
            ['conditions' => 'Complete or remove the incomplete conditions.'],
            $this->errors(Workflow::TYPE_AUTOMATIC, [[['type' => 'subject', 'operator' => 'contains', 'value' => 'refused']]], $status)
        );
        \Eventy::removeFilter('workflow.validate_condition', $refuse, 20);
    }

    public function testActionsMustBeComplete()
    {
        $this->assertSame(['actions' => 'Add an action.'], $this->errors(Workflow::TYPE_MANUAL, [], []));
        $this->assertSame(
            ['actions' => 'Complete or remove the incomplete actions.'],
            $this->errors(Workflow::TYPE_MANUAL, [], [[['type' => 'no_such_action', 'value' => '1']]])
        );
        $this->assertSame(
            ['actions' => 'Enter the address to forward to.'],
            $this->errors(Workflow::TYPE_MANUAL, [], [[['type' => 'forward', 'value' => json_encode(['body' => '<p>FYI</p>', 'to' => 'not an address'])]]])
        );
        $this->assertSame([], $this->errors(Workflow::TYPE_MANUAL, [], [[['type' => 'forward', 'value' => json_encode(['body' => '<p>FYI</p>', 'to' => 'boss@example.org'])]]]));
        $this->assertSame(
            ['actions' => 'Complete or remove the incomplete actions.'],
            $this->errors(Workflow::TYPE_MANUAL, [], [[['type' => 'assign', 'value' => '999999']]]),
            'No such user.'
        );
        $this->assertSame(
            ['actions' => 'Only manual workflows can assign to the user running them.'],
            $this->errors(Workflow::TYPE_AUTOMATIC, [[['type' => 'subject', 'operator' => 'contains', 'value' => 'x']]], [[['type' => 'assign', 'value' => (string) Workflow::ASSIGNEE_CURRENT]]])
        );
        $this->assertSame([], $this->errors(Workflow::TYPE_MANUAL, [], [[['type' => 'assign', 'value' => (string) Workflow::ASSIGNEE_CURRENT]]]));
        $this->assertSame(
            ['actions' => 'Complete or remove the incomplete actions.'],
            $this->errors(Workflow::TYPE_MANUAL, [], [[['type' => 'status', 'value' => '99']]]),
            'Not one of the choices.'
        );
        $this->assertSame(
            ['actions' => 'Complete or remove the incomplete actions.'],
            $this->errors(Workflow::TYPE_MANUAL, [], [[['type' => 'notification', 'value' => []]]]),
            'Nobody to notify.'
        );
        $this->assertSame([], $this->errors(Workflow::TYPE_MANUAL, [], [[['type' => 'notification', 'value' => ['assignee']]]]));
    }

    /**
     * Modules add actions (workflows.actions_config) and can refuse one
     * (workflow.validate_action).
     */
    public function testModuleActions()
    {
        $add = function ($config) {
            $config['dummy']['items']['tag'] = ['title' => 'Add a Tag', 'values_type' => 'text'];

            return $config;
        };
        $refuse = function ($refused, $row) {
            return $row['type'] == 'tag' && $row['value'] == 'forbidden' ? true : $refused;
        };
        \Eventy::addFilter('workflows.actions_config', $add, 20, 1);
        \Eventy::addFilter('workflow.validate_action', $refuse, 20, 2);

        try {
            $this->assertSame([], $this->errors(Workflow::TYPE_MANUAL, [], [[['type' => 'tag', 'value' => 'vip']]]));
            $this->assertSame(
                ['actions' => 'Complete or remove the incomplete actions.'],
                $this->errors(Workflow::TYPE_MANUAL, [], [[['type' => 'tag', 'value' => '  ']]]),
                'A text action needs its text.'
            );
            $this->assertSame(
                ['actions' => 'Complete or remove the incomplete actions.'],
                $this->errors(Workflow::TYPE_MANUAL, [], [[['type' => 'tag', 'value' => 'forbidden']]])
            );
        } finally {
            \Eventy::removeFilter('workflows.actions_config', $add, 20);
            \Eventy::removeFilter('workflow.validate_action', $refuse, 20);
        }
    }

    public function testNamesAreUniquePerMailbox()
    {
        $this->workflow('Close', Workflow::TYPE_MANUAL, [[['type' => 'status', 'value' => '3']]], $this->mailbox->id);
        $close = ['name' => 'Close', 'type' => 'manual', 'actions' => [[['type' => 'status', 'value' => '3']]]];

        $refused = $this->saveWorkflow($this->admin, $this->mailbox, $close);

        $this->assertSame(['name' => 'A workflow with this name already exists.'], $refused['messages']);
        $this->assertSame(1, Workflow::where('name', 'Close')->count());

        // The same name for all mailboxes is another workflow.
        $this->assertNull($this->saveWorkflow($this->admin, null, $close));
        $this->assertSame(2, Workflow::where('name', 'Close')->count());
    }

    /**
     * An email action's value: an object in the API (JSON, as before, accepted too), stored as JSON
     * with its HTML made from its Markdown; a manual workflow keeps no conditions.
     */
    public function testHowAWorkflowIsKept()
    {
        $this->assertNull($this->saveWorkflow($this->admin, $this->mailbox, [
            'name' => 'Ask', 'type' => 'automatic', 'maxExecutions' => 3, 'applyToPrevious' => false,
            'conditions' => [[['type' => 'subject', 'operator' => 'contains', 'value' => 'refund'], ['type' => 'waiting', 'operator' => 'longer', 'value' => ['number' => 2, 'metric' => 'h']]]],
            'actions' => [
                [['type' => 'email_customer', 'value' => ['subject' => 'Your refund', 'body_markdown' => 'Hi **{%customer.firstName%}**', 'conv_history' => 'none', 'unknown' => 'x']]],
                // As the editor sent it before 2.93.0: its Markdown wasn't made HTML, so it couldn't be saved.
                [['type' => 'note', 'value' => json_encode(['body_markdown' => 'Check **this**'])]],
                [['type' => 'reply', 'value' => ['body' => '<p>Thanks</p><script>x</script>']]],
                [['type' => 'notification', 'value' => ['assignee', 'last_user']]],
            ],
        ]));
        $workflow = Workflow::where('name', 'Ask')->first();
        $this->assertSame(3, $workflow->max_executions);
        $this->assertSame(['type' => 'waiting', 'operator' => 'longer', 'value' => ['number' => '2', 'metric' => 'h']], $workflow->getConditions()[0][1]);
        $stored = $workflow->getActions();
        $this->assertIsString($stored[0][0]['value']);
        $this->assertEquals(
            ['subject' => 'Your refund', 'body' => '<p>Hi <strong>{%customer.firstName%}</strong></p>', 'body_markdown' => 'Hi **{%customer.firstName%}**', 'conv_history' => 'none'],
            json_decode($stored[0][0]['value'], true)
        );
        $this->assertSame('<p>Check <strong>this</strong></p>', json_decode($stored[1][0]['value'], true)['body']);
        $this->assertSame('<p>Thanks</p>', json_decode($stored[2][0]['value'], true)['body']);

        $got = $this->workflows($this->admin, $this->mailbox, 'get', ['ids' => [(string) $workflow->id]])['list'][0];
        $this->assertEquals(['subject' => 'Your refund', 'body' => '<p>Hi <strong>{%customer.firstName%}</strong></p>', 'body_markdown' => 'Hi **{%customer.firstName%}**', 'conv_history' => 'none'], $got['actions'][0][0]['value']);
        $this->assertSame(['assignee', 'last_user'], $got['actions'][3][0]['value']);
        $this->assertSame(['automatic', true, 3, false, 0], [$got['type'], $got['isActive'], $got['maxExecutions'], $got['applyToPrevious'], $got['ranOn']]);

        // Made manual: no conditions, nothing on existing conversations, no count.
        $this->assertNull($this->saveWorkflow($this->admin, $this->mailbox, ['type' => 'manual', 'applyToPrevious' => true, 'isActive' => false], $workflow->id));
        $workflow->refresh();
        $this->assertSame([Workflow::TYPE_MANUAL, '[]', false, false], [(int) $workflow->type, $workflow->conditions, $workflow->apply_to_prev, $workflow->active]);
        $this->assertNull($this->workflows($this->admin, $this->mailbox, 'get', ['ids' => [(string) $workflow->id]])['list'][0]['ranOn']);

        // Not a row.
        $refused = $this->saveWorkflow($this->admin, $this->mailbox, ['actions' => ['status']], $workflow->id);
        $this->assertSame(['invalidProperties', ['actions']], [$refused['type'], $refused['properties']]);
        $refused = $this->saveWorkflow($this->admin, $this->mailbox, ['maxExecutions' => 0], $workflow->id);
        $this->assertSame(['maxExecutions'], array_keys($refused['messages']));
    }

    public function testRefusals()
    {
        $global = $this->workflow('Everywhere', Workflow::TYPE_MANUAL, [[['type' => 'status', 'value' => '3']]], null);
        $own = $this->workflow('Here', Workflow::TYPE_MANUAL, [[['type' => 'status', 'value' => '3']]], $this->mailbox->id);

        // All mailboxes' workflows: admins.
        $this->assertSame(['error' => 'forbidden'], $this->workflows($this->agent, null, 'sort', ['ids' => [(string) $global->id]]));
        $this->assertSame(['error' => 'invalidArguments'], $this->mailboxApi($this->admin, 'Workflow/sort', ['mailboxId' => '999999', 'ids' => [(string) $global->id]]));

        // Deleting a global workflow: admins, even for users who may edit workflows.
        $this->agent->permissions = [User::PERM_EDIT_WORKFLOWS => true];
        $this->agent->save();
        $this->assertSame(['error' => 'forbidden'], $this->workflows($this->agent->fresh(), null, 'set', ['destroy' => [(string) $global->id]]));
        $this->assertNotNull(Workflow::find($global->id));
        // Another mailbox's (or all mailboxes') workflow isn't the mailbox's.
        $this->assertSame('notFound', $this->workflows($this->agent->fresh(), $this->mailbox, 'set', ['destroy' => [(string) $global->id]])['notDestroyed'][(string) $global->id]['type']);
        $this->assertSame([(string) $own->id], $this->workflows($this->agent->fresh(), $this->mailbox, 'set', ['destroy' => [(string) $own->id]])['destroyed']);
        // A mailbox they can't open.
        $other = $this->createMailbox();
        $this->assertSame(['error' => 'forbidden'], $this->workflows($this->agent->fresh(), $other, 'get'));

        $this->postAjax($this->admin, route('workflows.ajax'), ['action' => 'nonsense'])
            ->assertJson(['status' => 'error', 'msg' => 'Unknown action']);
    }

    public function testRunThatDeletesTheConversationRedirectsToTheMailbox()
    {
        $global = $this->workflow('Purge', Workflow::TYPE_MANUAL, [[['type' => 'delete_forever', 'value' => '']]], null);
        $conversation = $this->conversation();

        $response = $this->postAjax($this->agent, route('workflows.ajax'), [
            'action' => 'run', 'workflow_id' => $global->id, 'conversation_id' => $conversation->id, 'mailbox_id' => $this->mailbox->id,
        ]);

        $response->assertJson(['status' => 'success', 'redirect_url' => route('mailboxes.view', ['id' => $this->mailbox->id])]);
        $this->assertNull(Conversation::find($conversation->id));

        // A mailbox's workflow: to its mailbox.
        $own = $this->workflow('Purge here', Workflow::TYPE_MANUAL, [[['type' => 'delete_forever', 'value' => '']]], $this->mailbox->id);
        $conversation = $this->conversation();
        $this->postAjax($this->agent, route('workflows.ajax'), ['action' => 'run', 'workflow_id' => $own->id, 'conversation_id' => $conversation->id])
            ->assertJson(['status' => 'success', 'redirect_url' => route('mailboxes.view', ['id' => $this->mailbox->id])]);
    }

    public function testRunThatKeepsTheConversationStays()
    {
        $global = $this->workflow('Close', Workflow::TYPE_MANUAL, [[['type' => 'status', 'value' => (string) Conversation::STATUS_CLOSED]]], null);
        $conversation = $this->conversation();

        $response = $this->postAjax($this->agent, route('workflows.ajax'), ['action' => 'run', 'workflow_id' => $global->id, 'conversation_id' => $conversation->id]);

        $response->assertJson(['status' => 'success']);
        $this->assertArrayNotHasKey('redirect_url', $response->json());
    }
}
