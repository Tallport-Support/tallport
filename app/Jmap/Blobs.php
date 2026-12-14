<?php

namespace App\Jmap;

use App\User;

/**
 * Files uploaded for a later method call (RFC 8620 6.1, JmapController::upload()): kept encrypted
 * and for their uploader only, until a method uses them (a team chat message's files,
 * Types\TeamMessages) or they are a day old (tallport:clean-tmp).
 */
class Blobs
{
    const DISK = 'local_app';
    const DIRECTORY = 'jmap-blobs';
    const MAX_AGE = 86400;

    /**
     * The largest file (maxSizeUpload): a message's size limit.
     */
    public static function maxSize()
    {
        return (int) (config('app.max_message_size') ?: 20) * 1024 * 1024;
    }

    /**
     * The upload's answer: the blob's ID, its type and size.
     */
    public static function store(User $user, $contents, $type)
    {
        $id = 'B'.\Str::random(40);
        self::disk()->put(self::path($user, $id), \Crypt::encryptString($contents));

        return ['accountId' => Session::ACCOUNT_ID, 'blobId' => $id, 'type' => (string) $type, 'size' => strlen($contents)];
    }

    /**
     * The blob's contents, or null when the user has no such blob.
     */
    public static function get(User $user, $id)
    {
        if (!self::valid($id) || !self::disk()->exists(self::path($user, $id))) {
            return null;
        }
        try {
            return \Crypt::decryptString(self::disk()->get(self::path($user, $id)));
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * The blob as an uploaded file named $name (a temporary copy, for code that takes uploads: delete
     * it after), or null when the user has no such blob.
     */
    public static function file(User $user, $id, $name)
    {
        $contents = self::get($user, $id);
        if ($contents === null) {
            return null;
        }
        $path = tempnam(sys_get_temp_dir(), 'blob');
        file_put_contents($path, $contents);

        return new \Illuminate\Http\UploadedFile($path, (string) $name, null, null, true);
    }

    public static function delete(User $user, $id)
    {
        if (self::valid($id)) {
            self::disk()->delete(self::path($user, $id));
        }
    }

    /**
     * Blobs no method used: gone after a day.
     */
    public static function prune()
    {
        $disk = self::disk();
        foreach ($disk->allFiles(self::DIRECTORY) as $path) {
            if ($disk->lastModified($path) < now()->getTimestamp() - self::MAX_AGE) {
                $disk->delete($path);
            }
        }
    }

    protected static function valid($id)
    {
        return is_string($id) && preg_match('/^B[A-Za-z0-9]{40}$/', $id);
    }

    protected static function path(User $user, $id)
    {
        return self::DIRECTORY.'/'.$user->id.'/'.$id;
    }

    protected static function disk()
    {
        return \Storage::disk(self::DISK);
    }
}
