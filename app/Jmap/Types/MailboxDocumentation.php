<?php

namespace App\Jmap\Types;

use App\Ai\Document;
use App\Ai\DocumentApiKey;
use App\Ai\Documents;
use App\Ai\GitHub;
use App\Jmap\MethodError;
use App\Jobs\AiIndexDocument;
use App\Mailbox;

/**
 * A mailbox's AI documentation (js/app/mailboxai.js), by the mailbox's ID, for admins: whether
 * the embedding provider can use it (isAvailable), its pages (documents: a GitHub folder's files
 * right after it), the GitHub tokens for private repositories (each for an owner, '' for the
 * others; shown by their kind and last characters), the key websites push pages with (apiKey: its
 * start and end, when it was last used) and an example of pushing one (apiExample). Pages are
 * added, indexed, turned off and deleted with its methods, as are the tokens and the key; each
 * answers what to say (message) or why not (error).
 */
class MailboxDocumentation extends Type
{
    const PROPERTIES = ['id', 'isAvailable', 'documents', 'githubTokens', 'apiKey', 'apiExample'];

    public function get(array $arguments)
    {
        $ids = $this->ids($arguments, false);
        $properties = $this->properties($arguments);
        $objects = [];
        foreach (Mailbox::whereIn('id', array_filter($ids, 'ctype_digit') ?: [0])->get() as $mailbox) {
            if ($this->visible($mailbox)) {
                $objects[$mailbox->id] = $this->object($mailbox, $properties ?? self::PROPERTIES);
            }
        }

        return $this->found($objects, $ids, $properties, substr(sha1(json_encode($objects)), 0, 16));
    }

    /**
     * Adds pages (mailboxId, urls: one per line): fetched and indexed; a page already added is
     * fetched again, and a GitHub folder or repository adds each Markdown file in it.
     */
    public function addPages(array $arguments)
    {
        $mailbox = $this->mailbox($arguments);
        $urls = array_unique(array_filter(array_map([Document::class, 'normalizeSourceUrl'], preg_split('/\R+/', (string) ($arguments['urls'] ?? '')))));
        $invalid = array_filter($urls, fn ($url) => !Document::isHttpUrl($url) || mb_strlen($url) > 2048);
        if (!$urls || $invalid) {
            return ['message' => null, 'error' => $invalid ? __('Not an http or https URL').': '.implode(', ', $invalid) : __('Enter at least one URL.')];
        }
        foreach ($urls as $url) {
            $github = GitHub::parse($url);
            $document = Document::firstOrNew(['mailbox_id' => $mailbox->id, 'source_identifier' => hash('sha256', $url)]);
            if (!$document->exists) {
                $document->mailbox_id = $mailbox->id;
                $document->source_identifier = hash('sha256', $url);
                $document->source_type = $github && $github['type'] == 'folder' ? Document::SOURCE_TYPE_FOLDER : Document::SOURCE_TYPE_URL;
                $document->source_url = $url;
                $document->title = mb_substr($github && $github['type'] == 'folder'
                    ? $github['repo'].($github['path'] === '' ? '' : '/'.$github['path'])
                    : (basename((string) parse_url($url, PHP_URL_PATH)) ?: $url), 0, 191);
                $document->localized_urls = Document::localizedUrlsFor($url);
                $document->status = Document::STATUS_PENDING;
            }
            $document->enabled = true;
            $document->save();
            AiIndexDocument::dispatch($document->id, true);
        }

        return ['message' => __('Documentation added. It is being fetched and indexed.'), 'error' => null];
    }

    /**
     * Fetches and indexes what changed (mailboxId; documentId: one page, else all that are on;
     * force: every page again, with new embeddings).
     */
    public function index(array $arguments)
    {
        $mailbox = $this->mailbox($arguments);
        $documents = Document::where('mailbox_id', $mailbox->id)->where('enabled', true);
        if (!empty($arguments['documentId'])) {
            $documents->where('id', $this->document($mailbox, $arguments)->id);
        }
        foreach ($documents->pluck('id') as $document_id) {
            AiIndexDocument::dispatch($document_id, true, !empty($arguments['force']));
        }

        return ['message' => __('Documentation is being fetched and indexed.'), 'error' => null];
    }

