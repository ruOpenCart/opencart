<?php
declare(strict_types=1);

/** Keep --check in the Kit repository the single source of truth for namespace substitution. */
function verifyEmbeddedKit(string $source): void {
    $cmd = [PHP_BINARY, __DIR__ . '/../kit/embed.php', $source, '--check'];
    $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
    if (!is_resource($proc)) throw new RuntimeException('Не удалось запустить проверку OCN Kit');
    $result = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    if (proc_close($proc) !== 0) throw new RuntimeException('OCN Kit: ' . trim($result));
}

/** Check both directions. Metadata equality alone cannot detect a stale stand-alone ZIP. */
function verifyPackageSources(string $source, string $code, array $files, bool $publishedTheme = false): void {
    $expected = [];
    $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS));
    foreach ($items as $item) {
        $path = $item->getPathname();
        $name = str_replace('\\', '/', substr($path, strlen($source) + 1));
        if ($item->isLink() || !$item->isFile()) throw new RuntimeException("Недопустимый файл: $name");
        if ($code === 'ocn_theme_ai_simple' && (in_array($name, ['hot', 'dev.json'], true) || str_ends_with($name, '.map'))) continue;
        $expected[$name] = $path;
    }
    if ($code !== 'ocn_language_russian' && $code !== 'ocn_backup') {
        foreach (['LICENSE', 'LICENSE.ru.txt'] as $license) {
            $expected["system/library/licenses/$license"] = dirname($source) . "/$license";
        }
    }
    if ($code === 'ocn_updater') {
        // Exact contents depend on the committed core and the staged Admin ZIP (checked later).
        if (isset($files['system/library/patch6.php'])) unset($files['system/library/patch6.php']);
        foreach (['system/library/re_index.php', 'system/library/patch.php', 'system/library/patch3.php', 'system/library/patch4.php','system/library/patch5.php'] as $name) {
            if (empty($files[$name])) throw new RuntimeException("Нет файла перехода: $name");
            unset($files[$name]);
        }
    }
    foreach ($expected as $name => $path) {
        if (!isset($files[$name])) throw new RuntimeException("Нет в ZIP: $name");
        $src = file_get_contents($path);
        if ($src === false) throw new RuntimeException("Не удалось прочитать: $name");
        $actual = $files[$name];
        // The theme and language builders reformat install.json. Updater writes LF.
        if ($name === 'install.json') {
            $src = json_decode($src, true, 32, JSON_THROW_ON_ERROR);
            $actual = json_decode($actual, true, 32, JSON_THROW_ON_ERROR);
        } elseif ($publishedTheme && $code === 'ocn_theme_ai_simple' && preg_match('/\.(php|twig|css|xml)$/D', $name)) {
            // The pinned GitHub archive and a Windows checkout may differ in line endings.
            $src = str_replace("\r\n", "\n", $src);
            $actual = str_replace("\r\n", "\n", $actual);
        } elseif ($code === 'ocn_updater' && !str_starts_with($name, 'system/library/licenses/')) {
            $src = str_replace("\r\n", "\n", $src);
        }
        if ($src !== $actual) throw new RuntimeException("ZIP отличается от исходников: $name");
        unset($files[$name]);
    }
    if ($files) throw new RuntimeException('Лишний файл в ZIP: ' . array_key_first($files));
}

