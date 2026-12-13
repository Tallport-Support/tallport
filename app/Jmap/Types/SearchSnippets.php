<?php

namespace App\Jmap\Types;

use App\Conversation;
use App\Jmap\MethodError;
use App\Jmap\Session;
use App\Search\ConversationSearch;
use App\Search\SearchQuery;

/**
 * Where a search's words are in its results (as JMAP Mail's SearchSnippet/get, RFC 8621 5):
 * for each conversation, an excerpt around the first word found, the words in <mark>
 * (ConversationSearch::snippet(), escaped HTML), or null. Only with the search index.
 */
class SearchSnippets extends Type
{
    public function get(array $arguments)
    {
        $filter = $arguments['filter'] ?? null;
        $ids = $arguments['conversationIds'] ?? null;
        if (!is_array($filter) || !is_string($filter['text'] ?? null)) {
            throw new MethodError('invalidArguments', 'filter is a search (with text).');
        }
        if (!is_array($ids) || !array_is_list($ids) || array_filter($ids, fn ($id) => !is_string($id))) {
            throw new MethodError('invalidArguments', 'conversationIds is a list of IDs.');
        }
        if (count($ids) > Session::MAX_OBJECTS_IN_GET) {
            throw new MethodError('requestTooLarge', 'At most '.Session::MAX_OBJECTS_IN_GET.' ids.');
        }
        $numbers = array_filter($ids, fn ($id) => ctype_digit($id));
        $visible = $numbers ? (new Conversations($this->user))->visible(Conversation::whereIn('conversations.id', $numbers))->pluck('conversations.id')->all() : [];
        $snippets = ConversationSearch::available() ? ConversationSearch::snippets($visible, SearchQuery::parse(trim($filter['text']))) : [];

        $list = [];
        $not_found = [];
        foreach ($ids as $id) {
            if (in_array((int) $id, $visible) && ctype_digit($id)) {
                $list[] = ['conversationId' => $id, 'subject' => null, 'preview' => $snippets[(int) $id] ?? null];
            } else {
                $not_found[] = $id;
            }
        }

        return ['accountId' => Session::ACCOUNT_ID, 'list' => $list, 'notFound' => $not_found];
    }
}
