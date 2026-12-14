<?php

namespace App\Jmap\Types;

use App\ActivityLog;
use App\Ai\Usage;
use App\Customer;
use App\Jmap\MethodError;
use App\Jmap\Session;
use App\Misc\ChatLog;
use App\SendLog;
use App\Thread;
use App\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Rap2hpoutre\LaravelLogViewer\LaravelLogViewer;

/**
 * Manage › Logs (js/app/logs.js), for administrators; the application's log files for operators.
 * Log/get gives the logs there are, in their order: each its title and its entries on a page.
 * Log/query answers a page of a log (ActivityLog's names: an activity log, out_emails, ai, app or a
 * channel's out_telegram, out_nostr, out_matrix) for its filter: its columns, its entries as cells,
 * each a list of parts ({text, url, newTab, title, muted, badge, outline, pre, break}) or a text, their
 * Details, the filters it has and whether it can be cleared. Log/clear empties an activity log, or
 * deletes a log file or all of them.
 */
class Logs extends Type
{
    const FILTERS = ['feature', 'outcome', 'model', 'mailboxId', 'level', 'search', 'file', 'threadId'];

    const CHANNELS = [ActivityLog::NAME_OUT_TELEGRAM => 'telegram', ActivityLog::NAME_OUT_NOSTR => 'nostr', ActivityLog::NAME_OUT_MATRIX => 'matrix'];

    /**
     * Entries on a page.
     */
    const LIMITS = ['activity' => 20, 'other' => 50];

    const LEVEL_TONES = ['emergency' => 'danger', 'alert' => 'danger', 'critical' => 'danger', 'error' => 'danger', 'failed' => 'danger', 'warning' => 'warning', 'processed' => 'success'];

    public function get(array $arguments)
    {
        if (!$this->user->isAdmin()) {
            throw new MethodError('forbidden', 'Logs are for administrators.');
        }
        $logs = [];
        foreach (ActivityLog::menuNames($this->user) as $name) {
            $logs[$name] = ['id' => $name, 'title' => ActivityLog::getLogTitle($name), 'limit' => self::limit($name)];
        }

        return $this->found($logs, $this->ids($arguments, true), null, substr(sha1(json_encode($logs)), 0, 16));
    }

    public function query(array $arguments)
    {
        $name = $this->name($arguments);
        $filter = $arguments['filter'] ?? [];
        if (!is_array($filter) || array_diff(array_keys($filter), self::FILTERS) || array_filter($filter, fn ($value) => $value !== null && !is_string($value))) {
            throw new MethodError('invalidArguments', 'filter has '.implode(', ', self::FILTERS).', each a string.');
        }
        $position = $arguments['position'] ?? 0;
        if (!is_int($position) || $position < 0) {
            throw new MethodError('invalidArguments', 'position is a number from 0.');
        }
        $filter = array_map(fn ($value) => trim((string) $value), $filter);
        $limit = self::limit($name);
        $page = intdiv($position, $limit) + 1;

        if ($name == ActivityLog::NAME_APP_LOGS) {
            $log = $this->appLog($filter, $page, $limit);
        } elseif ($name == ActivityLog::NAME_AI) {
            $log = $this->aiLog($filter, $page, $limit);
        } elseif (isset(self::CHANNELS[$name])) {
            $log = $this->channelLog(self::CHANNELS[$name], $filter, $page);
        } elseif ($name == ActivityLog::NAME_OUT_EMAILS) {
            $log = $this->sendLog($filter, $page, $limit);
        } else {
            $log = $this->activityLog($name, $page, $limit);
        }

        return [
            'accountId' => Session::ACCOUNT_ID,
            'name'      => $name,
            'title'     => ActivityLog::getLogTitle($name),
            'position'  => ($page - 1) * $limit,
            'limit'     => $limit,
        ] + $log + ['filters' => [], 'search' => null, 'clearable' => false, 'file' => null, 'tooLarge' => false];
    }

