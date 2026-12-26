<?php
declare(strict_types=1);

// Always use the reviewed generator, never execute PHP from an archive being verified.
require_once __DIR__ . '/../admin/ocn_admin.ocmod/system/library/integrity.php';

function writeIntegrityManifest(string $upload, string $version): void {
    $path = $upload . '/' . \OcnAdmin\Integrity::FILE;
    $json = \OcnAdmin\Integrity::manifest($upload, $version);
    if (is_link($path) || file_put_contents($path, $json) !== strlen($json)) {
        throw new RuntimeException('Cannot write RE integrity manifest');
    }
}

function verifyIntegrityManifest(string $upload, string $version): bool {
    $path = $upload . '/' . \OcnAdmin\Integrity::FILE;
    try {
        return !is_link($upload) && !is_link($upload . '/system') && !is_link($path) && is_file($path)
            && filesize($path) <= 4194304 && file_get_contents($path) === \OcnAdmin\Integrity::manifest($upload, $version);
    } catch (Throwable) {
        return false;
    }
}
