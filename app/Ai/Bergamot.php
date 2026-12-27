<?php

namespace App\Ai;

use Illuminate\Support\Facades\Http;

/**
 * Mozilla's Bergamot translator (Firefox's translations) on the server, for quick translations
 * (App\Ai\QuickTranslation): resources/translation/translate-linux-x86_64 (dev/translation-worker.php), one
 * process per language model, the text through its stdin and stdout, each text and its
 * translation a little-endian 32-bit length and the UTF-8 bytes. Texts are HTML (its html mode):
 * the markup goes where the words it was beside go. A model is downloaded from
 * Mozilla when first needed: only those in resources/translation/models.json, checked against their
 * hashes. It goes in storage/app/translation, each model in a folder of its own.
 */
class Bergamot
{
    const CDN = 'https://firefox-settings-attachments.cdn.mozilla.net/';

    /**
     * At most this many models stay loaded in a process (about 200 to 450 MB each); a long-running
     * one (a queue worker) closes one unused for this many seconds (closeIdle()).
     */
    const MAX_WORKERS = 2;

    const IDLE_SECONDS = 90;

    /**
     * A translation is waited for this many seconds; each text and its translation are at most
     * this many bytes.
     */
    const TIMEOUT = 15;

    const MAX_BYTES = 65536;

    /**
     * A model whose download failed is tried again after this many seconds, not each time a
     * message asks for it (a server that can't reach Mozilla).
     */
    const RETRY_AFTER = 3600;

    /**
     * Tests: the worker's command (before its model's config.yml), false for none, and the models' folder.
     */
    public static $command = null;

    public static $directory = null;

    /**
     * Running workers: model folder => [process, pipes, last used].
     */
    protected static $workers = [];

    /**
     * resources/translation/models.json, or a test's own.
     */
    public static $catalogue = null;

    /**
     * The models that may be downloaded: "from_to" (Mozilla's language codes) => version and files
     * ({kind: [location, sha256, size]}).
     */
    public static function catalogue()
    {
        return self::$catalogue ??= json_decode(file_get_contents(resource_path('translation/models.json')), true);
    }

    public static function has($from, $to)
    {
        return isset(self::catalogue()[$from.'_'.$to]);
    }

    /**
     * Why the worker can't run here, or null: it's built for Linux on x86-64 processors with SSE4.1,
     * started with proc_open, and copied into storage to be run (an update's files lose their
     * executable bit).
     */
    public static function unavailable()
    {
        if (self::$command !== null) {
            return self::$command ? null : __('Not found');
        }
        static $processor = null;
        $processor ??= PHP_OS_FAMILY === 'Linux' && php_uname('m') === 'x86_64' && preg_match('/^flags\s*:.*\bsse4_1\b/m', (string) @file_get_contents('/proc/cpuinfo'));
        if (!$processor) {
            return __('Needs Linux on an x86-64 processor with SSE4.1.');
        }
        if (!function_exists('proc_open')) {
            return __('Needs the PHP function :function.', ['function' => 'proc_open']);
        }
        if (!is_file(resource_path('translation/translate-linux-x86_64'))) {
            return __('Not found');
        }

        return null;
    }

    public static function directory()
    {
        return self::$directory ?? storage_path('app/translation');
    }

    /**
     * A model's folder: named by its language pair, version and the start of its hash, so that an
     * updated catalogue's model is downloaded again.
     */
    public static function folder($from, $to)
    {
        $pack = self::catalogue()[$from.'_'.$to] ?? null;

        return $pack ? self::directory().'/'.$from.'_'.$to.'-'.$pack['version'].'-'.substr($pack['files']['model'][1], 0, 12) : null;
    }

    /**
     * Whether a model is ready: its config.yml is written once all its files are checked.
     */
    public static function installed($from, $to)
    {
        $folder = self::folder($from, $to);

        return $folder && is_file($folder.'/config.yml');
    }

    /**
     * The installed models' language pairs ("from_to") and their size in bytes.
     */
    public static function models()
    {
        $models = [];
        foreach (array_keys(self::catalogue()) as $pair) {
            [$from, $to] = explode('_', $pair);
            if (self::installed($from, $to)) {
                $models[$pair] = array_sum(array_map('filesize', glob(self::folder($from, $to).'/*')));
            }
        }

        return $models;
    }