/** A full install knows more package versions than an RE1 -> RE2 update. */
function updaterIntegrity(string $json): string {
    $manifest = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
    foreach ($manifest['packages'] as $code => $version) {
        if ($code !== 'ocn_admin') unset($manifest['packages'][$code]);
    }
    foreach ($manifest['files'] as $file => $hash) {
        if (str_starts_with($file, 'extension/ocn_') && !str_starts_with($file, 'extension/ocn_admin/')) {
            unset($manifest['files'][$file]);
        }
    }
    return json_encode($manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
}

/** Reconstruct the reviewed patch as data. Never include PHP from an archive. */
function verifyUpdaterBridge(string $upload, string $version): void {
    if ($version === '4.1.0.4.RE6') {
        require_once __DIR__.'/../updater/re6.php';
        $base = __DIR__.'/dist/opencart-4.1.0.4.RE5.zip';
        $patch = Re6Bridge::generate($base, $upload);
        $expected = Re6Bridge::previousFiles($base);
        $expected['system/library/patch6.php'] = "<?php\nreturn ".var_export($patch, true).";\n";
        foreach ($expected as $path => $bytes) {
            $file = "$upload/extension/ocn_updater/$path";
            if (!is_file($file) || file_get_contents($file) !== $bytes) {
                throw new RuntimeException("RE6 Updater mismatch: $path");
            }
        }
        return;
    }
    if ($version === '4.1.0.4.RE5') {
        require_once __DIR__.'/../updater/re5.php';
        $base = __DIR__.'/dist/opencart-4.1.0.4.RE4.zip';
        $patch = Re5Bridge::generate($base, $upload);
        $expected = Re5Bridge::previousFiles($base);
        $expected['system/library/patch5.php'] = "<?php\nreturn ".var_export($patch, true).";\n";
        foreach ($expected as $path => $bytes) {
            $file = "$upload/extension/ocn_updater/$path";
            if (!is_file($file) || file_get_contents($file) !== $bytes) {
                throw new RuntimeException("RE5 Updater mismatch: $path");
            }
        }
        return;
    }
    if ($version === '4.1.0.4.RE4') {
        require_once __DIR__.'/../updater/re4.php';
        $base = __DIR__.'/dist/opencart-4.1.0.4.RE3.zip';
        $patch = Re4Bridge::generate($base, $upload);
        $expected = Re4Bridge::previousFiles($base);
        $expected['system/library/patch4.php'] = "<?php\nreturn ".var_export($patch, true).";\n";
        foreach ($expected as $path => $bytes) {
            $file = "$upload/extension/ocn_updater/$path";
            if (!is_file($file) || file_get_contents($file) !== $bytes) {
                throw new RuntimeException("RE4 Updater mismatch: $path");
            }
        }
        return;
    }
    if ($version === '4.1.0.4.RE3') {
        require_once __DIR__.'/../updater/re3.php';
        $library = "$upload/extension/ocn_updater/system/library";
        $manifest = json_decode(file_get_contents("$upload/system/ocn-integrity.json"), true, 16, JSON_THROW_ON_ERROR);
        $fresh = ($manifest['packages']['ocn_admin'] ?? null) === '1.2.0';
        $patch = Re3Bridge::generate(__DIR__.'/dist/opencart-4.1.0.4.RE2.zip', $upload, $fresh);
        if (!is_file("$library/patch3.php") || file_get_contents("$library/patch3.php") !== "<?php\nreturn ".var_export($patch,true).";\n"
            || hash_file('sha256', "$library/patch.php") !== Re3Bridge::LEGACY
            || file_get_contents("$library/re_index.php") !== file_get_contents("$upload/system/library/re_index.php")) {
            throw new RuntimeException('RE3 requires the matching Updater with RE1 and RE2 recovery');
        }
        return;
    }
    if ($version !== '4.1.0.4.RE2') throw new RuntimeException("Unknown transition to $version");
    $baseline = __DIR__ . '/dist/opencart-4.1.0.4.RE1.zip';
    if (!is_file($baseline) || hash_file('sha256', $baseline) !== '7eff40765a1a3a764a9a9fb0a8d4402f7fda778d5a847164c0f035cc1c9ff5fb') {
        throw new RuntimeException('Для проверки перехода нужен исходный ZIP RE1 в ocn/re/dist');
    }
    $previous = new PharData($baseline);
    $paths = require __DIR__ . '/../updater/paths.php';
    $patch = [];
    foreach ($paths as $name) {
        $before = isset($previous["upload/$name"]) ? $previous["upload/$name"]->getContent() : null;
        $after = file_get_contents("$upload/$name");
        if ($after === false) throw new RuntimeException("Нет целевого файла: $name");
        if ($name === 'system/ocn-integrity.json') $after = updaterIntegrity($after);
        $patch[$name] = ['from' => $before === null ? null : hash('sha256', $before),
            'to' => hash('sha256', $after), 'data' => base64_encode($after)];
    }
    $library = "$upload/extension/ocn_updater/system/library";
    if (file_get_contents("$library/patch.php") !== "<?php\nreturn " . var_export($patch, true) . ";\n"
        || file_get_contents("$library/re_index.php") !== file_get_contents("$upload/system/library/re_index.php")) {
        throw new RuntimeException('ZIP Updater устарел. Повторите --prepare-updater и пересоберите пакет.');
    }
}

/** The preinstalled files must be the same bytes that a later reinstall would use. */
function verifyInstalledFiles(string $upload, string $code, string $zip, ?string $source = null): void {
    $entries = new RecursiveIteratorIterator(new PharData($zip));
    $files = [];
    $extension = "$upload/extension/$code";
    $expected = [];
    foreach ($entries as $file) {
        $name = str_replace('\\', '/', $entries->getSubPathName());
        $data = $file->getContent();
        if ($source !== null) $files[$name] = $data;
        if (str_starts_with($name, 'ocmod/')) continue;
        $external = str_starts_with($name, 'image/') || str_starts_with($name, 'system/storage/');
        $path = ($external ? $upload : $extension) . '/' . $name;
        if (!is_file($path) || is_link($path) || file_get_contents($path) !== $data) {
            throw new RuntimeException("Предустановленный файл отличается от ZIP: $name");
        }
        if (!$external) $expected[$name] = true;
    }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($extension, FilesystemIterator::SKIP_DOTS)) as $item) {
        $name = str_replace('\\', '/', substr($item->getPathname(), strlen($extension) + 1));
        if (!isset($expected[$name])) throw new RuntimeException("Лишний файл в предустановке: $name");
    }
    if ($source !== null) {
        verifyEmbeddedKit($source);
        verifyPackageSources($source, $code, $files);
    }
}

