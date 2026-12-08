<?php
/**
 * Чистая установка архива сборки в Docker и проверка, что магазин открывается.
 *
 * php ocn/re/install-test.php [архив.zip] [--language=ru-ru] [--countries=cis|ru|all] [--no-demo]
 *                             [--no-seo-url] [--port=8095] [--keep] [--web]
 *
 * По умолчанию берётся ocn/re/dist/opencart-<OCN_RE_VERSION>.zip. Архив распаковывается
 * в ocn/re/build/install-test, поднимается отдельный проект ocn-re-install-test
 * (MySQL 5.7 и образ из tools/), установка идёт через install/cli_install.php.
 * Проверяется:
 *   - витрина и админка отвечают 200 без PHP-ошибок;
 *   - в базе нужный язык;
 *   - включены выбранные страны, демо-товары есть или их нет;
 *   - на русской установке у России 89 субъектов;
 *   - ЧПУ включены, .htaccess создан и ссылка с главной в виде ЧПУ открывается, адрес через index.php
 *     переадресуется на ЧПУ (с --no-seo-url — выключены);
 *   - галочка согласия и баннер cookie на русской установке;
 *   - canonical, Open Graph и разметка Organization на главной, noindex на поиске;
 *   - карта сайта, её первая часть и robots.txt; ненайденный адрес в журнале 404, а они — нет.
 * После проверки стенд удаляется; с --keep остаётся открытым на http://localhost:<порт>/.
 *
 * --web: магазин не ставится, стенд остаётся для установки через браузер (http://localhost:<порт>/install/).
 * Данные базы для формы: хост db, пользователь root, пароль opencart, база opencart.
 */

declare(strict_types=1);

require __DIR__ . DIRECTORY_SEPARATOR . 'check.php';

$reDir = str_replace('\\', '/', realpath(__DIR__));
$root = dirname($reDir, 2);
$compose = $reDir . '/install-test/compose.yml';
$target = $reDir . '/build/install-test';
$usage = 'php ocn/re/install-test.php [архив.zip] [--language=ru-ru] [--countries=cis|ru|all] [--no-demo] [--no-seo-url] [--port=8095] [--keep] [--web]';

$options = ['zip' => '', 'language' => 'ru-ru', 'countries' => '', 'demo' => true, 'seo_url' => true, 'port' => '8095', 'keep' => false, 'web' => false];

foreach (array_slice($argv, 1) as $arg) {
	if ($arg === '--keep') {
		$options['keep'] = true;
	} elseif ($arg === '--web') {
		$options['web'] = true;
	} elseif ($arg === '--no-demo') {
		$options['demo'] = false;
	} elseif ($arg === '--no-seo-url') {
		$options['seo_url'] = false;
	} elseif (preg_match('/^--(language|port|countries)=(.+)$/', $arg, $match)) {
		$options[$match[1]] = $match[2];
	} elseif (!str_starts_with($arg, '-') && $options['zip'] === '') {
		$options['zip'] = $arg;
	} else {
		fail("Неизвестный аргумент: {$arg}\n{$usage}");
	}
}

if (!preg_match('/^[a-z]{2}-[a-z]{2}$/', $options['language']) || !ctype_digit($options['port'])) {
	fail('Язык в виде ru-ru, порт — число.');
}

if (!in_array($options['countries'], ['', 'cis', 'ru', 'all'], true)) {
	fail('Страны: cis, ru или all.');
}

// Так же выбирает установщик, если страны не заданы.
$countries = $options['countries'] !== '' ? $options['countries'] : ($options['language'] === 'ru-ru' ? 'cis' : 'all');

if ($options['zip'] === '') {
	$version = readReVersion((string)file_get_contents($root . '/upload/system/startup.php'));
	$options['zip'] = $reDir . '/dist/opencart-' . $version . '.zip';
}

if (!is_file($options['zip'])) {
	fail('Нет архива ' . $options['zip'] . '. Сначала: php ocn/re/build.php');
}

putenv('RE_TEST_PORT=' . $options['port']);
$base = 'http://localhost:' . $options['port'] . '/';

// Стенд прошлого запуска мог остаться.
docker(['compose', '-f', $compose, 'down', '-v', '--remove-orphans'], false);

fwrite(STDOUT, 'Распаковка ' . basename($options['zip']) . PHP_EOL);
clearDir($target);
(new PharData($options['zip']))->extractTo($target, null, true);

if (!is_file($target . '/upload/install/cli_install.php')) {
	fail('В архиве нет upload/install/cli_install.php');
}

fwrite(STDOUT, 'Запуск стенда' . PHP_EOL);
docker(['compose', '-f', $compose, 'up', '-d', '--wait']);

$prepare = [
	'cd /var/www/html',
	'cp config-dist.php config.php',
	'cp admin/config-dist.php admin/config.php',
];

