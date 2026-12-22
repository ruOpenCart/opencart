<?php
// Disposable RE2 --install=all only. Exercise actual admin routes and recovery after interrupted file transfers.
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || getenv('RE_DEMO_TEST') !== '1') exit(2);
require 'admin/config.php';
if (HTTP_SERVER !== 'http://localhost:4386/admin/' || HTTP_CATALOG !== 'http://localhost:4386/') exit(2);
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
$call = static function(string $tab, array $post = [], array $query = []) use ($token, $sid, $lang): string {
	$url = 'http://127.0.0.1/admin/index.php?' . http_build_query(['route'=>'extension/ocn_admin/other/admin.service', 'user_token'=>$token, 'tab'=>$tab] + $query);
	$ch = curl_init($url);
	curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER=>true, CURLOPT_TIMEOUT=>30, CURLOPT_COOKIE=>"OCSESSID=$sid; language=$lang"]);
	if ($post) curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
	$html = curl_exec($ch);
	$status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
	check($status === ($post && $post['op'] !== 'demoPreview' ? 303 : 200), "Unexpected HTTP status $status in $tab");
	if (!$post || $post['op'] === 'demoPreview') check(str_contains($html, 'id="ocn-service"') && !preg_match('/Warning:|Fatal error:|Deprecated:/', $html), "Rendering $tab failed");
	return $html;
};

