<?php

namespace App\Jmap\Types;

use App\Conversation;
use App\Jmap\MethodError;
use App\Jmap\Session;
use App\Jmap\SetError;
use App\Mailbox;
use App\Misc\EditorVars;
use App\Misc\Markdown;
use App\User;
use App\Workflow;
use App\Workflows\Actions;
use App\Workflows\Conditions;
use App\Workflows\Runner;
use Illuminate\Support\Facades\Validator;

/**
 * Workflows (App\Workflow, js/app/workflows.js): a mailbox's (mailboxId), for those who may edit
 * them (Workflow::canEdit()), or all mailboxes' (mailboxId null), for admins. get gives them in
 * their order: name, type (automatic or manual), whether it's on (isActive) and was completed
 * (isComplete: one imported may not be), how often it may run on a conversation (maxExecutions),
 * whether it also runs on those from before it (applyToPrevious), its conditions (AND groups of OR
 * rows: {type, operator, value}) and actions (groups of one row; an email's value an object), and
 * on how many conversations it ran (ranOn). set creates, changes and deletes them; one saved on
 * and for existing conversations runs on those in the background. sort puts them in a new order.
 * run runs a manual one on a conversation, for whoever sees it. A mailbox's /get says how many of
 * all mailboxes' run before them (globalCount); editor gives what the editor offers.
 */
class Workflows extends Type
{
    const PROPERTIES = ['id', 'name', 'type', 'isActive', 'isComplete', 'maxExecutions', 'applyToPrevious', 'conditions', 'actions', 'ranOn'];

    const SETTABLE = ['name', 'type', 'isActive', 'maxExecutions', 'applyToPrevious', 'conditions', 'actions'];

    const TYPES = ['automatic' => Workflow::TYPE_AUTOMATIC, 'manual' => Workflow::TYPE_MANUAL];

    /**
     * An email action's settings, as stored.
     */
    const EMAIL_FIELDS = ['to', 'cc', 'bcc', 'subject', 'body', 'body_markdown', 'no_signature', 'conv_history', 'sender_name'];

    public function get(array $arguments)
    {
        $mailbox = $this->mailbox($arguments);
        $ids = $this->ids($arguments, true);
        $properties = $this->properties($arguments);
        $workflows = Workflow::where('mailbox_id', $mailbox ? $mailbox->id : null)->orderBy('sort_order')->orderBy('id')->get();
        $counts = !$properties || in_array('ranOn', $properties)
            ? \DB::table(Workflow::CONVERSATIONS_TABLE)->whereIn('workflow_id', $workflows->pluck('id'))->groupBy('workflow_id')->selectRaw('workflow_id, count(*) as ran')->pluck('ran', 'workflow_id')
            : collect();
        $objects = [];
        foreach ($workflows as $workflow) {
            $objects[$workflow->id] = $this->object($workflow, (int) ($counts[$workflow->id] ?? 0));
        }

        // All mailboxes' run first.
        $global_count = $mailbox ? Workflow::whereNull('mailbox_id')->where('active', true)->count() : 0;

        return $this->found($objects, $ids, $properties, $this->state($mailbox)) + ['globalCount' => $global_count];
    }

    /**
     * What the editor offers for a mailbox's workflows (mailboxId; null: all mailboxes'): the
     * conditions and actions there are, and the variables of its emails.
     */
    public function editor(array $arguments)
    {
        $mailbox = $this->mailbox($arguments);
        $mailbox_id = $mailbox ? $mailbox->id : null;

        return [
            'accountId'  => Session::ACCOUNT_ID,
            'mailboxId'  => $mailbox ? (string) $mailbox->id : null,
            'conditions' => self::editorConfig(Conditions::config($mailbox_id)),
            'actions'    => self::editorConfig(Actions::config($mailbox_id)),
            'editorVars' => EditorVars::menu(),
        ];
    }

