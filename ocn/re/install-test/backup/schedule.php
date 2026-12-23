<?php
declare(strict_types=1);

// Run only OCN Backup on the development shop. Other cron jobs may send real mail.
if (PHP_SAPI !== 'cli' || !\OcnBackup\Writers::active('/var/lib/ocn/vault')) exit(2);
umask(0077);
require '/var/www/html/config.php';
require DIR_EXTENSION . 'ocn_backup/system/library/schedule.php';
if (HTTP_SERVER !== 'http://localhost:4360/' || DB_HOSTNAME !== 'db') exit(2);
define('VERSION', '4.1.0.4');
$db = new mysqli(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, (int)DB_PORT);
if (!$db->query("SELECT 1 FROM " . DB_PREFIX . "cron WHERE code='ocn_backup' AND status=1 AND action='extension/ocn_backup/cron/backup'")->num_rows) {
    exit;
}
$db->close();
$engine = \OcnBackup\Runtime::open(rtrim(DIR_OPENCART, '/'), DB_HOSTNAME, (int)DB_PORT, DB_USERNAME, DB_PASSWORD, DB_DATABASE, DB_PREFIX);
$schedule = new \OcnBackup\Schedule($engine, static function (string $code, int $count): void {
    error_log("OCN Backup schedule: $code ($count)");
});
$state = $schedule->tick();
echo json_encode(array_intersect_key($state, array_flip(['enabled','next','last','removed','kept'])), JSON_THROW_ON_ERROR), PHP_EOL;
