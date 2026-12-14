<?php

namespace App\Jmap\Types;

use App\Inbox\Changes;
use App\Jmap\MethodError;
use App\Jmap\Session;
use App\Misc\Sidebar;
use App\User;

/**
 * A JMAP type's methods for one user (App\Jmap\Api::METHODS): only what they may see.
 */
abstract class Type
{
    /**
     * The type's properties, in the order its objects have them.
     */
    const PROPERTIES = [];

    protected $user;

    protected $mailbox_ids = null;

    public function __construct(User $user)
    {
        $this->user = $user;
    }

    /**
     * The "ids" argument: IDs (strings), at most maxObjectsInGet; null for all when the type can.
     */
    protected function ids(array $arguments, $all_allowed)
    {
        $ids = $arguments['ids'] ?? null;
        if ($ids === null) {
            if (!$all_allowed) {
                throw new MethodError('requestTooLarge', 'Give the ids to get.');
            }

            return null;
        }
        if (!is_array($ids) || !array_is_list($ids) || array_filter($ids, fn ($id) => !is_string($id))) {
            throw new MethodError('invalidArguments', 'ids is a list of IDs.');
        }
        if (count($ids) > Session::MAX_OBJECTS_IN_GET) {
            throw new MethodError('requestTooLarge', 'At most '.Session::MAX_OBJECTS_IN_GET.' ids.');
        }

        return array_values(array_unique($ids));
    }

    /**
     * The "properties" argument: null for all, or known ones (the ID always comes too).
     */
    protected function properties(array $arguments)
    {
        $properties = $arguments['properties'] ?? null;
        if ($properties === null) {
            return null;
        }
        if (!is_array($properties) || array_diff($properties, static::PROPERTIES)) {
            throw new MethodError('invalidArguments', 'Unknown properties.');
        }

        return array_values(array_unique(array_merge(['id'], $properties)));
    }

    /**
     * The arguments with "section" (a settings page's name, Tallport's) as the properties of that
     * page ($sections), with $more; without it, as they are.
     */
    protected static function section(array $arguments, array $sections, array $more = [])
    {
        if (!isset($arguments['section'])) {
            return $arguments;
        }
        if (!is_string($arguments['section']) || !isset($sections[$arguments['section']]) || isset($arguments['properties'])) {
            throw new MethodError('invalidArguments', 'section is one of '.implode(', ', array_keys($sections)).', without properties.');
        }

        return ['properties' => [...$sections[$arguments['section']], ...$more]] + $arguments;
    }

    /**
     * A /get response: the objects asked for (all: null), in that order, and the IDs not found.
     */
    protected function found(array $objects, $ids, $properties, $state)
    {
        $list = [];
        $not_found = [];
        foreach ($ids ?? array_map('strval', array_keys($objects)) as $id) {
            if (isset($objects[$id])) {
                $list[] = $properties ? array_intersect_key($objects[$id], array_flip($properties)) : $objects[$id];
            } else {
                $not_found[] = $id;
            }
        }

        return ['accountId' => Session::ACCOUNT_ID, 'state' => $state, 'list' => $list, 'notFound' => $not_found];
    }

    /**
     * A date as JMAP writes it (UTCDate).
     */
    protected static function date($value)
    {
        return $value ? \Carbon\Carbon::parse($value)->utc()->format('Y-m-d\TH:i:s\Z') : null;
    }

    /**
     * Security settings and API keys need the password confirmed recently (UserAccount/confirmPassword).
     */
    protected function passwordConfirmed()
    {
        if (!\App\Auth\PasswordConfirmation::isRecent()) {
            throw new MethodError('passwordRequired', 'Confirm the password first (UserAccount/confirmPassword).');
        }
    }

    /**
     * The mailboxes the user may see.
     */
    protected function mailboxIds()
    {
        if ($this->mailbox_ids === null) {
            $this->mailbox_ids = array_map('intval', $this->user->mailboxesIdsCanView());
        }

        return $this->mailbox_ids;
    }

    /**
     * The sidebar's numbers for the user (Sidebar::unreadCounts()): unread conversations by folder
     * and mailbox, and where active ones wait for them; until the next change.
     */
    protected function unreadCounts()
    {
        $scope = (new Conversations($this->user))->scope();

        return \Cache::remember('jmap_unread_'.$this->user->id.'_'.Changes::latest().'_'.$scope, 60, fn () => Sidebar::unreadCounts($this->user));
    }
}
