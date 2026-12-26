<?php
declare(strict_types=1);

use OcnAdmin\Integrity;

if (PHP_SAPI !== 'cli') exit(1);
require_once __DIR__ . '/../integrity.php';

function expectIntegrity(bool $condition, string $label): void {
    if (!$condition) throw new LogicException($label);
}

function removeIntegrityFixture(string $root): void {
    foreach (new FilesystemIterator($root, FilesystemIterator::SKIP_DOTS) as $item) {
        $path = $item->getPathname();
        if (!$item->isLink() && $item->isDir()) removeIntegrityFixture($path);
        elseif (!unlink($path)) throw new RuntimeException('Fixture cleanup failed');
    }
    rmdir($root);
}

$root = sys_get_temp_dir() . '/ocn-integrity-' . bin2hex(random_bytes(12));
$version = '4.1.0.4.RE2';
if (!mkdir($root, 0700)) throw new RuntimeException('No test directory');
try {
    foreach (['index.php','cron.php','admin/index.php','system/startup.php','system/library/cache/file.php',
        'catalog/view/a.twig','catalog/js/a.js','extension/opencart/catalog/controller/a.php',
        'extension/ocn_one/catalog/controller/a.php','extension/ocn_two/catalog/controller/a.php',
        'config.php','admin/config.php','system/storage/logs/private.php','image/photo.js','install/index.php'] as $path) {
        $file = "$root/$path";
        if (!is_dir(dirname($file))) mkdir(dirname($file), 0700, true);
        file_put_contents($file, 'fixture');
    }
    foreach (['ocn_one','ocn_two'] as $code) {
        file_put_contents("$root/extension/$code/install.json", json_encode(['code'=>$code,'version'=>'1.0.0']));
    }

    $scan = static fn(?array $db = null) => Integrity::scan($root, "$root/manager/", $db);
    expectIntegrity($scan()['status'] === 'unavailable', 'No baseline');
    writeIntegrityManifest($root, $version);
    $manifest = "$root/" . Integrity::FILE;
    $original = file_get_contents($manifest);
    expectIntegrity(verifyIntegrityManifest($root, $version), 'Reproducible manifest');
    expectIntegrity(!verifyIntegrityManifest($root, '4.1.0.4.RE3'), 'Different release');
    rename("$root/admin", "$root/manager");
    file_put_contents("$root/manager/config.php", 'private');
    file_put_contents("$root/config.php", 'private');
    $report = $scan();
    expectIntegrity($report['status'] === 'ok' && $report['checked'] === 10, 'Renamed admin, private and runtime paths');
    removeIntegrityFixture("$root/extension/ocn_two");
    expectIntegrity($scan()['status'] === 'ok', 'Omitted package');
    expectIntegrity($scan(['ocn_two'=>'1.0.0'])['counts']['missing'] === 1, 'Deleted registered package');
    file_put_contents("$root/extension/ocn_one/install.json", '{"code":"ocn_one","version":"1.1.0"}');
    $report = $scan(['ocn_one'=>'1.1.0']);
    expectIntegrity($report['status'] === 'ok' && $report['skipped'] === ['ocn_one'], 'Different installed version');
    expectIntegrity($scan(['ocn_one'=>'1.0.0'])['counts']['modified'] === 1, 'Inconsistent version');
    file_put_contents("$root/manager/index.php", 'changed');
    unlink("$root/catalog/view/a.twig");
    file_put_contents("$root/catalog/js/extra.js", 'added');
    $report = $scan();
    expectIntegrity($report['status'] === 'changes' && $report['counts'] === [
        'modified'=>1,'missing'=>1,'extra'=>1,'unreadable'=>0
    ] && in_array('admin/index.php', array_column($report['items'], 'path'), true), 'Classify changes');
    if (DIRECTORY_SEPARATOR === '/') {
        symlink("$root/config.php", "$root/catalog/unsafe.php");
        symlink("$root", "$root/system/recursive");
        $report = $scan();
        expectIntegrity($report['status'] === 'incomplete' && $report['counts']['unreadable'] === 2, 'No symlink traversal');
        unlink("$root/system/recursive");
        unlink("$root/catalog/unsafe.php");
    }
    for ($i = 0; $i < 110; ++$i) file_put_contents("$root/catalog/js/extra-$i.js", 'added');
    $report = $scan();
    expectIntegrity($report['truncated'] && count($report['items']) === 100 && $report['counts']['extra'] === 111, 'Bounded result');
    expectIntegrity(file_get_contents($manifest) === $original, 'Read-only checker');
    expectIntegrity(!verifyIntegrityManifest($root, $version), 'Modified release rejected');
    file_put_contents($manifest, 'invalid');
    expectIntegrity($scan()['status'] === 'unavailable', 'Corrupt baseline');
    echo "PASS integrity reference, private paths, admin rename, packages, changes and result limit\n";
} finally {
    removeIntegrityFixture($root);
}
