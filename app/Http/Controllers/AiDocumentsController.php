<?php

namespace App\Http\Controllers;

use App\Ai\Document;
use App\Ai\DocumentApiKey;
use App\Ai\Documents;
use App\Jobs\AiIndexDocument;
use App\Mailbox;
use Illuminate\Http\Request;

/**
 * A mailbox's AI documentation page (Mailboxes › the mailbox › Documentation, js/app/mailboxai.js),
 * and the API websites push documents to.
 */
class AiDocumentsController extends Controller
{
    const MAX_API_CONTENT = 1000000;

    public function index($id)
    {
        return view('mailboxes/documentation', ['mailbox' => Mailbox::findOrFail($id)]);
    }

    /**
     * Push a document (Markdown) for a mailbox: Authorization: Bearer <key>.
     */
    public function api(Request $request)
    {
        [$api_key, $token] = $this->apiKey($request);
        if (!$api_key) {
            return response()->json(['status' => 'error', 'message' => $token === '' ? 'Missing Authorization bearer token.' : 'Invalid Authorization bearer token.'], 401);
        }

        $data = $request->json()->all() ?: $request->all();
        $errors = $this->apiErrors($data);
        if ($errors) {
            return response()->json(['status' => 'error', 'message' => 'Documentation payload is invalid.', 'errors' => $errors], 422);
        }

        $identifier = trim($data['identifier']);
        $content = trim($data['content']);
        $public_url = !empty($data['public_url']) ? Document::normalizeSourceUrl($data['public_url']) : '';

        $document = Document::firstOrNew([
            'mailbox_id'        => $api_key->mailbox_id,
            'source_identifier' => Document::apiSourceIdentifier($identifier),
        ]);
        $created = !$document->exists;
        $document->mailbox_id = $api_key->mailbox_id;
        $document->source_identifier = Document::apiSourceIdentifier($identifier);
        $document->source_type = Document::SOURCE_TYPE_API;
        $document->title = mb_substr(trim($data['title'] ?? '') ?: Documents::title($content) ?: $identifier, 0, 191);
        $document->source_url = $public_url ?: 'api://'.mb_substr(trim(preg_replace('/[^A-Za-z0-9._:-]+/', '-', $identifier), '-') ?: hash('sha256', $identifier), 0, 190);
        $document->canonical_locale = trim($data['canonical_locale'] ?? '') ?: Document::CANONICAL_LOCALE;
        $document->localized_urls = $this->localizedUrls($data, $public_url);
        $document->enabled = !array_key_exists('enabled', $data) || filter_var($data['enabled'], FILTER_VALIDATE_BOOLEAN);
        $document->metadata = ['api_identifier' => $identifier, 'submitted_at' => now()->toDateTimeString(), 'has_public_url' => (bool) $public_url];
        $document->setContent($content);
        $document->save();

        $api_key->last_used_at = now();
        $api_key->save();

        $indexing = ['status' => 'skipped', 'message' => 'Document is disabled'];
        if (!Documents::available()) {
            $indexing = ['status' => 'skipped', 'message' => 'The embedding provider does not support embeddings'];
        } elseif ($document->enabled) {
            if (Documents::needsIndexing($document)) {
                AiIndexDocument::dispatch($document->id);
                $indexing = ['status' => 'queued', 'message' => 'Documentation is being indexed'];
            } else {
                $indexing = ['status' => 'skipped', 'message' => 'Document is unchanged'];
            }
        }

        return response()->json([
            'status'   => 'success',
            'message'  => $created ? 'Documentation created.' : 'Documentation updated.',
            'document' => $this->apiDocument($document->fresh()),
            'indexing' => $indexing,
            'status_url' => route('ai.documents.api.show', ['id' => $document->id]),
        ], $indexing['status'] == 'queued' || $created ? 202 : 200);
    }

    /**
     * Poll a queued document without exposing another mailbox's documents.
     */
    public function apiShow(Request $request, $id)
    {
        [$api_key, $token] = $this->apiKey($request);
        if (!$api_key) {
            return response()->json(['status' => 'error', 'message' => $token === '' ? 'Missing Authorization bearer token.' : 'Invalid Authorization bearer token.'], 401);
        }

        $document = Document::where('mailbox_id', $api_key->mailbox_id)->find($id);
        if (!$document) {
            return response()->json(['status' => 'error', 'message' => 'Document not found.'], 404);
        }

        $api_key->last_used_at = now();
        $api_key->save();

        return response()->json(['status' => 'success', 'document' => $this->apiDocument($document)]);
    }

