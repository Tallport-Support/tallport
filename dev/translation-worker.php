<?php

/**
 * The local translation worker (resources/translation/translate-linux-x86_64, App\Translation\Local):
 * Mozilla's Bergamot translator from the sources pinned in dev/translation-sources, with
 * dev/translation-worker.cpp as its program, linked statically so it runs on any x86-64 Linux.
 * Its licences go to resources/translation/licenses.txt. Needs curl, tar, cmake, ninja and clang.
 *
 * php dev/translation-worker.php
 */
$root = dirname(__DIR__);
$manifest = file_get_contents(__DIR__.'/translation-sources');
$work = sys_get_temp_dir().'/tallport-translation-worker';
$source = $work.'/'.substr(hash('sha256', $manifest), 0, 12).'/source';
$build = dirname($source).'/build';
@mkdir($source, 0777, true);

function run(array $command)
{
    passthru(implode(' ', array_map('escapeshellarg', $command)), $status);
    if ($status) {
        fwrite(STDERR, 'Failed: '.implode(' ', $command)."\n");
        exit(1);
    }
}

function patch($path, $before, $after)
{
    $content = file_get_contents($path);
    if (!str_contains($content, $before)) {
        fwrite(STDERR, "Unexpected source in $path\n");
        exit(1);
    }
    file_put_contents($path, str_replace($before, $after, $content));
}

$commits = [];
foreach (array_filter(explode("\n", $manifest)) as $line) {
    [$folder, $repository, $commit, $checksum] = preg_split('/\s+/', trim($line));
    $commits[$folder] = $commit;
    if (file_exists($source.'/.ready')) {
        continue;
    }
    $archive = $work.'/'.$commit.'.tgz';
    if (!file_exists($archive) || hash_file('sha256', $archive) !== $checksum) {
        run(['curl', '-fsSL', '--retry', '2', '-o', $archive, "https://codeload.github.com/$repository/tar.gz/$commit"]);
    }
    if (hash_file('sha256', $archive) !== $checksum) {
        fwrite(STDERR, "Invalid source archive for $repository\n");
        exit(1);
    }
    @mkdir($source.'/'.$folder, 0777, true);
    run(['tar', 'xzf', $archive, '--strip-components=1', '-C', $source.'/'.$folder]);
}
if (!file_exists($source.'/.ready')) {
    $marian = $source.'/3rd_party/marian-dev';
    patch($marian.'/CMakeLists.txt', "execute_process(COMMAND git submodule update --init --recursive --no-fetch\n                WORKING_DIRECTORY \${CMAKE_CURRENT_SOURCE_DIR})", '');
    // Recent Clang rejects the upstream negative enum sentinel in constexpr.
    patch($marian.'/src/3rd_party/sentencepiece/src/trainer_interface.cc', 'constexpr unicode_script::ScriptType kAnyType', 'const unicode_script::ScriptType kAnyType');
    // Upstream expects a Git checkout to generate this header.
    $cmake = $marian.'/src/CMakeLists.txt';
    $text = file_get_contents($cmake);
    file_put_contents($cmake, substr($text, 0, strpos($text, 'set(MARIAN_GIT_DIR ')).substr($text, strpos($text, 'add_custom_target(marian_version')));
    file_put_contents($marian.'/src/common/git_revision.h', '#define GIT_REVISION "'.substr($commits['3rd_party/marian-dev'], 0, 8)."\"\n");
    touch($source.'/.ready');
}

copy(__DIR__.'/translation-worker.cpp', $source.'/app/bergamot.cpp');
run([
    'cmake', '-S', $source, '-B', $build, '-G', 'Ninja',
    '-DCMAKE_EXE_LINKER_FLAGS=-static',
    '-DCMAKE_POLICY_VERSION_MINIMUM=3.5',
    '-DCMAKE_C_COMPILER=clang',
    '-DCMAKE_CXX_COMPILER=clang++',
    '-DGIT_SUBMODULE=OFF',
    '-DUSE_WASM_COMPATIBLE_SOURCE=ON',
    '-DBUILD_ARCH=x86-64',
    '-DSSPLIT_USE_INTERNAL_PCRE2=OFF',
    '-DUSE_INTGEMM=ON',
    '-DCMAKE_BUILD_TYPE=Release',
]);
run(['cmake', '--build', $build, '--parallel', getenv('CMAKE_BUILD_PARALLEL_LEVEL') ?: '8', '--target', 'bergamot']);
run(['strip', '-o', $root.'/resources/translation/translate-linux-x86_64', $build.'/app/bergamot']);

// Linked into it: the sources' licences, and those of the C and C++ libraries and PCRE2.
$licenses = $manifest;
$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS));
$found = [];
foreach ($files as $file) {
    if ($file->isFile() && preg_match('/^(license|copying|notice)/i', $file->getFilename())) {
        $found[] = substr($file->getPathname(), strlen($source) + 1);
    }
}
sort($found);
foreach ($found as $path) {
    $licenses .= "\n$path\n".file_get_contents($source.'/'.$path)."\n";
}
foreach (['libc6', 'libpcre2-8-0', 'libstdc++6'] as $package) {
    $licenses .= file_get_contents("/usr/share/doc/$package/copyright");
}
// Some licences come with Windows line ends.
file_put_contents($root.'/resources/translation/licenses.txt', str_replace("\r\n", "\n", $licenses));
echo "Built resources/translation/translate-linux-x86_64\n";