    /**
     * Turns a page on or off (mailboxId, documentId, isEnabled); on, it's fetched and indexed.
     */
    public function enable(array $arguments)
    {
        $document = $this->document($this->mailbox($arguments), $arguments);
        if (!is_bool($arguments['isEnabled'] ?? null)) {
            throw new MethodError('invalidArguments', 'isEnabled is true or false.');
        }
        $document->enabled = $arguments['isEnabled'];
        $document->save();
        if ($document->enabled) {
            AiIndexDocument::dispatch($document->id, true);
        }

        return ['message' => null, 'error' => null];
    }

    /**
     * Deletes a page (mailboxId, documentId), a folder with its files.
     */
    public function delete(array $arguments)
    {
        $document = $this->document($this->mailbox($arguments), $arguments);
        foreach ($document->isFolder() ? $document->files()->push($document) : [$document] as $deleted) {
            $deleted->chunks()->delete();
            $deleted->delete();
        }

        return ['message' => __('Documentation deleted.'), 'error' => null];
    }

    /**
     * Adds a GitHub token (mailboxId, owner: an account or organization, '' for the others,
     * token), in place of the owner's; refused, says which (property: owner or token).
     */
    public function addGithubToken(array $arguments)
    {
        $mailbox = $this->mailbox($arguments);
        $owner = strtolower(trim((string) ($arguments['owner'] ?? '')));
        $token = trim((string) ($arguments['token'] ?? ''));
        if ($owner !== '' && !preg_match('/^[a-z0-9][a-z0-9-]{0,38}$/', $owner)) {
            return ['message' => null, 'error' => __('Not a GitHub account or organization name.'), 'property' => 'owner'];
        }
        if ($token === '' || mb_strlen($token) > 255) {
            return ['message' => null, 'error' => __('validation.required', ['attribute' => __('GitHub Access Token')]), 'property' => 'token'];
        }
        $tokens = GitHub::tokens($mailbox->id);
        $tokens[$owner] = $token;
        GitHub::setTokens($mailbox->id, $tokens);

        return ['message' => __('Saved'), 'error' => null, 'property' => null];
    }

    public function removeGithubToken(array $arguments)
    {
        $mailbox = $this->mailbox($arguments);
        $tokens = GitHub::tokens($mailbox->id);
        unset($tokens[strtolower((string) ($arguments['owner'] ?? ''))]);
        GitHub::setTokens($mailbox->id, $tokens);

        return ['message' => null, 'error' => null];
    }

    /**
     * Makes the mailbox's API key, a new one in place of the old: shown once (key).
     */
    public function newApiKey(array $arguments)
    {
        $mailbox = $this->mailbox($arguments);

        return ['key' => DocumentApiKey::issue($mailbox->id), 'message' => __('New API key for :mailbox. Copy it now: it is not shown again.', ['mailbox' => $mailbox->name]), 'error' => null];
    }

    public function revokeApiKey(array $arguments)
    {
        DocumentApiKey::where('mailbox_id', $this->mailbox($arguments)->id)->delete();

        return ['message' => __('API key revoked.'), 'error' => null];
    }

    protected function visible(Mailbox $mailbox)
    {
        return $this->user->isAdmin();
    }

    protected function mailbox(array $arguments)
    {
        $id = $arguments['mailboxId'] ?? null;
        $mailbox = is_string($id) && ctype_digit($id) ? Mailbox::find($id) : null;
        if (!$mailbox) {
            throw new MethodError('invalidArguments', __('Mailbox not found'));
        }
        if (!$this->visible($mailbox)) {
            throw new MethodError('forbidden', __('Not enough permissions'));
        }

        return $mailbox;
    }

