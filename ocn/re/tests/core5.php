<?php
// Five OpenCart 4.1.0.4 core errors, see re13-core.md. Disposable stand only: the test adds data and a public test route.
// php ocn/re/install-test.php --vanilla --package=ocn/language/dist/ocn_language_russian.ocmod.zip --name=core5-vanilla --port=4170 --keep
// php ocn/re/tests/core5.php core5-vanilla 4170 [--patch]
// --patch copies the fixed core files into the stand first. Without it the test shows the original behaviour.
error_reporting(E_ALL); set_error_handler(function($n,$m,$f,$l){ throw new ErrorException("$m line $l"); });
if ($argc < 3 || !preg_match('/^core5-[a-z0-9-]+$/', $argv[1])) exit("php core5.php core5-<name> <port> [--patch]\n"); [$_, $project, $port] = $argv; $phase = in_array('--patch', $argv, true) ? 'patched' : 'as installed'; $base = "http://localhost:$port/"; $web = $project . '-web-1';
$db = new mysqli('127.0.0.1', 'root', 'opencart', 'opencart', $port + 1); $db->set_charset('utf8mb4'); $db->query("SET SESSION sql_mode=''");
$root = str_replace('\\', '/', dirname(__DIR__, 3)); $stand = "$root/ocn/re/build/$project/upload";
is_dir("$stand/catalog/controller/qa") || mkdir("$stand/catalog/controller/qa"); copy(__DIR__ . '/core5-store.php', "$stand/catalog/controller/qa/test.php");
if ($phase === 'patched') foreach (['admin/controller/sale/returns.php', 'admin/view/template/sale/returns_form.twig', 'catalog/controller/api/cart.php', 'catalog/controller/checkout/cart.php', 'catalog/controller/common/cart.php', 'catalog/controller/mail/order.php', 'catalog/model/checkout/cart.php', 'catalog/model/checkout/order.php', 'system/library/cart/cart.php'] as $f) copy("$root/upload/$f", "$stand/$f");
// Letters go to a file inside the container.
shell_exec("docker exec $web sh -c \"echo 'sendmail_path=\\\"/usr/bin/tee -a /tmp/mail.txt\\\"' > /usr/local/etc/php/conf.d/zz-qa.ini; apache2ctl graceful 2>/dev/null\""); sleep(2);
$pass = $fail = 0;
function ok(bool $c, string $label, $detail = '') { global $pass, $fail; $c ? $pass++ : $fail++; echo $c ? '  OK   ' : '  FAIL ', $label, $detail === '' ? '' : ' | ' . (is_string($detail) ? $detail : json_encode($detail, JSON_UNESCAPED_UNICODE)), "\n"; }
function one(string $sql) { global $db; return $db->query($sql)->fetch_row()[0] ?? null; }
function all(string $sql): array { global $db; return $db->query($sql)->fetch_all(MYSQLI_ASSOC); }
class Http { public $c; function __construct() { $this->c = curl_init(); curl_setopt_array($this->c, [CURLOPT_COOKIEFILE => '', CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 60, CURLOPT_USERAGENT => 'Mozilla/5.0 QA']); }
	function go(string $path, $post = null): string { global $base; curl_setopt_array($this->c, [CURLOPT_URL => $base . $path] + ($post === null ? [CURLOPT_HTTPGET => true, CURLOPT_POSTFIELDS => null] : [CURLOPT_POST => true, CURLOPT_POSTFIELDS => is_array($post) ? http_build_query($post) : $post])); if ($post === null) curl_setopt($this->c, CURLOPT_HTTPGET, true); $r = curl_exec($this->c); if ($r === false) throw new Exception(curl_error($this->c)); return $r; }
	function json(string $path, $post = null): array { $r = $this->go($path, $post); $j = json_decode($r, true); return is_array($j) ? $j : ['__raw' => mb_substr(trim(preg_replace('/\s+/', ' ', strip_tags($r))), 0, 230)]; } }
