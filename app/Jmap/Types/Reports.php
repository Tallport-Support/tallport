<?php

namespace App\Jmap\Types;

use App\Http\Controllers\ReportsController;
use App\Jmap\MethodError;
use App\Jmap\Session;
use App\Reports\Report;

/**
 * Reports (js/app/reports.js): Report/run counts a report (ReportsController::REPORTS) for its
 * filter (period, from, to, mailboxId, type, userId) and chart (type, groupBy) as the user may
 * see it. It answers the filter as applied and what each can be; with figures (the default)
 * also the metrics, the chart and the tables. Times are seconds: the browser writes them.
 */
class Reports extends Type
{
    const FILTERS = ['period', 'from', 'to', 'mailboxId', 'type', 'userId'];

    public function run(array $arguments)
    {
        if (!ReportsController::canAccess($this->user)) {
            throw new MethodError('forbidden', 'Reports need the Access Reports permission.');
        }
        $name = $arguments['name'] ?? null;
        if (!is_string($name) || !isset(ReportsController::REPORTS[$name])) {
            throw new MethodError('invalidArguments', 'name is one of: '.implode(', ', array_keys(ReportsController::REPORTS)).'.');
        }
        $filter = $arguments['filter'] ?? [];
        $chart = $arguments['chart'] ?? [];
        if (!is_array($filter) || array_diff(array_keys($filter), self::FILTERS) || array_filter($filter, fn ($value) => $value !== null && !is_scalar($value))
            || !is_array($chart) || array_diff(array_keys($chart), ['type', 'groupBy']) || array_filter($chart, fn ($value) => $value !== null && !is_string($value))) {
            throw new MethodError('invalidArguments', 'filter has '.implode(', ', self::FILTERS).'; chart has type and groupBy.');
        }

        $class = ReportsController::REPORTS[$name];
        $report = new $class($this->user, [
            'period'  => $filter['period'] ?? null,
            'from'    => $filter['from'] ?? null,
            'to'      => $filter['to'] ?? null,
            'mailbox' => $filter['mailboxId'] ?? null,
            'type'    => $filter['type'] ?? null,
            'user'    => $filter['userId'] ?? null,
        ]);
        $applied = $report->filters;
        $mailboxes = $report->mailboxes();
        $result = [
            'accountId' => Session::ACCOUNT_ID,
            'name'      => $name,
            'filter'    => [
                'period'    => $applied['period'],
                'from'      => $applied['from'],
                'to'        => $applied['to'],
                'mailboxId' => $applied['mailbox'] ? (string) $applied['mailbox'] : null,
                'type'      => $applied['type'] === null ? null : (string) $applied['type'],
                'userId'    => $applied['user'] ? (string) $applied['user'] : null,
            ],
            // What each filter can be, as [value, name]: a mailbox only when there's a choice.
            'choices'   => [
                'periods'   => self::pairs(Report::periodNames()),
                'mailboxes' => count($mailboxes) > 1 ? $mailboxes->map(fn ($mailbox) => [(string) $mailbox->id, $mailbox->name])->values()->all() : [],
                'types'     => self::pairs(Report::types()),
                'users'     => $report->hasUserFilter() ? $report->users()->map(fn ($user) => [(string) $user->id, $user->getFullName()])->values()->all() : [],
            ],
        ];
        if (!($arguments['figures'] ?? true)) {
            return $result;
        }

        $data = $report->data(['type' => $chart['type'] ?? null, 'group_by' => $chart['groupBy'] ?? null]);
        $result['metrics'] = self::camel($data['metrics']);
        $result['chart'] = [
            'type'     => $data['chart']['type'],
            'types'    => self::pairs($data['chart']['types']),
            'groupBy'  => $data['chart']['group_by'],
            'groupBys' => $data['chart']['group_bys'],
            'labels'   => $data['chart']['labels'],
            'current'  => $data['chart']['datasets'][0]['data'],
            'previous' => $data['chart']['datasets'][1]['data'],
        ];
        $result['tables'] = [];
        foreach ($data as $key => $table) {
            if (str_starts_with($key, 'table_')) {
                $result['tables'][\Str::camel(substr($key, 6))] = self::camel($table);
            }
        }

        return $result;
    }

    /**
     * A list of [value, name] from value => name, in order (keys may be numbers).
     */
    protected static function pairs($names)
    {
        $pairs = [];
        foreach ($names as $value => $name) {
            $pairs[] = [(string) $value, $name];
        }

        return $pairs;
    }

    /**
     * The report's arrays with camelCase keys, and IDs (…Id) as strings.
     */
    protected static function camel($value)
    {
        if (!is_array($value)) {
            return $value;
        }
        $camel = [];
        foreach ($value as $key => $item) {
            $key = is_string($key) ? \Str::camel($key) : $key;
            $camel[$key] = is_string($key) && str_ends_with($key, 'Id') && $item !== null ? (string) $item : self::camel($item);
        }

        return $camel;
    }
}
