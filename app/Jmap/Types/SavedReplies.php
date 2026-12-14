<?php

namespace App\Jmap\Types;

use App\Attachment;
use App\Conversation;
use App\Jmap\Blobs;
use App\Jmap\MethodError;
use App\Jmap\Session;
use App\Jmap\SetError;
use App\Mailbox;
use App\Misc\EditorVars;
use App\Misc\Markdown;
use App\SavedReply;
use Illuminate\Support\Facades\Validator;

/**
 * A mailbox's saved replies (App\SavedReply, js/app/savedreplies.js), for those who may manage
 * them (SavedReply::canManage()). Each call names the mailbox (mailboxId). get gives them in their
 * order, those under one right after it (depth; isCategory: others are under it): its name, where
 * it is (parentId), whether it's in every mailbox (isGlobal), put in every new reply (isDefault) or
 * sent as written (asWritten), its text (HTML; in Markdown, textMarkdown) and files. set creates,
 * changes and deletes them: a deleted one's files go too, and what's under it moves up. sort puts
 * one level in a new order. render gives one as it's put in a reply, to whoever may use it.
 * /get comes with what a saved reply's page offers (choices()).
 */
class SavedReplies extends Type
{
    const PROPERTIES = ['id', 'name', 'parentId', 'depth', 'isCategory', 'isGlobal', 'isDefault', 'asWritten', 'text', 'textMarkdown', 'isMarkdown', 'files'];

    const SETTABLE = ['name', 'parentId', 'isGlobal', 'isDefault', 'asWritten', 'text', 'textMarkdown', 'files'];

    const MAX_FILES = 20;

    public function get(array $arguments)
    {
        $mailbox = $this->mailbox($arguments);
        $ids = $this->ids($arguments, true);
        $properties = $this->properties($arguments);
        $objects = [];
        foreach (SavedReply::tree(SavedReply::ofMailbox($mailbox->id)) as [$saved_reply, $depth, $has_children]) {
            $objects[$saved_reply->id] = $this->object($saved_reply, $depth, $has_children);
        }

        return $this->found($objects, $ids, $properties, $this->state($mailbox)) + ['choices' => self::choices()];
    }

    /**
     * What a saved reply's page offers: the editor's variables (all of them: a saved reply is put
     * in by someone) and the largest file.
     */
    public static function choices()
    {
        return ['editorVars' => EditorVars::menu(), 'maxFileSize' => Blobs::maxSize()];
    }

    public function set(array $arguments)
    {
        $mailbox = $this->mailbox($arguments);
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
        $response = ['accountId' => Session::ACCOUNT_ID, 'oldState' => $this->state($mailbox), 'created' => null, 'updated' => null, 'destroyed' => null, 'notCreated' => null, 'notUpdated' => null, 'notDestroyed' => null];

        foreach ($create as $creation_id => $properties) {
            try {
                if (!isset($properties['name'])) {
                    throw new SetError('invalidProperties', __('validation.required', ['attribute' => __('Name')]), ['name'], ['name' => __('validation.required', ['attribute' => __('Name')])]);
                }
                $saved_reply = new SavedReply();
                $saved_reply->mailbox_id = $mailbox->id;
                $saved_reply->user_id = $this->user->id;
                $saved_reply->sort_order = (int) SavedReply::where('mailbox_id', $mailbox->id)->max('sort_order') + 1;
                $this->save($mailbox, $saved_reply, $properties);
                $response['created'][$creation_id] = ['id' => (string) $saved_reply->id];
            } catch (SetError $e) {
                $response['notCreated'][$creation_id] = $e->toArray();
            }
        }
        foreach ($update as $id => $patch) {
            $saved_reply = $this->savedReply($mailbox, $id);
            if (!$saved_reply) {
                $response['notUpdated'][(string) $id] = (new SetError('notFound'))->toArray();
                continue;
            }
            try {
                $this->save($mailbox, $saved_reply, $patch);
                $response['updated'][(string) $id] = null;
            } catch (SetError $e) {
                $response['notUpdated'][(string) $id] = $e->toArray();
            }
        }
        foreach ($destroy as $id) {
            $saved_reply = $this->savedReply($mailbox, $id);
            if (!$saved_reply) {
                $response['notDestroyed'][$id] = (new SetError('notFound'))->toArray();
                continue;
            }
            $saved_reply->deleteWithAttachments();
            $response['destroyed'][] = $id;
        }
        $response['newState'] = $this->state($mailbox);

        return $response;
    }

