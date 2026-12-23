<?php
declare(strict_types=1);

use OcnBackup\Runtime;
use OcnBackup\Schedule;

// Run via rotation7.py. No published ports, external network, persistent database or vault.
const VAULT = '/var/www/vault';
const TRIAL = '/var/www/autotrial';
const BACKUP = 'extension/ocn_backup/module/backup';

if (PHP_SAPI !== 'cli' || getcwd() !== '/var/www/html' || __DIR__ !== '/input'
	|| getenv('OCN_PROBE_DIR') !== TRIAL || !\OcnBackup\Writers::active(VAULT)) exit(2);
ini_set('zend.exception_ignore_args', '1');
require 'config.php';
require DIR_EXTENSION . 'ocn_backup/system/library/schedule.php';

function check(bool $ok, string $message): void {
	if (!$ok) throw new LogicException($message);
}

function enableSchedule(mysqli $db, bool $enabled): void {
	$curl = curl_init();
	$token = '';
	$request = static function (string $route, array $fields = []) use ($curl, &$token): string {
		$url = 'http://localhost/admin/index.php?route=' . $route . '&user_token=' . $token;
		curl_reset($curl);
		curl_setopt_array($curl, [CURLOPT_URL => $url, CURLOPT_COOKIEFILE => '', CURLOPT_PROXY => '',
			CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_USERAGENT => 'Rotation QA']);
		if ($fields) curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($fields));
		$html = curl_exec($curl);
		// RE2 installs queued packages on the first dashboard request and refreshes permissions.
		if ($route === 'common/dashboard' && curl_getinfo($curl, CURLINFO_RESPONSE_CODE) === 302) {
			$html = curl_exec($curl);
		}
		check(is_string($html) && curl_getinfo($curl, CURLINFO_RESPONSE_CODE) === 200, 'Admin request failed');
		return $html;
	};
	check(preg_match('/login_token=([A-Za-z0-9]+)/', $request('common/login'), $match) === 1, 'Login');
	$login = $request('common/login.login&login_token=' . $match[1], ['username' => 'admin', 'password' => DB_PASSWORD]);
	check(preg_match('/user_token=([A-Za-z0-9]+)/', $login, $match) === 1, 'Admin token');
	$token = $match[1];
	$request('common/dashboard');
	if ($enabled) {
		check(cronStatus($db) === '0', 'Cron enabled by default');
	}
	check(preg_match('/data-csrf="([a-zA-Z0-9]+)"/', $request(BACKUP), $match) === 1, 'Backup CSRF');
	$result = json_decode($request(BACKUP . '.api', [
		'action' => 'schedule', 'csrf' => $match[1], 'enabled' => (string)(int)$enabled, 'tested' => '1',
		'time' => '03:00', 'profile' => 'full', 'daily' => '1', 'weekly' => '0', 'probe_days' => '7'
	]), true, 32, JSON_THROW_ON_ERROR);
	check($result['enabled'] === $enabled, 'Schedule switch');
}

