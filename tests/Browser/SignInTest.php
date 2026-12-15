<?php

namespace Tests\Browser;

use Tests\BrowserTestCase;

/**
 * Signing in and out.
 */
class SignInTest extends BrowserTestCase
{
    public function test_signing_in_and_out()
    {
        $user = $this->createAdmin(['email' => 'agent@example.org']);
        $this->createMailbox([$user], ['name' => 'Support']);

        $this->open('/mailbox/support/closed');
        $this->waitForPath('/login');
        $this->signInWith('agent@example.org', 'not it');
        $this->waitForElement('#email[aria-invalid=true]');
        $this->expectPageError('422');
        $this->signInWith('agent@example.org', 'password');
        // Where they were going.
        $this->waitForPath('/mailbox/support/closed');
        $this->waitForElement('#conv-layout, .split-view__empty, .f-empty-state');

        // Signed out, what it still asked for would be refused.
        $this->settle();
        $this->click('.app-sidebar__account > summary');
        $this->click('.app-sidebar__account button, .app-sidebar__account a', 'Log Out');
        $this->waitForPath('/login');
    }

    private function signInWith($email, $password)
    {
        $this->fill('#email', $email);
        $this->fill('#password', $password);
        $this->press('Enter');
    }
}