    public function clear(array $arguments)
    {
        $name = $this->name($arguments);
        $result = ['accountId' => Session::ACCOUNT_ID, 'name' => $name];
        if ($name == ActivityLog::NAME_APP_LOGS) {
            $viewer = new LaravelLogViewer();
            $files = $viewer->getFiles(true);
            if (!empty($arguments['all'])) {
                foreach ($files as $file) {
                    app('files')->delete($viewer->getStoragePath().'/'.$file);
                }

                return $result + ['message' => __('Done')];
            }
            $file = $arguments['file'] ?? null;
            if (!is_string($file) || !in_array($file, $files, true) || basename($file) !== $file) {
                throw new MethodError('invalidArguments', 'file is one of the log files, or all is true.');
            }
            app('files')->delete($viewer->getStoragePath().'/'.$file);

            return $result + ['message' => __('Done')];
        }
        if (!$this->clearable($name)) {
            throw new MethodError('invalidArguments', 'This log can\'t be cleared.');
        }
        ActivityLog::where('log_name', $name)->delete();

        return $result + ['message' => __('Log successfully cleared')];
    }

    /**
     * The log asked for, if the user may read it.
     */
    protected function name(array $arguments)
    {
        if (!$this->user->isAdmin()) {
            throw new MethodError('forbidden', 'Logs are for administrators.');
        }
        $name = $arguments['name'] ?? null;
        if (!is_string($name) || !preg_match('/^[a-z0-9_]{1,64}$/', $name)) {
            throw new MethodError('invalidArguments', 'name is a log\'s name.');
        }
        if ($name == ActivityLog::NAME_APP_LOGS && !$this->user->can('operate')) {
            throw new MethodError('forbidden', 'The application\'s log files are the operator\'s.');
        }

        return $name;
    }

    /**
     * Entries on a page of the log.
     */
    public static function limit($name)
    {
        return $name == ActivityLog::NAME_APP_LOGS || $name == ActivityLog::NAME_AI || isset(self::CHANNELS[$name])
            ? self::LIMITS['other'] : self::LIMITS['activity'];
    }

    /**
     * Activity logs can be emptied, not the other logs.
     */
    protected function clearable($name)
    {
        return !in_array($name, [ActivityLog::NAME_OUT_EMAILS, ActivityLog::NAME_APP_LOGS, ActivityLog::NAME_AI], true) && !isset(self::CHANNELS[$name]);
    }

    /**
     * An activity log: the date, who did it, what happened and its properties, as columns where
     * this page has them; the long text (status, error or event) kept to a line, whole in Details.
     */
    protected function activityLog($name, $page, $limit)
    {
        $activities = ActivityLog::inLog($name)->orderBy('created_at', 'desc')->orderBy('id', 'desc')->paginate($limit, ['*'], 'page', $page);
        $rows = [];
        foreach ($activities as $activity) {
            $row = ['date' => $activity->created_at];
            if ($activity->causer) {
                $row[$activity->causer_type == 'App\User' ? 'user' : 'customer'] = $activity->causer;
            }
            $row['event'] = $activity->getEventDescription();
            foreach ($activity->properties as $property => $value) {
                $row[$property] = is_string($value) ? $value : json_encode($value);
            }
            $rows[] = ['id' => (string) $activity->id, 'values' => $row];
        }

        return $this->table($rows, $activities->total(), ActivityLog::getLogTitle($name)) + ['clearable' => $this->clearable($name) && $activities->total() > 0];
    }

    /**
     * Outgoing emails (the send log), all or one message's: the recipient once, the status in
     * plain words; the technical part in Details.
     */
    protected function sendLog(array $filter, $page, $limit)
    {
        $query = SendLog::orderBy('created_at', 'desc')->orderBy('id', 'desc');
        if (($filter['threadId'] ?? '') !== '') {
            $query->where('thread_id', (int) $filter['threadId']);
        }
        $records = $query->paginate($limit, ['*'], 'page', $page);
        $rows = [];
        foreach ($records as $record) {
            [$status, $details] = $record->getStatusForPeople();
            $rows[] = ['id' => (string) $record->id, 'values' => [
                'date'         => $record->created_at,
                'type'         => $record->getMailTypeName(),
                'recipient'    => $record->customer ?: ($record->user ?: $record->email),
                'email'        => $record->email,
                'status'       => $status,
                'conversation' => $record->thread_id ? Thread::find($record->thread_id) : '',
                'details'      => $details,
            ]];
        }

        return $this->table($rows, $records->total(), ActivityLog::getLogTitle(ActivityLog::NAME_OUT_EMAILS), ['date', 'type', 'recipient', 'status', 'conversation'])
            + ['filter' => ['threadId' => ($filter['threadId'] ?? '') !== '' ? (string) (int) $filter['threadId'] : null]];
    }