function captured(): array { global $web; $r = (string)shell_exec("docker exec $web sh -c \"cat /tmp/qa.jsonl 2>/dev/null; rm -f /tmp/qa.jsonl\""); return array_map(fn($l) => json_decode($l, true), array_filter(explode("\n", $r))); }
function data(array $rows, string $view): array { foreach (array_reverse($rows) as $r) if ($r['at'] === 'data' && str_ends_with($r['view'], $view)) return $r; return ['products' => [], 'totals' => []]; }
function html(array $rows, string $view): string { foreach (array_reverse($rows) as $r) if ($r['at'] === 'html' && str_ends_with($r['view'], $view)) return $r['html']; return ''; }
function dict(string $lang, string $file): array { global $root, $stand; $_ = []; include $lang === 'ru-ru' ? "$stand/extension/ocn_language_russian/catalog/language/ru-ru/$file.php" : "$root/upload/catalog/language/en-gb/$file.php"; return $_; }
// Expected phrase as a pattern: the price is the only free part.
function phrase(string $lang, string $file, array $p, bool $trial = true): string { $d = dict($lang, $file) + dict($lang, 'checkout/cart'); $s = '';
	if ($trial && $p['trial_status']) $s .= sprintf($d['text_subscription_trial'], '@@', $p['trial_cycle'], $d['text_' . $p['trial_frequency']], $p['trial_duration']);
	$s .= $p['duration'] ? sprintf($d['text_subscription_duration'], '@@', $p['cycle'], $d['text_' . $p['frequency']], $p['duration']) : sprintf($d['text_subscription_cancel'], '@@', $p['cycle'], $d['text_' . $p['frequency']]);
	return '#^' . str_replace('@@', '[^ ]*[\d.,]+[^\d]{0,3}', preg_quote($s, '#')) . '$#u'; }
function num(string $s): float { $s = preg_replace('/[^\d.,]/u', '', html_entity_decode($s)); $s = trim($s, '.,'); if (preg_match('/^(.*)[.,](\d{1,2})$/', $s, $m)) return (float)(preg_replace('/\D/', '', $m[1]) . '.' . $m[2]); return (float)preg_replace('/\D/', '', $s); }

