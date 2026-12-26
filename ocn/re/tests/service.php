<?php
// Disposable RE2 --install=all only. Exercise actual admin routes and the CLI dispatcher.
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || getenv('RE_SERVICE_TEST') !== '1') exit(2);
require 'admin/config.php';
if (!in_array(HTTP_CATALOG, ['http://localhost:4386/','http://localhost:4396/'], true) || HTTP_SERVER !== HTTP_CATALOG . 'admin/') exit(2);
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, (int)DB_PORT);
$p = DB_PREFIX;
function check(bool $ok, string $msg): void {
	if (!$ok) throw new RuntimeException($msg);
}
$sid = bin2hex(random_bytes(13));
$token = bin2hex(random_bytes(16));
$user = (int)$db->query("SELECT user_id FROM {$p}user WHERE user_group_id=1 AND status=1 LIMIT 1")->fetch_row()[0];
$data = $db->real_escape_string(json_encode(['user_id'=>$user,'user_token'=>$token]));
$lang = getenv('RE_LANG') === 'en-gb' ? 'en-gb' : 'ru-ru';
$stage7 = getenv('RE_STAGE7') === '1';
$call = static function(string $tab, array $post = [], array $query = []) use ($token, $sid, $lang): string {
	$route = $tab === 'quick' ? 'extension/ocn_admin/other/admin.cache' : 'extension/ocn_admin/other/admin.service';
	$url = 'http://127.0.0.1/admin/index.php?' . http_build_query(['route'=>$route, 'user_token'=>$token, 'tab'=>$tab] + $query);
	$ch = curl_init($url);
	curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER=>true, CURLOPT_TIMEOUT=>$tab === 'integrity' ? 180 : 30, CURLOPT_COOKIE=>"OCSESSID=$sid; language=$lang"]);
	if ($post) curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
	$html = curl_exec($ch);
	$status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
	check($status === ($post && !in_array($tab,['quick','integrity'],true) ? 303 : 200), "Unexpected HTTP status $status in $tab");
	if (!$post || $tab === 'integrity') check(str_contains($html, 'id="ocn-service"') && !preg_match('/Warning:(?! ServiceFixture)|Fatal error:|Deprecated:/', $html), "Rendering $tab failed");
	return $html;
};
$file = DIR_CATALOG . 'controller/cron/re_fixture.php';
$log = DIR_LOGS . 'service-test.log';
$key = DIR_CACHE . 'cache.re_service.' . (time()+600);
$thumb = DIR_IMAGE . 'cache/no_image-1971x1971.png';
$twig = DIR_CACHE . 'template/ab/ab' . str_repeat('1',30) . '.php';
foreach ([$file,$log,$key,$thumb,$twig] as $path) check(!file_exists($path), 'Occupied fixture');
$jobs = $db->query("SELECT cron_id,status FROM {$p}cron")->fetch_all(MYSQLI_ASSOC);
$db->query("INSERT INTO {$p}session (session_id,data,expire) VALUES ('$sid','$data',UTC_TIMESTAMP()+INTERVAL 15 MINUTE)");
try {
	if ($stage7) {
		check(version_compare(PHP_VERSION, '8.1', '>='), 'PHP version');
		if ($lang === 'ru-ru' && !$db->query("SELECT 1 FROM {$p}language WHERE code='ru-ru'")->num_rows) {
			// An English installation starts with a single language. Add the second locale only to this temporary shop.
			$db->query("INSERT INTO {$p}language (name,code,locale,extension,sort_order,status) VALUES ('Русский','ru-ru','ru-ru,ru','ocn_language_russian',2,1)");
			foreach (glob(DIR_CACHE . 'cache.language.*') as $path) unlink($path);
		}
		$scan = $call('integrity', ['op'=>'scan']);
		check(str_contains($scan, $lang === 'ru-ru' ? 'Обслуживание магазина' : 'Store maintenance'), "Admin locale $lang");
		check(str_contains($scan, $lang === 'ru-ru' ? 'Проверенные файлы совпадают с эталоном.' : 'Verified files match the manifest.'), 'Clean integrity scan');
		$reference = json_decode(file_get_contents(DIR_SYSTEM . 'ocn-integrity.json'), true, 16, JSON_THROW_ON_ERROR);
		$files = count($reference['files']);
		$packages = count($reference['packages']);
		check(str_contains($scan, (string)$files) && !str_contains($scan, '<summary>'), 'Unscanned reference file or package');
		foreach ($reference['packages'] as $code => $version) {
			$registered = $db->query("SELECT version FROM {$p}extension_install WHERE code='" . $db->real_escape_string($code) . "'")->fetch_row()[0] ?? '';
			check($registered === $version, 'Package registry: ' . $code);
		}
		echo "OK $lang clean RE2 manifest, $files files, $packages registered packages\n";
	}
	file_put_contents($log, "2026-12-20 10:00:00 - PHP Warning: ServiceFixture password=secretfixture\n2026-12-20 10:01:00 - PHP Notice: OtherFixture\n");
	$html = $call('logs', [], ['log_file'=>'service-test.log','log_search'=>'ServiceFixture','log_level'=>'warning']);
	check(str_contains($html,'ServiceFixture •••') && !str_contains($html, 'secretfixture') && !str_contains($html, 'OtherFixture'), 'Log filtering');
	check(!str_contains($call('logs', [], ['log_file'=>'../config.php']), 'DB_PASSWORD'), 'Path traversal');
	echo "OK $lang logs\n";
	$html = $call('cache');
	check(str_contains($html, $lang === 'ru-ru' ? 'Обслуживание магазина' : 'Store maintenance') && str_contains($html, 'name="group"'), 'Cache page');
	$ack = ['ocn_risk_ack'=>'1'];
	foreach ([$twig,$thumb,$key] as $path) {
		if (!is_dir(dirname($path))) mkdir(dirname($path),0755,true);
		file_put_contents($path,'fixture');
	}
	$call('cache',['op'=>'clear','group'=>'system']);
	clearstatcache();
	check(is_file($key), 'Unconfirmed clearing');
	foreach (['system'=>$key,'images'=>$thumb,'twig'=>$twig] as $group=>$path) {
		check(is_file($path), "Missing $group fixture before clearing");
		$call('cache',['op'=>'clear','group'=>$group]+$ack);
		clearstatcache();
		check(!file_exists($path) && is_file(DIR_IMAGE . 'no_image.png'), "Clear $group");
		check(str_contains($call('cache'),'alert-success'), "Clear $group feedback");
	}
	file_put_contents($key, 'quick');
	file_put_contents($thumb, 'keep');
	$quick = json_decode($call('quick',['clear'=>'1']), true);
	clearstatcache();
	check(!empty($quick['success']) && $quick['bytes']>=5 && !is_file($key) && is_file($thumb), 'Quick cache action');
	$call('cache',['op'=>'refresh']+$ack);
	check(str_contains($call('cache'),'alert-success'), 'OCMOD rebuild');
	echo "OK $lang separate caches, confirmation and refresh\n";
	file_put_contents($file, <<<'PHP'
<?php
namespace Opencart\Catalog\Controller\Cron;
class ReFixture extends \Opencart\System\Engine\Controller {
	public function index(int $id, string $code): void {
		if ($code === 're_fixture_error') throw new \RuntimeException('secretfixture');
		if ($this->config->get('application') !== 'Catalog') throw new \RuntimeException('Expected catalog');
	}
}
PHP);
	$db->query("UPDATE {$p}cron SET status=0");
	foreach (['re_fixture','re_fixture_error'] as $code) {
		$db->query("INSERT INTO {$p}cron SET code='$code', description='test',cycle='hour', action='cron/re_fixture',status=1,date_added=NOW(),date_modified='2020-01-01 00:00:00'");
		$ids[$code] = $db->insert_id;
	}
	$id = $ids['re_fixture'];
	$revision = static function(?int $job = null) use ($id,$call): array {
		$id = $job ?? $id;
		$html = $call('cron');
		check(str_contains($html,'cron.php') && preg_match('/name="cron_id" value="'.$id.'">\s*<input type="hidden" name="revision" value="([a-f0-9]+)"/',$html,$m) === 1, 'Cron list');
		return ['revision'=>$m[1],'cron_id'=>$id];
	};
	if ($stage7) {
		$currencyId = (int)$db->query("SELECT cron_id FROM {$p}cron WHERE code='currency' AND action='cron/currency'")->fetch_row()[0];
		check($currencyId > 0, 'Missing currency cron');
		$retryOff = $lang === 'ru-ru' ? 'Выключить повторы' : 'Disable retries';
		$retryOn = $lang === 'ru-ru' ? 'Включить повторы' : 'Enable retries';
		$cron = $call('cron');
		check(substr_count($cron, 'name="op" value="retry_off"') === 1 && str_contains($cron,$retryOff), 'Only one safe registered retry');
		$disable = ['op'=>'retry_off'] + $revision($currencyId);
		$call('cron', $disable);
		check(str_contains($call('cron'),$retryOff), 'Retry without acknowledgement rejected');
		$call('cron', $disable + $ack);
		check(str_contains($call('cron'),$retryOn), 'Retry off');
		$call('cron', ['op'=>'retry_on'] + $disable + $ack);
		check(str_contains($call('cron'),$retryOn), 'Stale retry form rejected');
		$call('cron', ['op'=>'retry_on'] + $revision($currencyId) + $ack);
		check(str_contains($call('cron'),$retryOff), 'Retry on');
		echo "OK $lang retry toggle, confirmation and stale revision\n";
	}
	$enabled = static fn(): bool => (bool)$db->query("SELECT status FROM {$p}cron WHERE cron_id=$id")->fetch_row()[0];
	$ref = $revision();
	$call('cron',['op'=>'disable']+$ref);
	check($enabled(), 'Unconfirmed toggle');
	$call('cron',['op'=>'disable']+$ref+$ack);
	check(!$enabled(), 'Disable');
	$call('cron',['op'=>'enable']+$revision()+$ack);
	check($enabled(), 'Enable');
	$run = ['op'=>'run']+$revision()+$ack;
	$call('cron',$run);
	$history = static fn(int $key): array => json_decode($db->query("SELECT history FROM {$p}re_cron_history WHERE cron_id=$key")->fetch_row()[0] ?? '[]',true);
	check(($history($id)[0]['state'] ?? '') === 'success' && $history($id)[0]['manual'], 'Manual job');
	$call('cron',$run);
	check(count($history($id)) === 1, 'Manual replay');
	$db->query("UPDATE {$p}cron SET date_modified='2020-01-01 00:00:00' WHERE cron_id=$id");
	passthru('php cron.php',$status);
	check(!$status && count($history($id)) === 2 && !$history($id)[0]['manual'] && $history($id)[0]['state']==='success', 'Automatic run');
	$error = $history($ids['re_fixture_error']);
	check($error[0]['state']==='error' && !str_contains($call('cron'),'secretfixture'), 'Handler failure');
	if ($stage7) {
		$title = 'RE Cron · #' . $ids['re_fixture_error'];
		$db->set_charset('utf8mb4');
		$notification = $db->query("SELECT notification_id, text FROM {$p}notification WHERE title='$title' AND status=0");
		check($notification->num_rows === 1, 'Native cron error in inbox');
		$row = $notification->fetch_assoc();
		check(!str_contains($row['text'],'secretfixture'), 'Redacted native notification');
		$noticeId = (int)$row['notification_id'];
		$inserted = [];
		foreach (['OCN Backup','OCN Updater','Shop'] as $prefix) {
			$db->query("INSERT INTO {$p}notification (title,text,status,date_added) VALUES ('$prefix · RE7Test','<b>RE7Body</b>',0,NOW())");
			$inserted[] = $db->insert_id;
		}
		$filter = ['source'=>'cron','state'=>'unread','q'=>$title];
		$inbox = $call('inbox', [], $filter);
		check(str_contains($inbox, $lang === 'ru-ru' ? 'Центр уведомлений' : 'Notification center'), 'Localized inbox title');
		check(preg_match('/id="nav-notification"[^>]*><a[^>]*tab=inbox/', $inbox) === 1, 'Header links to inbox');
		check(str_contains($inbox, "<strong>$title</strong>") && !str_contains($inbox, 'RE7Body') && !str_contains($inbox,'secretfixture'), 'Cron source and query filter');
		$backup = $call('inbox', [], ['source'=>'backup','q'=>'RE7Test']);
		check(substr_count($backup, 'RE7Body') === 1 && !str_contains($backup, '<b>RE7Body</b>'), 'Filtered text only');
		$mark = ['ids'=>[(string)$noticeId,(string)$inserted[0]]];
		// Disposable installation only. Check the POST independently of hidden controls.
		$original = $db->query("SELECT permission FROM {$p}user_group WHERE user_group_id=1")->fetch_row()[0];
		$permissions = json_decode($original, true, 512, JSON_THROW_ON_ERROR);
		$permissions['modify'] = array_values(array_diff($permissions['modify'], ['tool/notification']));
		$setPermissions = $db->prepare("UPDATE {$p}user_group SET permission=? WHERE user_group_id=1");
		try {
			$setPermissions->execute([json_encode($permissions, JSON_THROW_ON_ERROR)]);
			$limited = $call('inbox', [], $filter);
			check(str_contains($limited, "<strong>$title</strong>") && !preg_match('/<input\b[^>]*name="ids\[\]"/i', $limited), 'Read-only inbox');
			$call('inbox', ['op'=>'read'] + $mark, $filter);
			check((int)$db->query("SELECT status FROM {$p}notification WHERE notification_id=$noticeId")->fetch_row()[0] === 0, 'Read-only POST refused');
		} finally {
			$setPermissions->execute([$original]);
		}
		echo "OK $lang read-only permissions\n";
		$call('inbox', ['op'=>'read'] + $mark, $filter);
		check(!str_contains($call('inbox', [], $filter), "<strong>$title</strong>"), 'Read removed from unread');
		check(str_contains($call('inbox', [], ['state'=>'read','source'=>'backup']), 'RE7Body'), 'Read multiple');
		$call('inbox', ['op'=>'unread'] + $mark);
		check(str_contains($call('inbox', [], $filter), "<strong>$title</strong>"), 'Mark unread');
		echo "OK $lang bell, inbox, redaction, filtering, bulk read/unread\n";
	}
	$entry = $history($id);
	$entry[0]['started'] = time()-1000;
	$entry[0]['state'] = 'running';
	$json = $db->real_escape_string(json_encode($entry));
	$db->query("UPDATE {$p}re_cron_history SET history='$json' WHERE cron_id=$id");
	check(str_contains($call('cron'),$lang === 'ru-ru' ? 'Более 15 минут' : 'No result for 15 minutes'), 'Stuck job warning');
	echo "OK $lang manual, status, stale, cron.php, errors, duration and stuck warning\n";
} finally {
	if (isset($noticeId)) {
		$created = implode(',', [$noticeId, ...($inserted ?? [])]);
		$db->query("DELETE FROM {$p}notification WHERE notification_id IN ($created)");
	}
	foreach ([$file,$log,$key,$thumb,$twig] as $path) if (is_file($path)) unlink($path);
	foreach ($jobs as $job) $db->query("UPDATE {$p}cron SET status=".(int)$job['status']." WHERE cron_id=".(int)$job['cron_id']);
	$db->query("DELETE FROM {$p}session WHERE session_id='$sid'");
	foreach ($ids ?? [] as $id) {
		$db->query("DELETE FROM {$p}cron WHERE cron_id=$id");
		if ($db->query("SHOW TABLES LIKE '{$p}re_cron_history'")->num_rows) $db->query("DELETE FROM {$p}re_cron_history WHERE cron_id=$id");
	}
}