    public function set(array $arguments)
    {
        $mailbox = $this->mailbox($arguments);
        foreach (['create', 'update'] as $name) {
            if (isset($arguments[$name]) && (!is_array($arguments[$name]) || ($arguments[$name] && array_is_list($arguments[$name])))) {
                throw new MethodError('invalidArguments', $name.' is an object.');
            }
        }
        $create = $arguments['create'] ?? [];
        $update = $arguments['update'] ?? [];
        $destroy = $arguments['destroy'] ?? [];
        if (!is_array($destroy) || !array_is_list($destroy) || array_filter($destroy, fn ($id) => !is_string($id))) {
            throw new MethodError('invalidArguments', 'destroy is a list of IDs.');
        }
        if (count($create) + count($update) + count($destroy) > Session::MAX_OBJECTS_IN_SET) {
            throw new MethodError('requestTooLarge', 'At most '.Session::MAX_OBJECTS_IN_SET.' objects.');
        }
        $response = ['accountId' => Session::ACCOUNT_ID, 'oldState' => $this->state($mailbox), 'created' => null, 'updated' => null, 'destroyed' => null, 'notCreated' => null, 'notUpdated' => null, 'notDestroyed' => null];

        foreach ($create as $creation_id => $properties) {
            try {
                if (!isset($properties['name'])) {
                    throw new SetError('invalidProperties', __('validation.required', ['attribute' => __('Name')]), ['name'], ['name' => __('validation.required', ['attribute' => __('Name')])]);
                }
                $workflow = new Workflow();
                $workflow->mailbox_id = $mailbox ? $mailbox->id : null;
                $workflow->type = Workflow::TYPE_AUTOMATIC;
                $workflow->active = true;
                $workflow->max_executions = 1;
                $workflow->sort_order = (int) Workflow::where('mailbox_id', $workflow->mailbox_id)->max('sort_order') + 1;
                $this->save($mailbox, $workflow, $properties);
                $response['created'][$creation_id] = ['id' => (string) $workflow->id];
            } catch (SetError $e) {
                $response['notCreated'][$creation_id] = $e->toArray();
            }
        }
        foreach ($update as $id => $patch) {
            $workflow = $this->workflow($mailbox, $id);
            if (!$workflow) {
                $response['notUpdated'][(string) $id] = (new SetError('notFound'))->toArray();
                continue;
            }
            try {
                $this->save($mailbox, $workflow, $patch);
                $response['updated'][(string) $id] = null;
            } catch (SetError $e) {
                $response['notUpdated'][(string) $id] = $e->toArray();
            }
        }
        foreach ($destroy as $id) {
            $workflow = $this->workflow($mailbox, $id);
            if (!$workflow) {
                $response['notDestroyed'][$id] = (new SetError('notFound'))->toArray();
                continue;
            }
            \DB::table(Workflow::CONVERSATIONS_TABLE)->where('workflow_id', $workflow->id)->delete();
            $workflow->delete();
            $response['destroyed'][] = $id;
        }
        $response['newState'] = $this->state($mailbox);

        return $response;
    }

    /**
     * Puts them in a new order (mailboxId, ids: the workflows in theirs).
     */
    public function sort(array $arguments)
    {
        $mailbox = $this->mailbox($arguments);
        $ids = $arguments['ids'] ?? null;
        if (!is_array($ids) || !array_is_list($ids) || array_filter($ids, fn ($id) => !is_string($id) || !ctype_digit($id))) {
            throw new MethodError('invalidArguments', 'ids is a list of IDs.');
        }
        foreach ($ids as $i => $id) {
            Workflow::where('mailbox_id', $mailbox ? $mailbox->id : null)->where('id', $id)->update(['sort_order' => $i + 1]);
        }

        return ['accountId' => Session::ACCOUNT_ID, 'newState' => $this->state($mailbox)];
    }

    /**
     * Conditions or actions for the editor (Conditions::config(), Actions::config()): choices as
     * [value, title] pairs (JavaScript would reorder numeric keys); none: [].
     */
    public static function editorConfig(array $config)
    {
        foreach ($config as $group_key => $group) {
            foreach ((array) ($group['items'] ?? []) as $key => $item) {
                if (array_key_exists('values', $item)) {
                    $options = [];
                    foreach ((array) $item['values'] as $value => $title) {
                        $options[] = [(string) $value, (string) $title];
                    }
                    $config[$group_key]['items'][$key]['values'] = $options;
                }
            }
        }

        return $config;
    }

