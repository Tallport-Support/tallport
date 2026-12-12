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

    protected function failure($name, array $arguments, $user = null)
    {
        $response = $this->jmap([[$name, $arguments, 'c']], $user)['c'];
        $this->assertSame('error', $response[0]);

        return $response[1]['type'];
    }
}