    /**
     * The activity and send logs' rows as columns that have something on this page; Details
     * shows every column and the details.
     */
    protected function table(array $rows, $total, $title, ?array $columns = null)
    {
        if ($columns === null) {
            $columns = [];
            foreach ($rows as $row) {
                $columns = array_values(array_unique(array_merge($columns, array_keys($row['values']))));
            }
        }
        $entries = [];
        foreach ($rows as $row) {
            $cells = [];
            foreach (array_unique(array_merge($columns, ['details'])) as $column) {
                $cell = $this->activityCell($row['values'], $column);
                if ($cell !== '') {
                    $cells[$column] = $cell;
                }
            }
            $entries[] = ['id' => $row['id'], 'cells' => array_intersect_key($cells, array_flip($columns)), 'detailsTitle' => $title,
                'details' => array_map(fn ($column) => [ActivityLog::formatColTitle($column), $cells[$column]], array_keys($cells))];
        }
        $columns = array_values(array_filter($columns, fn ($column) => collect($entries)->contains(fn ($entry) => isset($entry['cells'][$column]))));

        return [
            'columns' => array_map(fn ($column) => ['id' => $column, 'title' => ActivityLog::formatColTitle($column)], $columns),
            'long'    => collect(['status', 'error', 'event'])->first(fn ($column) => in_array($column, $columns, true)),
            'entries' => $entries,
            'total'   => $total,
        ];
    }

    /**
     * A value of an activity or send log as a cell: people and conversations as links.
     */
    protected function activityCell(array $row, $column)
    {
        $value = $row[$column] ?? null;
        if ($value === null || $value === '') {
            return '';
        }
        if ($column == 'conversation' && is_string($value) && preg_match('/^#[0-9]+\-([0-9]+)$/', $value, $match)) {
            $value = Thread::find($match[1]) ?: $value;
        }
        if ($column == 'thread' && !is_object($value)) {
            $value = Thread::find($value) ?: $value;
        }
        if ($value instanceof User || $value instanceof Customer) {
            $name = $value->getFullName(true);

            return [['text' => $name, 'url' => $value->url(), 'title' => !empty($row['email']) && $row['email'] != $name ? $row['email'] : null]];
        }
        if ($column == 'date') {
            return User::dateFormat(new Carbon($value), 'M j, H:i:s');
        }
        if ($value instanceof Thread) {
            return [['text' => '#'.($value->conversation->number ?? ''), 'url' => route('conversations.view', ['id' => $value->conversation_id]).'#thread-'.$value->id, 'newTab' => true]];
        }

        return (string) $value;
    }