    /**
     * What a workflow lacks: errors by property ('conditions', 'actions'), or [].
     */
    public static function validate($type, array $conditions, array $actions, ?Mailbox $mailbox)
    {
        $errors = [];
        $mailbox_id = $mailbox ? $mailbox->id : null;
        if ($type == Workflow::TYPE_AUTOMATIC && !$conditions) {
            $errors['conditions'] = __('Add a condition.');
        }
        foreach ($conditions as $group) {
            foreach ($group as $row) {
                $item = Conditions::item($row['type'], $mailbox_id);
                $value = $row['value'] ?? null;
                if (!$item || empty($row['operator']) || !isset($item['operators'][$row['operator']])) {
                    $errors['conditions'] = __('Complete or remove the incomplete conditions.');
                } elseif (($item['values_type'] ?? '') == 'date' && !Conditions::seconds((array) $value)) {
                    $errors['conditions'] = __('Enter a time for the date conditions.');
                } elseif (!isset($item['values']) && !in_array($row['operator'], ['customer', 'note']) && trim((string) (is_scalar($value) ? $value : '')) === '' && ($item['values_type'] ?? '') != 'date') {
                    $errors['conditions'] = __('Complete or remove the incomplete conditions.');
                } elseif ($row['operator'] == 'regex' && @preg_match((string) $value, '') === false) {
                    $errors['conditions'] = __('Not a valid regex pattern: :pattern', ['pattern' => $value]);
                } elseif (\Eventy::filter('workflow.validate_condition', false, $row, null)) {
                    $errors['conditions'] = __('Complete or remove the incomplete conditions.');
                }
            }
        }

        if (!$actions) {
            $errors['actions'] = __('Add an action.');
        }
        foreach ($actions as $group) {
            foreach ($group as $row) {
                $item = Actions::item($row['type'], $mailbox_id);
                $value = $row['value'] ?? null;
                $email = Actions::email($value);
                if (!$item) {
                    $errors['actions'] = __('Complete or remove the incomplete actions.');
                } elseif (in_array($row['type'], Actions::EMAIL_TYPES) && trim(strip_tags((string) ($email['body'] ?? ''), '<img>')) === '') {
                    $errors['actions'] = __('Write the text of the emails and notes.');
                } elseif ($row['type'] == 'forward' && !Conversation::sanitizeEmails($email['to'] ?? '')) {
                    $errors['actions'] = __('Enter the address to forward to.');
                } elseif ($row['type'] == 'assign' && !in_array((int) $value, [-1, Workflow::ASSIGNEE_CURRENT]) && !User::nonDeleted()->where('id', (int) $value)->exists()) {
                    $errors['actions'] = __('Complete or remove the incomplete actions.');
                } elseif ($row['type'] == 'assign' && (int) $value == Workflow::ASSIGNEE_CURRENT && $type == Workflow::TYPE_AUTOMATIC) {
                    $errors['actions'] = __('Only manual workflows can assign to the user running them.');
                } elseif (!empty($item['values']) && $row['type'] != 'notification' && !in_array((string) (is_scalar($value) ? $value : ''), array_map('strval', array_keys($item['values'])), true)) {
                    $errors['actions'] = __('Complete or remove the incomplete actions.');
                } elseif ($row['type'] == 'notification' && !array_filter((array) $value)) {
                    $errors['actions'] = __('Complete or remove the incomplete actions.');
                } elseif (($item['values_type'] ?? '') == 'text' && trim((string) (is_scalar($value) ? $value : '')) === '') {
                    $errors['actions'] = __('Complete or remove the incomplete actions.');
                } elseif (\Eventy::filter('workflow.validate_action', false, $row, null)) {
                    $errors['actions'] = __('Complete or remove the incomplete actions.');
                }
            }
        }

        return $errors;
    }

