<?php
/**
 * Ставит тему AI Simple в только что установленный оригинальный магазин (сервис vanilla-shop).
 * Файлы темы уже лежат в extension/ocn_theme_ai_simple (подключены из ocn/theme), поэтому загрузка через
 * установщик не нужна: вход в админку, extension/theme.install, затем тема магазина и её статус в настройках,
 * как их сохраняет админка. Запускается из start.sh при работающем Apache.
 */

declare(strict_types=1);

const BASE = 'http://127.0.0.1/';
const EXTENSION = 'ocn_theme_ai_simple';
const CODE = 'ai_simple';

$jar = tempnam(sys_get_temp_dir(), 'ocn-jar-');

function request(string $jar, string $url, ?string $post = null): array {
	$curl = curl_init($url);

	curl_setopt_array($curl, [
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_COOKIEJAR      => $jar,
		CURLOPT_COOKIEFILE     => $jar,
		CURLOPT_TIMEOUT        => 120,
		// Админка пишет user agent в журнал входов.
		CURLOPT_USERAGENT      => 'ocn-vanilla',
	]);

	if ($post !== null) {
		curl_setopt($curl, CURLOPT_POST, true);
		curl_setopt($curl, CURLOPT_POSTFIELDS, $post);
	}

	$body = (string)curl_exec($curl);
	$status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
	curl_close($curl);

	return [$status, $body];
}

function stop(string $message): never {
	fwrite(STDERR, 'Тема не установлена: ' . $message . PHP_EOL);
	exit(1);
}

for ($i = 0; $i < 30 && request($jar, BASE)[0] === 0; $i++) {
	sleep(1);
}

[$status, $body] = request($jar, BASE . 'admin/index.php?route=common/login');

if (!preg_match('/login_token=([A-Za-z0-9]+)/', $body, $match)) {
	stop('страница входа ответила ' . $status . ' без login_token');
}

[, $body] = request($jar, BASE . 'admin/index.php?route=common/login.login&login_token=' . $match[1], http_build_query(['username' => 'admin', 'password' => 'admin']));

if (!preg_match('/user_token=([A-Za-z0-9]+)/', $body, $match)) {
	stop('вход в админку: ' . mb_substr(strip_tags($body), 0, 300));
}

[$status, $body] = request($jar, BASE . 'admin/index.php?route=extension/theme.install&user_token=' . $match[1] . '&extension=' . EXTENSION . '&code=' . CODE);
$json = json_decode($body, true);

if (!is_array($json) || isset($json['error'])) {
	stop('extension/theme.install ответил ' . $status . ': ' . mb_substr(strip_tags($body), 0, 300));
}

$db = new mysqli('vanilla-db', 'root', 'opencart', 'opencart');

foreach ([['config', 'config_theme', CODE], ['theme_' . CODE, 'theme_' . CODE . '_status', '1']] as [$code, $key, $value]) {
	$db->query("DELETE FROM oc_setting WHERE store_id = 0 AND `key` = '{$key}'");
	$db->query("INSERT INTO oc_setting SET store_id = 0, code = '{$code}', `key` = '{$key}', value = '{$value}', serialized = 0");
}

@unlink($jar);
echo 'Тема AI Simple установлена и включена' . PHP_EOL;
