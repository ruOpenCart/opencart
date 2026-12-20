<?php
/**
 * Ставит тему AI Simple (SHOP_THEME=ai_simple) и пакеты из SHOP_PACKAGES в магазин на оригинальном OpenCart.
 * Файлы уже подключены ссылками extension/<код> (start.sh), поэтому загрузка через установщик не нужна:
 * вход в админку и extension/<тип>.install для основного расширения пакета, как кнопка «Установить».
 * Уже установленные расширения пропускаются, поэтому скрипт запускается при каждом старте.
 * Общий статус <тип>_<код>_status включается, если его читает код расширения. Тема при первой установке
 * становится темой магазина. Запускается из start.sh при работающем Apache.
 */

declare(strict_types=1);

const BASE = 'http://127.0.0.1/';
const TYPES = ['analytics', 'captcha', 'currency', 'dashboard', 'feed', 'fraud', 'language', 'marketplace', 'module', 'other', 'payment', 'report', 'shipping', 'theme', 'total'];

$db = new mysqli((string)getenv('SHOP_DB_HOST'), 'root', 'opencart', 'opencart');
$db->set_charset('utf8mb4');

// startup/extension берёт пути языков, шаблонов и классов из реестра пакетов.
// Регистрируем ссылки до входа в админку, в том числе на существующих томах.
foreach (glob('/var/www/html/extension/ocn_*', GLOB_ONLYDIR) as $directory) {
	$code = basename($directory);

	if (!is_link($directory) || !is_file($directory . '/install.json') || !preg_match('/^ocn_[a-z0-9_]+$/', $code)) {
		continue;
	}

	$manifest = json_decode(file_get_contents($directory . '/install.json'), true, 512, JSON_THROW_ON_ERROR);
	$existing = $db->query("SELECT extension_install_id, version FROM oc_extension_install WHERE code = '{$code}'")->fetch_assoc();

	if ($existing) {
		// Ссылка сразу показывает новую сборку. Не меняем записи ZIP штатного установщика.
		if ($existing['version'] !== $manifest['version']) {
			$sync = $db->prepare('UPDATE oc_extension_install SET version = ?
				WHERE extension_install_id = ? AND extension_id = 0 AND extension_download_id = 0
				AND NOT EXISTS (SELECT 1 FROM oc_extension_path WHERE extension_install_id = ?)');
			$sync->bind_param('sii', $manifest['version'], $existing['extension_install_id'], $existing['extension_install_id']);
			$sync->execute();
			$sync->close();
		}

		continue;
	}

	$description = $manifest['description'] ?? '';
	$statement = $db->prepare('INSERT INTO oc_extension_install
		(extension_id, extension_download_id, name, description, code, version, author, link, status, date_added)
		VALUES (0, 0, ?, ?, ?, ?, ?, ?, 1, NOW())');
	$statement->bind_param('ssssss', $manifest['name'], $description, $code, $manifest['version'], $manifest['author'], $manifest['link']);
	$statement->execute();
	$statement->close();
}

$jar = tempnam(sys_get_temp_dir(), 'ocn-jar-');
$token = '';
$failed = 0;

$codes = preg_split('/[\s,]+/', trim((string)getenv('SHOP_PACKAGES')), -1, PREG_SPLIT_NO_EMPTY);

if (getenv('SHOP_THEME') === 'ai_simple') {
	array_unshift($codes, 'ocn_theme_ai_simple');
}

foreach (array_unique($codes) as $code) {
	if (!preg_match('/^ocn_[a-z0-9_]+$/', $code) || !is_dir('/var/www/html/extension/' . $code)) {
		fwrite(STDERR, $code . ': нет каталога extension/' . $code . ' (нужен ocn/<имя>/' . $code . '.ocmod)' . PHP_EOL);
		$failed++;
		continue;
	}

	foreach (mainExtensions($code) as [$type, $name]) {
		$found = $db->query("SELECT 1 FROM oc_extension WHERE extension = '{$code}' AND type = '{$type}' AND code = '{$name}'")->num_rows;

		if ($found) {
			continue;
		}

		if ($token === '') {
			$token = login($jar);
		}

		[$status, $body] = request($jar, BASE . 'admin/index.php?route=extension/' . $type . '.install&user_token=' . $token . '&extension=' . $code . '&code=' . $name);
		$json = json_decode($body, true);

		if (!is_array($json) || isset($json['error'])) {
			fwrite(STDERR, $code . ': ' . $type . '/' . $name . ' не установлен, ответ ' . $status . ': ' . mb_substr(trim(strip_tags($body)), 0, 300) . PHP_EOL);
			$failed++;
			continue;
		}

		$source = (string)file_get_contents('/var/www/html/extension/' . $code . '/admin/controller/' . $type . '/' . $name . '.php');
		$settings = [];

		if (str_contains($source, $type . '_' . $name . '_status')) {
			$settings[] = [$type . '_' . $name, $type . '_' . $name . '_status', '1'];
		}

		if ($type === 'theme') {
			$settings[] = ['config', 'config_theme', $name];
		}

		foreach ($settings as [$group, $key, $value]) {
			$db->query("DELETE FROM oc_setting WHERE store_id = 0 AND `key` = '{$key}'");
			$db->query("INSERT INTO oc_setting SET store_id = 0, code = '{$group}', `key` = '{$key}', value = '{$value}', serialized = 0");
		}

		echo $code . ': ' . $type . '/' . $name . ' установлен' . ($settings ? ', включён' : '') . PHP_EOL;
	}
}

@unlink($jar);
exit($failed ? 1 : 0);

/**
 * Основные расширения пакета: admin/controller/<тип>/<код>.php; из нескольких — то, чьим именем кончается код
 * пакета (ocn_slider → module/slider), как в ocn/re/install-test.php.
 *
 * @return list<array{0:string,1:string}>
 */
function mainExtensions(string $code): array {
	$found = [];

	foreach (glob('/var/www/html/extension/' . $code . '/admin/controller/*/*.php') ?: [] as $file) {
		$type = basename(dirname($file));
		$name = basename($file, '.php');

		if (in_array($type, TYPES, true) && preg_match('/^[a-z0-9_]+$/', $name)) {
			$found[] = [$type, $name];
		}
	}

	if (count($found) > 1) {
		$main = array_values(array_filter($found, fn($item) => $item[1] === $code || str_ends_with($code, '_' . $item[1])));
		$found = $main ?: $found;
	}

	return $found;
}

function request(string $jar, string $url, ?string $post = null): array {
	$curl = curl_init($url);

	curl_setopt_array($curl, [
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_COOKIEJAR      => $jar,
		CURLOPT_COOKIEFILE     => $jar,
		CURLOPT_TIMEOUT        => 120,
		// Админка пишет user agent в журнал входов.
		CURLOPT_USERAGENT      => 'ocn-docker',
	]);

	if ($post !== null) {
		curl_setopt($curl, CURLOPT_POST, true);
		curl_setopt($curl, CURLOPT_POSTFIELDS, $post);
	}

	$body = (string)curl_exec($curl);
	$status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);

	return [$status, $body];
}

function login(string $jar): string {
	for ($i = 0; $i < 30 && request($jar, BASE)[0] === 0; $i++) {
		sleep(1);
	}

	[$status, $body] = request($jar, BASE . 'admin/index.php?route=common/login');

	if (preg_match('/login_token=([A-Za-z0-9]+)/', $body, $match)) {
		[, $body] = request($jar, BASE . 'admin/index.php?route=common/login.login&login_token=' . $match[1], http_build_query(['username' => 'admin', 'password' => 'admin']));

		if (preg_match('/user_token=([A-Za-z0-9]+)/', $body, $match)) {
			return $match[1];
		}
	}

	fwrite(STDERR, 'Вход в админку не удался (ответ ' . $status . ')' . PHP_EOL);
	exit(1);
}