    /**
     * Puts one level in a new order (mailboxId, ids: the saved replies in theirs).
     */
    public function sort(array $arguments)
    {
        $mailbox = $this->mailbox($arguments);
        $ids = $arguments['ids'] ?? null;
        if (!is_array($ids) || !array_is_list($ids) || array_filter($ids, fn ($id) => !is_string($id) || !ctype_digit($id))) {
            throw new MethodError('invalidArguments', 'ids is a list of IDs.');
        }
        foreach ($ids as $i => $id) {
            SavedReply::where('mailbox_id', $mailbox->id)->where('id', $id)->update(['sort_order' => $i + 1]);
        }

        return ['accountId' => Session::ACCOUNT_ID, 'newState' => $this->state($mailbox)];
    }

    /**
     * A saved reply put in a reply, for whoever may use it (SavedReply::canUse()): in the mailbox
     * the reply is written in (mailboxId, one the user sees), the saved reply (id; null: the
     * mailbox's default, if any), its variables filled in for the conversation (conversationId, if
     * the user sees it). Its text (HTML; in Markdown, textMarkdown) and copies of its files for the
     * reply (attachments: {id, name, size, url}); id null when the mailbox has no default.
     */
    public function render(array $arguments)
    {
        $mailbox_id = $arguments['mailboxId'] ?? null;
        $mailbox = is_string($mailbox_id) && ctype_digit($mailbox_id) ? Mailbox::find($mailbox_id) : null;
        if (!$mailbox || !in_array($mailbox->id, $this->mailboxIds(), true)) {
            throw new MethodError('forbidden', __('Not enough permissions'));
        }
        $id = $arguments['id'] ?? null;
        if ($id !== null && (!is_string($id) || !ctype_digit($id))) {
            throw new MethodError('invalidArguments', 'id is a saved reply\'s ID, or null for the mailbox\'s default.');
        }
        $saved_reply = $id === null ? SavedReply::template($mailbox->id) : SavedReply::find($id);
        if (!$saved_reply || !$saved_reply->canUse($this->user)) {
            if ($id !== null) {
                throw new MethodError('notFound', __('Saved reply not found'));
            }

            return ['accountId' => Session::ACCOUNT_ID, 'id' => null];
        }
        $conversation_id = $arguments['conversationId'] ?? null;
        $conversation = is_string($conversation_id) && ctype_digit($conversation_id) ? Conversation::find($conversation_id) : null;
        if ($conversation && !$this->user->can('view', $conversation)) {
            $conversation = null;
        }

        return [
            'accountId'    => Session::ACCOUNT_ID,
            'id'           => (string) $saved_reply->id,
            'text'         => $saved_reply->render($mailbox, $this->user, $conversation),
            'textMarkdown' => $saved_reply->renderMarkdown($mailbox, $this->user, $conversation),
            'attachments'  => $saved_reply->copyAttachments(),
        ];
    }

