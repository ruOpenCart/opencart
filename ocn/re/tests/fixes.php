<?php
// Run with: php ocn/re/tests/fixes.php [upload directory]
declare(strict_types=1);

use Opencart\System\Engine\Registry;
use Opencart\Admin\Controller\Ocn\Fixes as Admin;
use Opencart\Catalog\Controller\Ocn\Fixes as Catalog;
use Opencart\Catalog\Controller\Api\ShippingMethod;

$root = $argv[1] ?? dirname(__DIR__, 3) . '/upload';
foreach (['system/engine/registry', 'system/engine/controller', 'system/library/language', 'catalog/controller/api/shipping_method', 'admin/controller/ocn/fixes', 'catalog/controller/ocn/fixes'] as $file) {
	require "$root/$file.php";
}
define('VERSION', '4.1.0.4');
define('OCN_RE_VERSION', VERSION . '.RE2');
function check(bool $passed, string $message): void {
	if (!$passed) {
		throw new RuntimeException($message);
	}
}

$r = new Registry();
$stub = new class {
	public array $server = [], $post = [], $get = [], $data = ['customer' => [], 'shipping_address' => [], 'currency' => 'RUB'], $calls = [];
	public function language(string $route): void {}
	public function model(string $route): void {}
	public string $theme = 'basic';
	public string $locale = 'en-gb';
	public function get(string $key): string { if ($key === 'config_language_admin') return $this->locale; return $key === 'config_theme' ? $this->theme : $key; }
	public function hasShipping(): bool { return true; }
	public function calculate(float $price): float { return $price; }
	public function format(float $price): string { return (string)$price; }
	public function getExtensionByCode(string $type, string $code): array { return ['extension' => 'demo', 'code' => $code]; }
	public function controller(string $route, string $currency): void { $this->calls[] = [$route, $currency]; }
};
foreach (['request', 'session', 'cart', 'config', 'tax', 'currency', 'language', 'load', 'model_setting_extension'] as $key) {
	$r->set($key, $stub);
}
$catalog = new Catalog($r);
$route = 'checkout/checkout';
$parts = ['register', 'payment_address', 'shipping_address', 'shipping_method', 'payment_method'];
$html = ['header' => '<head></head><div id="container">'];
foreach ($parts as $part) {
	$html[$part] = file_get_contents("$root/catalog/view/template/checkout/$part.twig");
}
$test = $html;
$catalog->checkoutQueue($route, $test);
$joined = implode('', $test);
check(substr_count($joined, "ocnCheckoutLoad('#checkout-confirm',") === 8, 'checkout totals');
check(substr_count($joined, 'id="re-checkout-layout"') === 1, 'stock checkout footer');
check(substr_count($joined, "ocnCheckoutLoad('#cart',") === 1, 'cart refresh');
check(substr_count($joined, 'function ocnCheckoutLoad(') === 1, 'queue helper');
$once = $test;
$catalog->checkoutQueue($route, $test);
check($test === $once, 'duplicate queue with standalone patch');
$stub->theme = 'ai_simple';
$test = $html;
$catalog->checkoutQueue($route, $test);
check($test === $html, 'AI Simple must keep its own queue');
$stub->theme = 'basic';
$test = ['payment_method' => '<p>Custom</p>'];
$catalog->checkoutQueue($route, $test);
check($test === ['payment_method' => '<p>Custom</p>'], 'no stock checkout calls');

$shipping = new ShippingMethod($r);
$route = 'api/shipping_method';
$args = [];
foreach ([[0,0,true], ['0','0',true], ['15.50',0,true], [0,1,true], [12,2,true], ['',0,false], [null,0,false], [-1,0,false], ['abc',0,false], ['1e999',0,false], [1,'',false], [1,'1.2',false], [1,-1,false], [1,[],false]] as [$cost,$tax,$valid]) {
	$stub->post = ['shipping_method' => ['code' => 'test.flat', 'name' => 'Test', 'cost' => $cost, 'tax_class_id' => $tax]];
	$catalog->shipping($route, $args);
	$result = $shipping->index();
	check(isset($result['success']) === $valid, 'shipping validation');
	if ($valid) {
		$method = $stub->data['shipping_method'];
		check($method['cost'] === (float)$cost && $method['tax_class_id'] === (int)$tax, 'wrong amounts');
	}
}