/** Check every entry in the final ZIP against staging, without extracting or executing it. */
function verifyReArchive(string $staging, string $archive): void {
    if (!is_file($archive) || is_link($archive)) throw new RuntimeException("Нет итогового ZIP: $archive");
    $expected = [];
    $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($staging, FilesystemIterator::SKIP_DOTS));
    foreach ($items as $item) {
        $name = str_replace('\\', '/', substr($item->getPathname(), strlen($staging) + 1));
        if (!$item->isFile() || $item->isLink()) throw new RuntimeException("Недопустимый файл: $name");
        $expected[$name] = $item->getPathname();
    }

    // The RE writer emits classic ZIP with no archive comment or explicit directory entries.
    $end = file_get_contents($archive, false, null, -22);
    if (strlen($end) !== 22 || substr($end, 0, 4) !== "PK\x05\x06"
        || unpack('v', substr($end, 10, 2))[1] !== count($expected)) {
        throw new RuntimeException('Некорректный ZIP или неверное количество файлов');
    }

    if (class_exists(ZipArchive::class)) {
        $zip = new ZipArchive();
        if ($zip->open($archive, ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true) {
            throw new RuntimeException('Нарушена структура итогового ZIP');
        }
        try {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                $name = $stat['name'];
                if (!isset($expected[$name])) throw new RuntimeException("Лишняя или повторная запись в ZIP: $name");
                $path = $expected[$name];
                if (!$zip->getExternalAttributesIndex($i, $os, $attributes)
                    || (($attributes >> 16) & 0170000) === 0120000 || $stat['size'] !== filesize($path)
                    || ($data = $zip->getFromIndex($i)) === false || crc32($data) !== $stat['crc']
                    || hash('sha256', $data) !== hash_file('sha256', $path)) {
                    throw new RuntimeException("Итоговый ZIP отличается от проверенной сборки: $name");
                }
                unset($expected[$name], $data);
            }
        } finally {
            $zip->close();
        }
    } else {
        // Regular RE builds without --local-ocn also support PHP CLI with Phar alone.
        $entries = new RecursiveIteratorIterator(new PharData($archive));
        foreach ($entries as $file) {
            $name = str_replace('\\', '/', $entries->getSubPathName());
            if (!isset($expected[$name]) || $file->getSize() !== filesize($expected[$name])
                || hash('sha256', $file->getContent()) !== hash_file('sha256', $expected[$name])) {
                throw new RuntimeException("Итоговый ZIP отличается от проверенной сборки: $name");
            }
            unset($expected[$name]);
        }
    }
    if ($expected) throw new RuntimeException('Пропущен файл в ZIP: ' . array_key_first($expected));
}

/** The prepared ZIP and sidecar are in the same directory as their destinations. */
function replaceReArchive(string $temporary, string $zipPath): string {
	$digest = hash_file('sha256', $temporary);
	$checksum = $zipPath . '.sha256';
	$line = $digest . '  ' . basename($zipPath) . "\n";

	if (!$digest || file_put_contents($temporary . '.sha256', $line) !== strlen($line)) {
		throw new RuntimeException('Не удалось подготовить SHA-256 архива');
	}

	if (!rename($temporary, $zipPath)) {
		throw new RuntimeException('Не удалось заменить ' . $zipPath);
	}

	if (!rename($temporary . '.sha256', $checksum)) {
		if (is_file($checksum)) unlink($checksum);
		throw new RuntimeException('Не удалось заменить ' . $checksum);
	}

	return $digest;
}
