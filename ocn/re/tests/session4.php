<?php
// Disposable RE2, port 4402, --install=all. Run with php on stdin in the web container.
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || getenv('RE_SESSION_TEST') !== '1') exit(2);
require 'config.php';
if (HTTP_SERVER !== 'http://localhost:4402/' || DB_HOSTNAME !== 'db' || DB_PREFIX !== 'oc_') exit(2);
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, (int)DB_PORT);
function check(bool $ok, string $label): void {
	if (!$ok) throw new RuntimeException($label);
}
function visit(string &$sid, string $path, array $post = [], bool $head = false): string {
	$ch = curl_init('http://127.0.0.1/' . $path);
	curl_setopt_array($ch, [
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_HTTPHEADER => ['Host: localhost:4402'],
		CURLOPT_COOKIE => $sid ? 'OCSESSID=' . $sid : '',
		CURLOPT_NOBODY => $head,
		CURLOPT_TIMEOUT => 20,
		CURLOPT_HEADERFUNCTION => static function ($ch, $header) use (&$sid) {
			if (preg_match('/^Set-Cookie: OCSESSID=([a-zA-Z0-9,-]+);/i', $header, $m)) $sid = $m[1];
			return strlen($header);
		},
	]);
	if ($post) curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
	$html = curl_exec($ch);
	$status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
	check(is_string($html) && in_array($status,[200,301,302],true) && $sid !== '' && !preg_match('/Fatal error:|Warning:|Deprecated:/', $html), "HTTP $status " . strtok($path,'?'));
	return $html;
}
function state(string $sid): ?array {
	global $db;
	$row = $db->query("SELECT data FROM oc_session WHERE session_id='" . $db->real_escape_string($sid) . "'")->fetch_row();
	return $row ? json_decode($row[0],true) : null;
}
function theme(string $name): void {
	global $db;
	$db->query("UPDATE oc_setting SET value='$name' WHERE store_id=0 AND `key`='config_theme'");
}
$orig = $db->query("SELECT value FROM oc_setting WHERE `key`='config_theme' AND store_id=0")->fetch_row()[0];
check(in_array($orig,['ai_simple','default'],true), 'theme');
check(!$db->query("SELECT 1 FROM oc_setting WHERE `key`='re_skip_empty_sessions'")->num_rows, 'fresh options');
$id = 0;
require DIR_SYSTEM . 'library/cache/file.php';
$cache = new \Opencart\System\Library\Cache\File();
$usd = (int)$db->query("SELECT status FROM oc_currency WHERE code='USD'")->fetch_row()[0];
try {
	foreach (['default','ai_simple'] as $name) {
		theme($name);
		foreach (['','laptop-notebook','desktops'] as $path) {
			$sid = '';
			$html = visit($sid, $path);
			check(str_contains($html,'id="content"'), 'Page did not render');
			$stored = state($sid);
			check(!$stored, 'Unexpected state on ' . $name . ' ' . $path . ' ' . implode(',',array_keys($stored ?? [])));
			$first = $sid;
			visit($sid, $path);
			check($sid === $first && state($sid) === null, 'repeat GET');
		}
		$sid = '';
		visit($sid, '', [], true);
		check(state($sid) === null, 'HEAD');
		echo "$name GET/HEAD no guest rows, stable cookie OK\n";
	}
	$db->query("INSERT INTO oc_setting SET store_id=0,code='re_test', `key`='re_skip_empty_sessions',value='0',serialized=0");
	$sid = '';
	visit($sid,'');
	check((state($sid)['currency'] ?? '') === 'RUB', 'disabled');
	$db->query("UPDATE oc_setting SET value='1' WHERE code='re_test' AND `key`='re_skip_empty_sessions'");
	$db->query("UPDATE oc_session SET expire=DATE_ADD(UTC_TIMESTAMP(), INTERVAL 2 MINUTE) WHERE session_id='$sid'");
	$expire = $db->query("SELECT expire FROM oc_session WHERE session_id='$sid'")->fetch_row()[0];
	visit($sid,'');
	check($db->query("SELECT expire FROM oc_session WHERE session_id='$sid'")->fetch_row()[0] === $expire, 'old empty rows should expire naturally');
	$sid = '';
	visit($sid,'');
	check(state($sid) === null, 'enabled');
	echo "configuration 0/1 OK\n";

	$cart = $sid;
	$json = json_decode(visit($sid,'index.php?route=checkout/cart.add',['product_id'=>40,'quantity'=>1]),true);
	check(isset($json['success']) && $cart === $sid, 'add cart');
	visit($sid,'');
	check($cart === $sid && $db->query("SELECT 1 FROM oc_cart WHERE session_id='$sid' AND product_id=40")->num_rows === 1, 'guest cart');
	$json = json_decode(visit($sid,'index.php?route=product/compare.add',['product_id'=>40]),true);
	visit($sid,'');
	check(isset($json['success']) && in_array(40, state($sid)['compare'] ?? []), 'comparison');
	echo "cart and comparison OK\n";

	$db->query("UPDATE oc_currency SET status=1 WHERE code='USD'");
	$cache->delete('currency');
	$currency = '';
	visit($currency,'index.php?route=common/currency.save',['code'=>'USD']);
	visit($currency,'');
	check((state($currency)['currency'] ?? '') === 'USD', 'customer currency');
	echo "customer currency OK\n";

	$admin = '';
	visit($admin,'admin/');
	check(isset(state($admin)['login_token']), 'admin token');
	$customer = '';
	visit($customer,'login');
	$token = state($customer)['login_token'] ?? '';
	check($token !== '', 'customer token');
	$email = bin2hex(random_bytes(8)) . '@example.invalid';
	$password = bin2hex(random_bytes(9));
	$hash = password_hash($password,PASSWORD_DEFAULT);
	$db->query("INSERT INTO oc_customer SET customer_group_id=1,store_id=0,language_id=2,firstname='Test',lastname='Session',email='$email',password='$hash',telephone='',status=1,custom_field='[]',date_added=NOW()");
	$id = $db->insert_id;
	visit($customer,'index.php?route=account/login.login&login_token=' . urlencode($token),['email'=>$email,'password'=>$password]);
	visit($customer,'');
	check((int)(state($customer)['customer_id'] ?? 0) === $id && isset(state($customer)['customer_token']), 'customer login');
	visit($customer,'index.php?route=account/logout&customer_token=' . urlencode(state($customer)['customer_token']));
	check(!isset(state($customer)['customer_id']) && !isset(state($customer)['customer_token']), 'logout');
	echo "admin, customer login and logout OK\n";
} finally {
	theme($orig);
	$db->query("UPDATE oc_currency SET status=$usd WHERE code='USD'");
	$cache->delete('currency');
	$db->query("DELETE FROM oc_setting WHERE code='re_test' AND `key`='re_skip_empty_sessions'");
	if ($id) $db->query("DELETE FROM oc_customer WHERE customer_id=$id");
}