    protected function apiKey(Request $request)
    {
        $token = trim((string) $request->header('Authorization'));
        if (stripos($token, 'Bearer ') === 0) {
            $token = trim(substr($token, 7));
        }

        return [DocumentApiKey::findByToken($token), $token];
    }

    protected function apiErrors(array $data)
    {
        $errors = [];
        if (empty($data['identifier']) || !is_string($data['identifier']) || mb_strlen(trim($data['identifier'])) > 191) {
            $errors['identifier'] = ['Identifier is required and must be 191 characters or fewer.'];
        }
        if (empty($data['content']) || !is_string($data['content']) || trim($data['content']) === '') {
            $errors['content'] = ['Content is required.'];
        } elseif (strlen($data['content']) > self::MAX_API_CONTENT) {
            $errors['content'] = ['Content must be '.self::MAX_API_CONTENT.' bytes or fewer.'];
        }
        foreach (['title' => 191, 'public_url' => 2048, 'canonical_locale' => 10] as $field => $max) {
            if (isset($data[$field]) && (!is_string($data[$field]) || mb_strlen(trim($data[$field])) > $max)) {
                $errors[$field] = [ucfirst(str_replace('_', ' ', $field)).' must be a string of '.$max.' characters or fewer.'];
            }
        }
        if (!empty($data['public_url']) && !isset($errors['public_url']) && !Document::isHttpUrl(trim($data['public_url']))) {
            $errors['public_url'] = ['Public URL must be a valid http or https URL.'];
        }
        if (!empty($data['canonical_locale']) && is_string($data['canonical_locale']) && !in_array(trim($data['canonical_locale']), Document::SUPPORTED_LOCALES)) {
            $errors['canonical_locale'] = ['Canonical locale must be one of: '.implode(', ', Document::SUPPORTED_LOCALES).'.'];
        }
        if (isset($data['enabled']) && filter_var($data['enabled'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) === null) {
            $errors['enabled'] = ['Enabled must be true or false.'];
        }
        if (isset($data['localized_urls'])) {
            if (!is_array($data['localized_urls'])) {
                $errors['localized_urls'] = ['Localized URLs must be an object keyed by locale.'];
            } else {
                foreach ($data['localized_urls'] as $locale => $url) {
                    if (!in_array($locale, Document::SUPPORTED_LOCALES)) {
                        $errors['localized_urls.'.$locale] = ['Locale must be one of: '.implode(', ', Document::SUPPORTED_LOCALES).'.'];
                    } elseif ($url !== null && $url !== '' && (!is_string($url) || mb_strlen($url) > 2048 || !Document::isHttpUrl(trim($url)))) {
                        $errors['localized_urls.'.$locale] = ['Localized URL must be a valid http or https URL of 2048 characters or fewer.'];
                    }
                }
            }
        }

        return $errors;
    }

    protected function localizedUrls(array $data, $public_url)
    {
        if (!empty($data['localized_urls']) && is_array($data['localized_urls'])) {
            $urls = [];
            foreach ($data['localized_urls'] as $locale => $url) {
                if (is_string($url) && trim($url) !== '') {
                    $urls[$locale] = Document::normalizeSourceUrl($url);
                }
            }

            return $urls;
        }

        return $public_url ? Document::localizedUrlsFor($public_url) : [];
    }

    protected function apiDocument(Document $document)
    {
        return [
            'id'              => $document->id,
            'mailbox_id'      => $document->mailbox_id,
            'title'           => $document->title,
            'identifier'      => $document->metadata['api_identifier'] ?? null,
            'source_type'     => $document->source_type,
            'source_url'      => $document->isPrivate() ? null : $document->source_url,
            'status'          => $document->status == Document::STATUS_INDEXED && $document->embedding_fingerprint !== Documents::embeddingFingerprint()
                ? Document::STATUS_PENDING : $document->status,
            'enabled'         => $document->enabled,
            'chunks_count'    => $document->chunks()->count(),
            'content_hash'    => $document->content_hash,
            'last_indexed_at' => $document->last_indexed_at ? $document->last_indexed_at->toDateTimeString() : null,
            'last_error'      => $document->last_error,
        ];
    }
}