// Fixture, once per stand
if (!one("SELECT COUNT(*) FROM oc_event WHERE code='qa'")) {
	if (!one("SELECT COUNT(*) FROM oc_language WHERE code='en-gb'")) {
		$db->query("INSERT INTO oc_language SET name='English',code='en-gb',locale='en-US',extension='',sort_order=2,status=1"); $en = $db->insert_id; $ru = (int)one("SELECT language_id FROM oc_language WHERE code='ru-ru'");
		foreach (all("SELECT TABLE_NAME t FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='opencart' AND COLUMN_NAME='language_id'") as $t) { $t = $t['t']; if (in_array($t, ['oc_language', 'oc_seo_url', 'oc_order', 'oc_customer'])) continue;
			$cols = array_column(array_filter(all("SHOW COLUMNS FROM $t"), fn($c) => !str_contains($c['Extra'], 'auto_increment') && $c['Field'] !== 'language_id' && !str_contains($c['Extra'], 'GENERATED')), 'Field'); $l = implode(',', array_map(fn($c) => "`$c`", $cols));
			$db->query("INSERT IGNORE INTO $t (language_id,$l) SELECT $en,$l FROM $t WHERE language_id=$ru"); } }
	$set = fn($k, $v) => $db->query("UPDATE oc_setting SET value='" . $db->real_escape_string($v) . "' WHERE `key`='$k' AND store_id=0");
	foreach (['config_country_id' => 222, 'config_zone_id' => 3563, 'config_tax' => 1, 'config_tax_default' => 'shipping', 'config_checkout_id' => 0, 'config_mail_engine' => 'mail', 'config_error_display' => 1, 'config_error_log' => 1] as $k => $v) $set($k, (string)$v);
	$db->query("UPDATE oc_currency SET status=1"); $db->query("UPDATE oc_currency SET decimal_place=2");
	$db->query("INSERT INTO oc_geo_zone SET name='QA UK',description='QA'"); $gz = $db->insert_id; $db->query("INSERT INTO oc_zone_to_geo_zone SET country_id=222,zone_id=0,geo_zone_id=$gz");
	$rate = []; foreach ([['QA VAT', 20, 'P'], ['QA Eco', 2, 'F']] as [$n, $v, $t]) { $db->query("INSERT INTO oc_tax_rate SET geo_zone_id=$gz,name='$n',rate=$v,type='$t'"); $rate[$t] = $db->insert_id; $db->query("INSERT INTO oc_tax_rate_to_customer_group SELECT {$rate[$t]},customer_group_id FROM oc_customer_group"); }
	foreach (['mixed' => 'PF', 'percent' => 'P', 'fixed' => 'F'] as $n => $types) { $db->query("INSERT INTO oc_tax_class SET title='QA $n',description='QA'"); $cls[$n] = $db->insert_id; foreach (str_split($types) as $i => $t) $db->query("INSERT INTO oc_tax_rule SET tax_class_id={$cls[$n]},tax_rate_id={$rate[$t]},based='shipping',priority=$i"); }
	$vanilla = one("SELECT COUNT(*) FROM oc_tax_rule WHERE tax_class_id=9");
	if (!$vanilla) $db->query("UPDATE oc_product SET tax_class_id={$cls['mixed']} WHERE product_id=40");
	$db->query("UPDATE oc_product SET price=101,quantity=1000,status=1,minimum=1,shipping=1 WHERE product_id IN (40,28,29,36)");
	$db->query("UPDATE oc_product SET tax_class_id={$cls['mixed']},price=100 WHERE product_id=28"); $db->query("UPDATE oc_product SET tax_class_id={$cls['percent']} WHERE product_id=29"); $db->query("UPDATE oc_product SET tax_class_id={$cls['fixed']} WHERE product_id=36");
	$db->query("DELETE FROM oc_product_discount WHERE product_id IN (40,28,29,36)");
	$db->query("DELETE FROM oc_product_option WHERE product_id IN (40,28,29,36)");
	foreach (['day', 'week', 'semi_month', 'month', 'year'] as $f) foreach ([1, 0] as $trial) {
		$db->query("INSERT INTO oc_subscription_plan SET trial_frequency='$f',trial_duration=" . ($trial ? 2 : 0) . ",trial_cycle=1,trial_status=$trial,frequency='$f',duration=" . ($trial ? 6 : 0) . ",cycle=" . ($trial ? 1 : 2) . ",status=1,sort_order=0"); $id = $db->insert_id;
		$db->query("INSERT INTO oc_subscription_plan_description SELECT $id,language_id,'QA $f $trial' FROM oc_language");
		foreach ([28, 29] as $p) $db->query("INSERT INTO oc_product_subscription SELECT $p,$id,customer_group_id," . ($p == 28 ? '5,10' : '7,20') . " FROM oc_customer_group"); }
	$pw = $db->real_escape_string(password_hash('qa-pass-1', PASSWORD_DEFAULT));
	$db->query("INSERT INTO oc_customer SET customer_group_id=1,store_id=0,language_id=1,firstname='QA',lastname='Buyer',email='qa@example.test',telephone='1234567',password='$pw',custom_field='',ip='',status=1,safe=1,date_added=NOW()"); $c = $db->insert_id;
	foreach ([[222, 3563, 'Glasgow'], [176, (int)one("SELECT zone_id FROM oc_zone WHERE country_id=176 LIMIT 1"), 'Moscow']] as [$co, $z, $city]) $db->query("INSERT INTO oc_address SET customer_id=$c,firstname='QA',lastname='Buyer',address_1='Test 1',city='$city',postcode='101000',country_id=$co,zone_id=$z,custom_field='',`default`=0");
	$db->query("UPDATE oc_country SET status=1 WHERE country_id IN (222,176)");
	foreach (['checkout/cart_list', 'checkout/confirm', 'common/cart', 'mail/order_add', 'mail/order_alert'] as $v) foreach (['before' => -100, 'after' => 100] as $w => $o) $db->query("INSERT INTO oc_event SET code='qa',description='qa',`trigger`='catalog/view/$v/$w',action='qa/test.$w',status=1,sort_order=$o");
	$db->query("UPDATE oc_api SET `key`='qa-local-key',status=1 WHERE api_id=1");
}
shell_exec("docker exec $web sh -c \"rm -rf /var/www/html/system/storage/cache/* ; rm -f /tmp/qa.jsonl /tmp/mail.txt; : > /var/www/html/system/storage/logs/error.log\"");
if (!str_contains($project, 'vanilla')) $db->query("UPDATE oc_product SET tax_class_id=(SELECT tax_class_id FROM oc_tax_class WHERE title='QA mixed') WHERE product_id=40");
foreach ([41 => 'mixed', 33 => 'percent'] as $pid => $n) $db->query("UPDATE oc_product SET price=101,quantity=1000,status=1,minimum=1,shipping=1,tax_class_id=(SELECT tax_class_id FROM oc_tax_class WHERE title='QA $n') WHERE product_id=$pid"); $db->query("DELETE FROM oc_product_discount WHERE product_id IN (41,33)"); $db->query("DELETE FROM oc_product_option WHERE product_id IN (41,33)"); $db->query("UPDATE oc_address SET company='',address_2='' WHERE company IS NULL OR address_2 IS NULL"); $customer = (int)one("SELECT customer_id FROM oc_customer WHERE email='qa@example.test'"); $plans = all("SELECT * FROM oc_subscription_plan sp WHERE EXISTS(SELECT 1 FROM oc_subscription_plan_description d WHERE d.subscription_plan_id=sp.subscription_plan_id AND d.name LIKE 'QA %') ORDER BY subscription_plan_id");
$currency = one("SELECT value FROM oc_setting WHERE `key`='config_currency' AND store_id=0"); $complete = 5;
echo "=== $phase $project theme=" . one("SELECT value FROM oc_setting WHERE `key`='config_theme' AND store_id=0") . " currency=$currency PHP " . trim(shell_exec("docker exec $web php -r \"echo PHP_VERSION;\"")) . " DB " . $db->server_info . "\n";

