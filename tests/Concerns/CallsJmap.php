<?php

namespace Tests\Concerns;

use App\Jmap\Session;

/**
 * Calls the app's API (App\Jmap) as a user, in feature tests.
 */
trait CallsJmap
{
    /**
     * Method calls ([name, arguments, id], the account added) as a user: the responses by ID.
     */
    protected function jmap(array $calls, $user = null)
    {
        foreach ($calls as $i => $call) {
            $calls[$i][1] = array_merge(['accountId' => Session::ACCOUNT_ID], $call[1]);
        }
        $response = $this->actingAs($user ?: $this->agent)->postJson(route('jmap.api'), [
            'using'       => [Session::CORE, Session::TALLPORT],
            'methodCalls' => $calls,
        ])->assertOk();
        $responses = [];
        foreach ($response->json('methodResponses') as $method_response) {
            $responses[$method_response[2]] = $method_response;
        }

        return $responses;
    }

    /**
     * One call's result (failing the test on an error).
     */
    protected function result($name, array $arguments, $user = null)
    {
        $response = $this->jmap([[$name, $arguments, 'c']], $user)['c'];
        $this->assertSame($name, $response[0], json_encode($response[1]));

        return $response[1];
    }

    /**
     * What push says to a user (App\Jmap\EventSource), one look: its events after the given one
     * (as a browser connecting with ?since=, or Last-Event-ID in $headers), each [event, id, data].
     */
    protected function pushed($user, $since = 0, array $query = [], array $headers = [])
    {
        $lifetime = \App\Jmap\EventSource::$lifetime;
        \App\Jmap\EventSource::$lifetime = 0;
        try {
            $response = $this->actingAs($user)->get(route('jmap.eventsource', $query + ['types' => '*', 'closeafter' => 'no', 'ping' => 0, 'since' => $since]), $headers)->assertOk();
            $this->assertStringStartsWith('text/event-stream', $response->headers->get('Content-Type'));
            $content = $response->streamedContent();
        } finally {
            \App\Jmap\EventSource::$lifetime = $lifetime;
        }
        $events = [];
        foreach (explode("\n\n", trim($content)) as $block) {
            $event = ['event' => null, 'id' => null, 'data' => null];
            foreach (explode("\n", $block) as $line) {
                [$field, $value] = array_pad(explode(': ', $line, 2), 2, '');
                if ($field === 'event') {
                    $event['event'] = $value;
                } elseif ($field === 'id') {
                    $event['id'] = (int) $value;
                } elseif ($field === 'data') {
                    $event['data'] = json_decode($value, true);
                }
            }
            if ($event['event']) {
                $events[] = $event;
            }
        }

        return $events;
    }

    /**
     * The data of the pushed events of one name.
     */
    protected function pushedOf(array $events, $name)
    {
        return array_values(array_column(array_filter($events, fn ($event) => $event['event'] === $name), 'data'));
    }

    protected function failure($name, array $arguments, $user = null)
    {
        $response = $this->jmap([[$name, $arguments, 'c']], $user)['c'];
        $this->assertSame('error', $response[0]);

        return $response[1]['type'];
    }
}
