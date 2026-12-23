<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || getenv('RE_UPGRADE_TEST') !== '1' || !is_file(__DIR__ . '/../build/re3-up-4394/upload/config.php')) {
	http_response_code(404);
	exit(2);
}

const UPDATER = 'extension/ocn_updater/other/updater';

function check(bool $ok, string $message): void {
	if (!$ok) {
		throw new RuntimeException($message);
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
	global $curl, $port, $token;
	// Reconstruct each URL locally. Never send session credentials to a URL supplied by HTML or JSON.
	$url = "http://localhost:$port/admin/index.php?route=$route&" . http_build_query(['user_token' => $token] + $query);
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

function installPackage(): void {
	$zip = dirname(__DIR__, 2) . '/updater/dist/ocn_updater.ocmod.zip';
	check(is_readable($zip), 'Build the updater ZIP first');
	$reply = api('marketplace/installer.upload', [], ['file' => new CURLFile($zip, 'application/zip', basename($zip))]);
	check(!empty($reply['success']), 'Upload failed');
	echo "upload OK\n";

	$id = 0;
	for ($page = 1; $page <= 20 && !$id; $page++) {
		$list = dom(request('marketplace/installer.list', ['sort' => 'date_added', 'order' => 'DESC', 'page' => $page]));
		$modal = $list->evaluate('string(//div[starts-with(@id,"extension-install-")][.//input[@value="ocn_updater"]]/@id)');
		if (preg_match('/^extension-install-(\d+)$/D', $modal, $match)) {
			$id = (int)$match[1];
		}
		if (!$list->query('//a[contains(@href,"page=")]')->length) {
			break;
		}
	}
	check($id > 0, 'ocn_updater missing from installer list');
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
	$reply = api('extension/other.install', ['extension' => 'ocn_updater', 'code' => 'updater']);
	check(!empty($reply['success']), 'Extension install failed');
	echo "other.install OK\n";
}

function inspectPage(bool $changed = false): array {
	$page = dom(request(UPDATER));
	$alerts = '//*[@id="content"]//*[@role="alert"]';
	$success = $page->query($alerts . '[contains(@class,"alert-success")]')->length > 0;
	foreach ($page->query($alerts . '|//*[@id="updater-state"]|//section[@aria-labelledby="updater-state"]//dd|//details/summary|//li[.//span[contains(@class,"text-bg-danger")]]/div/strong') as $node) {
		echo trim(preg_replace('/\s+/u', ' ', $node->textContent)) . PHP_EOL;
	}
	check($page->query('//*[@id="updater-state"]')->length === 1, 'Updater inspection unavailable');
	$forms = [];
	foreach ($page->query('//section[@aria-labelledby="updater-actions"]//form[@method="post"]') as $form) {
		$route = params($form->getAttribute('action'))['route'] ?? '';
		if (in_array($route, [UPDATER . '.apply', UPDATER . '.rollback'], true)) {
			$revision = $page->evaluate('string(.//input[@name="revision"]/@value)', $form);
			$confirm = $page->evaluate('string(.//input[@name="confirm" and @type="checkbox" and not(@disabled)]/@value)', $form);
			check(preg_match('/^[a-f0-9]{64}$/D', $revision) === 1 && $confirm === '1', 'Invalid form');
			$forms[substr($route, strlen(UPDATER) + 1)] = compact('revision', 'confirm');
		}
	}
	echo 'actions: ' . (implode(', ', array_keys($forms)) ?: '-') . PHP_EOL;
	check(!$changed || $success, 'No success notice after POST');
	return $forms;
}

try {
	[, $port, $action] = $argv + [1 => '', 2 => ''];
	check($argc === 3 && in_array($port, ['4394'], true) && in_array($action, ['install', 'status', 'apply', 'rollback', 'slider', 'keep', 'restore'], true),
		'Usage: php upgrade3.php 4394 install|status|apply|rollback|slider|keep|restore');
	$curl = curl_init();
	$token = null;
	check((bool)preg_match('/login_token=([A-Za-z0-9]+)/', request('common/login'), $match), 'Login form unavailable');
	$reply = api('common/login.login', ['login_token' => $match[1]], http_build_query([
		'username' => getenv('OCN_QA_USER'), 'password' => getenv('OCN_QA_PASS')
	]));
	$token = params($reply['redirect'] ?? '')['user_token'] ?? '';
	check(is_string($token) && $token !== '', 'Login failed');
	if (in_array($action, ['keep', 'restore'], true)) {
		$args = ['extension' => 'ocn_slider', 'code' => 'slider'];
		if ($action === 'keep') {
			$response = api('extension/module.uninstall', $args, http_build_query(['ocn_risk_ack' => '1', 'ocn_keep' => '1']));
		} else {
			$response = api('extension/module.install', $args);
		}
		check(!empty($response['success']), 'Missing confirmation');
		echo "OK $action\n";
		exit;
	}
	if ($action === 'slider') {
		$editor = 'extension/ocn_slider/module/slider';
		$input = ['name' => 'RE slider', 'status' => 1, 'slide' => [['image' => 'no_image.png', 'enabled' => 1]]];
		$id = (int)api("$editor.save", [], http_build_query($input))['module_id'];
		check($id > 0, 'Missing slider');
		api("$editor.save", [], http_build_query(['module_id' => $id, 'name' => 'RE slider updated'] + $input));
		api("$editor.settingsHistory", [], http_build_query(['kind' => 'slider', 'id' => $id, 'action' => 'backup']));
		echo "OK slider and history $id\n";
		exit;
	}
	if ($action === 'install') {
		installPackage();
	}
	$forms = inspectPage();
	if ($action === 'apply' || $action === 'rollback') {
		check(isset($forms[$action]), "$action unavailable");
		request(UPDATER . '.' . $action, [], http_build_query($forms[$action]), 303);
		inspectPage(true);
	}
} catch (Throwable $error) {
	fwrite(STDERR, ($error instanceof RuntimeException ? $error->getMessage() : get_class($error)) . "\n");
	exit(1);
}