function cronStatus(mysqli $db): string {
	$rows = $db->query("SELECT status FROM oc_cron WHERE code='ocn_backup' AND cycle='minute'
		AND action='extension/ocn_backup/cron/backup'")->fetch_all();
	check(count($rows) === 1, 'Cron registration');
	return $rows[0][0];
}

function checkTrial(mysqli $db): void {
	check(count(scandir(TRIAL)) === 2 && !$db->query("SHOW DATABASES LIKE 'ocnprobe%'")->num_rows, 'Probe leak');
}

$db = new mysqli(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE);
$engine = Runtime::open(getcwd(), DB_HOSTNAME, (int)DB_PORT, DB_USERNAME, DB_PASSWORD, DB_DATABASE, DB_PREFIX);
$schedule = new Schedule($engine);
if ($argv[1] === 'enable') {
	check(str_contains(file_get_contents('system/startup.php'), '4.1.0.4.RE2'), 'RE2 required');
	check(!$schedule->status()['enabled'] && !$engine->automatic('full'), 'Expected empty RE2');
	$password = $db->real_escape_string(getenv('OCN_PROBE_PASSWORD'));
	$db->query("CREATE USER 'audit7'@'%' IDENTIFIED BY '$password'");
	$db->query("GRANT SELECT, INSERT, CREATE, DROP, REFERENCES ON `ocnprobe%`.* TO 'audit7'@'%'");
	enableSchedule($db, true);
	check(cronStatus($db) === '1', 'Cron disabled');
	// Isolate our job and make it due without modifying the host clock or another shop.
	$db->query("UPDATE oc_cron SET status=0 WHERE code <> 'ocn_backup'");
	$db->query("UPDATE oc_cron SET date_modified=NOW()-INTERVAL 2 MINUTE WHERE code='ocn_backup'");
	$data = $schedule->status();
	check($data['enabled'] && $data['next'] > time() && !$data['last'], 'First run must be deferred');
	$data['next'] = time() - 60;
	file_put_contents(VAULT . '/.schedule.json', json_encode($data, JSON_THROW_ON_ERROR));
	exit("PASS clean RE2, schedule enabled via admin, stock cron due\n");
}

$first = $schedule->status();
check(($first['probe']['state'] ?? '') === 'passed' && $first['kept'] === 1, 'Initial cron trial ' . json_encode($first['alerts']));
checkTrial($db);
$base = $first['probe']['id'];
$stamp = $first['last'];
$day = 86400;
check($first['probe']['files'] > 4000 && $first['probe']['tables'] > 100 && $first['pinned']['full'] === $base, 'First full');
echo "PASS stock cron tested {$first['probe']['files']} files, {$first['probe']['tables']} tables\n";

// Subsequent runs use the scheduler clock, never the host clock.
$second = $schedule->tick($stamp + $day);
check(count($engine->automatic('full')) === 2 && $second['kept'] === 2 && $second['probe'] === $first['probe'], 'Last proven point lost');
try {
	$engine->delete($base);
	throw new LogicException('Manual removal of the last proven point succeeded');
} catch (RuntimeException $e) {
	check($e->getMessage() === 'last', 'Unexpected removal error');
}

// Keep an image delta that will still need its parent after a newer full point passes.
$child = $engine->start('custom', ['oc_product'], ['groups' => ['images'], 'parent' => $base]);
while (!in_array($child['state'], ['done', 'failed'], true)) {
	$child = $engine->step($child['id'], $child['cursor']);
}
check($child['state'] === 'done', 'Image delta');
$marker = TRIAL . '/occupied';
file_put_contents($marker, 'preserve');
$failed = $schedule->tick($stamp + 7 * $day);
check(count(glob(VAULT . '/*/manifest.json')) === 4 && $failed['probe']['state'] === 'failed' && $failed['pinned']['full'] === $base && $failed['removed'] === 0
	&& $failed['kept'] === 3 && file_get_contents($marker) === 'preserve'
	&& in_array('probe', array_column($failed['alerts'], 'code'), true), 'Unsafe failed probe');
unlink($marker);
echo "PASS failed trial kept all 3 points and reported the failure\n";
$recovered = $schedule->tick($stamp + 8 * $day);
$latest = $recovered['pinned']['full'];
checkTrial($db);
check($recovered['probe']['state'] === 'passed' && $latest !== $base && $recovered['removed'] === 2
	&& $recovered['kept'] === 2 && count(glob(VAULT . '/*/manifest.json')) === 3, 'Retry retention');
$engine->download($child['id']);
foreach ([$base, $latest] as $id) {
	check($engine->verifyUpdate($id, hash_file('sha256', VAULT . "/$id/manifest.json"))['verified'], 'Invalid full');
}
echo "PASS new full tested, expired points removed, image delta and its parent retained\n";
$engine->delete($child['id']);
$rotation = $engine->rotate($engine->automatic('full'), 1, 0);
check($rotation['kept'] === [$latest] && $rotation['removed'] === [$base] && !is_dir(VAULT . "/$base"), 'Release dependency');
enableSchedule($db, false);
check(cronStatus($db) === '0' && !$schedule->tick($stamp + 9 * $day)['enabled']
	&& array_keys($engine->automatic('full')) === [$latest], 'Disabled schedule');
echo "PASS released parent, last tested full retained, cron disabled via admin\n";