$admin = new Admin($r);
$args = [];
$route = 'marketplace/promotion';
$admin->promotion($route, $args);
check($route === 'ocn/fixes.emptyPromotion' && $admin->emptyPromotion() === '', 'skip recommendations before HTTP');
$route = 'extension/ocn_privacy/other/privacy.nothing';
$admin->promotion($route, $args);
check($route === 'extension/ocn_privacy/other/privacy.nothing', 'keep privacy decision');
$route = 'marketplace/marketplace_list';
$items = ['extensions' => ['demo'], 'promotions' => ['sponsor']];
$admin->featured($route, $items);
check($items === ['extensions' => ['demo'], 'promotions' => []], 'keep regular marketplace results');
$route = 'common/footer';
foreach (['', 'Версия ', 'Version '] as $label) {
	$stub->locale = $label === 'Версия ' ? 'ru-ru' : 'en-gb';
	$footer = ['text_version' => $label ? $label . VERSION . ' · PHP 8.1' : ''];
	$admin->footer($route, $footer);
	$admin->footer($route, $footer);
	check($footer['text_version'] === ($label ? 'OpenCart ' . VERSION . ($label === 'Версия ' ? ' · Сборка ' : ' · Build ') . 'RE2 · PHP 8.1' : ''), 'admin version or visibility');
}
$route = 'common/login.login';
$admin->agent($route, $args);
check($stub->server['HTTP_USER_AGENT'] === '', 'missing agent');
$stub->server['HTTP_USER_AGENT'] = 'Test';
$admin->agent($route, $args);
check($stub->server['HTTP_USER_AGENT'] === 'Test', 'existing agent');
foreach (['tool/upgrade' => 'notice', 'tool/upgrade.download' => 'blocked', 'tool/upgrade.install' => 'blocked'] as $route => $method) {
	$admin->upgrade($route, $args);
	check($route === 'ocn/fixes.' . $method, 'updater');
}
$route = 'setting/setting.editSetting';
$output = null;
foreach ([['other_admin', []], ['config', ['config_currency' => 'USD'], 1], ['config', ['config_currency' => 'EUR', 'config_currency_engine' => 'cbr']]] as $args) {
	$admin->currency($route, $args, $output);
}
check($stub->calls === [['extension/demo/currency/cbr.currency', 'EUR']], 'incorrect currency event');
require "$root/admin/controller/ocn/retention.php";
define('DB_PREFIX', 'test_');
define('DIR_LANGUAGE', "$root/admin/language/");
$r->set('db', $events = new class {
	public array $rows = [];
	public function query(string $sql): object {
		check(str_contains($sql, 'status=1'), 'Only active retention events');
		return (object)['rows' => $this->rows];
	}
});
$retention = new Opencart\Admin\Controller\Ocn\Retention($r);
$route = 'marketplace/extension';
$args = ['user_token' => 'fixture'];
$all = [];
foreach (['ui' => 'admin/view/marketplace/extension/after', 'before' => 'admin/controller/extension/*/before', 'after' => 'admin/controller/extension/*/after'] as $method => $trigger) {
	$all[$method] = ['code' => 're_retention_' . $method, 'trigger' => $trigger, 'action' => 'ocn/retention.' . $method];
}
foreach (array_keys($all) as $missing) {
	$events->rows = array_diff_key($all, [$missing => true]);
	$html = '<body></body>';
	$retention->ui($route, $args, $html);
	check($html === '<body></body>', 'No retention prompt without ' . $missing);
}
$events->rows = $all;
$retention->ui($route, $args, $html);
check(substr_count($html, 'view/javascript/ocn/retention.js') === 1, 'Load retention prompt with all three events');
check(str_contains($html, 'data-manager="index.php?route=extension/module.snapshots&amp;user_token=fixture"'), 'Manager endpoint');
$route = 'extension/module.snapshots';
$retention->before($route, $args);
check($route === 'ocn/retention.manager', 'Manager route');
// Read-only accounts must not download raw settings, activate an extension or purge snapshots.
$r->set('user', new class {
	public function hasPermission(string $mode, string $route): bool {
		return $mode === 'access';
	}
});
$r->set('response', $response = new class {
	public string $body = '';
	public function addHeader(string $header): void {}
	public function setOutput(string $body): void { $this->body = $body; }
});
$r->set('request', $stub);
$stub->get = ['route' => 'extension/module.snapshots'];
$stub->server = ['REQUEST_METHOD' => 'POST'];
foreach (['ru-ru', 'en-gb'] as $lang) {
	$r->set('config', new class($lang) {
		public function __construct(private string $lang) {}
		public function get(string $key): string { return $this->lang; }
	});
	$_ = [];
	require DIR_LANGUAGE . $lang . '/ocn/retention.php';
	foreach (['export', 'restore', 'purge', 'preview', 'import', 'rollback', 'discardUndo', 'policy'] as $action) {
		$stub->post = ['action' => $action, 'target' => 'ocn_slider/module/slider', 'ocn_risk_ack' => '1'];
		$response->body = '';
		$retention->manager();
		check((json_decode($response->body, true)['error'] ?? null) === $_['error_manager_access'], "Read-only $lang $action");
	}
}
echo "OK: checkout queue, shipping API, login, updater, currency, retention events\n";
