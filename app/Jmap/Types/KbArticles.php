<?php

namespace App\Jmap\Types;

use App\Jmap\MethodError;
use App\Jmap\Session;
use App\Jmap\SetError;
use App\KbArticle;
use App\Misc\Markdown;
use Illuminate\Support\Facades\Validator;

/**
 * The knowledge base (App\KbArticle, js/app/kb.js): the articles of the user's mailboxes and of all
 * mailboxes (mailboxId null). query finds them, by category then title (filter: text in the title
 * or text, category; null for those without one). get gives an article's title, category, mailbox,
 * last change and text (HTML; in Markdown, bodyMarkdown), whether the user may change it (canEdit),
 * and what the editor offers (choices). set creates, changes and deletes them, for those who may
 * manage the knowledge base (KbArticle::canManage()); an article of all mailboxes is an
 * administrator's.
 */
class KbArticles extends Type
{
    const PROPERTIES = ['id', 'title', 'category', 'mailboxId', 'mailboxName', 'updatedAt', 'updatedBy', 'body', 'bodyMarkdown', 'isMarkdown', 'canEdit'];

    const SETTABLE = ['title', 'category', 'mailboxId', 'body', 'bodyMarkdown'];

    const QUERY_LIMIT = 500;

    public function query(array $arguments)
    {
        $filter = $arguments['filter'] ?? [];
        $position = $arguments['position'] ?? 0;
        $limit = $arguments['limit'] ?? self::QUERY_LIMIT;
        if (!is_array($filter) || ($filter && array_is_list($filter)) || array_diff(array_keys($filter), ['text', 'category'])
            || (isset($filter['text']) && !is_string($filter['text'])) || (isset($filter['category']) && !is_string($filter['category']))) {
            throw new MethodError('unsupportedFilter', 'Articles are queried by text and category.');
        }
        if (!is_int($position) || $position < 0 || !is_int($limit) || $limit < 0) {
            throw new MethodError('invalidArguments', 'position and limit are positive numbers.');
        }
        $query = KbArticle::visibleTo($this->user);
        $text = trim($filter['text'] ?? '');
        if ($text !== '') {
            $like = '%'.addcslashes($text, '%_\\').'%';
            $query->where(function ($query) use ($like) {
                $query->where('title', 'like', $like)->orWhere('body', 'like', $like);
            });
        }
        if (array_key_exists('category', $filter)) {
            $filter['category'] === null ? $query->whereNull('category') : $query->where('category', $filter['category']);
        }
        $total = !empty($arguments['calculateTotal']) ? (clone $query)->count() : null;
        $ids = $query->orderBy('category')->orderBy('title')->offset($position)->limit(min($limit, self::QUERY_LIMIT))->pluck('id');

        return array_filter([
            'accountId'           => Session::ACCOUNT_ID,
            'queryState'          => $this->state(),
            'canCalculateChanges' => false,
            'position'            => $position,
            'ids'                 => $ids->map(fn ($id) => (string) $id)->values()->all(),
            'total'               => $total,
        ], fn ($value) => $value !== null);
    }

    public function get(array $arguments)
    {
        $ids = $this->ids($arguments, true);
        $properties = $this->properties($arguments);
        $query = KbArticle::visibleTo($this->user)->with(['mailbox', 'updatedBy']);
        if ($ids !== null) {
            $query->whereIn('id', array_filter($ids, fn ($id) => ctype_digit($id)));
        }
        $objects = [];
        foreach ($query->orderBy('category')->orderBy('title')->get() as $article) {
            $objects[$article->id] = $this->object($article);
        }

        return $this->found($objects, $ids, $properties, $this->state()) + ['choices' => $this->choices()];
    }

    public function set(array $arguments)
    {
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
        if (($create || $update || $destroy) && !KbArticle::canManage($this->user)) {
            throw new MethodError('forbidden', __('Not enough permissions'));
        }
        $response = ['accountId' => Session::ACCOUNT_ID, 'oldState' => $this->state(), 'created' => null, 'updated' => null, 'destroyed' => null, 'notCreated' => null, 'notUpdated' => null, 'notDestroyed' => null];

        foreach ($create as $creation_id => $properties) {
            try {
                $article = new KbArticle();
                $article->created_by_user_id = $this->user->id;
                $this->save($article, $properties);
                $response['created'][$creation_id] = ['id' => (string) $article->id];
            } catch (SetError $e) {
                $response['notCreated'][$creation_id] = $e->toArray();
            }
        }
        foreach ($update as $id => $patch) {
            try {
                $this->save($this->article($id), $patch);
                $response['updated'][(string) $id] = null;
            } catch (SetError $e) {
                $response['notUpdated'][(string) $id] = $e->toArray();
            }
        }
        foreach ($destroy as $id) {
            try {
                $this->article($id)->delete();
                $response['destroyed'][] = $id;
            } catch (SetError $e) {
                $response['notDestroyed'][$id] = $e->toArray();
            }
        }
        $response['newState'] = $this->state();

        return $response;
    }