if ($options['web']) {
	docker(['compose', '-f', $compose, 'exec', '-T', 'web', 'bash', '-c', implode(' && ', array_merge($prepare, ['chown -R www-data:www-data .']))]);

	fwrite(STDOUT, PHP_EOL . 'Установщик: ' . $base . 'install/' . PHP_EOL);
	fwrite(STDOUT, 'База: хост db, пользователь root, пароль opencart, база opencart.' . PHP_EOL);
	fwrite(STDOUT, 'Остановить: docker compose -f ocn/re/install-test/compose.yml down -v' . PHP_EOL);
	exit(0);
}

$errors = [];

try {
	$install = implode(' && ', array_merge($prepare, [
		'php install/cli_install.php install --username admin --password admin --email email@example.com'
			. ' --http_server ' . $base . ' --language ' . $options['language']
			. ' --db_driver mysqli --db_hostname db --db_username root --db_password opencart'
			. ' --db_database opencart --db_port 3306 --db_prefix oc_'
			. ' --countries ' . $countries . ' --demo ' . ($options['demo'] ? '1' : '0')
			. ' --seo_url ' . ($options['seo_url'] ? '1' : '0'),
		'chown -R www-data:www-data system/storage image',
	]));

	$output = docker(['compose', '-f', $compose, 'exec', '-T', 'web', 'bash', '-c', $install], false);
	fwrite(STDOUT, trim($output) . PHP_EOL);

	if (!str_contains($output, 'SUCCESS')) {
		$errors[] = 'установка не прошла';
	} else {
		foreach (['' => 'витрина', 'admin/' => 'админка'] as $path => $label) {
			[$status, $body] = httpGet($base . $path);
			$title = preg_match('#<title>([^<]*)</title>#u', $body, $match) ? trim($match[1]) : '';
			fwrite(STDOUT, $label . ': ' . $status . ' «' . $title . '»' . PHP_EOL);

			if ($status !== 200) {
				$errors[] = $label . ' ответила ' . $status;
			}

			if (preg_match('/(Fatal error|Parse error|Warning:|Notice:|Deprecated:)/', $body, $match)) {
				$errors[] = $label . ': на странице «' . $match[1] . '»';
			}

			// Заголовок админки берётся из языкового файла: на русском он должен быть русским.
			if ($path === 'admin/' && $options['language'] === 'ru-ru' && !preg_match('/\p{Cyrillic}/u', $title)) {
				$errors[] = 'админка не на русском: «' . $title . '»';
			}
		}

		$sql = "SELECT code, extension, status FROM oc_language;"
			. " SELECT `key`, value FROM oc_setting WHERE `key` IN ('config_language_catalog','config_language_admin','config_country_id','config_zone_id','config_currency','config_timezone','config_seo_url');"
			. " SELECT i.code, i.version, i.status, COUNT(p.path) AS paths FROM oc_extension_install i LEFT JOIN oc_extension_path p ON p.extension_install_id = i.extension_install_id GROUP BY i.extension_install_id;"
			. " SELECT code, symbol_right, decimal_place, value, status FROM oc_currency;"
			. " SELECT (SELECT COUNT(*) FROM oc_country WHERE status = 1) AS countries_on, (SELECT COUNT(*) FROM oc_country) AS countries, (SELECT COUNT(*) FROM oc_zone WHERE country_id = 176) AS ru_zones, (SELECT COUNT(*) FROM oc_product) AS products, (SELECT COUNT(*) FROM oc_category) AS categories, (SELECT COUNT(*) FROM oc_module) AS modules;";
		$db = docker(['compose', '-f', $compose, 'exec', '-T', 'db', 'mysql', '-uroot', '-popencart', 'opencart', '-e', $sql], false);
		fwrite(STDOUT, trim(preg_replace('/^mysql: \[Warning\].*$/m', '', $db)) . PHP_EOL);

		if (!preg_match('/^' . preg_quote($options['language'], '/') . '\t/m', $db)) {
			$errors[] = 'в oc_language нет ' . $options['language'];
		}

		if (!preg_match('/^countries_on\tcountries\tru_zones\tproducts\tcategories\tmodules\r?\n(\d+)\t(\d+)\t(\d+)\t(\d+)\t(\d+)\t(\d+)/m', $db, $count)) {
			$errors[] = 'не прочитаны счётчики стран и товаров';
		} else {
			$expected = ['cis' => 10, 'ru' => 1, 'all' => (int)$count[2]][$countries];

			if ((int)$count[1] !== $expected) {
				$errors[] = 'включено стран: ' . $count[1] . ', ожидалось ' . $expected . ' (' . $countries . ')';
			}

			if ($options['language'] === 'ru-ru' && (int)$count[3] !== 89) {
				$errors[] = 'субъектов РФ: ' . $count[3] . ', ожидалось 89';
			}

			if ($options['demo'] && (int)$count[4] === 0) {
				$errors[] = 'нет демо-товаров';
			}

			if (!$options['demo'] && ((int)$count[4] + (int)$count[5]) !== 0) {
				$errors[] = 'демо-данные остались: товаров ' . $count[4] . ', категорий ' . $count[5];
			}
		}

		// ЧПУ: .htaccess создан установщиком, ссылки с главной без index.php открываются.
		$htaccess = is_file($target . '/upload/.htaccess');

		if (!preg_match('/^config_seo_url	(\d)/m', $db, $seo) || ($seo[1] === '1') !== $options['seo_url'] || $htaccess !== $options['seo_url']) {
			$errors[] = 'ЧПУ: config_seo_url ' . ($seo[1] ?? '?') . ', .htaccess ' . ($htaccess ? 'есть' : 'нет') . ', ожидалось ' . ($options['seo_url'] ? 'включены' : 'выключены');
		}

		if ($options['seo_url']) {
			[, $home] = httpGet($base);
			preg_match_all('#href="(' . preg_quote($base, '#') . '[^"?]+)"#', $home, $links);
			$links = array_values(array_filter(array_unique($links[1]), fn($link) => !preg_match('#\.(css|js|png|jpe?g|webp|svg|ico)$#', $link)));

			if (!$links) {
				$errors[] = 'на главной нет ссылок в виде ЧПУ';
			}

			foreach (array_slice($links, 0, 5) as $link) {
				[$status] = httpGet($link);
				fwrite(STDOUT, 'ЧПУ: ' . $status . ' ' . $link . PHP_EOL);

				if ($status !== 200) {
					$errors[] = 'ЧПУ ' . $link . ' ответила ' . $status;
				}
			}

			// Маршрутизатор ЧПУ (ocn_seo): адрес через index.php переадресуется на ЧПУ страницы.
			[$status, $location] = httpRedirect($base . 'index.php?route=information/information&information_id=1');
			fwrite(STDOUT, '301: ' . $status . ' ' . $location . PHP_EOL);

			if ($status !== 301 || !str_starts_with($location, $base) || str_contains($location, 'route=') || httpGet($location)[0] !== 200) {
				$errors[] = 'index.php?route=information/information ответил ' . $status . ' ' . $location . ', ожидалась 301 на открывающийся ЧПУ';
			}
		}

		// Поиск по каталогу работает и с демо-данными, и без них.
		[$status, $body] = httpGet($base . 'index.php?route=product/search&search=a&language=' . $options['language']);

		if ($status !== 200 || preg_match('/(Fatal error|Warning:|Notice:)/', $body)) {
			$errors[] = 'поиск ответил ' . $status . ' или с ошибкой PHP';
		}

		// Согласие на обработку ПДн (ocn_privacy): галочка в регистрации есть только там, где есть
		// страница согласия из русских данных установки.
		[$status, $body] = httpGet($base . 'index.php?route=account/register&language=' . $options['language']);
		$consent = str_contains($body, 'name="ocn_consent"');
		$expected = $options['language'] === 'ru-ru';

		if ($status !== 200 || $consent !== $expected) {
			$errors[] = 'регистрация ответила ' . $status . ', галочка согласия ' . ($consent ? 'есть' : 'нет') . ', ожидалось ' . ($expected ? 'есть' : 'нет');
		}

		// Баннер cookie: на русской установке включён страницей 7 и с текстом ocn_privacy.
		$banner = str_contains($body, 'id="cookie"') && str_contains($body, 'cookie.confirm');
		$text = str_contains($body, 'Только необходимые');

		if ($banner !== $expected || $text !== $expected) {
			$errors[] = 'баннер cookie ' . ($banner ? 'есть' : 'нет') . ($text ? ' с текстом ocn_privacy' : '') . ', ожидалось ' . ($expected ? 'есть с текстом ocn_privacy' : 'нет');
		}

		// Мета-теги (ocn_seo): canonical главной и Open Graph, noindex на поиске.
		[, $body] = httpGet($base);

		if (!str_contains($body, 'href="' . $base . '" rel="canonical"') || !str_contains($body, 'property="og:site_name"')) {
			$errors[] = 'на главной нет canonical на корень магазина или Open Graph';
		}

		if (!str_contains($body, '"@type":"Organization"')) {
			$errors[] = 'на главной нет разметки Organization';
		}

		[, $body] = httpGet($base . 'index.php?route=product/search&search=a&language=' . $options['language']);

		if (!str_contains($body, '<meta name="robots" content="noindex, follow"/>')) {
			$errors[] = 'на поиске нет noindex';
		}

		// Карта сайта и robots.txt (ocn_seo): файла robots.txt в архиве нет, оба адреса отдаёт OpenCart.
		// Без ЧПУ сервер не передаёт /sitemap.xml в OpenCart, карта открывается через index.php.
		$sitemap = $options['seo_url'] ? $base . 'sitemap.xml' : $base . 'index.php?route=extension/ocn_seo/other/sitemap';

		[$status, $body] = httpGet($sitemap);

		if ($status !== 200 || !str_contains($body, '<sitemapindex') || !preg_match('#<loc>([^<]+)</loc>#', $body, $part)) {
			$errors[] = 'карта сайта ' . $sitemap . ' ответила ' . $status . ' без списка частей';
		} else {
			[$status, $body] = httpGet(html_entity_decode($part[1], ENT_QUOTES | ENT_XML1, 'UTF-8'));
			fwrite(STDOUT, 'Карта сайта: ' . $status . ' ' . $part[1] . ', адресов ' . substr_count($body, '<url>') . PHP_EOL);

			if ($status !== 200 || !substr_count($body, '<url>')) {
				$errors[] = 'часть карты сайта ' . $part[1] . ' ответила ' . $status . ' без адресов';
			}
		}

		if ($options['seo_url']) {
			[$status, $body] = httpGet($base . 'robots.txt');

			if ($status !== 200 || !str_contains($body, 'Sitemap: ' . $base . 'sitemap.xml')) {
				$errors[] = 'robots.txt ответил ' . $status . ' без строки Sitemap';
			}

			// Журнал 404 (ocn_seo): ненайденный адрес попадает в журнал, карта сайта и robots.txt — нет.
			[$status] = httpGet($base . 'install-test-missing');

			$log = docker(['compose', '-f', $compose, 'exec', '-T', 'db', 'mysql', '-uroot', '-popencart', 'opencart', '-N', '-e', "SELECT `url` FROM `oc_ocn_seo_not_found` ORDER BY `url`"], false);
			$log = array_values(array_filter(array_map('trim', explode("\n", preg_replace('/^mysql: \[Warning\].*$/m', '', $log)))));

			fwrite(STDOUT, 'Журнал 404: ' . $status . ', адреса: ' . implode(', ', $log) . PHP_EOL);

			if ($status !== 404 || $log != ['/install-test-missing']) {
				$errors[] = 'журнал 404 ведётся неверно: ' . ($log ? implode(', ', $log) : 'пуст');
			}
		}
	}
} finally {
	if ($options['keep']) {
		fwrite(STDOUT, PHP_EOL . 'Стенд оставлен: ' . $base . ' (admin / admin).' . PHP_EOL);
		fwrite(STDOUT, 'Остановить: docker compose -f ocn/re/install-test/compose.yml down -v' . PHP_EOL);
	} else {
		docker(['compose', '-f', $compose, 'down', '-v'], false);
	}
}

