<?php
declare(strict_types=1);

// Only inside an isolated trial project with a read-only copy of the local demo vault.
use OcnBackup\{Engine,Files,Rehearsal};
require '/input/ocn_backup/system/library/runtime.php';
require '/input/ocn_backup/system/library/rehearsal.php';
ini_set('zend.exception_ignore_args', '1');
function expectTrial(bool $ok, string $step): void {
    if (!$ok) throw new RuntimeException($step);
}
umask(0077);
$target = '/var/www/trial';
$vault = '/var/www/vault';
expectTrial(PHP_SAPI === 'cli' && __DIR__ === '/input' && getenv('OCN_RESTORE_DIR') === $target
    && !is_writable('/source/vault') && count(scandir($vault)) === 2, 'isolated runtime');
$cloud = is_file('/source/archive.ocnbk');
if ($cloud) {
    $job = json_decode(fgets(STDIN), true, 16, JSON_THROW_ON_ERROR);
    expectTrial(hash_equals($job['archive'], hash_file('sha256', '/source/archive.ocnbk')), 'download digest');
} else {
    $job = json_decode(file_get_contents('/source/vault/job.json'), true, 512, JSON_THROW_ON_ERROR);
}
$id = $job['id'];
expectTrial(preg_match('/^[a-f0-9]{32}$/D', $id) && ($cloud || ($job['source'] ?? '') === 'api' || ($job['state'] === 'done' && $job['profile'] === 'full'
    && $job['core'] === '4.1.0.4' && $job['consistency'] === 'frozen')), 'expected completed full copy');
if (!$cloud) {
    exec("cp -R /source/vault/$id $vault/", $output, $status);
    expectTrial(!$status, 'copy snapshot');
}
$pass = getenv('TRIAL_SECRET');
$db = new mysqli('db', 'rehearsal', $pass, 'trial');
$db->set_charset('utf8mb4');
$db->query("SET SESSION time_zone='+00:00', sql_mode='STRICT_ALL_TABLES,NO_AUTO_VALUE_ON_ZERO'");
expectTrial(!$db->query('SHOW TABLES')->num_rows, 'empty trial');
$version = json_decode(file_get_contents('/input/ocn_backup/install.json'), true)['version'];
$engine = new Engine($db, $vault, $version, 'oc_', [getcwd(), getcwd().'/storage', getcwd().'/admin']);
if ($cloud) {
    $engine->cloudArchive($id, $job['sha256'], '/source/archive.ocnbk', base64_decode($job['key'], true), true);
    unset($job['key']);
    echo "Cloud archive verified and imported\n";
}
$engine->restore($id, $job['sha256']);
$meta = json_decode(file_get_contents("$vault/$id/manifest.json"), true);
expectTrial($meta['profile'] === 'full' && $meta['opencart'] === '4.1.0.4' && $meta['consistency'] === 'frozen', 'full snapshot manifest');
$count = 0;
foreach (Files::entries("$vault/$id", $meta['files']) as $path => $entry) {
    expectTrial(hash_file('sha256', "$target/$path") === $entry['sha256'], 'file hash');
    $count++;
}
foreach ($meta['tables'] as $name => $table) {
    expectTrial((int)$db->query("SELECT COUNT(*) FROM `$name`")->fetch_row()[0] === $table['rows'], 'row count');
}
$ascii = $db->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=database() AND character_set_name='ascii'")->fetch_row()[0];
echo "Restored $count files, ", count($meta['tables']), " tables, $ascii ASCII columns\n";
$config = ['host'=>'db', 'port'=>3306, 'user'=>'rehearsal', 'password'=>$pass, 'prefix'=>'oc_', 'database'=>'trial', 'url'=>'http://127.0.0.1:8020/'];
Rehearsal::configure($target, $config);
Rehearsal::smoke($target, $config);
echo "Smoke OK\n";
