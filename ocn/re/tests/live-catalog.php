<?php
declare(strict_types=1);
// Deliberately no auto_prepend_file or mock transport. Only the initial beta ZIP is mounted.
const OCN_TEST_LIBRARY = true;
require __DIR__ . '/stable-upgrade.php';
const BETA = '1.0.0-beta.22';
const BETA_SHA = 'f5495e89b9b4526d7265996acf0a4d8c912ef3210a5065a3e28209d5d3881fc6';
const TARGETS = ['ocn_updater' => '1.0.0', 'ocn_admin' => '1.1.0', 'ocn_seo' => '1.1.0', 'ocn_theme_ai_simple' => '1.1.0'];

function executeAction(mysqli $db, string $code, string $action): void {
	$last = (int)$db->query('SELECT MAX(id) FROM oc_ocn_update_log')->fetch_row()[0];
	perform($code, $action);
	$rows = $db->query("SELECT issue FROM oc_ocn_update_log WHERE id>$last AND operation='$action' AND code='$code'")->fetch_all();
	check($rows === [['']], "$action $code: " . ($rows[0][0] ?? 'not logged'));
}

try {
	$stage = $argv[1] ?? '';
	check(in_array($stage, ['setup', 'before', 'after', 'rollback'], true), 'Invalid stage');
	check(!ini_get('auto_prepend_file') && !is_file('/input/transport.php'), 'Mock transport present');
	$password = getenv('RE_INSPECT');
	check(is_string($password) && strlen($password) >= 12, 'Use a disposable test password');
	if ($stage === 'setup') {
		check(hash_file('sha256', '/input/ocn_updater.ocmod.zip') === BETA_SHA, 'Unexpected beta ZIP');
		setup();
		foreach (['config.php', 'admin/config.php'] as $file) {
			$config = str_replace('http://localhost/', 'http://127.0.0.1:4386/', file_get_contents($file));
			check((bool)file_put_contents($file, $config), 'Config');
		}
	}
	require 'admin/config.php';
	check(HTTP_SERVER === 'http://127.0.0.1:4386/admin/' && DB_HOSTNAME === 'db', 'Isolated shop only');
	$db = new mysqli(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE);
	if ($stage === 'setup') {
		$stmt = $db->prepare("UPDATE oc_user SET password=? WHERE username='admin'");
		$stmt->execute([password_hash($password, PASSWORD_DEFAULT)]);
		check($stmt->affected_rows === 1, 'Fixture login');
		exit;
	}
	$curl = curl_init();
	$token = null;
	check(preg_match('/login_token=([A-Za-z0-9]+)/', request('common/login'), $match) === 1, 'Login');
	$reply = api('common/login.login', ['login_token' => $match[1]], http_build_query(['username' => 'admin', 'password' => $password]));
	$token = params($reply['redirect'] ?? '')['user_token'] ?? '';
	check($token !== '', 'Login failed');
	if ($stage === 'before') {
		request('common/dashboard', [], null, 302);
		request('common/dashboard');
		installPackage('updater', 'other');
	}
	require_once DIR_EXTENSION . 'ocn_updater/system/library/components.php';
	$settings = static fn() => $db->query("SELECT store_id,code,`key`,value FROM oc_setting
		WHERE code IN ('other_admin','other_seo','theme_ai_simple') ORDER BY store_id,code,`key`")->fetch_all();
	$baseline = '/tmp/original.json';
	if ($stage === 'before') {
		smoke();
		echo "PASS installed beta Updater, editors and storefront\n";
		exit;
	}
	if ($stage === 'after') {
		$state = ['settings' => $settings(), 'core' => hash_file('sha256', 'system/startup.php')];
		check(count(array_unique(array_column($state['settings'], 1))) === 3, 'Original settings');
		foreach (TARGETS as $code => $_) {
			$state['zip'][$code] = hash_file('sha256', \OcnUpdater\Tree::archive($code));
			verifyPackage($db, $code, $code === 'ocn_updater' ? BETA : '1.0.0', $state['zip'][$code]);
		}
		check((bool)file_put_contents($baseline, json_encode($state, JSON_THROW_ON_ERROR)), 'Baseline');
		$since = $db->query('SELECT UTC_TIMESTAMP()')->fetch_row()[0];
		request(UPDATER . '.refresh', [], '', 303);
		$rows = $db->query("SELECT code,report FROM oc_ocn_releases WHERE checked >= '$since'")->fetch_all(MYSQLI_ASSOC);
		$reports = array_column($rows, 'report', 'code');
		$release = json_decode(file_get_contents('/input/release.json'), true, 64, JSON_THROW_ON_ERROR);
		$packages = array_column($release['packages'], null, 'code');
		foreach (TARGETS as $code => $version) {
			$report = json_decode($reports[$code] ?? '{}', true, 8, JSON_THROW_ON_ERROR);
			check(($report['version'] ?? '') === $version, "Expected $code $version in live catalog");
			check($packages[$code]['version'] === $version && $report['asset'] === $packages[$code]['url']
				&& $report['sha256'] === $packages[$code]['sha256'], "$code mismatch with release.json");
			echo "$code $version ", $report['sha256'], "\n";
		}
		foreach (TARGETS as $code => $version) {
			executeAction($db, $code, 'preview');
			executeAction($db, $code, 'update');
			verifyPackage($db, $code, $version, $packages[$code]['sha256']);
			$previous = $db->query("SELECT previous FROM oc_ocn_snapshots WHERE code='$code' AND slot='last'")->fetch_row();
			check(($previous[0] ?? '') === ($code === 'ocn_updater' ? BETA : '1.0.0'), "$code rollback point");
		}
		toggleTheme($db, true);
	} else {
		$state = json_decode(file_get_contents($baseline), true, 16, JSON_THROW_ON_ERROR);
		toggleTheme($db, false);
		foreach (array_reverse(TARGETS) as $code => $_) {
			executeAction($db, $code, 'restore');
			verifyPackage($db, $code, $code === 'ocn_updater' ? BETA : '1.0.0', $state['zip'][$code]);
			check(!$db->query("SELECT slot FROM oc_ocn_snapshots WHERE code='$code'")->num_rows, "$code stale rollback point");
		}
	}
	smoke();
	checkEvents($db);
	check(hash_file('sha256', 'system/startup.php') === $state['core'], 'Core changed');
	$current = $settings();
	foreach ($state['settings'] as $row) check(in_array($row, $current, true), 'Setting changed');
	check(!$db->query("SELECT code FROM oc_ocn_snapshots WHERE slot='pending'")->num_rows, 'Interrupted operation');
	echo "PASS $stage, original settings, events, core, editors and storefront\n";
} catch (Throwable $e) {
	fwrite(STDERR, get_class($e) . ' line ' . $e->getLine() . ' ' . ($e instanceof RuntimeException ? $e->getMessage() : '') . PHP_EOL);
	exit(1);
}