    /**
     * Saves what's given of a saved reply ($properties, SETTABLE): refused, says why (by property).
     */
    protected function save(Mailbox $mailbox, SavedReply $saved_reply, $properties)
    {
        if (!is_array($properties) || ($properties && array_is_list($properties)) || array_diff(array_keys($properties), self::SETTABLE)) {
            throw new SetError('invalidProperties', 'Unknown properties.', array_values(array_diff(array_keys((array) $properties), self::SETTABLE)));
        }
        $validator = Validator::make($properties, [
            'name'         => 'sometimes|required|string|max:'.SavedReply::NAME_MAX_LENGTH,
            'parentId'     => 'nullable|string',
            'isGlobal'     => 'boolean:strict',
            'isDefault'    => 'boolean:strict',
            'asWritten'    => 'boolean:strict',
            'text'         => 'nullable|string',
            'textMarkdown' => 'nullable|string',
            'files'        => 'array|list|max:'.self::MAX_FILES,
        ], [], ['name' => __('Name'), 'files' => __('Attachments')]);
        if ($validator->fails()) {
            $messages = array_map(fn ($errors) => $errors[0], $validator->errors()->messages());
            throw new SetError('invalidProperties', reset($messages), array_keys($messages), $messages);
        }
        if (array_key_exists('name', $properties)) {
            $name = trim($properties['name']);
            if ($name === '') {
                $message = __('validation.required', ['attribute' => __('Name')]);
                throw new SetError('invalidProperties', $message, ['name'], ['name' => $message]);
            }
            if (SavedReply::where('mailbox_id', $mailbox->id)->where('name', $name)->where('id', '!=', (int) $saved_reply->id)->exists()) {
                $message = __('A saved reply with this name already exists in this mailbox.');
                throw new SetError('invalidProperties', $message, ['name'], ['name' => $message]);
            }
            $saved_reply->name = $name;
        }
        if (array_key_exists('parentId', $properties)) {
            $parent_id = $properties['parentId'];
            // Not under itself or what's under it.
            if ($parent_id !== null && !$this->possibleParents($mailbox, $saved_reply)->contains('id', (int) $parent_id)) {
                throw new SetError('invalidProperties', 'parentId is another of the mailbox\'s saved replies, not one under this one.', ['parentId']);
            }
            $saved_reply->parent_saved_reply_id = $parent_id === null ? null : (int) $parent_id;
        }
        foreach (['isGlobal' => 'global', 'isDefault' => 'auto_load', 'asWritten' => 'as_written'] as $property => $column) {
            if (array_key_exists($property, $properties)) {
                $saved_reply->$column = $properties[$property];
            }
        }
        // In Markdown, the HTML made from it; in rich text, the HTML as written.
        $text = array_key_exists('textMarkdown', $properties) && $properties['textMarkdown'] !== null
            ? Markdown::fromInput(['text_markdown' => $properties['textMarkdown']], 'text')
            : (array_key_exists('text', $properties) ? [(string) $properties['text'], null] : null);
        if ($text) {
            $saved_reply->text = \Helper::stripDangerousTags($text[0]);
            $saved_reply->text_markdown = $text[1];
        } elseif (!$saved_reply->exists) {
            $saved_reply->text = '';
        }
        $removed = [];
        $added = [];
        if (array_key_exists('files', $properties)) {
            [$kept, $added] = $this->files($saved_reply, $properties['files']);
            $removed = array_values(array_diff(array_map('intval', (array) $saved_reply->attachments), $kept));
            $saved_reply->attachments = array_merge($kept, array_map(fn ($attachment) => $attachment->id, $added)) ?: null;
        }
        $saved_reply->save();
        if ($removed) {
            Attachment::deleteForever(Attachment::whereIn('id', $removed)->get());
        }
        foreach ((array) ($properties['files'] ?? []) as $file) {
            if (isset($file['blobId'])) {
                Blobs::delete($this->user, $file['blobId']);
            }
        }
        // One default reply per mailbox.
        if ($saved_reply->auto_load) {
            SavedReply::where('mailbox_id', $mailbox->id)->where('id', '!=', $saved_reply->id)->update(['auto_load' => false]);
        }
    }

