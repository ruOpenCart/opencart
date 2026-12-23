<?php
declare(strict_types=1);

$previousMask = umask(0077);
putenv('OCN_BACKUP_DIR=/var/lib/ocn/vault');
require '/opt/ocn-guard.php';
umask($previousMask);
unset($previousMask);
putenv('OCN_WRITERS_GUARDED=1');
if (is_file('/var/lib/ocn/vault/.cloud-live-yandex.json')) {
    putenv('OCN_CLOUD_MODE=live');
}