    /**
     * One of the mailbox's pages (documentId), never another mailbox's.
     */
    protected function document(Mailbox $mailbox, array $arguments)
    {
        $id = $arguments['documentId'] ?? null;
        $document = is_string($id) && ctype_digit($id) ? Document::where('mailbox_id', $mailbox->id)->find($id) : null;
        if (!$document) {
            throw new MethodError('invalidArguments', 'No such page.');
        }

        return $document;
    }

    protected function object(Mailbox $mailbox, array $properties)
    {
        $values = [
            'id'           => fn () => (string) $mailbox->id,
            'isAvailable'  => fn () => (bool) Documents::available(),
            'documents'    => fn () => $this->documents($mailbox),
            'githubTokens' => fn () => array_map(fn ($owner, $token) => [
                // The kind of token (its prefix) and its last characters, to tell them apart.
                'owner' => (string) $owner, 'preview' => (preg_match('/^(github_pat_|gh[a-z]_)/', $token, $prefix) ? $prefix[1] : '').'…'.mb_substr($token, -4),
            ], array_keys($tokens = GitHub::tokens($mailbox->id)), $tokens),
            'apiKey'       => function () use ($mailbox) {
                $key = DocumentApiKey::where('mailbox_id', $mailbox->id)->first();

                return $key ? ['preview' => $key->key_preview, 'lastUsedAt' => self::date($key->last_used_at)] : null;
            },
            'apiExample'   => fn () => 'curl -X POST "'.route('ai.documents.api').'" \\
  -H "Authorization: Bearer YOUR_MAILBOX_KEY" \\
  -H "Content-Type: application/json" \\
  -d \'{
    "identifier": "setup/android",
    "content": "# Android setup\\n\\nMarkdown...",
    "public_url": "https://docs.example.com/en/setup/android"
  }\'',
        ];

        return array_map(fn ($value) => $value(), array_intersect_key($values, array_flip(array_merge(['id'], $properties))));
    }

    /**
     * The mailbox's pages by title, a folder's files right after it: where each is from (a link,
     * or an API page's identifier), whether it's on, its state (indexed with the current
     * embeddings, failed with why, or pending), its chunks (a folder: its files) and when it was
     * last indexed.
     */
    protected function documents(Mailbox $mailbox)
    {
        $documents = Document::where('mailbox_id', $mailbox->id)->withCount('chunks')->orderBy('title')->get();
        $files = $documents->groupBy(fn ($document) => (int) ($document->metadata['folder_id'] ?? 0));
        $fingerprint = Documents::embeddingFingerprint();
        $listed = [];
        foreach ($files->get(0, collect()) as $document) {
            $listed[] = $document;
            if ($document->isFolder()) {
                array_push($listed, ...$files->get($document->id, collect())->all());
            }
        }

        return array_map(fn (Document $document) => [
            'id'            => (string) $document->id,
            'title'         => (string) $document->title,
            'sourceUrl'     => str_starts_with((string) $document->source_url, 'api://') ? null : (string) $document->source_url,
            'isLink'        => Document::isHttpUrl($document->source_url),
            'apiIdentifier' => str_starts_with((string) $document->source_url, 'api://') ? (string) ($document->metadata['api_identifier'] ?? $document->source_url) : null,
            'isEnabled'     => (bool) $document->enabled,
            'isFolder'      => $document->isFolder(),
            'inFolder'      => !empty($document->metadata['folder_id']),
            'status'        => $document->status == Document::STATUS_INDEXED && ($document->isFolder() || $document->embedding_fingerprint == $fingerprint) ? 'indexed'
                : ($document->status == Document::STATUS_FAILED ? 'failed' : 'pending'),
            'lastError'     => $document->status == Document::STATUS_FAILED ? (string) $document->last_error : null,
            'chunks'        => $document->isFolder() ? count($files->get($document->id, [])) : (int) $document->chunks_count,
            'lastIndexedAt' => self::date($document->last_indexed_at),
        ], $listed);
    }
}
