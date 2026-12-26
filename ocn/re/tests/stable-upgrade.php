<?php
declare(strict_types=1);
// Run only from stable-upgrade.py in the disposable shop container.
if (PHP_SAPI !== 'cli' || __DIR__ !== '/input' || getcwd() !== '/var/www/html'
	|| getenv('STABLE_TEST') !== '1') exit(2);

const UPDATER = 'extension/ocn_updater/other/updater';
const EDITORS = ['ocn_admin' => 'other/admin', 'ocn_seo' => 'other/seo', 'ocn_theme_ai_simple' => 'theme/ai_simple'];

function check(bool $ok, string $message): void {
	if (!$ok) throw new RuntimeException($message);
}

function setup(): void {
	$pass = getenv('RE6_SECRET');
	check((bool)preg_match('/^[a-f0-9]{16}$/D', $pass) && !is_file('config.php'), 'Fixture only');
	check(hash_file('sha256', '/input/re1.zip') === '7eff40765a1a3a764a9a9fb0a8d4402f7fda778d5a847164c0f035cc1c9ff5fb', 'Unexpected RE1');
	exec('unzip -q /input/re1.zip "upload/*" -d /tmp && cp -a /tmp/upload/. .', $ignored, $result);
	check($result === 0, 'RE1 extraction');
	check(copy('/input/ocn_updater.ocmod.zip', '/tmp/ocn_updater.ocmod.zip'), 'Updater ZIP');
	copy('config-dist.php', 'config.php');
	copy('admin/config-dist.php', 'admin/config.php');
	exec('php install/cli_install.php install --username admin --password "$RE6_SECRET" --email qa@example.test'
		. ' --http_server http://localhost/ --language ru-ru --db_driver mysqli --db_hostname db --db_username root'
		. ' --db_password "$RE6_SECRET" --db_database opencart --db_port 3306 --db_prefix oc_'
		. ' --countries cis --demo 1 --seo_url 1 --install all >/tmp/setup.log', $ignored, $result);
	check($result === 0 && str_contains(file_get_contents('/tmp/setup.log'), 'SUCCESS'), 'RE1 install');
	rename('install', '/tmp/installed');
	exec('chown -R www-data:www-data /var/www/html', $ignored, $result);
	check($result === 0, 'Owner');
	if (!defined('OCN_TEST_LIBRARY')) {
		file_put_contents('/usr/local/etc/php/conf.d/fixture.ini', "auto_prepend_file=/input/transport.php\n");
	}
}