    /**
     * Saves what's given of an article ($properties, SETTABLE; a new one needs its title and
     * mailbox): refused, says why (by property).
     */
    protected function save(KbArticle $article, $properties)
    {
        if (!is_array($properties) || ($properties && array_is_list($properties)) || array_diff(array_keys($properties), self::SETTABLE)) {
            throw new SetError('invalidProperties', 'Unknown properties.', array_values(array_diff(array_keys((array) $properties), self::SETTABLE)));
        }
        $required = $article->exists ? 'sometimes|required' : 'required';
        $validator = Validator::make($properties, [
            'title'        => $required.'|string|max:'.KbArticle::TITLE_MAX_LENGTH,
            'category'     => 'nullable|string|max:'.KbArticle::CATEGORY_MAX_LENGTH,
            'body'         => 'nullable|string',
            'bodyMarkdown' => 'nullable|string',
        ], [], ['title' => __('Title'), 'category' => __('Category')]);
        if ($validator->fails()) {
            $messages = array_map(fn ($errors) => $errors[0], $validator->errors()->messages());
            throw new SetError('invalidProperties', reset($messages), array_keys($messages), $messages);
        }
        if (array_key_exists('title', $properties)) {
            $title = trim(strip_tags($properties['title']));
            if ($title === '') {
                $message = __('validation.required', ['attribute' => __('Title')]);
                throw new SetError('invalidProperties', $message, ['title'], ['title' => $message]);
            }
            $article->title = $title;
        }
        if (array_key_exists('category', $properties)) {
            $article->category = trim(strip_tags((string) $properties['category'])) ?: null;
        }
        if (array_key_exists('mailboxId', $properties) || !$article->exists) {
            $mailbox_id = $properties['mailboxId'] ?? null;
            $mailbox_id = is_string($mailbox_id) && ctype_digit($mailbox_id) ? (int) $mailbox_id : null;
            if (($mailbox_id === null && ($properties['mailboxId'] ?? null) !== null)
                || ($mailbox_id && !in_array($mailbox_id, $this->mailboxIds(), true))
                || (!$mailbox_id && !$this->user->isAdmin())) {
                $message = __('Choose a mailbox you have access to.');
                throw new SetError('invalidProperties', $message, ['mailboxId'], ['mailboxId' => $message]);
            }
            $article->mailbox_id = $mailbox_id;
        }
        // In Markdown, the HTML made from it; in rich text, the HTML as written.
        $body = array_key_exists('bodyMarkdown', $properties) && $properties['bodyMarkdown'] !== null
            ? Markdown::fromInput(['body_markdown' => $properties['bodyMarkdown']], 'body')
            : (array_key_exists('body', $properties) ? [(string) $properties['body'], null] : null);
        if ($body) {
            $article->body = \Helper::stripDangerousTags($body[0]);
            $article->body_markdown = $body[1];
        } elseif (!$article->exists) {
            $article->body = '';
        }
        $article->updated_by_user_id = $this->user->id;
        $article->save();
    }

    /**
     * An article the user may change.
     */
    protected function article($id)
    {
        $article = ctype_digit((string) $id) ? KbArticle::visibleTo($this->user)->find($id) : null;
        if (!$article) {
            throw new SetError('notFound');
        }
        if (!$article->canBeEditedBy($this->user)) {
            throw new SetError('forbidden', __('Not enough permissions'));
        }

        return $article;
    }

    protected function object(KbArticle $article)
    {
        return [
            'id'           => (string) $article->id,
            'title'        => (string) $article->title,
            'category'     => $article->category,
            'mailboxId'    => $article->mailbox_id ? (string) $article->mailbox_id : null,
            'mailboxName'  => $article->mailbox ? $article->mailbox->name : null,
            'updatedAt'    => self::date($article->updated_at),
            'updatedBy'    => $article->updatedBy ? $article->updatedBy->getFullName() : null,
            'body'         => \Helper::stripDangerousTags((string) $article->body),
            'bodyMarkdown' => $article->body_markdown,
            'isMarkdown'   => Markdown::isMarkdown($article->body_markdown, $article->body),
            // Those it sees are of its mailboxes (KbArticle::canBeEditedBy()).
            'canEdit'      => KbArticle::canManage($this->user),
        ];
    }

    /**
     * What the knowledge base offers the user: whether they may write articles (canManage), the
     * categories in use, the mailboxes an article can be of, and whether of all of them
     * (allMailboxes).
     */
    protected function choices()
    {
        return [
            'canManage'    => KbArticle::canManage($this->user),
            'categories'   => KbArticle::visibleTo($this->user)->whereNotNull('category')->distinct()->orderBy('category')->pluck('category')->all(),
            'mailboxes'    => $this->user->mailboxesCanView()->map(fn ($mailbox) => ['id' => (string) $mailbox->id, 'name' => $mailbox->name])->values()->all(),
            'allMailboxes' => $this->user->isAdmin(),
        ];
    }

    protected function state()
    {
        return substr(sha1(json_encode(KbArticle::orderBy('id')->get(['id', 'updated_at'])->toArray())), 0, 16);
    }
}