function login(): Http { $h = new Http; $h->go('index.php?route=account/login&language=en-gb'); $p = $h->go('index.php?route=account/login&language=en-gb'); if (!preg_match('/login_token=([A-Za-z0-9]+)/', $p, $m)) throw new Exception('no login_token'); $j = $h->json('index.php?route=account/login.login&language=en-gb&login_token=' . $m[1], ['email' => 'qa@example.test', 'password' => 'qa-pass-1']); if (empty($j['redirect']) || isset($j['error'])) throw new Exception('login ' . json_encode($j)); return $h; }
function clearCart() { global $db; $db->query('DELETE FROM oc_cart'); }

echo "1. sale/returns.save\n";
$a = new Http; $p = $a->go('admin/index.php?route=common/login'); preg_match('/login_token=([A-Za-z0-9]+)/', $p, $m); $j = $a->json('admin/index.php?route=common/login.login&login_token=' . $m[1], ['username' => 'admin', 'password' => 'admin']); preg_match('/user_token=([A-Za-z0-9]+)/', $j['redirect'] ?? '', $m); $token = $m[1];
$q = new Http; $order = $q->json('index.php?route=qa/test.order&language=en-gb', json_encode(['language' => 'en-gb', 'currency' => $currency, 'customer_id' => $customer, 'products' => [['product_id' => 40, 'plan' => 0]]]))['order_id'];
$full = ['return_id' => 0, 'product_id' => 40, 'customer_id' => $customer, 'firstname' => 'QA', 'lastname' => 'Buyer', 'email' => 'qa@example.test', 'telephone' => '1234567', 'product' => 'iPhone', 'model' => 'p11', 'quantity' => 1, 'opened' => 0, 'return_reason_id' => one('SELECT MIN(return_reason_id) FROM oc_return_reason'), 'return_action_id' => one('SELECT MIN(return_action_id) FROM oc_return_action'), 'return_status_id' => 1, 'comment' => '', 'date_ordered' => '2026-12-26'];
$n = one('SELECT COUNT(*) FROM oc_return');
foreach (['empty' => '', 'spaces' => '  ', 'text' => 'abc', 'text after number' => $order . 'abc', 'fraction' => '1.5', 'zero' => '0', 'negative' => '-1', 'too big' => '99999999999999999999', 'unknown' => '999999', 'array' => ['1']] as $k => $v) {
	$j = $a->json("admin/index.php?route=sale/returns.save&user_token=$token", ['order_id' => $v] + $full); ok(isset($j['error']['order_id']) && count($j['error']) === 2, "order_id $k", $j); }
