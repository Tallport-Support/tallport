<?php

/**
 * The language models local translation may download (resources/translation/models.json,
 * App\Translation\Local): from Mozilla's catalogue of Firefox's translation models, those to and from
 * English, the latest of each, with their files' hashes and sizes. Refreshed by hand and reviewed.
 *
 * php dev/translation-models.php [records.json]
 */
$url = 'https://firefox.settings.services.mozilla.com/v1/buckets/main/collections/translations-models/records';
$data = json_decode(file_get_contents($argv[1] ?? $url), true, 512, JSON_THROW_ON_ERROR);

function check($pattern, $value)
{
    if (!preg_match($pattern, (string) $value)) {
        fwrite(STDERR, "Unexpected value in the catalogue: $value\n");
        exit(1);
    }
}

$groups = [];
foreach ($data['data'] as $record) {
    [$from, $to, $version] = [$record['fromLang'], $record['toLang'], $record['version']];
    if (!preg_match('/^[12]\.\d+$/', $version) || !in_array('en', [$from, $to])) {
        continue;
    }
    $attachment = $record['attachment'];
    check('/^[a-z]{2}(-Han[st])?$/', $from);
    check('/^[a-z]{2}(-Han[st])?$/', $to);
    check('/^[0-9a-f]{64}$/', $attachment['hash']);
    check('/^[a-zA-Z0-9.\/_-]+$/', $attachment['location']);
    $groups[$from.'_'.$to][$version][$record['fileType']] = [$attachment['location'], $attachment['hash'], $attachment['size']];
}
$catalogue = [];
foreach ($groups as $pair => $versions) {
    uksort($versions, 'version_compare');
    foreach ($versions as $version => $files) {
        ksort($files);
        if (in_array(array_keys($files), [['lex', 'model', 'vocab'], ['lex', 'model', 'srcvocab', 'trgvocab']])) {
            $catalogue[$pair] = ['files' => $files, 'version' => (string) $version];
        }
    }
}
ksort($catalogue);
file_put_contents(dirname(__DIR__).'/resources/translation/models.json', json_encode($catalogue, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
echo count($catalogue)." language models\n";