if ($errors) {
	fail("Проверка установки не прошла:\n  " . implode("\n  ", $errors));
}

fwrite(STDOUT, 'Установка прошла.' . PHP_EOL);
exit(0);

// ---------------------------------------------------------------------------

/**
 * @param list<string> $args
 */
function docker(array $args, bool $strict = true): string {
	$process = proc_open(array_merge(['docker'], $args), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

	if (!is_resource($process)) {
		fail('Не удалось запустить docker.');
	}

	$stdout = (string)stream_get_contents($pipes[1]);
	$stderr = (string)stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);
	$code = proc_close($process);

	if ($strict && $code !== 0) {
		fail('docker ' . implode(' ', array_slice($args, 0, 4)) . ":\n" . trim($stderr));
	}

	return $stdout . $stderr;
}

/**
 * @return array{0:int,1:string}
 */
function httpGet(string $url): array {
	$context = stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 60]]);
	$body = @file_get_contents($url, false, $context);
	$status = 0;

	foreach ($http_response_header ?? [] as $header) {
		if (preg_match('#^HTTP/\S+\s+(\d{3})#', $header, $match)) {
			$status = (int)$match[1];
		}
	}

	return [$status, (string)$body];
}

/**
 * Код ответа и Location без перехода по переадресации.
 */
function httpRedirect(string $url): array {
	$context = stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 60, 'follow_location' => 0]]);
	@file_get_contents($url, false, $context);
	$status = 0;
	$location = '';

	foreach ($http_response_header ?? [] as $header) {
		if (preg_match('#^HTTP/\S+\s+(\d{3})#', $header, $match)) {
			$status = (int)$match[1];
		} elseif (stripos($header, 'Location:') === 0) {
			$location = trim(substr($header, 9));
		}
	}

	return [$status, $location];
}

function clearDir(string $dir): void {
	if (is_dir($dir)) {
		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
			RecursiveIteratorIterator::CHILD_FIRST
		);

		foreach ($iterator as $item) {
			$item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
		}
	} elseif (!mkdir($dir, 0777, true) && !is_dir($dir)) {
		fail('Не удалось создать ' . $dir);
	}
}