    /**
     * Saves what's given of a workflow ($properties, SETTABLE): refused, says why (by property). A
     * manual one has no conditions.
     */
    protected function save(?Mailbox $mailbox, Workflow $workflow, $properties)
    {
        if (!is_array($properties) || ($properties && array_is_list($properties)) || array_diff(array_keys($properties), self::SETTABLE)) {
            throw new SetError('invalidProperties', 'Unknown properties.', array_values(array_diff(array_keys((array) $properties), self::SETTABLE)));
        }
        $validator = Validator::make($properties, [
            'name'            => 'sometimes|required|string|max:75',
            'type'            => 'in:'.implode(',', array_keys(self::TYPES)),
            'isActive'        => 'boolean:strict',
            'maxExecutions'   => 'integer|min:1|max:1000000',
            'applyToPrevious' => 'boolean:strict',
            'conditions'      => 'array|list',
            'actions'         => 'array|list',
        ], [], ['name' => __('Name'), 'maxExecutions' => __('Max Executions')]);
        if ($validator->fails()) {
            $messages = array_map(fn ($errors) => $errors[0], $validator->errors()->messages());
            throw new SetError('invalidProperties', reset($messages), array_keys($messages), $messages);
        }
        if (array_key_exists('name', $properties)) {
            $name = trim(strip_tags($properties['name']));
            if ($name === '') {
                $message = __('validation.required', ['attribute' => __('Name')]);
                throw new SetError('invalidProperties', $message, ['name'], ['name' => $message]);
            }
            if (Workflow::where('mailbox_id', $mailbox ? $mailbox->id : null)->where('name', $name)->where('id', '!=', (int) $workflow->id)->exists()) {
                $message = __('A workflow with this name already exists.');
                throw new SetError('invalidProperties', $message, ['name'], ['name' => $message]);
            }
            $workflow->name = $name;
        }
        $type = array_key_exists('type', $properties) ? self::TYPES[$properties['type']] : (int) $workflow->type;
        $conditions = $type == Workflow::TYPE_AUTOMATIC
            ? (array_key_exists('conditions', $properties) ? $this->rows($properties['conditions'], 'conditions') : $workflow->getConditions())
            : [];
        $actions = array_key_exists('actions', $properties) ? $this->rows($properties['actions'], 'actions') : $workflow->getActions();
        $errors = self::validate($type, $conditions, $actions, $mailbox);
        if ($errors) {
            throw new SetError('invalidProperties', reset($errors), array_keys($errors), $errors);
        }

        $workflow->type = $type;
        $workflow->setConditions($conditions);
        $workflow->setActions($actions);
        $workflow->complete = true;
        if (array_key_exists('isActive', $properties)) {
            $workflow->active = $properties['isActive'];
        }
        if (array_key_exists('maxExecutions', $properties)) {
            $workflow->max_executions = $properties['maxExecutions'];
        }
        if (array_key_exists('applyToPrevious', $properties)) {
            $workflow->apply_to_prev = $properties['applyToPrevious'];
        }
        $workflow->apply_to_prev = $type == Workflow::TYPE_AUTOMATIC && $workflow->apply_to_prev;
        $workflow->save();

        if ($workflow->active && $workflow->apply_to_prev) {
            \App\Jobs\ApplyWorkflow::dispatch($workflow->id)->onQueue('default');
        }
    }

