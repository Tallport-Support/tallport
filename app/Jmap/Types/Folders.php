<?php

namespace App\Jmap\Types;

use App\Conversation;
use App\Folder;
use App\Inbox\Changes;
use App\Misc\AllMailboxes;

/**
 * The folders the user sees: their mailboxes' folders and their own personal ones (Mine,
 * Starred), and All Mailboxes' (negative IDs). Each says how its list is sorted (sort: as
 * Conversation/query's comparators; null when a client can't sort a copy so, Sent), which date
 * its rows show (timeProperty) and how many its list has (totalConversations); for the user, how
 * many of those are unread (unreadConversations, as the sidebar counts them) and whether active
 * ones wait for them, assigned to them or to nobody (hasActiveForUser: the sidebar's dot). Type
 * is the app's code (Folder::TYPE_*).
 */
class Folders extends Type
{
    const PROPERTIES = ['id', 'mailboxId', 'userId', 'type', 'name', 'sort', 'timeProperty', 'totalConversations', 'unreadConversations', 'hasActiveForUser'];

    public function get(array $arguments)
    {
        $ids = $this->ids($arguments, true);
        $properties = $this->properties($arguments);
        $objects = $this->objects();

        return $this->found($objects, $ids, $properties, substr(sha1(json_encode($objects)), 0, 16));
    }

    protected function objects()
    {
        $folders = Folder::whereIn('mailbox_id', $this->mailboxIds() ?: [0])->where(function ($query) {
            $query->whereNull('user_id')->orWhere('user_id', $this->user->id);
        })->get();
        if (AllMailboxes::isAvailable($this->user)) {
            $folders = $folders->concat(AllMailboxes::folders($this->user));
        }
        $properties = array_flip(Conversations::SORT);
        $totals = $this->totals($folders);
        $counts = $this->unreadCounts();
        $objects = [];
        foreach ($folders as $folder) {
            $sort = [];
            foreach ($folder->getOrderByArray() as $block) {
                foreach ($block as $column => $direction) {
                    $sort[] = ['property' => $properties[$column] ?? null, 'isAscending' => $direction == 'asc'];
                }
            }
            $sorting = Conversation::getConvTableSorting(null, $folder);
            $time = Conversation::SORT_COLUMNS[$sorting['sort_by']] ?? $folder->getWaitingSinceField();
            $objects[$folder->id] = [
                'id'                  => (string) $folder->id,
                'mailboxId'           => $folder->id < 0 ? null : (string) $folder->mailbox_id,
                'userId'              => $folder->user_id ? (string) $folder->user_id : null,
                'type'                => (int) $folder->type,
                'name'                => (string) $folder->getTypeName(),
                'sort'                => $sort && !in_array(null, array_column($sort, 'property'), true) ? $sort : null,
                'timeProperty'        => $properties[$time] ?? 'lastReplyAt',
                'totalConversations'  => $totals[$folder->id] ?? null,
                'unreadConversations' => (int) ($counts['folders'][$folder->id] ?? 0),
                'hasActiveForUser'    => !empty($counts['for_you']['folders'][$folder->id]),
            ];
        }

        return $objects;
    }

    /**
     * How many conversations each folder's list has (as its own query counts them), until the
     * next change. Not Sent's (grouped by the user's replies).
     */
    protected function totals($folders)
    {
        $scope = (new Conversations($this->user))->scope();

        return \Cache::remember('jmap_folder_totals_'.$this->user->id.'_'.Changes::latest().'_'.$scope, 60, function () use ($folders) {
            $totals = [];
            foreach ($folders as $folder) {
                if ($folder->type == AllMailboxes::TYPE_SENT) {
                    continue;
                }
                $query = $folder->id < 0 ? AllMailboxes::query($folder, $this->user) : Conversation::getQueryByFolder($folder, $this->user->id);
                $totals[$folder->id] = (int) $query->count();
            }

            return $totals;
        });
    }
}