ok(one('SELECT COUNT(*) FROM oc_return') == $n, 'no return created');
$j = $a->json("admin/index.php?route=sale/returns.save&user_token=$token", ['order_id' => $order, 'product_id' => 0, 'product' => '', 'model' => ''] + $full); ok(isset($j['error']['product'], $j['error']['model']) && !isset($j['error']['order_id']), 'existing order without product', $j);
$j = $a->json("admin/index.php?route=sale/returns.save&user_token=$token", ['order_id' => $order] + $full); ok(!empty($j['return_id']) && one("SELECT order_id FROM oc_return WHERE return_id=" . (int)($j['return_id'] ?? 0)) == $order, 'valid return is created', $j);
if (!empty($j['return_id'])) { $j = $a->json("admin/index.php?route=sale/returns.save&user_token=$token", ['order_id' => $order, 'return_id' => $j['return_id'], 'comment' => 'edit'] + $full); ok(isset($j['success']), 'existing return is edited', $j); }

echo "2. Subscription periods\n"; captured();
$ip = trim($q->go('index.php?route=qa/test.ip')); if (!one("SELECT COUNT(*) FROM oc_api_ip WHERE ip='$ip'")) $db->query("INSERT INTO oc_api_ip SET api_id=1,ip='$ip'"); $user = one('SELECT username FROM oc_api WHERE api_id=1');
$h = login(); $sample = [];
foreach (['ru-ru', 'en-gb'] as $lang) {
	clearCart(); foreach ($plans as $p) { $j = $h->json("index.php?route=checkout/cart.add&language=$lang", ['product_id' => 28, 'quantity' => 1, 'subscription_plan_id' => $p['subscription_plan_id']]); if (!isset($j['success'])) ok(false, 'add', $j); }
	captured(); $h->go("index.php?route=checkout/cart&language=$lang"); $h->go("index.php?route=common/cart.info&language=$lang"); $confirm = $h->go("index.php?route=checkout/confirm.confirm&language=$lang"); $cap = captured();
	$post = []; foreach ($plans as $i => $p) $post['product'][$i] = ['product_id' => 28, 'quantity' => 1, 'subscription_plan_id' => $p['subscription_plan_id']];
	$time = time(); $sig = base64_encode(hash_hmac('sha1', "api/order\ncart\n$user\nlocalhost:$port\n/\n0\n$lang\n$currency\n" . md5(http_build_query($post)) . "\n$time\n", 'qa-local-key', true));
	$api = (new Http)->json('index.php?' . http_build_query(['route' => 'api/order', 'call' => 'cart', 'username' => $user, 'store_id' => 0, 'language' => $lang, 'currency' => $currency, 'time' => $time, 'signature' => rawurlencode($sig)]), $post);
	$sets = ['checkout/cart' => [data($cap, 'checkout/cart_list')['products'], 'checkout/cart', true, html($cap, 'checkout/cart_list')], 'common/cart' => [data($cap, 'common/cart')['products'], 'common/cart', false, html($cap, 'common/cart')], 'checkout/confirm' => [data($cap, 'checkout/confirm')['products'], 'checkout/confirm', true, $confirm], 'api/order cart' => [$api['products'] ?? [], 'api/cart', true, null]];
	foreach ($sets as $name => [$rows, $file, $trial, $page]) { $bad = []; foreach ($plans as $i => $p) { $s = $rows[$i]['subscription'] ?? '-'; if (!preg_match(phrase($lang, $file, $p, $trial), $s)) $bad[] = $s; if ($page !== null && !str_contains(html_entity_decode($page), html_entity_decode($s))) $bad[] = 'not in HTML: ' . $s; }
		ok(!$bad && count($rows) === 10, "$lang $name, 5 units x 2 plans", $bad ? array_slice($bad, 0, 3) : $rows[2]['subscription']); if ($rows === [] ) echo '       ' . json_encode($api, JSON_UNESCAPED_UNICODE) . "\n"; } }