$groups = ['products','categories','manufacturers','banners','images'];
$ack = ['ocn_risk_ack'=>'1'];
$preview = static function(array $groups) use ($call): array {
	$page = $call('demo',['op'=>'demoPreview','groups'=>$groups]);
	if (!preg_match('/name="ticket" value="([a-f0-9]+)"/',$page,$m)) {
		echo mb_substr(preg_replace('/\s+/',' ',strip_tags(explode('id="ocn-service"', $page)[1] ?? '')),0,355).PHP_EOL;
		throw new RuntimeException('No preview');
	}
	return ['op'=>'demoApply','ticket'=>$m[1],'groups'=>$groups];
};
$latest = static function() use ($call): array {
	$page = $call('demo');
	check(preg_match('/name="revision" value="([a-f0-9]+)"/',$page,$m) === 1, 'Missing backup');
	return ['op'=>'demoRestore', 'revision'=>$m[1]];
};
$counts = static function() use ($p,$db): array {
	$counts=[];
	foreach (['product','category','manufacturer','banner','module','seo_url','layout_module'] as $table) {
		$counts[] = (int)$db->query("SELECT COUNT(*) FROM {$p}$table")->fetch_row()[0];
	}
	return $counts;
};
$state = static function() use ($db,$p): string {
	$all=[];
	foreach ($db->query("SHOW TABLES")->fetch_all() as [$table]) {
		if (!preg_match('/^(product|category|manufacturer|banner|module|seo_url|layout_module)(_|$)/',substr($table,strlen($p)))) continue;
		$rows=$db->query("SELECT * FROM $table")->fetch_all();
		sort($rows);
		$all[$table]=$rows;
	}
	foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(DIR_IMAGE.'catalog/demo')) as $file) {
		if ($file->isFile()) $all[$file->getPathname()] = hash_file('sha256',$file->getPathname());
	}
	ksort($all);
	return hash('sha256',serialize($all));
};
$db->query("INSERT INTO {$p}session (session_id,data,expire) VALUES ('$sid','$data',UTC_TIMESTAMP()+INTERVAL 15 MINUTE)");
try {
	$before = $state();
	$first = $counts();
	check(array_slice($first,0,5) === [19,38,6,3,4], 'Expected original demo data');
	$args = $preview($groups);
	echo "OK preview\n";
	$call('demo',$args);
	check($state()===$before,'No unconfirmed operation');
	$call('demo',$args+$ack);
	check(array_slice($counts(),0,5) === [0,0,0,0,0],'Incomplete removal');
	check(!file_exists(DIR_IMAGE . 'catalog/demo/htc_touch_hd_1.jpg'), 'Expected archived image');
	$undo = $latest();
	$clean = $state();
	$call('demo',$undo);
	check($state() === $clean, 'Unconfirmed restore');
	// A new upload must never be overwritten.
	$img = DIR_IMAGE . 'catalog/demo/htc_touch_hd_1.jpg';
	file_put_contents($img,'merchant');
	$call('demo',$undo+$ack);
	check(file_get_contents($img)==='merchant' && $counts()[0]===0 && $latest()===$undo, 'Image conflict');
	unlink($img);
	$db->query("INSERT INTO {$p}manufacturer SET manufacturer_id=5, name='New brand',image='',sort_order=0");
	$call('demo',$undo+$ack);
	check($counts()[0]===0 && $latest()===$undo,'Occupied ID must reject restore');
	$db->query("DELETE FROM {$p}manufacturer WHERE manufacturer_id=5 AND name='New brand'");
	$call('demo',$undo+$ack);
	check($state()===$before,'Roundtrip mismatch');
	echo "OK $lang full restore and conflicts\n";
	$change = $preview(['products']);
	$db->query("UPDATE {$p}product SET model='My camera' WHERE product_id=28");
	$modified = $state();
	$call('demo',$change+$ack);
	check($state()===$modified,'Stale preview');
	$changed = $preview(['products']);
	$call('demo',['groups'=>['banners']]+$changed+$ack);
	check($state()===$modified,'Group substitution');
	$db->query("INSERT INTO {$p}customer_wishlist SET customer_id=100009,product_id=29,date_added=NOW()");
	$db->query("INSERT INTO {$p}manufacturer SET manufacturer_id=100009,name='Custom',image='',sort_order=0");
	$custom = $state();
	$call('demo',$preview(['products'])+$ack);
	check($counts()[0]>=2 && $counts()[0]<19 && $counts()[1]===38 && $counts()[2]===7, 'Wrong selection');
	check($db->query("SELECT 1 FROM {$p}product WHERE product_id IN (28,29)")->num_rows === 2, 'Edited or referenced product deleted');
	$level1 = $state();
	$firstUndo = $latest();
	$call('demo',$preview(['banners'])+$ack);
	check($counts()[3]===0,'Second removal');
	$call('demo',$firstUndo+$ack);
	check($counts()[3]===0,'Wrong restoration order');
	$call('demo',$latest()+$ack);
	check($state()===$level1 && $latest()===$firstUndo,'Undo last');
	$call('demo',$firstUndo+$ack);
	check($state()===$custom,'Did not preserve edits');
	$db->query("DELETE FROM {$p}customer_wishlist WHERE customer_id=100009 AND product_id=29");
	$db->query("DELETE FROM {$p}manufacturer WHERE manufacturer_id=100009 AND name='Custom'");
	$db->query("UPDATE {$p}product SET model='Product 1' WHERE product_id=28");
	check($state()===$before,'Test cleanup');
	echo "OK $lang stale, selection, edits, custom, linked rows, two backups and exact restoration\n";
	$call('demo',$preview(['images'])+$ack);
	clearstatcache();
	check(is_file($img) && $state() !== $before,'Image-only cleanup lost an active reference or found no unused files');
	$call('demo',$latest()+$ack);
	check($state()===$before,'Image-only rollback mismatch');
	echo "OK images protected by live references\n";
	$archive = DIR_STORAGE . 'ocn_demo_images/';
	$batch = bin2hex(random_bytes(16));
	$path = 'catalog/demo/htc_touch_hd_1.jpg';
	$files = [$path=>hash_file('sha256',DIR_IMAGE . $path)];
	$marker = $archive . hash('sha256',DB_DATABASE . '/' . DB_PREFIX) . '.pending';
	check(!is_file($marker), 'Unexpected pending operation');
	$json = json_encode(compact('batch','files'));
	file_put_contents($marker,$json);
	rename(DIR_IMAGE . $path, $archive . hash('sha256', $batch . ':' . $path) . '.bin');
	$revision = hash('sha256',$json);
	check(str_contains($call('demo'), 'demoRecover'), 'Recovery button');
	$call('demo',['op'=>'demoRecover','revision'=>$revision]+$ack);
	clearstatcache();
	check(!is_file($marker) && $state()===$before, 'Interrupted transfer recovery');
	echo "OK interrupted transfer recovery\n";
} finally {
	$db->query("DELETE FROM {$p}session WHERE session_id='$sid'");
}
