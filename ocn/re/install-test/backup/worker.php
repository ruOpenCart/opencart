<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || !\OcnBackup\Writers::active('/var/lib/ocn/vault')) exit(2);
require '/var/www/html/config.php';
foreach ([
    'WEBROOT' => rtrim(DIR_OPENCART, '/'),
    'STORAGE' => rtrim(DIR_STORAGE, '/'),
    'ADMIN' => '/var/www/html/admin',
    'CORE_VERSION' => '4.1.0.4',
    'DB_HOST' => DB_HOSTNAME,
    'DB_PORT' => DB_PORT,
    'DB_USER' => DB_USERNAME,
    'DB_PASSWORD' => DB_PASSWORD,
    'DB_DATABASE' => DB_DATABASE,
    'PREFIX' => DB_PREFIX
] as $key => $value) {
    putenv('OCN_' . $key . '=' . $value);
}
$argv = [DIR_EXTENSION . 'ocn_backup/system/update.php', 'worker'];
require $argv[0];
