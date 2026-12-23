<?php
// Disposable RE1 -> RE2 on MySQL or fresh RE2 on MariaDB only.
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || getenv('RE_PERF_TEST') !== '1') exit(2);
require 'admin/config.php';
if (!in_array(HTTP_SERVER, ['http://localhost:4400/admin/','http://localhost:4406/admin/'], true) || DB_HOSTNAME !== 'db') exit(2);
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli(DB_HOSTNAME,DB_USERNAME,DB_PASSWORD,DB_DATABASE,(int)DB_PORT);
$p = DB_PREFIX;
function verify(bool $ok, string $step): void {
	if (!$ok) throw new RuntimeException($step);
}
function hasIndex(): bool {
	global $db, $p;
	return $db->query("SHOW INDEX FROM {$p}category_path WHERE Key_name='ocn_re_path_id' AND Column_name='path_id'")->num_rows === 1;
}
verify(hasIndex(), 'Expected installed index');
$sid = bin2hex(random_bytes(13));
$token = bin2hex(random_bytes(16));
$user = (int)$db->query("SELECT user_id FROM {$p}user WHERE user_group_id=1 AND status=1 LIMIT 1")->fetch_row()[0];
$data = $db->real_escape_string(json_encode(['user_id'=>$user,'user_token'=>$token]));
$db->query("INSERT INTO {$p}session (session_id,data,expire) VALUES ('$sid','$data',UTC_TIMESTAMP()+INTERVAL 15 MINUTE)");
function page(string $lang, array $form = []): string {
	global $token, $sid;
	$c = curl_init('http://127.0.0.1/admin/index.php?route=extension/ocn_admin/other/admin.service&tab=performance&user_token='.$token);
	curl_setopt_array($c, [CURLOPT_RETURNTRANSFER=>true, CURLOPT_TIMEOUT=>30, CURLOPT_COOKIE=>"OCSESSID=$sid; language=$lang"]);
	if ($form) curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($form));
	$html = curl_exec($c);
	verify(curl_getinfo($c, CURLINFO_RESPONSE_CODE) === ($form ? 303 : 200), 'HTTP');
	if (!$form) verify(str_contains($html,'id="re-perf-index"') && !preg_match('/Warning:|Fatal error:|Deprecated:/',$html), 'Render');
	return $html;
}
$added = 0;
function clearLanguages(): void {
	foreach (glob(DIR_CACHE . 'cache.language.*') as $file) if (is_file($file)) unlink($file);
}
try {
	if (!$db->query("SELECT 1 FROM {$p}language WHERE code='en-gb'")->num_rows) {
		$db->query("INSERT INTO {$p}language SET name='English', code='en-gb', locale='en_GB.UTF-8', extension='', sort_order=1,status=1");
		$added = $db->insert_id;
		clearLanguages();
	}
	foreach (['ru-ru'=>'Производительность','en-gb'=>'Performance'] as $lang=>$heading) {
		$html = page($lang);
		verify(str_contains($html,$heading) && substr_count($html,'name="state"') === 3, "Form $lang");
		foreach (['catalog'=>'re_catalog_fast','sessions'=>'re_skip_empty_sessions'] as $target=>$key) {
			$count = fn() => $db->query("SELECT * FROM {$p}setting WHERE `key`='$key' AND code='re_performance' AND value='0'")->num_rows;
			$form = ['op'=>'performance','target'=>$target,'state'=>'on'];
			page($lang,$form);
			verify(!$count() && str_contains(page($lang),'alert-danger'), 'Confirmation');
			$form['ocn_risk_ack']='1';
			page($lang,$form);
			verify($count() === 1 && str_contains(page($lang),'alert-success'), 'Disable');
			page($lang,$form);
			verify($count() === 1 && str_contains(page($lang),'alert-danger'), 'Reject stale change');
			$form['state']='off';
			page($lang,$form);
			verify(!$count() && str_contains(page($lang),'alert-success'), 'Re-enable');
		}
		echo "OK $lang settings, confirmation and stale form\n";
	}
	if (HTTP_SERVER === 'http://localhost:4406/admin/') {
		$form = ['op'=>'performance','target'=>'index','state'=>'managed','ocn_risk_ack'=>'1'];
		page('ru-ru',$form);
		verify(!hasIndex(), 'Drop managed index');
		$db->query("ALTER TABLE {$p}category_path ADD INDEX fixture_external (path_id,category_id)");
		try {
			page('ru-ru',$form);
			verify(str_contains(page('ru-ru'),'alert-danger') && $db->query("SHOW INDEX FROM {$p}category_path WHERE Key_name='fixture_external'")->num_rows === 2, 'Preserve existing index');
		} finally {
			$db->query("ALTER TABLE {$p}category_path DROP INDEX fixture_external");
		}
		$form['state']='missing';
		page('en-gb',$form);
		verify(hasIndex(), 'Restore index');
		echo "OK remove, external and restore\n";
	} else {
		page('ru-ru',['op'=>'performance','target'=>'catalog','state'=>'on','ocn_risk_ack'=>'1']);
		verify(str_contains(page('ru-ru'),'alert-success'), 'Prepare RE1 rollback with override');
	}
} finally {
	if ($added) {
		$db->query("DELETE FROM {$p}language WHERE language_id=".(int)$added);
		clearLanguages();
	}
	$db->query("DELETE FROM {$p}session WHERE session_id='$sid'");
}