    /**
     * Each call to an AI model, newest first: filtered by feature, outcome (errors) and model.
     */
    protected function aiLog(array $filter, $page, $limit)
    {
        $query = Usage::with(['mailbox', 'conversation'])->orderBy('created_at', 'desc')->orderBy('id', 'desc');
        $feature = $filter['feature'] ?? '';
        if ($feature !== '') {
            $query->where('feature', $feature);
        }
        $outcome = ($filter['outcome'] ?? '') == 'errors' ? 'errors' : '';
        if ($outcome) {
            $query->where('status', '!=', Usage::STATUS_OK);
        }
        $model = $filter['model'] ?? '';
        if ($model !== '') {
            $query->where('model', $model);
        }
        $calls = $query->paginate($limit, ['*'], 'page', $page);
        $none = [['text' => '—', 'muted' => true]];
        $entries = [];
        foreach ($calls as $call) {
            [$status_name, $status_tone] = $call->statusName();
            $provider = \App\Ai\Providers::PRESETS[$call->provider]['name'] ?? $call->provider;
            $model_cell = $call->model ? [['text' => $provider.' ·', 'muted' => true], ['text' => $call->model]] : $none;
            foreach ([[$call->backup, __('Backup'), false], [$call->fast_tier, __('Fast'), true], [$call->fast, __('Less Reasoning'), true]] as [$shown, $text, $outline]) {
                if ($shown) {
                    $model_cell[] = ['text' => $text, 'badge' => 'neutral', 'outline' => $outline];
                }
            }
            $date = User::dateFormat($call->created_at, 'M j, H:i:s');
            $error = (string) $call->error;
            $entries[] = [
                'id'    => (string) $call->id,
                'cells' => [
                    'date'         => $date,
                    'feature'      => Usage::featureName($call->feature),
                    'model'        => $model_cell,
                    'duration'     => $call->duration_ms !== null ? Usage::formatDuration($call->duration_ms) : $none,
                    'tokens'       => $call->input_tokens || $call->output_tokens ? number_format($call->input_tokens).' / '.number_format($call->output_tokens) : $none,
                    'mailbox'      => $call->mailbox ? $call->mailbox->name : '',
                    'conversation' => $call->conversation ? [['text' => '#'.$call->conversation->number, 'url' => route('conversations.view', ['id' => $call->conversation_id]), 'newTab' => true]] : '',
                    'status'       => array_merge([['text' => $status_name, 'badge' => $status_tone]], $error !== '' ? [['text' => $error, 'muted' => true]] : []),
                ],
                'detailsTitle' => Usage::featureName($call->feature),
                'details'      => $error === '' ? null : [
                    [__('Date'), $date], [__('Model'), $provider.' · '.$call->model], [__('Status'), $status_name], [__('Error'), [['text' => $error, 'pre' => true]]],
                ],
            ];
        }
        $features = Usage::select('feature')->distinct()->orderBy('feature')->pluck('feature');
        $models = Usage::whereNotNull('model')->select('model')->distinct()->orderBy('model')->pluck('model');

        return [
            'columns' => self::columns(['date' => __('Date'), 'feature' => __('Feature'), 'model' => __('Model'), 'duration' => __('Duration'),
                'tokens' => __('Tokens (In / Out)'), 'mailbox' => __('Mailbox'), 'conversation' => __('Conversation'), 'status' => __('Status')]),
            'long'    => 'status',
            'entries' => $entries,
            'total'   => $calls->total(),
            'filter'  => ['feature' => $feature ?: null, 'outcome' => $outcome ?: null, 'model' => $model ?: null],
            'filters' => [
                ['id' => 'feature', 'label' => __('Feature'), 'options' => array_merge([['', __('All Features')]], $features->map(fn ($name) => [$name, Usage::featureName($name)])->all())],
                ['id' => 'outcome', 'label' => __('Status'), 'options' => [['', __('All')], ['errors', __('Errors')]]],
                ['id' => 'model', 'label' => __('Model'), 'options' => array_merge([['', __('All Models')]], $models->map(fn ($name) => [$name, $name])->all())],
            ],
        ];
    }

    /**
     * A channel's sends, receipts and connections (App\Misc\ChatLog), by outcome and mailbox.
     */
    protected function channelLog($channel, array $filter, $page)
    {
        $outcome = ($filter['outcome'] ?? '') === 'failed' ? 'failed' : '';
        $mailbox_id = (int) ($filter['mailboxId'] ?? 0);
        $log = ChatLog::page($channel, $outcome, $mailbox_id, $page);
        $entries = [];
        foreach ($log['entries'] as $entry) {
            $details = [];
            if ($entry['message']) {
                $details[] = [__('Details'), [['text' => $entry['message'], 'pre' => true]]];
            }
            foreach ($entry['details'] as $label => $value) {
                $details[] = [(string) $label, [['text' => is_scalar($value) ? (string) $value : json_encode($value), 'pre' => true]]];
            }
            $entries[] = [
                'id'    => $entry['key'],
                'cells' => [
                    'date'         => User::dateFormat($entry['date'], 'M j, H:i:s'),
                    'mailbox'      => $entry['mailbox']->name ?? '—',
                    'conversation' => $entry['conversation'] ? [['text' => '#'.$entry['conversation']->number, 'url' => route('conversations.view', ['id' => $entry['conversation']->id])]] : '—',
                    'customer'     => (string) $entry['customer'],
                    'type'         => (string) $entry['type'],
                    'status'       => array_merge([['text' => $entry['status'], 'badge' => $entry['tone']]], $entry['message'] ? [['text' => $entry['message'], 'muted' => true]] : []),
                ],
                'detailsTitle' => ucfirst($channel),
                'details'      => $details ?: null,
            ];
        }

        return [
            'columns' => self::columns(['date' => __('Date'), 'mailbox' => __('Mailbox'), 'conversation' => __('Conversation'),
                'customer' => __('Customer'), 'type' => __('Type'), 'status' => __('Status')]),
            'long'    => 'status',
            'entries' => $entries,
            'total'   => $log['entries']->total(),
            'filter'  => ['outcome' => $outcome ?: null, 'mailboxId' => $mailbox_id ? (string) $mailbox_id : null],
            'filters' => [
                ['id' => 'outcome', 'label' => __('Status'), 'options' => [['', __('All')], ['failed', __('Failed')]]],
                ['id' => 'mailboxId', 'label' => __('Mailbox'), 'options' => array_merge([['', __('All Mailboxes')]], $log['mailboxes']->map(fn ($mailbox) => [(string) $mailbox->id, $mailbox->name])->all())],
            ],
        ];
    }

