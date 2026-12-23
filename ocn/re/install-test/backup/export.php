<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || !\OcnBackup\Writers::active('/var/lib/ocn/vault')) exit(2);
umask(0077);
require '/var/www/html/config.php';
if (HTTP_SERVER !== 'http://localhost:4360/') exit(2);
require DIR_EXTENSION . 'ocn_backup/system/library/runtime.php';
$key = base64_decode(trim(fgets(STDIN)), true);
if (strlen($key) !== 32) exit(3);
$engine = \OcnBackup\Runtime::open(rtrim(DIR_OPENCART, '/'), DB_HOSTNAME, (int)DB_PORT, DB_USERNAME, DB_PASSWORD, DB_DATABASE, DB_PREFIX);
foreach ($engine->status()['copies'] as $copy) {
    if ($copy['profile'] !== 'full' || $copy['consistency'] !== 'frozen' || $copy['parent']) continue;
    $path = '/tmp/re2-' . bin2hex(random_bytes(12)) . '.ocnbk';
    $engine->cloudArchive($copy['id'], $copy['sha256'], $path, $key, false);
    echo json_encode(['path'=>$path, 'id'=>$copy['id'], 'sha256'=>$copy['sha256'], 'archive'=>hash_file('sha256', $path)], JSON_THROW_ON_ERROR);
    exit;
}
throw new RuntimeException('No independent full backup');
