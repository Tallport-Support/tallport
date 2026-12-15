<?php

namespace App\Http\Middleware;

use Closure;

/**
 * A mailbox's settings pages (/mailbox/support/settings/website-chat) by its short name, or by its
 * ID (older links, modules' links): the controllers get its ID. A page at a name it had, when it's
 * the user's to open, is at its address now (an ID's, the browser says: js/app/mailboxsettings.js).
 */
class MailboxAddress
{
    public function handle($request, Closure $next)
    {
        $route = $request->route();
        $name = $route->hasParameter('mailbox_id') ? 'mailbox_id' : 'id';
        $value = (string) $route->parameter($name);
        if ($value === '' || ctype_digit($value)) {
            return $next($request);
        }
        $mailbox = \App\Misc\Addresses::findMailbox($value);
        abort_unless($mailbox, 404);
        $route->setParameter($name, $mailbox->id);

        $response = $next($request);
        if ($mailbox->getSlug() === $value || !$response->isSuccessful()) {
            return $response;
        }
        $query = $request->getQueryString();

        return redirect()->to(route($route->getName(), [$name => $mailbox->getSlug()] + $route->parameters()).($query ? '?'.$query : ''));
    }
}
