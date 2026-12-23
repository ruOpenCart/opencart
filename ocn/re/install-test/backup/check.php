<?php
declare(strict_types=1);

$vault = '/var/lib/ocn/vault';
exit(\OcnBackup\Writers::active($vault) && is_writable($vault) && !is_writable('/opt/ocn-guard.php') ? 0 : 1);