echo "3. Order mail phrases\n"; $trialPlans = array_map(fn($p) => ['product_id' => 28, 'plan' => $p['subscription_plan_id']], $plans);
// A limited plan without trial is the third kind of phrase.
if (!one("SELECT COUNT(*) FROM oc_subscription_plan WHERE trial_status=0 AND duration=3")) { $db->query("INSERT INTO oc_subscription_plan SET trial_frequency='day',trial_duration=0,trial_cycle=1,trial_status=0,frequency='month',duration=3,cycle=1,status=1,sort_order=0"); $id = $db->insert_id; $db->query("INSERT INTO oc_subscription_plan_description SELECT $id,language_id,'Limited' FROM oc_language"); foreach ([28, 29] as $p) $db->query("INSERT INTO oc_product_subscription SELECT $p,$id,customer_group_id," . ($p == 28 ? '5,10' : '7,20') . " FROM oc_customer_group"); }
$limited = all("SELECT * FROM oc_subscription_plan WHERE trial_status=0 AND duration=3")[0]; $mail = array_merge($plans, [$limited]); $lines = array_map(fn($p) => ['product_id' => 28, 'plan' => $p['subscription_plan_id']], $mail);
foreach (['ru-ru', 'en-gb'] as $session) foreach (['ru-ru', 'en-gb'] as $lang) foreach ([0, 1] as $preload) {
	captured(); $j = (new Http)->json("index.php?route=qa/test.order&language=$session", json_encode(['language' => $lang, 'currency' => $currency, 'customer_id' => $customer, 'products' => $lines, 'preload' => $preload, 'statuses' => [1]])); $cap = captured();
	foreach (['mail/order_add' => $lang, 'mail/order_alert' => $session] as $view => $expect) { $rows = data($cap, $view)['products']; $out = html_entity_decode(html($cap, $view)); $bad = []; foreach ($mail as $i => $p) { $s = $rows[$i]['subscription'] ?? '-'; if (!preg_match(phrase($expect, 'mail/order_add', $p), $s) || !str_contains($out, "[$s]")) $bad[] = $s; }
		ok(!$bad && count($rows) === 11 && !isset($j['error']), "session $session, order $lang, cart dictionary " . ($preload ? 'loaded' : 'not loaded') . ", $view", $bad ? [$bad[0], $j['error'] ?? ''] : $rows[2]['subscription']); } }
$j = (new Http)->json("index.php?route=qa/test.order&language=en-gb&original=1", json_encode(['language' => 'ru-ru', 'currency' => $currency, 'customer_id' => $customer, 'products' => array_slice($lines, 0, 2), 'statuses' => [1]])); $cap = captured(); ok(strlen(html($cap, 'mail/order_add')) > 1000 && !str_contains(html($cap, 'mail/order_add') . html($cap, 'mail/order_alert'), 'mail_text_') && !isset($j['error']), 'stock mail templates render', strlen(html($cap, 'mail/order_add')) . '/' . strlen(html($cap, 'mail/order_alert')) . ' bytes');
$sent = (int)shell_exec("docker exec $web sh -c \"grep -c ^To: /tmp/mail.txt\""); ok($sent === 18, 'letters handed to the local sink', $sent);

echo "4. Subscriptions on completion\n"; $other = $currency === 'EUR' ? 'USD' : 'EUR'; $active = one("SELECT value FROM oc_setting WHERE `key`='config_subscription_active_status_id'"); $by = []; foreach ($plans as $p) $by[$p['trial_frequency'] . $p['trial_status']] = $p;
$run = function (array $products, array $statuses, int $id = 0) use ($customer, $other) { $r = (new Http)->json('index.php?route=qa/test.order&language=en-gb', json_encode(($id ? ['order_id' => $id] : ['language' => 'ru-ru', 'currency' => $other, 'customer_id' => $customer, 'products' => $products]) + ['statuses' => $statuses])); return $r; };
$w = $by['week1']['subscription_plan_id']; $mo = $by['month0']['subscription_plan_id'];
$j = $run([['product_id' => 28, 'plan' => $w], ['product_id' => 28, 'plan' => $mo]], [1, $complete]); $id = $j['order_id'] ?? 0; $s = all("SELECT * FROM oc_subscription WHERE order_id=$id ORDER BY subscription_id");
ok(!isset($j['error']) && count($s) === 2 && one("SELECT order_status_id FROM oc_order WHERE order_id=$id") == $complete, 'two plans, status 0 > 1 > 5: two subscriptions', $j + ['subscriptions' => count($s), 'status' => one("SELECT order_status_id FROM oc_order WHERE order_id=$id")]);
if (count($s) === 2) {
	ok($s[0]['currency'] === $other && $s[1]['currency'] === $other && $s[0]['language'] === 'ru-ru', 'currency and language of the order', [$s[0]['currency'], $s[0]['language']]);
	ok($s[0]['date_next'] >= date('Y-m-d', strtotime('+6 days')) && substr($s[0]['date_next'], 0, 10) === date('Y-m-d', strtotime('+1 week')) && substr($s[1]['date_next'], 0, 10) === date('Y-m-d', strtotime('+2 month')), 'next payment dates', [$s[0]['date_next'], $s[1]['date_next']]);
	ok([$s[0]['trial_remaining'], $s[0]['remaining'], $s[1]['remaining']] == [1, 6, 0] && $s[0]['subscription_status_id'] == $active && $s[1]['subscription_status_id'] == $active, 'payments left and active status', [$s[0]['trial_remaining'], $s[0]['remaining'], $s[1]['remaining'], $s[0]['subscription_status_id']]);
	$r1 = $run([], [$complete], $id); $r2 = $run([], [1, $complete], $id); $n = one("SELECT COUNT(*) FROM oc_subscription WHERE order_id=$id"); $np = one("SELECT COUNT(*) FROM oc_subscription_product WHERE order_id=$id"); ok($n == 2 && $np == 2 && !isset($r1['error']) && !isset($r2['error']), 'repeated completion creates no duplicates', ['subscriptions' => $n, 'products' => $np]); }