    /**
     * The application's log files (storage/logs, read by rap2hpoutre/laravel-log-viewer): one
     * file's records, newest first, by level and by text in the message, context or stack.
     */
    protected function appLog(array $filter, $page, $limit)
    {
        $viewer = new LaravelLogViewer();
        $files = $viewer->getFiles(true);
        $file = $filter['file'] ?? '';
        if ($file !== '' && (!in_array($file, $files, true) || basename($file) !== $file)) {
            throw new MethodError('invalidArguments', 'file is one of the log files.');
        }
        if ($file !== '') {
            $viewer->setFile($viewer->getStoragePath().'/'.$file);
        }
        $records = $viewer->all();
        $file = (string) $viewer->getFileName();
        $standard = true;
        if (is_array($records) && $records) {
            $first = reset($records);
            $standard = !$first || $first['context'] || $first['level'];
        }
        $levels = is_array($records) ? array_values(array_unique(array_filter(array_column($records, 'level')))) : [];
        $level = in_array($filter['level'] ?? '', $levels, true) ? $filter['level'] : '';
        $search = $filter['search'] ?? '';
        $matching = is_array($records) ? array_values(array_filter($records, function ($record) use ($level, $search) {
            // The viewer reads a file in another format line by line, an empty file as one blank line.
            if (trim($record['text'].$record['context'].$record['stack']) === '') {
                return false;
            }
            if ($level !== '' && $record['level'] !== $level) {
                return false;
            }

            return $search === '' || mb_stripos($record['text'].' '.$record['context'].' '.$record['stack'], $search) !== false;
        })) : [];

        $entries = [];
        foreach (array_slice($matching, ($page - 1) * $limit, $limit, true) as $index => $record) {
            $message = array_values(array_filter([
                $standard && $record['context'] ? ['text' => $record['context'], 'muted' => true] : null,
                ['text' => $record['text']],
                isset($record['in_file']) ? ['text' => $record['in_file'], 'break' => true] : null,
            ]));
            $cells = $standard
                ? ['level' => [['text' => ucfirst($record['level']), 'badge' => self::LEVEL_TONES[$record['level']] ?? 'neutral']], 'date' => (string) $record['date'], 'message' => $message]
                : ['date' => (string) $record['date'], 'message' => $message];
            $stack = trim((string) $record['stack']);
            $whole = trim(($standard ? $record['context'].' ' : '').$record['text']).(isset($record['in_file']) ? "\n".$record['in_file'] : '');
            $details = [[__('Date'), (string) $record['date']], [__('Message'), [['text' => $whole, 'pre' => true]]]];
            if ($standard) {
                array_unshift($details, [__('Level'), $cells['level']]);
            }
            if ($stack !== '') {
                $details[] = [__('Details'), [['text' => $stack, 'pre' => true]]];
            }
            $entries[] = ['id' => (string) $index, 'cells' => $cells, 'detailsTitle' => __('App Logs'), 'details' => $details];
        }

        return [
            'columns'  => self::columns($standard ? ['level' => __('Level'), 'date' => __('Date'), 'message' => __('Message')] : ['date' => '#', 'message' => __('Message')]),
            'long'     => 'message',
            'entries'  => $entries,
            'total'    => count($matching),
            'filter'   => ['file' => $file ?: null, 'level' => $level ?: null, 'search' => $search ?: null],
            'filters'  => array_values(array_filter([
                ['id' => 'file', 'label' => __('File'), 'options' => array_map(fn ($name) => [$name, $name], $files)],
                $levels ? ['id' => 'level', 'label' => __('Level'), 'options' => array_merge([['', __('All')]], array_map(fn ($name) => [$name, ucfirst($name)], $levels))] : null,
            ])),
            'search'   => ['label' => __('Search')],
            'file'     => $file ? ['name' => $file, 'download' => route('logs.app', ['dl' => Crypt::encrypt($file)]), 'others' => count($files) > 1] : null,
            'tooLarge' => $records === null,
        ];
    }

    protected static function columns(array $titles)
    {
        return array_map(fn ($id, $title) => ['id' => $id, 'title' => $title], array_keys($titles), $titles);
    }
}
