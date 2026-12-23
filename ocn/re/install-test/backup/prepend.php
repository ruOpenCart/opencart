<?php
declare(strict_types=1);

$previousMask = umask(0077);
putenv('OCN_BACKUP_DIR=/var/lib/ocn/vault');
require '/opt/ocn-guard.php';
umask($previousMask);
unset($previousMask);
putenv('OCN_WRITERS_GUARDED=1');
if (PHP_SAPI === 'cli' && is_dir('/var/lib/ocn-cloud/private/oauth')) {
    putenv('OCN_CLOUD_AUTH_DIR=/var/lib/ocn-cloud/private/oauth');
}
// Only the CLI worker gets the private volume. Web can read queue receipts.
if (glob('/var/lib/ocn/vault/.cloud-live-*.json')) {
    putenv('OCN_CLOUD_MODE=live');
}
