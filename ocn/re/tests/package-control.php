<?php
declare(strict_types=1);

// php -d extension=zip ocn/re/tests/package-control.php
if (PHP_SAPI !== 'cli' || !class_exists(ZipArchive::class)) exit(2);
require_once __DIR__ . '/../package-control.php';

function rejectChange(string $case, callable $test): void {
    try {
        $test();
    } catch (RuntimeException $error) {
        echo "PASS reject $case\n";
        return;
    }
    throw new LogicException("Undetected: $case");
}

function fixtureZip(string $file, array $contents): void {
    $zip = new ZipArchive();
    if ($zip->open($file, ZipArchive::CREATE | ZipArchive::EXCL) !== true) throw new RuntimeException('ZIP');
    foreach ($contents as $name => $bytes) $zip->addFromString($name, $bytes);
    if (!$zip->close()) throw new RuntimeException('Close ZIP');
}

$dir = dirname(__DIR__) . '/build/test-packages-' . bin2hex(random_bytes(10));
$source = $dir . '/upload/extension/ocn_language_russian';
$meta = '{"code":"ocn_language_russian","version":"4.1.0.4.RE13"}';
$files = ['install.json'=>$meta, 'language.php'=>"<?php\n// local\n"];
if (!mkdir($source, 0700, true)) throw new RuntimeException('Temporary directory');
try {
    foreach ($files as $name => $data) file_put_contents("$source/$name", $data);
    verifyPackageSources($source, 'ocn_language_russian', ['install.json'=>"$meta\n"] + $files);
    echo "PASS matching sources\n";
    $theme = $files + ['system/library/licenses/LICENSE'=>'license','system/library/licenses/LICENSE.ru.txt'=>'license'];
    foreach (['LICENSE', 'LICENSE.ru.txt'] as $license) file_put_contents(dirname($source) . "/$license", 'license');
    $theme['language.php'] = str_replace("\n", "\r\n", $files['language.php']);
    verifyPackageSources($source, 'ocn_theme_ai_simple', $theme, true);
    rejectChange('unverified theme EOL', fn() => verifyPackageSources($source, 'ocn_theme_ai_simple', $theme));
    $theme['language.php'] .= 'changed';
    rejectChange('published theme code', fn() => verifyPackageSources($source, 'ocn_theme_ai_simple', $theme, true));
    echo "PASS published theme line endings\n";
    rejectChange('unchanged version with stale code', fn() => verifyPackageSources($source, 'ocn_language_russian', ['language.php'=>'stale'] + $files));
    rejectChange('missing file', fn() => verifyPackageSources($source, 'ocn_language_russian', ['install.json'=>$meta]));
    rejectChange('extra file', fn() => verifyPackageSources($source, 'ocn_language_russian', ['other.php'=>'extra'] + $files));
    rejectChange('missing Kit', fn() => verifyEmbeddedKit($source));
    verifyEmbeddedKit(dirname(__DIR__, 2) . '/language/ocn_language_russian.ocmod');
    echo "PASS embedded Kit\n";
    fixtureZip("$dir/pkg.zip", $files);
    verifyInstalledFiles("$dir/upload", 'ocn_language_russian', "$dir/pkg.zip");
    file_put_contents("$source/language.php", 'changed');
    rejectChange('divergent preinstallation', fn() => verifyInstalledFiles("$dir/upload", 'ocn_language_russian', "$dir/pkg.zip"));
    file_put_contents("$source/language.php", $files['language.php']);
    verifyReArchive($source, "$dir/pkg.zip");
    echo "PASS final ZIP\n";
    fixtureZip("$dir/wrong.zip", ['language.php'=>strtoupper($files['language.php'])] + $files);
    rejectChange('same length ZIP entry', fn() => verifyReArchive($source, "$dir/wrong.zip"));
    fixtureZip("$dir/extra.zip", ['extra.php'=>'extra'] + $files);
    rejectChange('extra ZIP entry', fn() => verifyReArchive($source, "$dir/extra.zip"));
    fixtureZip("$dir/missing.zip", ['install.json'=>$meta]);
    rejectChange('missing ZIP entry', fn() => verifyReArchive($source, "$dir/missing.zip"));
    file_put_contents("$dir/truncated.zip", substr(file_get_contents("$dir/pkg.zip"), 0, -8));
    rejectChange('truncated ZIP', fn() => verifyReArchive($source, "$dir/truncated.zip"));
    $manifest = ['format'=>1, 'version'=>'4.1.0.4.RE2', 'packages'=>['ocn_admin'=>'1'], 'files'=>['extension/ocn_admin/test.php'=>'a','index.php'=>'b']];
    $full = $manifest;
    $full['packages']['ocn_updater'] = '2';
    $full['files']['extension/ocn_updater/system/library/patch.php'] = 'c';
    if (json_decode(updaterIntegrity(json_encode($full)), true) !== $manifest) throw new LogicException('Recursive patch');
    echo "PASS bridge manifest excludes unrelated packages\n";
} finally {
    foreach (['LICENSE', 'LICENSE.ru.txt'] as $license) {
        $path = dirname($source) . "/$license";
        if (is_file($path)) unlink($path);
    }
    foreach (array_keys($files) as $name) unlink("$source/$name");
    foreach (glob("$dir/*.zip") as $zip) unlink($zip);
    foreach ([$source, dirname($source), "$dir/upload", $dir] as $path) rmdir($path);
}