    /**
     * Its files ($files): those it keeps ({id}) and new ones ({blobId, name}, uploaded), stored.
     */
    protected function files(SavedReply $saved_reply, array $files)
    {
        $own = array_map('intval', (array) $saved_reply->attachments);
        $kept = [];
        $contents = [];
        foreach ($files as $i => $file) {
            if (is_array($file) && is_string($file['id'] ?? null) && in_array((int) $file['id'], $own, true)) {
                $kept[] = (int) $file['id'];
            } elseif (is_array($file) && is_string($file['blobId'] ?? null) && is_string($file['name'] ?? null) && trim($file['name']) !== '') {
                $contents[$i] = Blobs::get($this->user, $file['blobId']);
                if ($contents[$i] === null) {
                    throw new SetError('blobNotFound', 'No such blob: '.$file['blobId'].'.', ['files']);
                }
            } else {
                throw new SetError('invalidProperties', 'files are its own ({id}) or uploaded ({blobId, name}).', ['files']);
            }
        }
        $added = [];
        foreach ($contents as $i => $content) {
            $mime_type = (new \finfo(FILEINFO_MIME_TYPE))->buffer($content) ?: 'application/octet-stream';
            $attachment = Attachment::create($files[$i]['name'], $mime_type, null, $content, null, false, null, $this->user->id);
            if (!$attachment) {
                Attachment::deleteForever(collect($added));
                throw new SetError('invalidProperties', __('Unsupported file type'), ['files'], ['files' => __('Unsupported file type')]);
            }
            $added[] = $attachment;
        }

        return [array_values(array_unique($kept)), $added];
    }

    protected function object(SavedReply $saved_reply, $depth, $has_children)
    {
        return [
            'id'           => (string) $saved_reply->id,
            'name'         => (string) $saved_reply->name,
            'parentId'     => $saved_reply->parent_saved_reply_id ? (string) $saved_reply->parent_saved_reply_id : null,
            'depth'        => $depth,
            'isCategory'   => (bool) $has_children,
            'isGlobal'     => (bool) $saved_reply->global,
            'isDefault'    => (bool) $saved_reply->auto_load,
            'asWritten'    => (bool) $saved_reply->as_written,
            'text'         => (string) $saved_reply->text,
            'textMarkdown' => $saved_reply->text_markdown,
            'isMarkdown'   => Markdown::isMarkdown($saved_reply->text_markdown, $saved_reply->text),
            'files'        => Attachment::whereIn('id', (array) $saved_reply->attachments)->orderBy('id')->get()->map(fn ($attachment) => [
                'id' => (string) $attachment->id, 'name' => (string) $attachment->file_name, 'size' => (int) $attachment->size, 'url' => $attachment->url(),
            ])->all(),
        ];
    }

    /**
     * The mailbox the call names (mailboxId), when the user may manage its saved replies.
     */
    protected function mailbox(array $arguments)
    {
        $id = $arguments['mailboxId'] ?? null;
        $mailbox = is_string($id) && ctype_digit($id) ? Mailbox::find($id) : null;
        if (!$mailbox) {
            throw new MethodError('invalidArguments', __('Mailbox not found'));
        }
        if (!SavedReply::canManage($this->user, $mailbox)) {
            throw new MethodError('forbidden', __('Not enough permissions'));
        }

        return $mailbox;
    }

    protected function savedReply(Mailbox $mailbox, $id)
    {
        return ctype_digit((string) $id) ? SavedReply::where('mailbox_id', $mailbox->id)->find($id) : null;
    }

    /**
     * Saved replies it can be put under: not itself or what's under it.
     */
    protected function possibleParents(Mailbox $mailbox, SavedReply $saved_reply)
    {
        $replies = SavedReply::ofMailbox($mailbox->id);
        if (!$saved_reply->exists) {
            return $replies;
        }
        $excluded = [$saved_reply->id];
        do {
            $more = $replies->whereIn('parent_saved_reply_id', $excluded)->pluck('id')->diff($excluded);
            $excluded = array_merge($excluded, $more->all());
        } while ($more->isNotEmpty());

        return $replies->whereNotIn('id', $excluded)->values();
    }

    protected function state(Mailbox $mailbox)
    {
        return substr(sha1(json_encode(SavedReply::where('mailbox_id', $mailbox->id)->orderBy('id')->get(['id', 'updated_at', 'sort_order', 'parent_saved_reply_id'])->toArray())), 0, 16);
    }
}