    /**
     * Conditions or actions as stored ($mode: which): groups of rows {type, operator, value}; an
     * email action's value as JSON, its HTML made from its Markdown.
     */
    protected function rows(array $groups, $mode)
    {
        $result = [];
        foreach ($groups as $group) {
            if (!is_array($group) || !array_is_list($group)) {
                throw new SetError('invalidProperties', $mode.' are lists of rows.', [$mode]);
            }
            $rows = [];
            foreach ($group as $row) {
                if (!is_array($row) || !is_string($row['type'] ?? null) || (isset($row['operator']) && !is_string($row['operator']))) {
                    throw new SetError('invalidProperties', $mode.' rows are {type, operator, value}.', [$mode]);
                }
                $stored = ['type' => $row['type']];
                if (isset($row['operator'])) {
                    $stored['operator'] = $row['operator'];
                }
                $value = $row['value'] ?? null;
                if ($mode == 'actions' && in_array($row['type'], Actions::EMAIL_TYPES)) {
                    $value = json_encode($this->email(Actions::email($value)), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                } elseif (is_int($value) || is_float($value)) {
                    $value = (string) $value;
                } elseif (is_array($value)) {
                    $value = array_map(fn ($one) => is_scalar($one) ? (string) $one : '', $value);
                } elseif ($value !== null && !is_string($value)) {
                    $value = (string) $value;
                }
                if ($value !== null) {
                    $stored['value'] = $value;
                }
                $rows[] = $stored;
            }
            $result[] = $rows;
        }

        return Workflow::groups($result);
    }

    /**
     * An email action's settings: the known ones, as text; written in Markdown, its HTML too.
     */
    protected function email(array $email)
    {
        $result = [];
        foreach (self::EMAIL_FIELDS as $field) {
            if (isset($email[$field]) && is_scalar($email[$field])) {
                $result[$field] = (string) $email[$field];
            }
        }
        if (isset($result['body_markdown'])) {
            $result['body'] = Markdown::toHtml($result['body_markdown']);
        } elseif (isset($result['body'])) {
            $result['body'] = \Helper::stripDangerousTags($result['body']);
        }

        return $result;
    }

    protected function object(Workflow $workflow, $ran_on)
    {
        $actions = $workflow->getActions();
        foreach ($actions as $i => $group) {
            foreach ($group as $j => $row) {
                if (in_array($row['type'], Actions::EMAIL_TYPES)) {
                    $actions[$i][$j]['value'] = (object) Actions::email($row['value'] ?? null);
                }
            }
        }

        return [
            'id'              => (string) $workflow->id,
            'name'            => (string) $workflow->name,
            'type'            => $workflow->isAutomatic() ? 'automatic' : 'manual',
            'isActive'        => (bool) $workflow->active,
            'isComplete'      => (bool) $workflow->complete,
            'maxExecutions'   => max(1, (int) $workflow->max_executions),
            'applyToPrevious' => (bool) $workflow->apply_to_prev,
            'conditions'      => $workflow->getConditions(),
            'actions'         => $actions,
            'ranOn'           => $workflow->isAutomatic() ? $ran_on : null,
        ];
    }

    /**
     * Runs an active manual workflow (workflowId) on a conversation the user sees (conversationId)
     * of its mailbox: what to say (message), and whether they still see the conversation (visible).
     */
    public function run(array $arguments)
    {
        $workflow_id = $arguments['workflowId'] ?? null;
        $conversation_id = $arguments['conversationId'] ?? null;
        if (!is_string($workflow_id) || !ctype_digit($workflow_id) || !is_string($conversation_id) || !ctype_digit($conversation_id)) {
            throw new MethodError('invalidArguments', 'workflowId and conversationId are IDs.');
        }
        $workflow = Workflow::find($workflow_id);
        $conversation = Conversation::find($conversation_id);
        if (!$workflow || !$conversation || $workflow->isAutomatic() || !$workflow->active
            || ($workflow->mailbox_id && $workflow->mailbox_id != $conversation->mailbox_id)
            || !$this->user->can('view', $conversation)
        ) {
            throw new MethodError('forbidden', __('Not enough permissions'));
        }
        Runner::runManual($workflow, [$conversation], $this->user);
        $conversation = Conversation::find($conversation->id);

        return [
            'accountId' => Session::ACCOUNT_ID,
            'message'   => __('Workflow :workflow has run', ['workflow' => $workflow->name]),
            'visible'   => $conversation && $this->user->can('view', $conversation),
        ];
    }

    /**
     * The mailbox the call names (mailboxId), when the user may edit its workflows; none (null):
     * all mailboxes', for admins.
     */
    protected function mailbox(array $arguments)
    {
        $id = $arguments['mailboxId'] ?? null;
        if ($id === null) {
            if (!$this->user->isAdmin()) {
                throw new MethodError('forbidden', __('Not enough permissions'));
            }

            return null;
        }
        $mailbox = is_string($id) && ctype_digit($id) ? Mailbox::find($id) : null;
        if (!$mailbox) {
            throw new MethodError('invalidArguments', __('Mailbox not found'));
        }
        if (!Workflow::canEdit($this->user, $mailbox)) {
            throw new MethodError('forbidden', __('Not enough permissions'));
        }

        return $mailbox;
    }

    protected function workflow(?Mailbox $mailbox, $id)
    {
        return ctype_digit((string) $id) ? Workflow::where('mailbox_id', $mailbox ? $mailbox->id : null)->find($id) : null;
    }

    protected function state(?Mailbox $mailbox)
    {
        return substr(sha1(json_encode(Workflow::where('mailbox_id', $mailbox ? $mailbox->id : null)->orderBy('id')->get(['id', 'updated_at', 'sort_order'])->toArray())), 0, 16);
    }
}
