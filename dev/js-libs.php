<?php
/**
 * The browser app's JavaScript libraries (dev/js-libs.json), committed in public/js/lib as their
 * npm packages have them, without Node: each package's tarball from the npm registry, checked
 * against its integrity, the listed files in public/js/lib/<name>-<version>/, and
 * public/js/lib/importmap.json for the page's import map (App\Misc\ImportMap).
 *
 *   php dev/js-libs.php          writes them (after changing dev/js-libs.json)
 *   php dev/js-libs.php --check  checks the committed ones against the packages (release-check.sh)
 */
$root = dirname(__DIR__);
$lib = $root.'/public/js/lib';
$check = in_array('--check', $argv);

$fail = function ($message) {
    fwrite(STDERR, $message."\n");
    exit(1);
};

$expected = [];
$imports = [];
foreach (json_decode(file_get_contents(__DIR__.'/js-libs.json'), true) as $name => $package) {
    $dir = str_replace('/', '-', ltrim($name, '@')).'-'.$package['version'];
    $url = 'https://registry.npmjs.org/'.$name.'/-/'.basename($name).'-'.$package['version'].'.tgz';
    $data = @file_get_contents($url);
    if ($data === false) {
        $fail("Can't download $url");
    }
    [$algorithm, $hash] = explode('-', $package['integrity'], 2);
    if (base64_encode(hash($algorithm, $data, true)) !== $hash) {
        $fail("$name ".$package['version'].": the download doesn't match its integrity");
    }
    $tarball = sys_get_temp_dir().'/tallport-js-lib-'.getmypid().'-'.$dir.'.tgz';
    file_put_contents($tarball, $data);
    foreach ($package['files'] as $from => $to) {
        $contents = @file_get_contents('phar://'.$tarball.'/package/'.$from);
        if ($contents === false) {
            $fail("$name ".$package['version']." has no $from");
        }
        $expected[$dir.'/'.$to] = $contents;
    }
    unlink($tarball);
    foreach ($package['imports'] as $specifier => $file) {
        $imports[$specifier] = 'js/lib/'.$dir.'/'.$file;
    }
}
$expected['importmap.json'] = json_encode(['imports' => $imports], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n";

$present = [];
if (is_dir($lib)) {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($lib, FilesystemIterator::SKIP_DOTS)) as $file) {
        $present[substr($file->getPathname(), strlen($lib) + 1)] = $file->getPathname();
    }
}

if ($check) {
    $problems = [];
    foreach ($expected as $path => $contents) {
        if (!isset($present[$path])) {
            $problems[] = "missing: $path";
        } elseif (file_get_contents($present[$path]) !== $contents) {
            $problems[] = "changed: $path";
        }
    }
    foreach (array_diff_key($present, $expected) as $path => $file) {
        $problems[] = "not in dev/js-libs.json: $path";
    }
    if ($problems) {
        $fail("public/js/lib differs from its packages:\n".implode("\n", $problems));
    }
    echo "public/js/lib matches its packages\n";
    exit(0);
}

foreach (array_diff_key($present, $expected) as $path => $file) {
    unlink($file);
    $dir = dirname($file);
    if ($dir !== $lib && !(new FilesystemIterator($dir))->valid()) {
        rmdir($dir);
    }
}
foreach ($expected as $path => $contents) {
    if (!is_dir(dirname($lib.'/'.$path))) {
        mkdir(dirname($lib.'/'.$path), 0755, true);
    }
    file_put_contents($lib.'/'.$path, $contents);
}
echo "public/js/lib written: ".implode(', ', array_keys($imports))."\n";