$j = $run([['product_id' => 28, 'plan' => $w], ['product_id' => 29, 'plan' => $w]], [$complete]); $id = $j['order_id'] ?? 0; $s = all("SELECT s.subscription_id,s.trial_price,s.price,(SELECT GROUP_CONCAT(product_id ORDER BY product_id) FROM oc_subscription_product sp WHERE sp.subscription_id=s.subscription_id) products FROM oc_subscription s WHERE order_id=$id");
ok(count($s) === 1 && (float)$s[0]['trial_price'] === 12.0 && (float)$s[0]['price'] === 30.0 && $s[0]['products'] === '28,29', 'two products on one plan: one subscription, 5+7 / 10+20', $s ?: $j);
if (count($s) === 1) { $run([], [1, $complete], $id); ok(one("SELECT COUNT(*) FROM oc_subscription WHERE order_id=$id") == 1 && one("SELECT COUNT(*) FROM oc_subscription_product WHERE order_id=$id") == 2, 'the same after repeated completion'); }
$j = $run([['product_id' => 28, 'plan' => $by['semi_month0']['subscription_plan_id']]], [$complete]); echo '  NOTE semi_month date_next: ' . one('SELECT date_next FROM oc_subscription WHERE order_id=' . (int)($j['order_id'] ?? 0)) . "\n";

echo "5. Fixed tax\n"; $addr = array_column(all("SELECT address_id,country_id FROM oc_address WHERE customer_id=$customer"), 'address_id', 'country_id');
foreach ([['mixed x1', [40 => 1]], ['mixed x2', [40 => 2]], ['mixed x3', [40 => 3]], ['two mixed lines', [40 => 3, 41 => 2]], ['percent x3', [33 => 3]], ['fixed x3', [36 => 3]], ['all kinds', [40 => 2, 41 => 1, 33 => 3, 36 => 4]]] as [$label, $cart]) {
	clearCart(); $h = login(); foreach ($cart as $pid => $qty) { $j = $h->json('index.php?route=checkout/cart.add&language=en-gb', ['product_id' => $pid, 'quantity' => $qty]); if (!isset($j['success'])) ok(false, "add $pid", $j); }
	foreach (['before address' => 0, 'UK address' => $addr[222], 'RU address' => $addr[176]] as $stage => $address) {
		if ($address) { $h->json("index.php?route=checkout/shipping_address.address&language=en-gb&address_id=$address"); $h->json("index.php?route=checkout/payment_address.address&language=en-gb&address_id=$address"); }
		captured(); $h->go('index.php?route=checkout/cart&language=en-gb'); $h->go('index.php?route=common/cart.info&language=en-gb'); $h->go('index.php?route=checkout/confirm.confirm&language=en-gb'); $cap = captured(); $r = [];
		foreach (['checkout/cart_list', 'common/cart', 'checkout/confirm'] as $v) { $d = data($cap, $v); $lines = array_sum(array_map(fn($p) => num($p['total']), $d['products'])); $t = 0; foreach ($d['totals'] as $x) if ($x['code'] === 'total') $t = round($x['value'], 2); $r[$v] = [round($lines, 2), $t]; }
		ok(count(array_filter($r, fn($x) => $x[0] > 0 && abs($x[0] - $x[1]) < .011)) === 3, "$label, $stage", count(array_unique(array_map('json_encode', $r))) === 1 ? 'lines ' . reset($r)[0] . ', total ' . reset($r)[1] : $r); } }

