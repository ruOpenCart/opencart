<?php
declare(strict_types=1);
// Run only from backup6.py in the disposable shop container.
if (PHP_SAPI !== 'cli' || __DIR__ !== '/input' || getcwd() !== '/var/www/html'
	|| getenv('OCN_BACKUP_DIR') !== '/var/www/vault' || getenv('OCN_RESTORE_DATABASE') !== 'probe') exit(2);

const SAMPLE = "Тест №6 \u{1f4e6}";
const UPDATER = 'extension/ocn_updater/other/updater';
const BACKUP = 'extension/ocn_backup/module/backup';

function check(bool $ok, string $message): void {
	if (!$ok) throw new RuntimeException($message);
}

function setup(): void {
	$pass = getenv('RE6_SECRET');
	check((bool)preg_match('/^[a-f0-9]{16}$/D', $pass) && !is_file('config.php'), 'Fixture only');
	check(hash_file('sha256', '/input/re1.zip') === '7eff40765a1a3a764a9a9fb0a8d4402f7fda778d5a847164c0f035cc1c9ff5fb', 'Unexpected RE1');
	exec('unzip -q /input/re1.zip "upload/*" -d /tmp && cp -a /tmp/upload/. .', $ignored, $result);
	check($result === 0, 'RE1 extraction');
	$archive = new ZipArchive;
	check($archive->open('/input/re2.zip', ZipArchive::RDONLY) === true, 'RE2 reader');
	foreach (['updater', 'backup'] as $name) {
		$file = "ocn_$name.ocmod.zip";
		$bytes = $archive->getFromName('upload/system/storage/marketplace/' . $file);
		check($bytes && file_put_contents('/tmp/' . $file, $bytes) === strlen($bytes), 'Missing ' . $file);
		file_put_contents('/tmp/re6-digests', "$name " . hash('sha256', $bytes) . PHP_EOL, FILE_APPEND);
	}
	$zip = new ZipArchive;
	check($zip->open('/tmp/ocn_backup.ocmod.zip') === true, 'Backup reader');
	check($zip->getFromName('system/guard.php') === $archive->getFromName('upload/extension/ocn_backup/system/guard.php'), 'Guard differs');
	check(file_put_contents('/tmp/re6-guard.php', $zip->getFromName('system/guard.php')) > 0, 'Guard');
	copy('config-dist.php', 'config.php');
	copy('admin/config-dist.php', 'admin/config.php');
	exec('php install/cli_install.php install --username admin --password "$RE6_SECRET" --email qa@example.test'
		. ' --http_server http://localhost/ --language ru-ru --db_driver mysqli --db_hostname db --db_username root'
		. ' --db_password "$RE6_SECRET" --db_database opencart --db_port 3306 --db_prefix oc_'
		. ' --countries cis --demo 1 --seo_url 1 --install all >/tmp/setup.log', $ignored, $result);
	check($result === 0 && str_contains(file_get_contents('/tmp/setup.log'), 'SUCCESS'), 'RE1 install');
	rename('install', '/tmp/installed');
	$db = new mysqli('db', 'root', $pass, 'opencart');
	$db->query("CREATE DATABASE probe CHARACTER SET utf8mb4");
	$trial = $db->real_escape_string(getenv('OCN_RESTORE_PASSWORD'));
	$db->query("CREATE USER 'trial'@'%' IDENTIFIED BY '$trial'");
	$db->query("GRANT SELECT, CREATE, INSERT, UPDATE, DELETE ON probe.* TO 'trial'@'%'");
	$db->set_charset('utf8mb4');
	$db->query("CREATE TABLE oc_qa_encoding (code CHAR(12) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
		label VARCHAR(64) NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
	$db->query("INSERT INTO oc_qa_encoding VALUES ('AbC-123.4567', '" . SAMPLE . "')");
	check($db->query("INSERT INTO oc_order SET total=123.45,order_status_id=1,date_added=NOW(),date_modified=NOW()"), 'Order fixture');
	$db->query("INSERT INTO oc_order_product SET order_id=" . $db->insert_id . ", product_id=40,quantity=1,name='QA Backup',total=123.45");
	file_put_contents('image/catalog/qa-re6.png', file_get_contents('image/catalog/cart.png'));
	file_put_contents('system/storage/upload/qa-re6.txt', 'Qa document');
	foreach (['/var/www/vault','/var/www/trial'] as $dir) {
		check(mkdir($dir, 0700) && chown($dir, 'www-data'), 'Private directory');
	}
	exec('chown -R www-data:www-data /var/www/html', $ignored, $result);
	check($result === 0, 'Owner');
	file_put_contents('/usr/local/etc/php/conf.d/re6-guard.ini', "auto_prepend_file=/tmp/re6-guard.php\n");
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

function rehearse(string $target): void {
	require_once 'extension/ocn_backup/system/library/rehearsal.php';
	$config = [
		'host' => 'db', 'port' => 3306, 'user' => 'trial', 'password' => getenv('OCN_RESTORE_PASSWORD'),
		'database' => 'probe', 'prefix' => 'oc_', 'url' => 'http://127.0.0.1:4430/'
	];
	\OcnBackup\Rehearsal::configure($target, $config);
	// Smoke lints admin/index.php. Additionally request the actual login form on loopback.
	$server = proc_open([PHP_BINARY, '-d', 'auto_prepend_file=', '-S', '127.0.0.1:4430'], [
		['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']
	], $pipes, "$target/web", []);
	check(is_resource($server), 'Trial server');
	try {
		$admin = curl_init($config['url'] . 'admin/index.php?route=common/login');
		curl_setopt_array($admin, [CURLOPT_RETURNTRANSFER => true, CURLOPT_PROXY => '', CURLOPT_TIMEOUT => 20]);
		for ($i = 0; $i < 50; $i++) {
			usleep(100000);
			check(proc_get_status($server)['running'], 'Trial server exited');
			$body = curl_exec($admin);
			if (curl_errno($admin) !== CURLE_COULDNT_CONNECT) {
				break;
			}
		}
		check(curl_getinfo($admin, CURLINFO_RESPONSE_CODE) === 200 && is_string($body)
			&& dom($body)->query('//form[@id="form-login" and .//input[@name="username"] and .//input[@name="password"]]')->length === 1,
			'Trial login form');
		curl_setopt($admin, CURLOPT_URL, $config['url']);
		$home = curl_exec($admin);
		check(curl_getinfo($admin, CURLINFO_RESPONSE_CODE) === 200 && is_string($home)
			&& str_contains($home, 'id="common-home"') && str_contains($home, '</html>'), 'Trial storefront');
		echo "PASS recovered RE1 HTTP storefront and admin login\n";
	} finally {
		proc_terminate($server);
		proc_close($server);
	}
	\OcnBackup\Rehearsal::smoke($target, $config);
	echo "PASS Rehearsal::smoke\n";
}

ini_set('display_errors', '0');
ini_set('zend.exception_ignore_args', '1');
try {
	if (($argv[1] ?? '') === 'setup') {
		setup();
		exit;
	}
	readfile('/tmp/re6-digests');
	require 'admin/config.php';
	$curl = curl_init();
	$token = null;
	check(preg_match('/login_token=([A-Za-z0-9]+)/', request('common/login'), $match) === 1, 'login');
	$reply = api('common/login.login', ['login_token' => $match[1]], http_build_query(['username' => 'admin', 'password' => DB_PASSWORD]));
	$token = params($reply['redirect'] ?? '')['user_token'] ?? '';
	check($token !== '', 'Token');
	installPackage('updater', 'other');
	installPackage('backup', 'module');
	$page = dom(request(UPDATER));
	check($page->query('//*[@id="ocn-backup-policy"]')->length === 1, 'Backup policy');
	$revision = $page->evaluate('string(//form[.//*[@id="confirm-apply"]]//input[@name="revision"]/@value)');
	check(strlen($revision) === 64, 'Revision');
	$post = ['confirm' => '1', 'revision' => $revision];
	request(UPDATER . '.apply', [], http_build_query($post), 303);
	check(str_contains(file_get_contents('system/startup.php'), '4.1.0.4.RE1'), 'Early patch');
	foreach (['WEBROOT' => dirname(DIR_APPLICATION), 'ADMIN' => rtrim(DIR_APPLICATION, '/'),
		'STORAGE' => rtrim(DIR_STORAGE, '/'), 'DB_HOST' => DB_HOSTNAME, 'DB_PORT' => DB_PORT,
		'DB_DATABASE' => DB_DATABASE, 'PREFIX' => DB_PREFIX, 'DB_USER' => DB_USERNAME,
		'DB_PASSWORD' => DB_PASSWORD, 'CORE_VERSION' => '4.1.0.4'] as $name => $value) {
		putenv("OCN_$name=$value");
	}
	exec('php extension/ocn_backup/system/update.php worker', $lines, $code);
	check(!$code && (json_decode(end($lines), true)['state'] ?? '') === 'ready', 'Worker not ready');
	echo "Backup worker ready\n";
	$page = dom(request(UPDATER));
	$nonce = $page->evaluate('string(//input[@name="point_confirm" and @data-target="re"]/@value)');
	check(strlen($nonce) === 64, 'Point confirmation');
	request(UPDATER . '.apply', [], http_build_query($post + ['point_confirm' => $nonce]), 303);
	$page = dom(request(UPDATER));
	$id = $page->evaluate('string(//*[@id="ocn-backup-result"]/code)');
	check($id && str_contains(file_get_contents('system/startup.php'), '4.1.0.4.RE2'), 'Patch failure');
	echo "RE2 upgrade OK\n";
	$csrf = dom(request(BACKUP))->evaluate('string(//*[@id="ocn-backup"]/@data-csrf)');
	$copies = api(BACKUP . '.api', [], http_build_query(['csrf' => $csrf, 'action' => 'status']))['copies'];
	check(count($copies) === 1 && $copies[0]['id'] === $id && $copies[0]['profile'] === 'full'
		&& $copies[0]['consistency'] === 'frozen', 'Missing full frozen snapshot');
	$target = getenv('OCN_RESTORE_DIR');
	$probe = new mysqli('db', 'trial', getenv('OCN_RESTORE_PASSWORD'), 'probe');
	check($probe->query('SHOW TABLES')->num_rows === 0 && count(scandir($target)) === 2, 'Nonempty trial target');
	$restored = api(BACKUP . '.api', [], http_build_query(['csrf' => $csrf, 'action' => 'restore', 'id' => $id, 'digest' => $copies[0]['sha256']]));
	check($restored['restored'] === $id, 'Restore failure');
	$dir = getenv('OCN_BACKUP_DIR') . '/' . $id;
	$meta = json_decode(file_get_contents($dir . '/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
	require_once 'extension/ocn_backup/system/library/files.php';
	$count = 0;
	foreach (\OcnBackup\Files::entries($dir, $meta['files']) as $path => $entry) {
		check(hash_file('sha256', "$target/$path") === $entry['sha256'], 'Bad file');
		$count++;
	}
	foreach ($meta['tables'] as $name => $table) {
		check((int)$probe->query("SELECT COUNT(*) FROM `$name`")->fetch_row()[0] === $table['rows'], 'Row count');
	}
	check(str_contains(file_get_contents("$target/web/system/startup.php"), '4.1.0.4.RE1'), 'Recovered core');
	check($probe->query("SELECT version FROM oc_extension_install WHERE code='ocn_admin'")->fetch_row()[0] === '1.0.0', 'Recovered Admin');
	check($probe->query("SELECT COUNT(*) FROM oc_order_product WHERE name='QA Backup' AND total=123.45")->fetch_row()[0] === '1', 'Order');
	check(hash_file('sha256', "$target/web/image/catalog/qa-re6.png") === hash_file('sha256', 'image/catalog/cart.png'), 'Image');
	check(file_get_contents("$target/storage/upload/qa-re6.txt") === 'Qa document', 'Document');
	$probe->set_charset('utf8mb4');
	check($probe->query("SELECT code, label, COLLATION(code), CHARSET(label) FROM oc_qa_encoding")->fetch_row()
		=== ['AbC-123.4567', SAMPLE, 'ascii_bin', 'utf8mb4'], 'Mixed ASCII and UTF-8 round trip');
	echo "PASS ASCII CHAR COLLATE ascii_bin and utf8mb4\n";
	rehearse($target);
	check(str_contains(file_get_contents('system/startup.php'), '4.1.0.4.RE2'), 'Live shop changed');
	$front = curl_init('http://localhost/');
	curl_setopt_array($front, [CURLOPT_RETURNTRANSFER => true, CURLOPT_PROXY => '', CURLOPT_TIMEOUT => 20]);
	$html = curl_exec($front);
	check(curl_getinfo($front, CURLINFO_RESPONSE_CODE) === 200 && is_string($html)
		&& str_contains($html, '</html>'), 'Live storefront');
	echo "PASS recovered RE1, $count files, ", count($meta['tables']), " tables, order, image, upload. Live RE2 intact.\n";
} catch (Throwable $e) {
	fwrite(STDERR, get_class($e) . ' line ' . $e->getLine() . ' ' . ($e instanceof RuntimeException ? $e->getMessage() : '') . PHP_EOL);
	exit(1);
}
