<?php
// CLI only, in the disposable RE2 store created by mailcron.ps1.
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || getenv('RE_MAILCRON') !== '1') exit(2);
require 'config.php';
if (HTTP_SERVER !== 'http://localhost:4396/' || DB_HOSTNAME !== 'db') exit(2);
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$sql = new mysqli(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, (int)DB_PORT);
$p = DB_PREFIX;

function check(bool $ok, string $message): void {
	if (!$ok) throw new RuntimeException($message);
}

function inbox(string $path): array {
	return json_decode(file_get_contents('http://smtp:8025/api/v1/' . $path), true, 32, JSON_THROW_ON_ERROR);
}

if (getenv('PHASE') === 'setup') {
	$sql->query("UPDATE {$p}cron SET status=0");
	$sql->query("UPDATE {$p}cron SET status=1,cycle='minute',date_modified=DATE_SUB(NOW(),INTERVAL 1 HOUR) WHERE action='cron/gdpr'");
	check($sql->affected_rows === 1, 'Expected one built-in GDPR job');
	exit;
}

if (getenv('PHASE') === 'clock') {
	$rs = $sql->query("SELECT h.history FROM {$p}re_cron_history h JOIN {$p}cron c ON h.cron_id=c.cron_id WHERE c.action='cron/gdpr'");
	$runs = json_decode($rs->fetch_row()[0] ?? '[]', true, 8, JSON_THROW_ON_ERROR);
	check(count($runs) >= 2, 'Missing scheduled executions');
	foreach ($runs as $run) check(!$run['manual'] && $run['state'] === 'success', 'Cron run failed');
	$delta = $runs[0]['started'] - $runs[1]['started'];
	check($delta >= 59 && $delta <= 62, 'Unexpected cron interval');
	check((int)$sql->query("SELECT COUNT(*) FROM {$p}re_cron_history WHERE cron_id=0 AND updated>=UNIX_TIMESTAMP()-90")->fetch_row()[0] === 1, 'Missing cron heartbeat');
	check((int)$sql->query("SELECT COUNT(*) FROM {$p}re_cron_history WHERE cron_id>0")->fetch_row()[0] === 1, 'Disabled jobs executed');
	echo 'OK clock ', count($runs), ' runs, interval ', $delta, "s\n";
	exit;
}

check(getenv('PHASE') === 'mail', 'Unknown phase');
$_SERVER += ['SERVER_NAME'=>'localhost', 'HTTP_HOST'=>'localhost:4396', 'SERVER_PORT'=>4396,
	'REQUEST_URI'=>'/', 'REQUEST_METHOD'=>'GET', 'REMOTE_ADDR'=>'127.0.0.1', 'SERVER_PROTOCOL'=>'HTTP/1.1', 'HTTP_USER_AGENT'=>'RE2 test'];
putenv('SERVER_NAME=localhost');
ob_start();
require 'index.php';
ob_end_clean();
restore_exception_handler();
restore_error_handler();
$config = $registry->get('config');
foreach (['mail_engine'=>'smtp', 'mail_smtp_hostname'=>'smtp', 'mail_smtp_port'=>1025, 'mail_smtp_timeout'=>5,
	'mail_smtp_username'=>'fixture', 'mail_smtp_password'=>bin2hex(random_bytes(16)), 'email'=>'store@example.invalid',
	'mail_alert'=>['order'], 'mail_alert_email'=>''] as $key=>$value) {
	$config->set('config_' . $key, $value);
}
$sql->query("UPDATE {$p}setting SET value='store@example.invalid' WHERE store_id=0 AND `key`='config_email'");
$registry->get('load')->model('checkout/order');
$model = $registry->get('model_checkout_order');
$order = [
	'subscription_id'=>0, 'invoice_prefix'=>'MC-', 'store_id'=>0, 'store_name'=>'Магазин', 'store_url'=>HTTP_SERVER,
	'customer_id'=>0, 'customer_group_id'=>1, 'firstname'=>'Тест', 'lastname'=>'Заказ', 'email'=>'buyer@example.invalid',
	'telephone'=>'', 'custom_field'=>[], 'total'=>517, 'comment'=>'', 'affiliate_id'=>0, 'commission'=>0, 'marketing_id'=>0,
	'tracking'=>'', 'language_id'=>(int)$config->get('config_language_id'), 'language_code'=>'ru-ru',
	'currency_id'=>$registry->get('currency')->getId('RUB'), 'currency_code'=>'RUB', 'currency_value'=>1,
	'ip'=>'127.0.0.1', 'forwarded_ip'=>'', 'user_agent'=>'fixture', 'accept_language'=>'ru-ru',
	'products'=>[['product_id'=>43, 'master_id'=>0, 'name'=>'Тестовый товар', 'model'=>'RE-MC', 'quantity'=>1, 'price'=>517, 'total'=>517, 'tax'=>0, 'reward'=>0]],
	'totals'=>[['extension'=>'opencart','code'=>'total','title'=>'Итого','value'=>517,'sort_order'=>1]]
];
foreach (['payment','shipping'] as $prefix) {
	foreach (['address_id'=>0, 'firstname'=>'Тест', 'lastname'=>'Заказ', 'company'=>'', 'address_1'=>'', 'address_2'=>'', 'city'=>'',
		'postcode'=>'', 'country'=>'', 'country_id'=>0, 'zone'=>'', 'zone_id'=>0, 'address_format'=>'', 'custom_field'=>[],
		'method'=>['name'=>'Тест','code'=>$prefix === 'payment' ? 'cod.cod' : 'flat.flat']] as $key=>$value) {
		$order[$prefix . '_' . $key] = $value;
	}
}
check(inbox('messages')['total'] === 0, 'Expected a fresh SMTP server');
$id = $model->addOrder($order);
$model->addHistory($id, 1, '', false);
$model->addHistory($id, 2, 'Передан в обработку', true);
$model->addHistory($id, 3, 'Без уведомления', false);
check((int)$model->getOrder($id)['order_status_id'] === 3, 'Last status');
$messages = inbox('messages');
check($messages['total'] === 3, 'Expected exactly three messages');
$types = [];
foreach ($messages['messages'] as $item) {
	$msg = inbox('message/' . rawurlencode($item['ID']));
	check($msg['From']['Address'] === 'store@example.invalid' && count($msg['To']) === 1, 'Envelope');
	check(str_contains($msg['Subject'], (string)$id) && preg_match('/[а-я]/ui', $msg['Subject']), 'Russian subject with order ID');
	$body = html_entity_decode(strip_tags($msg['HTML']), ENT_QUOTES, 'UTF-8');
	check(!str_contains($body, 'Без уведомления'), 'Unwanted alert');
	$history = str_contains($body, 'Передан в обработку');
	if (!$history) check(str_contains($body, 'Тестовый товар') && str_contains($body, '517'), 'Product and total');
	$types[] = $msg['To'][0]['Address'] . ($history ? ':history' : ':order');
}
sort($types);
check($types === ['buyer@example.invalid:history','buyer@example.invalid:order','store@example.invalid:order'], 'Wrong recipients');
echo "OK mail order, alert, status and silent update\n";
