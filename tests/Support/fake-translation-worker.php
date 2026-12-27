<?php

/**
 * A translation worker for tests (App\Ai\Bergamot): answers each text (HTML) in capitals, its markup as
 * it is, as the real one answers with its translation (a little-endian 32-bit length, then the UTF-8
 * bytes). "crash" ends it. A test can give its answers: answers.json beside the model's config.yml,
 * {text: answer}.
 */
$answers = json_decode((string) @file_get_contents(dirname($argv[1]).'/answers.json'), true) ?: [];
$input = fopen('php://stdin', 'rb');
while (($header = fread($input, 4)) !== false && strlen($header) == 4) {
    $length = unpack('V', $header)[1];
    $text = '';
    while (strlen($text) < $length && !feof($input)) {
        $text .= fread($input, $length - strlen($text));
    }
    if ($text === 'crash') {
        exit(2);
    }
    $answer = $answers[$text] ?? preg_replace_callback('/(<[^>]*>|&[#a-zA-Z0-9]+;)|[^<&]+/u', fn ($match) => !empty($match[1]) ? $match[1] : mb_strtoupper($match[0]), $text);
    fwrite(STDOUT, pack('V', strlen($answer)).$answer);
    fflush(STDOUT);
}
