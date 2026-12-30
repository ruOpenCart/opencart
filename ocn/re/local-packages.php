<?php
declare(strict_types=1);

use OcnUpdater\Github;
use OcnUpdater\Package;
use OcnUpdater\Schema;

if (PHP_SAPI !== 'cli') exit(1);

require_once __DIR__ . '/check.php';
require_once __DIR__ . '/../updater/ocn_updater.ocmod/system/library/github.php';
require_once __DIR__ . '/../updater/ocn_updater.ocmod/system/library/package.php';
require_once __DIR__ . '/../updater/ocn_updater.ocmod/system/library/schema.php';

/** Check local artifacts separately. Never substitute these for a release download. */
function localPackages(array $config, bool $prepareUpdater = false): array {
    if (!defined('DB_PREFIX')) define('DB_PREFIX', 'oc_');
    $root = dirname(__DIR__, 2);
    $expected = array_diff((new Github())->codes(), ['re']);
    // Backup uses its own Kit updater, including a running-job guard.
    $expected[] = 'ocn_backup';
    $stable = array_filter($config['packages'], static fn(array $package): bool => empty($package['prerelease']));
    $codes = array_column($stable, 'code');
    if (count($expected) !== count($codes) || array_diff($expected, $codes)) fail('Список пакетов RE не совпадает с каталогом OCN Updater');
    if ($prepareUpdater) {
        $config['packages'] = array_values(array_filter($config['packages'], static fn(array $p): bool => $p['code'] === 'ocn_admin'));
    }
    foreach ($config['packages'] as &$package) {
        // Explicitly selected betas are pinned to their verified public archive.
        if (!empty($package['prerelease'])) continue;
        $code = $package['code'];
        $dir = match ($code) {
            'ocn_language_russian'=>'language', 'ocn_theme_ai_simple'=>'theme', default=>substr($code, 4)
        };
        $source = 'ocn/' . $dir;
        $path = "$root/$source/$code.ocmod/install.json";
        $zip = $code === 'ocn_backup' ? "$source/$code.ocmod.zip" : "$source/dist/$code.ocmod.zip";
        $meta = json_decode(file_get_contents($path), true, 32, JSON_THROW_ON_ERROR);
        $version = $meta['version'];
        $publishedTheme = $code === 'ocn_theme_ai_simple' && isset($package['url']) && $version === $package['version'];
        if ($publishedTheme) {
            $zip = "ocn/re/build/packages/$code.ocmod.zip";
            if (function_exists('downloadPackage')) downloadPackage($package, dirname("$root/$zip"));
            if (!is_file("$root/$zip") || hash_file('sha256', "$root/$zip") !== $package['sha256']) {
                fail("Поместите проверенный ZIP {$package['url']} в $zip");
            }
        }
        try {
            $archive = new Package("$root/$zip", $code, $version);
            if ($archive->meta != $meta) throw new RuntimeException('install.json differs from source');
            verifyEmbeddedKit(dirname($path));
            $files = $archive->files;
            if ($archive->xml !== '') $files['ocmod/ocn_theme_ai_simple.ocmod.xml'] = $archive->xml;
            verifyPackageSources(dirname($path), $code, $files, $publishedTheme);
            $schema = $meta['ocn_schema'] ?? [];
            $from = $schema['from'] ?? null;
            if ($code === 'ocn_updater') {
                if ($schema !== ['format'=>1,'from'=>[],'tables'=>[]]) throw new RuntimeException('self-update must stay disabled');
            } else {
                if (!$from || !is_array($from) || count($from) !== count(array_unique($from))) throw new RuntimeException('from');
                foreach ($from as $old) {
                    if ($code === 'ocn_language_russian') {
                        $pattern = '/^(\d+\.\d+\.\d+\.\d+)\.RE([1-9]\d*)$/D';
                        $valid = preg_match($pattern, $old, $a) && preg_match($pattern, $version, $b) && $a[1] === $b[1] && $a[2] < $b[2];
                    } else {
                        $valid = preg_match('/^\d+\.\d+\.\d+(?:-(?:alpha|beta|rc)\.[1-9]\d*)?$/D', $old) && version_compare($old, $version, '<');
                    }
                    if (!$valid) throw new RuntimeException('invalid source version');
                    Schema::rules($code, $old, $meta);
                }
            }
        } catch (Throwable $error) {
            fail("$code $version — " . $error->getMessage() . " ($zip)");
        }
        fwrite(STDOUT, "$code " . (implode(', ', $from) ?: 'manual') . " -> $version OK\n");
        unset($package['url'], $package['tree'], $package['sha256']);
        $package['source'] = $source;
        $package['zip'] = $zip;
        $package['version'] = $version;
        $package['local_hash'] = hash_file('sha256', "$root/$zip");
    }
    return $config;
}

if (realpath($argv[0]) === __FILE__) {
    localPackages(readReleaseConfig(__DIR__ . '/release.json'));
}