function dom(string $html): DOMXPath {
	$doc = new DOMDocument();
	$doc->loadHTML('<?xml encoding="utf-8"?>' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
	return new DOMXPath($doc);
}

function params(string $href): array {
	parse_str((string)parse_url(html_entity_decode($href, ENT_QUOTES, 'UTF-8'), PHP_URL_QUERY), $params);
	return $params;
}

function request(string $route, array $query = [], array|string|null $post = null, int $expect = 200): string {
	global $curl, $token;
	// Reconstruct each URL locally. Never send session credentials to a URL supplied by HTML or JSON.
	$url = "http://localhost/admin/index.php?route=$route&" . http_build_query(['user_token' => $token] + $query);
	curl_reset($curl);
	curl_setopt_array($curl, [
		CURLOPT_URL => $url, CURLOPT_COOKIEFILE => '', CURLOPT_USERAGENT => 'ocn-updater-qa',
		CURLOPT_PROXY => '', CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4, CURLOPT_RETURNTRANSFER => true,
		CURLOPT_FOLLOWLOCATION => false, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 300
	]);
	if ($post !== null) {
		curl_setopt($curl, CURLOPT_POSTFIELDS, $post);
	}
	$body = curl_exec($curl);
	$status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
	check(is_string($body) && $status === $expect, "$route HTTP $status, curl " . curl_errno($curl));
	if ($expect === 303) {
		check((params((string)curl_getinfo($curl, CURLINFO_REDIRECT_URL))['route'] ?? '') === UPDATER, 'Unexpected redirect');
	}
	return $body;
}

function api(string $route, array $query = [], array|string|null $post = null): array {
	$data = json_decode(request($route, $query, $post), true);
	check(is_array($data), "$route invalid JSON");
	check(empty($data['error']), "$route rejected the request");
	return $data;
}

function installPackage(string $code, string $type): void {
	$package = 'ocn_' . $code;
	$zip = '/tmp/' . $package . '.ocmod.zip';
	check(is_readable($zip), 'Missing fixture ZIP');
	$reply = api('marketplace/installer.upload', [], ['file' => new CURLFile($zip, 'application/zip', basename($zip))]);
	check(!empty($reply['success']), 'Upload failed');
	echo "upload OK\n";

	$id = 0;
	for ($page = 1; $page <= 20 && !$id; $page++) {
		$list = dom(request('marketplace/installer.list', ['sort' => 'date_added', 'order' => 'DESC', 'page' => $page]));
		$modal = $list->evaluate('string(//div[starts-with(@id,"extension-install-")][.//input[@value="' . $package . '"]]/@id)');
		if (preg_match('/^extension-install-(\d+)$/D', $modal, $match)) {
			$id = (int)$match[1];
		}
		if (!$list->query('//a[contains(@href,"page=")]')->length) {
			break;
		}
	}
	check($id > 0, $package . ' missing from installer list');
	$route = 'marketplace/installer.install';
	$query = ['extension_install_id' => $id, 'page' => 1];
	for ($step = 0; $step < 500; $step++) {
		$reply = api($route, $query);
		if ($route === 'marketplace/installer.xml') {
			break;
		}
		$query = params($reply['next'] ?? '');
		$route = $query['route'] ?? '';
		check(in_array($route, ['marketplace/installer.install', 'marketplace/installer.xml'], true)
			&& (int)($query['extension_install_id'] ?? 0) === $id, 'Unexpected installer step');
	}
	check($step < 500 && !empty($reply['success']), 'Files/XML failed');
	echo "files + XML OK\n";
	$reply = api("extension/$type.install", ['extension' => $package, 'code' => $code]);
	check(!empty($reply['success']), 'Extension install failed');
	echo "$package installed\n";
}

function verifyPackage(mysqli $db, string $code, string $version, string $digest): void {
	$file = \OcnUpdater\Tree::archive($code);
	check(hash_file('sha256', $file) === $digest, "$code $version ZIP");
	$package = new \OcnUpdater\Package($file, $code, $version);
	\OcnUpdater\Tree::verify($code, $package);
	$row = $db->query("SELECT extension_install_id, version FROM oc_extension_install WHERE code='$code'")->fetch_assoc();
	check($row && $row['version'] === $version, "$code registry");
	$id = (int)$row['extension_install_id'];
	$paths = [$code => true];
	foreach ($package->files as $name => $_) {
		for ($path = "$code/$name"; !isset($paths[$path]); $path = dirname($path)) {
			$paths[$path] = true;
		}
	}
	$rows = $db->query("SELECT path FROM oc_extension_path WHERE extension_install_id=$id")->fetch_all();
	check(count($rows) === count($paths) && !array_diff(array_keys($paths), array_column($rows, 0)), "$code paths");
	$mods = $db->query("SELECT version,xml,status FROM oc_modification WHERE extension_install_id=$id")->fetch_all();
	check($mods === ($package->xml === '' ? [] : [[$version, $package->xml, '0']]), "$code OCMOD");
	echo "$code $version ZIP, ", count($package->files), " files, registry and XML OK\n";
}

function checkEvents(mysqli $db): void {
	$events = $db->query("SELECT code, `trigger`, action FROM oc_event WHERE status=1");
	foreach ($events as $event) {
		[, $code] = explode('/', $event['action']) + ['', ''];
		if (!isset(EDITORS[$code])) continue;
		$app = explode('/', $event['trigger'])[0];
		$controller = explode('.', $event['action'])[0];
		$path = str_replace("extension/$code/", "extension/$code/$app/controller/", $controller);
		check(is_file("$path.php"), "Missing controller $path");
	}
}

function toggleTheme(mysqli $db, bool $enable): void {
	$id = (int)$db->query("SELECT m.modification_id FROM oc_modification m JOIN oc_extension_install i
		USING (extension_install_id) WHERE i.code='ocn_theme_ai_simple'")->fetch_row()[0];
	check($id > 0, 'Theme modification');
	$action = $enable ? 'enable' : 'disable';
	check(!empty(api('marketplace/modification.' . $action, ['modification_id' => $id])['success']), "OCMOD $action");
	check(!empty(api('marketplace/modification.refresh')['success']), 'OCMOD refresh');
	clearstatcache();
	check(is_file('extension/ocmod/system/engine/loader.php') === $enable, 'OCMOD cache');
	echo "Theme OCMOD $action + refresh OK\n";
}

function smoke(): void {
	foreach (EDITORS as $code => $route) {
		$html = request("extension/$code/$route", ['store_id' => 0]);
		check(str_contains($html, '</html>') && str_contains($html, 'OCN'), "$code editor");
	}
	$front = curl_init('http://localhost/');
	curl_setopt_array($front, [CURLOPT_RETURNTRANSFER => true, CURLOPT_PROXY => '', CURLOPT_TIMEOUT => 20]);
	$html = curl_exec($front);
	check(curl_getinfo($front, CURLINFO_RESPONSE_CODE) === 200 && is_string($html)
		&& str_contains($html, '</html>') && str_contains($html, 'MacBook'), 'Storefront');
}

function perform(string $code, string $action): void {
	$page = dom(request(UPDATER));
	$revision = $page->evaluate('string(//tr[@data-component="' . $code . '"]//form[@data-action="' . $action . '"]//input[@name="revision"]/@value)');
	check(strlen($revision) === 64, "Missing $action $code");
	request(UPDATER . '.' . $action, [], http_build_query(['code' => $code, 'revision' => $revision, 'confirm' => '1']), 303);
}

ini_set('display_errors', '0');
ini_set('zend.exception_ignore_args', '1');
if (defined('OCN_TEST_LIBRARY')) return;
try {
	if (($argv[1] ?? '') === 'setup') {
		setup();
		exit;
	}
	require 'admin/config.php';
	$curl = curl_init();
	$token = null;
	check(preg_match('/login_token=([A-Za-z0-9]+)/', request('common/login'), $match) === 1, 'login');
	$reply = api('common/login.login', ['login_token' => $match[1]], http_build_query(['username' => 'admin', 'password' => DB_PASSWORD]));
	$token = params($reply['redirect'] ?? '')['user_token'] ?? '';
	check($token !== '', 'Token');
	// RE1 completes queued installs and grants editor permissions on the first dashboard visit.
	request('common/dashboard', [], null, 302);
	request('common/dashboard');
	installPackage('updater', 'other');
	require_once DIR_EXTENSION . 'ocn_updater/system/library/components.php';
	$db = new mysqli(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE);
	$startup = hash_file('sha256', 'system/startup.php');
	check(str_contains(file_get_contents('system/startup.php'), '4.1.0.4.RE1'), 'Expected original RE1');
	$settings = static fn() => $db->query("SELECT store_id,code,`key`,value FROM oc_setting
		WHERE code IN ('other_admin','other_seo','theme_ai_simple') ORDER BY store_id,code,`key`")->fetch_all();
	smoke();
	$original = $settings();
	check(count(array_unique(array_column($original, 1))) === 3, 'Expected existing settings');
	foreach (EDITORS as $code => $_) {
		$old[$code] = hash_file('sha256', \OcnUpdater\Tree::archive($code));
		verifyPackage($db, $code, '1.0.0', $old[$code]);
	}
	// Retain every event unrelated to the 1.1.0 sidebar callback, including locally registered ones.
	$db->query("INSERT INTO oc_event (code,description,`trigger`,action,status,sort_order)
		VALUES ('ocn_admin_sidebar_custom','Fixture','admin/view/qa/sidebar/before','extension/ocn_admin/event/catalog',1,950)");
	$events = static fn() => $db->query("SELECT * FROM oc_event WHERE code <> 'ocn_admin_sidebar' ORDER BY event_id")->fetch_all();
	$before = $events();
	request(UPDATER . '.refresh', [], '', 303);
	toggleTheme($db, true);
	perform('ocn_theme_ai_simple', 'preview');
	check(str_contains(request(UPDATER), 'Пакет несовместим'), 'Expected active XML preview guard');
	foreach (EDITORS as $code => $_) {
		if ($code === 'ocn_theme_ai_simple') toggleTheme($db, false);
		perform($code, 'preview');
		perform($code, 'update');
		verifyPackage($db, $code, '1.1.0', hash_file('sha256', "/input/$code.ocmod.zip"));
	}
	toggleTheme($db, true);
	smoke();
	// First visit to Admin 1.1.0 persists the new menu defaults. Rollback restores files, not user data.
	$expected = array_merge($original, [
		['0', 'other_admin', 'other_admin_menu_grouped', '1'],
		['0', 'other_admin', 'other_admin_menu_items', ''],
		['0', 'other_admin', 'other_admin_menu_mode', 'compact'],
	]);
	sort($expected);
	$current = $settings();
	sort($current);
	check($current === $expected, 'Settings after update');
	checkEvents($db);
	perform('ocn_theme_ai_simple', 'restore');
	check(str_contains(request(UPDATER), 'Пакет несовместим'), 'Expected active XML rollback guard');
	toggleTheme($db, false);
	foreach (array_reverse(EDITORS) as $code => $_) {
		perform($code, 'restore');
		verifyPackage($db, $code, '1.0.0', $old[$code]);
	}
	toggleTheme($db, true);
	smoke();
	check($before === $events(), "Unrelated event changed");
	checkEvents($db);
	$current = $settings();
	sort($current);
	check($current === $expected, 'Settings after rollback');
	check(hash_file('sha256', 'system/startup.php') === $startup, 'Core changed');
	echo "PASS upgrade and rollback, settings, editors and storefront\n";
} catch (Throwable $e) {
	fwrite(STDERR, get_class($e) . ' line ' . $e->getLine() . ' ' . ($e instanceof RuntimeException ? $e->getMessage() : '') . PHP_EOL);
	exit(1);
}
