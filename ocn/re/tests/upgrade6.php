<?php
declare(strict_types=1);

use OcnAdmin\Integrity;

if (PHP_SAPI !== 'cli' || getenv('RE_UPGRADE_TEST') !== '1') exit(2);
require 'config.php';
if (HTTP_SERVER !== 'http://localhost:4394/' || DB_PREFIX !== 'oc_') exit(2);
require 'extension/ocn_admin/system/library/integrity.php';
$db = new mysqli(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, (int)DB_PORT);
$registered = array_column($db->query('SELECT code, version FROM oc_extension_install')->fetch_all(MYSQLI_ASSOC), 'version', 'code');
$scan = static function (string $state) use ($registered): array {
    clearstatcache();
    $result = Integrity::scan(getcwd(), getcwd() . '/admin/', $registered);
    echo "Integrity {$result['status']}, checked {$result['checked']}, skipped " . count($result['skipped']) . PHP_EOL;
    if ($state !== $result['status'] || !$result['checked'] || in_array('ocn_admin', $result['skipped'], true)) {
        echo json_encode(array_slice($result['items'], 0, 7), JSON_THROW_ON_ERROR), PHP_EOL;
        exit(1);
    }
    return $result;
};
$scan('ok');
$file = 'catalog/controller/common/home.php';
$missing = 'admin/controller/common/dashboard.php';
$temp = 'catalog/controller/common/re6-' . bin2hex(random_bytes(8)) . '.php';
$original = file_get_contents($file);
if ($original === false || !is_file($missing) || file_exists($temp) || file_exists($missing . '.qa6')) exit(2);
try {
    file_put_contents($file, "\n", FILE_APPEND);
    rename($missing, $missing . '.qa6');
    file_put_contents($temp, "<?php\n");
    $changes = $scan('changes');
    $paths = array_column($changes['items'], 'state', 'path');
    if (count($paths) !== 3 || $paths[$file] !== 'modified' || $paths[$missing] !== 'missing' || $paths[$temp] !== 'extra') {
        throw new RuntimeException('Unexpected differences');
    }
} finally {
    file_put_contents($file, $original);
    if (file_exists($missing . '.qa6')) rename($missing . '.qa6', $missing);
    if (file_exists($temp)) unlink($temp);
}
$scan('ok');