echo "6. Checkout through HTTP, cash on delivery with the complete status\n"; $db->query("UPDATE oc_setting SET value='$complete' WHERE `key`='payment_cod_order_status_id'"); $db->query("UPDATE oc_setting SET value='0' WHERE `key`='payment_cod_geo_zone_id'");
clearCart(); $h = login(); $h->json('index.php?route=checkout/cart.add&language=ru-ru', ['product_id' => 28, 'quantity' => 1, 'subscription_plan_id' => $w]); $h->json('index.php?route=checkout/cart.add&language=ru-ru', ['product_id' => 40, 'quantity' => 2]);
$steps = []; foreach ([["shipping_address.address&address_id={$addr[222]}"], ['shipping_method.quote'], ['shipping_method.save', ['shipping_method' => 'flat.flat']], ] as $x) { $j = $h->json("index.php?route=checkout/{$x[0]}&language=ru-ru", $x[1] ?? null); if (isset($j['error']) || isset($j['__raw']) || isset($j['redirect'])) $steps[$x[0]] = $j; }
// Stock payment methods refuse subscriptions, so select one the way a gateway extension would.
$h->go('index.php?route=qa/test.payment'); captured(); $h->go('index.php?route=checkout/confirm.confirm&language=ru-ru'); $d = data(captured(), 'checkout/confirm'); $j = $h->json('index.php?route=extension/opencart/payment/cod.confirm&language=ru-ru'); $id = one('SELECT MAX(order_id) FROM oc_order'); $s = all("SELECT * FROM oc_subscription WHERE order_id=$id");
ok(!$steps && isset($j['redirect']) && count($s) === 1 && $s[0]['currency'] === $currency && one("SELECT order_status_id FROM oc_order WHERE order_id=$id") == $complete, 'order completed, subscription created', $steps ?: $j + ['subscriptions' => count($s), 'currency' => $s[0]['currency'] ?? '']);
$m = data(captured(), 'mail/order_add'); ok(isset($m['products'][0]) && preg_match(phrase('ru-ru', 'mail/order_add', $by['week1']), $m['products'][0]['subscription']), 'phrase in the letter', $m['products'][0]['subscription'] ?? '-');
echo '  NOTE order letter lines: ' . json_encode(array_map(fn($p) => [$p['quantity'], html_entity_decode($p['price']), html_entity_decode($p['total'])], $m['products'] ?? []), JSON_UNESCAPED_UNICODE) . ' checkout lines: ' . json_encode(array_map(fn($p) => [$p['quantity'], html_entity_decode($p['price']), html_entity_decode($p['total'])], $d['products']), JSON_UNESCAPED_UNICODE) . "\n";
echo "7. Completion through the signed store API\n"; $j = $run([['product_id' => 28, 'plan' => $mo]], [1]); $id = $j['order_id']; $post = ['order_id' => $id, 'order_status_id' => $complete, 'comment' => '', 'notify' => 0, 'override' => 0]; $time = time(); $sig = base64_encode(hash_hmac('sha1', "api/order\nhistory_add\n$user\nlocalhost:$port\n/\n0\nen-gb\n$currency\n" . md5(http_build_query($post)) . "\n$time\n", 'qa-local-key', true));
$j = (new Http)->json('index.php?' . http_build_query(['route' => 'api/order', 'call' => 'history_add', 'username' => $user, 'store_id' => 0, 'language' => 'en-gb', 'currency' => $currency, 'time' => $time, 'signature' => rawurlencode($sig)]), $post);
ok(isset($j['success']) && one("SELECT GROUP_CONCAT(currency) FROM oc_subscription WHERE order_id=$id") === $other, 'history_add completes the order, subscription keeps the order currency', $j + ['currency' => one("SELECT GROUP_CONCAT(currency) FROM oc_subscription WHERE order_id=$id")]);
$log = trim((string)shell_exec("docker exec $web sh -c \"cat /var/www/html/system/storage/logs/error.log\"")); ok($log === '', 'error.log is empty', mb_substr($log, 0, 600));
echo "=== $phase: OK $pass, FAIL $fail\n";
exit($fail ? 1 : 0);