    /**
     * Download a model, unless it's there; one download at a time. Throws when it can't, also for
     * a while after it couldn't (RETRY_AFTER).
     */
    public static function install($from, $to)
    {
        $pack = self::catalogue()[$from.'_'.$to] ?? null;
        if (!$pack) {
            throw new \RuntimeException('No translation model from '.$from.' to '.$to.'.');
        }
        $folder = self::folder($from, $to);
        $failed = 'quick_translation_failed_'.$from.'_'.$to;
        if (!self::installed($from, $to) && \Cache::get($failed)) {
            throw new \RuntimeException('Downloading the translation model from '.$from.' to '.$to.' failed recently. It is tried again later.');
        }
        if (!is_dir(self::directory()) && !@mkdir(self::directory(), 0755, true) && !is_dir(self::directory())) {
            throw new \RuntimeException('Could not create '.self::directory().'.');
        }
        $lock = fopen(self::directory().'/.install.lock', 'c');
        flock($lock, LOCK_EX);
        try {
            if (self::installed($from, $to)) {
                return;
            }
            if (!is_dir($folder)) {
                mkdir($folder, 0755);
            }
            try {
                self::download($pack, $folder, $from, $to);
            } catch (\Throwable $e) {
                \Cache::put($failed, true, self::RETRY_AFTER);
                throw $e;
            }
            $vocabularies = isset($pack['files']['vocab']) ? '[vocab.spm, vocab.spm]' : '[srcvocab.spm, trgvocab.spm]';
            // As Firefox runs them: quickest, one translation for each sentence; with the words'
            // alignment, for the markup.
            file_put_contents($folder.'/config.tmp', "relative-paths: true\nmodels: [model.bin]\nvocabs: $vocabularies\nshortlist: [lex.bin, false]\n"
                ."beam-size: 1\nnormalize: 1.0\nworkspace: 32\nmax-length-factor: 2.0\nskip-cost: true\ngemm-precision: int8shiftAlphaAll\n"
                ."mini-batch-words: 1024\nmax-length-break: 128\nssplit-mode: paragraph\nalignment: soft\n");
            rename($folder.'/config.tmp', $folder.'/config.yml');
            // The pair's earlier versions.
            foreach (glob(self::directory().'/'.$from.'_'.$to.'-*', GLOB_ONLYDIR) as $earlier) {
                if ($earlier !== $folder) {
                    array_map('unlink', glob($earlier.'/*'));
                    @rmdir($earlier);
                }
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * A model's files, each checked against its hash.
     */
    protected static function download(array $pack, $folder, $from, $to)
    {
        foreach ($pack['files'] as $kind => [$location, $hash, $size]) {
            $path = $folder.'/'.$kind.(str_ends_with($kind, 'vocab') ? '.spm' : '.bin');
            // An interrupted download can have some of the files already.
            if (is_file($path) && filesize($path) == $size && hash_file('sha256', $path) === $hash) {
                continue;
            }
            if (disk_free_space($folder) < $size + 100000000) {
                throw new \RuntimeException('Not enough disk space for the translation model from '.$from.' to '.$to.'.');
            }
            $temporary = $path.'.tmp';
            try {
                Http::withOptions(\Helper::setGuzzleDefaultOptions(['timeout' => 180, 'connect_timeout' => 10, 'allow_redirects' => false]))
                    ->sink($temporary)
                    // Again after a dropped connection or a gateway's error, not a refusal.
                    ->retry(2, 2000, fn ($e) => $e instanceof \Illuminate\Http\Client\ConnectionException || ($e instanceof \Illuminate\Http\Client\RequestException && in_array($e->response->status(), [502, 504])), false)
                    ->get(self::CDN.$location)->throw();
                if (filesize($temporary) != $size || hash_file('sha256', $temporary) !== $hash) {
                    throw new \RuntimeException('The translation model from '.$from.' to '.$to.' did not match its hash.');
                }
                rename($temporary, $path);
            } finally {
                @unlink($temporary);
            }
        }
    }

    /**
     * Texts translated with an installed model, in order. Throws when the worker fails.
     */
    public static function translate($from, $to, array $texts)
    {
        if (!self::installed($from, $to)) {
            throw new \RuntimeException('The translation model from '.$from.' to '.$to.' is not installed.');
        }
        $folder = self::folder($from, $to);
        $worker = self::$workers[$folder] ?? null;
        unset(self::$workers[$folder]);
        while (count(self::$workers) >= self::MAX_WORKERS) {
            self::close(array_key_first(self::$workers));
        }
        $worker ??= self::start($folder);
        // Last used last: the first is closed first.
        self::$workers[$folder] = $worker;
        $translations = [];
        try {
            $deadline = microtime(true) + self::TIMEOUT;
            foreach ($texts as $text) {
                $text = (string) $text;
                if (strlen($text) == 0 || strlen($text) > self::MAX_BYTES) {
                    throw new \RuntimeException('A text to translate is empty or too long.');
                }
                self::write($worker[1][0], pack('V', strlen($text)).$text, $deadline);
                $length = unpack('V', self::read($worker[1][1], 4, $deadline))[1];
                if ($length < 1 || $length > self::MAX_BYTES) {
                    throw new \RuntimeException('The translation worker gave an invalid answer.');
                }
                $translations[] = trim(self::read($worker[1][1], $length, $deadline));
            }
        } catch (\Throwable $e) {
            // Never to answer the next one with this one's translation.
            self::close($folder);
            throw $e;
        }
        self::$workers[$folder][2] = microtime(true);

        return $translations;
    }

    /**
     * Close the workers unused for a while (IDLE_SECONDS), or all.
     */
    public static function closeIdle($all = false)
    {
        foreach (self::$workers as $folder => $worker) {
            if ($all || microtime(true) - $worker[2] > self::IDLE_SECONDS) {
                self::close($folder);
            }
        }
    }

    protected static function start($folder)
    {
        $command = self::$command ?? [self::executable()];
        $process = proc_open(array_merge($command, [$folder.'/config.yml', 'html']), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, []);
        if (!is_resource($process)) {
            throw new \RuntimeException('Could not start the translation worker.');
        }
        stream_set_blocking($pipes[0], false);
        stream_set_blocking($pipes[1], false);

        return [$process, $pipes, microtime(true)];
    }

    /**
     * The worker copied into storage, executable, once for each build.
     */
    protected static function executable()
    {
        $source = resource_path('translation/translate-linux-x86_64');
        $path = self::directory().'/translate-'.hash_file('xxh128', $source);
        if (!is_file($path)) {
            if (!is_dir(self::directory())) {
                @mkdir(self::directory(), 0755, true);
            }
            array_map('unlink', glob(self::directory().'/translate-*'));
            if (!copy($source, $path.'.tmp') || !chmod($path.'.tmp', 0755) || !rename($path.'.tmp', $path)) {
                throw new \RuntimeException('Could not copy the translation worker into '.self::directory().'.');
            }
        }

        return $path;
    }

    protected static function close($folder)
    {
        $worker = self::$workers[$folder] ?? null;
        unset(self::$workers[$folder]);
        if ($worker) {
            // Without input the worker ends by itself.
            @fclose($worker[1][0]);
            @fclose($worker[1][1]);
            @proc_terminate($worker[0]);
            @proc_close($worker[0]);
        }
    }

    protected static function write($pipe, $bytes, $deadline)
    {
        while ($bytes !== '') {
            $read = null;
            $write = [$pipe];
            if (!self::wait($read, $write, $deadline)) {
                throw new \RuntimeException('The translation worker did not answer in time.');
            }
            $written = fwrite($pipe, $bytes);
            if ($written === false || ($written === 0 && feof($pipe))) {
                throw new \RuntimeException('The translation worker stopped.');
            }
            $bytes = substr($bytes, $written);
        }
    }

    protected static function read($pipe, $length, $deadline)
    {
        $bytes = '';
        while (strlen($bytes) < $length) {
            $read = [$pipe];
            $write = null;
            if (!self::wait($read, $write, $deadline)) {
                throw new \RuntimeException('The translation worker did not answer in time.');
            }
            $chunk = fread($pipe, $length - strlen($bytes));
            if ($chunk === false || ($chunk === '' && feof($pipe))) {
                throw new \RuntimeException('The translation worker stopped.');
            }
            $bytes .= $chunk;
        }

        return $bytes;
    }

    protected static function wait(&$read, &$write, $deadline)
    {
        $left = $deadline - microtime(true);
        if ($left <= 0) {
            return false;
        }
        $except = null;

        return (bool) @stream_select($read, $write, $except, (int) $left, (int) (($left - (int) $left) * 1000000));
    }
}
