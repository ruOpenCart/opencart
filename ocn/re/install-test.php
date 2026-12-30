<?php
/**
 * Чистая установка в Docker и проверка, что магазин открывается.
 *
 * php ocn/re/install-test.php [архив.zip] [--language=ru-ru] [--bilingual] [--countries=cis|ru|all] [--no-demo]
 *                             [--no-seo-url] [--port=4140] [--name=ocn-stand-<порт>] [--keep] [--web]
 *                             [--vanilla [--core=4.1.0.4]] [--package=<пакет>.ocmod.zip]...
 *                             [--theme-zip=<тема>.ocmod.zip --theme-code=<код>] [--enable]
 *                             [--copy=all|none|<коды>] [--install=default|all|none|<коды>]
 *                             [--exclude-default=dashboard/map,module/banner]
 *                             [--php=<версия>] [--db=mysql:<версия>|mariadb:<версия>]
 *
 * По умолчанию берётся ocn/re/dist/opencart-<OCN_RE_VERSION>.zip. Архив распаковывается
 * в ocn/re/build/<имя проекта>, поднимается отдельный проект Docker Compose (образ ocn-php из docker/php и база),
 * установка идёт через install/cli_install.php. Версии PHP, базы и ядра по умолчанию — из .env (если есть) или
 * .env.example: PHP_VERSION, DB_IMAGE, OPENCART_CORE.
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
 *
 * --vanilla: ядро из апстрим-тега (git archive <core> upload, по умолчанию 4.1.0.4), без правок RE и без архива
 * сборки, язык en-gb, штатная тема. Проверок RE (страны, ЧПУ, ocn_seo, ocn_privacy) нет.
 * --port и --name: порт сайта (база — на следующем порту) и имя проекта Docker Compose (контейнеры, тома, каталог
 * ocn/re/build/<имя>). Без --port берётся первая свободная пара 4140/4141, 4142/4143 … 4198/4199; имя по умолчанию —
 * ocn-stand-<порт>. Разные порты — стенды работают одновременно; стенд с тем же именем пересоздаётся.
 * --package: после установки магазина войти в админку по HTTP и поставить пакет штатным установщиком расширений
 * (marketplace/installer: загрузка, копирование файлов, XML), затем само расширение в его типе (extension/<тип>.install).
 * Ключ можно повторять. Код расширения — имя файла без .ocmod.zip.
 * --theme-zip и --theme-code: то же для архива темы; тема становится темой магазина (config_theme) и включается.
 * --enable: включить общий статус <тип>_<код>_status у установленных расширений, если его читает код расширения.
 * --copy и --install: какие пакеты архива скопировать и установить, как галочки на шаге 3 установщика. Коды через запятую,
 * например --install=ocn_seo,ocn_slider. Проверяются файлы и строки в базе каждого пакета, а после первого входа в
 * админку — что установились и отложенные модули. Проверки ocn_seo и ocn_privacy идут, только если они установлены.
 * --php: версия PHP образа ocn-php:<версия> (8.1 и новее, например 8.1 или 8.6.1; собирается из docker/php при первом
 * запуске). --db: образ базы, например mysql:8.4, mysql:9.7 или mariadb:11.8. Стенд каждый раз создаётся с пустыми
 * томами, поэтому версии можно менять от запуска к запуску.
 */

declare(strict_types=1);

require __DIR__ . DIRECTORY_SEPARATOR . 'check.php';

$reDir = str_replace('\\', '/', realpath(__DIR__));
$root = dirname($reDir, 2);
$compose = $reDir . '/install-test/compose.yml';
$usage = 'php ocn/re/install-test.php [архив.zip] [--language=ru-ru] [--countries=cis|ru|all] [--no-demo] [--no-seo-url] [--port=4140] [--name=ocn-stand-<порт>] [--keep] [--web]'
	. ' [--vanilla [--core=4.1.0.4]] [--package=<пакет>.ocmod.zip]... [--theme-zip=<тема>.ocmod.zip --theme-code=<код>] [--enable]'
	. ' [--copy=all|none|<коды>] [--install=default|all|none|<коды>] [--exclude-default=<тип/код,...>] [--php=<версия>] [--db=mysql:<версия>|mariadb:<версия>]';

// Версии по умолчанию — те же, что у окружений из compose.yml.
$env = readEnv($root);

$options = [
	'exclude_default' => '',
	'zip' => '', 'language' => '', 'countries' => '', 'demo' => true, 'seo_url' => true, 'port' => '', 'keep' => false, 'web' => false,
	'vanilla' => false, 'core' => $env['OPENCART_CORE'] ?? '4.1.0.4', 'name' => '', 'package' => [], 'theme_zip' => '', 'theme_code' => '', 'enable' => false, 'copy' => '', 'install' => '',
	'php' => $env['PHP_VERSION'] ?? '', 'db' => $env['DB_IMAGE'] ?? '', 'debian' => $env['DEBIAN_RELEASE'] ?? 'trixie',
];

foreach (array_slice($argv, 1) as $arg) {
	if ($arg === '--keep') {
		$options['keep'] = true;
	} elseif ($arg === '--bilingual') {
		$options['bilingual'] = true;
	} elseif ($arg === '--web') {
		$options['web'] = true;
	} elseif ($arg === '--vanilla') {
		$options['vanilla'] = true;
	} elseif ($arg === '--enable') {
		$options['enable'] = true;
	} elseif ($arg === '--no-demo') {
		$options['demo'] = false;
	} elseif ($arg === '--no-seo-url') {
		$options['seo_url'] = false;
	} elseif (preg_match('/^--package=(.+)$/', $arg, $match)) {
		$options['package'][] = $match[1];
	} elseif (preg_match('/^--(language|port|countries|core|name|theme-zip|theme-code|copy|install|exclude-default|php|db)=(.+)$/', $arg, $match)) {
		$options[str_replace('-', '_', $match[1])] = $match[2];
	} elseif (!str_starts_with($arg, '-') && $options['zip'] === '') {
		$options['zip'] = $arg;
	} else {
		fail("Неизвестный аргумент: {$arg}\n{$usage}");
	}
}

if ($options['language'] === '') {
	$options['language'] = $options['vanilla'] ? 'en-gb' : 'ru-ru';
}

if (!preg_match('/^[a-z]{2}-[a-z]{2}$/', $options['language']) || ($options['port'] !== '' && !ctype_digit($options['port']))) {
	fail('Язык в виде ru-ru, порт — число.');
}

if (!in_array($options['countries'], ['', 'cis', 'ru', 'all'], true)) {
	fail('Страны: cis, ru или all.');
}

if ($options['name'] !== '' && !preg_match('/^[a-z0-9][a-z0-9_-]*$/', $options['name'])) {
	fail('Имя проекта: строчные латинские буквы, цифры, «-» и «_».');
}

if ($options['vanilla'] && $options['zip'] !== '') {
	fail('С --vanilla архив сборки не нужен: ядро берётся из тега.');
}

foreach (['copy', 'install'] as $key) {
	if (!preg_match('/^[a-z0-9_,]*$/', $options[$key])) {
		fail('--' . $key . ': all, none, default или коды пакетов через запятую.');
	}

	if ($options['vanilla'] && $options[$key] !== '') {
		fail('--' . $key . ' с --vanilla не используется: в апстримном установщике нет выбора пакетов.');
	}
}

if ($options['exclude_default'] !== '') {
	require_once $root . '/upload/install/ocn_install.php';

	if ($options['vanilla'] || $options['web'] || array_diff(explode(',', $options['exclude_default']), OCN_INSTALL_DEFAULT_EXTENSIONS)) {
		fail('--exclude-default только для CLI сборки RE. Допустимы ' . implode(', ', OCN_INSTALL_DEFAULT_EXTENSIONS));
	}
}

if ($options['vanilla'] && $options['web']) {
	fail('--vanilla и --web вместе не используются: для установки через браузер возьмите стенд без --vanilla.');
}

if (!preg_match('/^\d+\.\d+(\.\d+)?$/', $options['php']) || version_compare($options['php'], '8.1', '<')) {
	fail('PHP: 8.1 или новее, например --php=8.1 или --php=8.6.1.');
}

if (!preg_match('/^(mysql|mariadb):[0-9][0-9.]*$/', $options['db'])) {
	fail('База: mysql:<версия> или mariadb:<версия>, например mysql:8.4 или mariadb:11.4.');
}

// В образах MariaDB 11 клиент называется mariadb, команды mysql в них нет.
define('DB_CLIENT', str_starts_with($options['db'], 'mariadb:') ? 'mariadb' : 'mysql');

if (!preg_match('/^[A-Za-z0-9._-]+$/', $options['core'])) {
	fail('Некорректный --core.');
}

if (($options['theme_zip'] === '') !== ($options['theme_code'] === '')) {
	fail('--theme-zip и --theme-code задаются вместе.');
}

if ($options['theme_code'] !== '' && !preg_match('/^[a-z0-9_]+$/', $options['theme_code'])) {
	fail('Код темы: строчные латинские буквы, цифры и «_».');
}

if (($options['package'] || $options['theme_zip'] !== '') && $options['web']) {
	fail('--package и --theme-zip ставятся после установки магазина, с --web их нет.');
}

// Пакеты ставятся по порядку: сначала --package, потом тема.
$packages = [];

foreach ($options['package'] as $path) {
	$packages[] = ['path' => $path, 'theme' => ''];
}

if ($options['theme_zip'] !== '') {
	$packages[] = ['path' => $options['theme_zip'], 'theme' => $options['theme_code']];
}

foreach ($packages as $key => $package) {
	$real = realpath($package['path']);

	if ($real === false || !is_file($real) || !str_ends_with($real, '.ocmod.zip')) {
		fail('Нет пакета ' . $package['path'] . ' (нужен файл *.ocmod.zip).');
	}

	$packages[$key]['path'] = str_replace('\\', '/', $real);
	$packages[$key]['code'] = basename($real, '.ocmod.zip');
}

// Так же выбирает установщик, если страны не заданы.
$countries = $options['countries'] !== '' ? $options['countries'] : ($options['language'] === 'ru-ru' ? 'cis' : 'all');

// Стенд с тем же именем прошлого запуска освобождает свои порты до выбора свободной пары.
if ($options['name'] !== '' && $options['port'] === '') {
	docker(['compose', '-p', $options['name'], '-f', $compose, 'down', '-v', '--remove-orphans'], false);
}

if ($options['port'] === '') {
	for ($port = 4140; $port <= 4198 && !(portFree($port) && portFree($port + 1)); $port += 2);

	if ($port > 4198) {
		fail('Порты 4140–4199 заняты: остановите стенды (docker compose ls) или задайте --port.');
	}

	$options['port'] = (string)$port;
}

$name = $options['name'] !== '' ? $options['name'] : 'ocn-stand-' . $options['port'];
$target = $reDir . '/build/' . $name;

if ($options['vanilla']) {
	exec('git -C ' . escapeshellarg($root) . ' rev-parse --verify --quiet ' . escapeshellarg($options['core'] . '^{tree}'), $ignored, $code);

	if ($code !== 0) {
		fail('В репозитории нет тега ' . $options['core'] . '.');
	}
} else {
	if ($options['zip'] === '') {
		$version = readReVersion((string)file_get_contents($root . '/upload/system/startup.php'));
		$options['zip'] = $reDir . '/dist/opencart-' . $version . '.zip';
	}

	if (!is_file($options['zip'])) {
		fail('Нет архива ' . $options['zip'] . '. Сначала: php ocn/re/build.php');
	}
}

putenv('RE_TEST_PORT=' . $options['port']);
putenv('RE_TEST_DIR=' . $target);
putenv('RE_TEST_DB_PORT=' . ((int)$options['port'] + 1));
putenv('RE_TEST_PHP=' . $options['php']);
putenv('RE_TEST_DEBIAN=' . $options['debian']);
putenv('RE_TEST_DB_IMAGE=' . $options['db']);
$base = 'http://localhost:' . $options['port'] . '/';
$dc = ['compose', '-p', $name, '-f', $compose];
$stop = 'docker compose -p ' . $name . ' -f ocn/re/install-test/compose.yml down -v';

// Стенд прошлого запуска мог остаться.
docker([...$dc, 'down', '-v', '--remove-orphans'], false);

clearDir($target);

if ($options['vanilla']) {
	// Ядро из апстрима: только upload выбранного тега, без правок RE.
	fwrite(STDOUT, 'Ядро ' . $options['core'] . ' (git archive upload)' . PHP_EOL);
	$core = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ocn-core-' . $name . '.zip';
	runGit($root, ['archive', '--format=zip', '-o', $core, $options['core'], 'upload']);
	(new PharData($core))->extractTo($target, null, true);
	unlink($core);
} else {
	fwrite(STDOUT, 'Распаковка ' . basename($options['zip']) . PHP_EOL);
	(new PharData($options['zip']))->extractTo($target, null, true);
}

if (!is_file($target . '/upload/install/cli_install.php')) {
	fail('Нет upload/install/cli_install.php');
}

fwrite(STDOUT, 'Запуск стенда ' . $name . ': PHP ' . $options['php'] . ', ' . $options['db'] . ', сайт ' . $base . ', база 127.0.0.1:' . ((int)$options['port'] + 1) . PHP_EOL);
docker([...$dc, 'up', '-d', '--wait']);

$prepare = [
	'cd /var/www/html',
	'cp config-dist.php config.php',
	'cp admin/config-dist.php admin/config.php',
];

if ($options['web']) {
	docker([...$dc, 'exec', '-T', 'web', 'bash', '-c', implode(' && ', array_merge($prepare, ['chown -R www-data:www-data .']))]);

	fwrite(STDOUT, PHP_EOL . 'Установщик: ' . $base . 'install/' . PHP_EOL);
	fwrite(STDOUT, 'База: хост db, пользователь root, пароль opencart, база opencart.' . PHP_EOL);
	fwrite(STDOUT, 'Остановить: ' . $stop . PHP_EOL);
	exit(0);
}

$errors = [];
$themeCode = $options['theme_code'];
$jar = tempnam(sys_get_temp_dir(), 'ocn-jar-');
$installed = [];

try {
	// Ядро RE принимает ещё страны, демо-данные и ЧПУ; апстримный установщик лишние ключи не читает.
	$extra = $options['vanilla'] ? '' : ' --countries ' . $countries . ' --demo ' . ($options['demo'] ? '1' : '0') . ' --seo_url ' . ($options['seo_url'] ? '1' : '0')
		. (!empty($options['bilingual']) ? ' --bilingual 1' : '')
		. ($options['copy'] === '' ? '' : ' --copy ' . $options['copy']) . ($options['install'] === '' ? '' : ' --install ' . $options['install'])
		. ($options['exclude_default'] === '' ? '' : ' --exclude_default ' . $options['exclude_default']);

	$install = implode(' && ', array_merge($prepare, [
		'php install/cli_install.php install --username admin --password admin --email email@example.com'
			. ' --http_server ' . $base . ' --language ' . $options['language']
			. ' --db_driver mysqli --db_hostname db --db_username root --db_password opencart'
			. ' --db_database opencart --db_port 3306 --db_prefix oc_' . $extra,
		'chown -R www-data:www-data system/storage image extension',
	]));

	$output = docker([...$dc, 'exec', '-T', 'web', 'bash', '-c', $install], false);
	fwrite(STDOUT, trim($output) . PHP_EOL);

	if (!str_contains($output, 'SUCCESS')) {
		$errors[] = 'установка не прошла';
	} else {
		// Пакеты и тема ставятся штатным установщиком расширений OpenCart по HTTP от имени администратора.
		if ($packages) {
			$token = adminLogin($base, $jar, $errors);

			foreach ($token === '' ? [] : $packages as $package) {
				$installed = array_merge($installed, installPackage($base, $jar, $token, $dc, $package, $options['enable'], $errors));
			}

			if ($token !== '' && $themeCode !== '') {
				// Выбор темы магазина в настройках сохраняет config_theme; статус темы включается вместе с ним.
				dbExec($dc, [['config', 'config_theme', $themeCode], ['theme_' . $themeCode, 'theme_' . $themeCode . '_status', '1']]);
				fwrite(STDOUT, 'Тема магазина: ' . $themeCode . PHP_EOL);
			}
		}

		foreach (['' => 'витрина', 'admin/' => 'админка'] as $path => $label) {
			[$status, $body] = httpGet($base . $path);
			if ($status === 0) {
				// Cold Docker bind mounts can time out the first read. Never repeat a POST or mask an HTTP error.
				fwrite(STDOUT, "Повтор GET: $label не вернула HTTP-ответ за первый запрос\n");
				[$status, $body] = httpGet($base . $path);
			}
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

		if ($options['vanilla']) {
			$db = dbQuery($dc, "SELECT code, extension, status FROM oc_language; SELECT `key`, value FROM oc_setting WHERE `key` IN ('config_language_catalog','config_language_admin','config_theme','config_seo_url'); SELECT (SELECT COUNT(*) FROM oc_product) AS products, (SELECT COUNT(*) FROM oc_category) AS categories;");
			fwrite(STDOUT, $db . PHP_EOL);

			if (!preg_match('/^' . preg_quote($options['language'], '/') . '\t/m', $db)) {
				$errors[] = 'в oc_language нет ' . $options['language'];
			}

			// Штатная тема ядра — basic.
			if (!$themeCode && !preg_match('/^config_theme\tbasic$/m', $db)) {
				$errors[] = 'тема магазина не basic';
			}
		} else {
			$chosen = checkChoice($dc, $target, $base, $jar, $options, $errors, $installed);
			$sql = "SELECT code, extension, status FROM oc_language;"
				. " SELECT `key`, value FROM oc_setting WHERE `key` IN ('config_language_catalog','config_language_admin','config_country_id','config_zone_id','config_currency','config_timezone','config_seo_url');"
				. " SELECT i.code, i.version, i.status, COUNT(p.path) AS paths FROM oc_extension_install i LEFT JOIN oc_extension_path p ON p.extension_install_id = i.extension_install_id GROUP BY i.extension_install_id;"
				. " SELECT code, symbol_right, decimal_place, value, status FROM oc_currency;"
				. " SELECT (SELECT COUNT(*) FROM oc_country WHERE status = 1) AS countries_on, (SELECT COUNT(*) FROM oc_country) AS countries, (SELECT COUNT(*) FROM oc_zone WHERE country_id = 176) AS ru_zones, (SELECT COUNT(*) FROM oc_product) AS products, (SELECT COUNT(*) FROM oc_category) AS categories, (SELECT COUNT(*) FROM oc_module) AS modules;";
			$db = docker([...$dc, 'exec', '-T', 'db', DB_CLIENT, '-uroot', '-popencart', 'opencart', '-e', $sql], false);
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

				if (in_array('ocn_seo', $chosen, true) && ($status !== 301 || !str_starts_with($location, $base) || str_contains($location, 'route=') || httpGet($location)[0] !== 200)) {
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
			$expected = $options['language'] === 'ru-ru' && in_array('ocn_privacy', $chosen, true);

			if ($status !== 200 || $consent !== $expected) {
				$errors[] = 'регистрация ответила ' . $status . ', галочка согласия ' . ($consent ? 'есть' : 'нет') . ', ожидалось ' . ($expected ? 'есть' : 'нет');
			}

			// Баннер cookie: на русской установке включён страницей 7 и с кнопкой «Только необходимые».
			$banner = str_contains($body, 'id="cookie"') && str_contains($body, 'cookie.confirm');
			$text = str_contains($body, 'Только необходимые');

			// AI Simple supplies the same button text independently of OCN Privacy.
			$themeNotice = $options['language'] === 'ru-ru' && in_array('ocn_theme_ai_simple', $chosen, true) && str_contains($body, 'class="ocn-cookie"');
			if ((($expected || $themeNotice) && !$banner) || $text !== ($expected || $themeNotice)) {
				$errors[] = 'баннер cookie ' . ($banner ? 'есть' : 'нет') . ($text ? ' с кнопкой «Только необходимые»' : '') . ', ожидалось ' . (($expected || $themeNotice) ? 'есть с кнопкой «Только необходимые»' : 'нет');
			}

			if (in_array('ocn_seo', $chosen, true)) {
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

					$log = docker([...$dc, 'exec', '-T', 'db', DB_CLIENT, '-uroot', '-popencart', 'opencart', '-N', '-e', "SELECT `url` FROM `oc_ocn_seo_not_found` ORDER BY `url`"], false);
					$log = array_values(array_filter(array_map('trim', explode("\n", preg_replace('/^mysql: \[Warning\].*$/m', '', $log)))));

					fwrite(STDOUT, 'Журнал 404: ' . $status . ', адреса: ' . implode(', ', $log) . PHP_EOL);

					if ($status !== 404 || $log != ['/install-test-missing']) {
						$errors[] = 'журнал 404 ведётся неверно: ' . ($log ? implode(', ', $log) : 'пуст');
					}
				}
			}
		}

		$errors = array_merge($errors, report($dc, $target, $base, $options, $packages !== [] || $options['copy'] . $options['install'] !== ''));
	}
} finally {
	@unlink($jar);

	if ($options['keep']) {
		fwrite(STDOUT, PHP_EOL . 'Стенд оставлен: ' . $base . ' (admin / admin).' . PHP_EOL);
		fwrite(STDOUT, 'Остановить: ' . $stop . PHP_EOL);
	} else {
		docker([...$dc, 'down', '-v'], false);
	}
}

if ($errors) {
	fail("Проверка установки не прошла:\n  " . implode("\n  ", $errors));
}

fwrite(STDOUT, 'Установка прошла.' . PHP_EOL);
exit(0);

// ---------------------------------------------------------------------------

/**
 * Переменные .env.example, поверх них .env, если он есть.
 *
 * @return array<string,string>
 */
function readEnv(string $root): array {
	$env = [];

	foreach (['.env.example', '.env'] as $file) {
		foreach (is_file($root . '/' . $file) ? file($root . '/' . $file, FILE_IGNORE_NEW_LINES) : [] as $line) {
			// Комментарий в конце строки отделяется пробелом: PHP_VERSION=8.6.1  # проверено.
			if (preg_match('/^([A-Z][A-Z0-9_]*)=(.*?)(?:\s+#.*)?$/', trim($line), $match)) {
				$env[$match[1]] = trim($match[2], " \t\"'");
			}
		}
	}

	return $env;
}

/**
 * Порт свободен на 127.0.0.1 и на всех адресах.
 */
function portFree(int $port): bool {
	foreach (['127.0.0.1', '0.0.0.0'] as $host) {
		$server = @stream_socket_server('tcp://' . $host . ':' . $port);

		if ($server === false) {
			return false;
		}

		fclose($server);
	}

	return true;
}

/**
 * @param list<string> $args
 */
function docker(array $args, bool $strict = true): string {
	// Вывод docker compose в stderr большой (ход загрузки): в файл, а не в канал, иначе при чтении
	// stdout до конца процесс упирается в полный канал stderr и зависает.
	$errFile = tempnam(sys_get_temp_dir(), 'ocn-docker-');
	$process = proc_open(array_merge(['docker'], $args), [1 => ['pipe', 'w'], 2 => ['file', $errFile, 'w']], $pipes);

	if (!is_resource($process)) {
		fail('Не удалось запустить docker.');
	}

	$stdout = (string)stream_get_contents($pipes[1]);
	fclose($pipes[1]);
	$code = proc_close($process);
	$stderr = (string)file_get_contents($errFile);
	unlink($errFile);

	if ($strict && $code !== 0) {
		fail('docker ' . implode(' ', array_slice($args, 0, 6)) . ":\n" . trim($stderr));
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

/**
 * Запрос к базе стенда. Предупреждения клиента о пароле в командной строке убираются.
 *
 * @param list<string> $dc
 */
function dbQuery(array $dc, string $sql, bool $batch = false): string {
	$args = array_merge([...$dc, 'exec', '-T', 'db', DB_CLIENT, '-uroot', '-popencart', 'opencart'], $batch ? ['-N'] : [], ['-e', $sql]);

	return trim(preg_replace('/^mysql: \[Warning\].*$/m', '', docker($args, false)));
}

/**
 * Записывает настройки магазина (store_id 0) так, как их сохраняет админка: старое значение ключа удаляется.
 *
 * @param list<string>                         $dc
 * @param list<array{0:string,1:string,2:string}> $settings код, ключ, значение
 */
function dbExec(array $dc, array $settings): void {
	$sql = '';

	foreach ($settings as [$code, $key, $value]) {
		if (!preg_match('/^[a-z0-9_]+$/', $code . $key) || !preg_match('/^[a-z0-9_]+$/', $value)) {
			fail('Недопустимая настройка ' . $key);
		}

		$sql .= "DELETE FROM oc_setting WHERE store_id = 0 AND `key` = '{$key}'; INSERT INTO oc_setting SET store_id = 0, code = '{$code}', `key` = '{$key}', value = '{$value}', serialized = 0;";
	}

	dbQuery($dc, $sql);
}

/**
 * Запрос от имени администратора: куки хранятся в файле $jar.
 *
 * @param array<string,mixed>|string|null $post
 *
 * @return array{0:int,1:string}
 */
function httpSession(string $jar, string $url, array|string|null $post = null): array {
	$curl = curl_init($url);

	curl_setopt_array($curl, [
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_COOKIEJAR      => $jar,
		CURLOPT_COOKIEFILE     => $jar,
		CURLOPT_TIMEOUT        => 300,
		CURLOPT_FOLLOWLOCATION => false,
		// Админка пишет user agent в журнал входов, без него вход падает.
		CURLOPT_USERAGENT      => 'ocn-install-test',
	]);

	if ($post !== null) {
		curl_setopt($curl, CURLOPT_POST, true);
		curl_setopt($curl, CURLOPT_POSTFIELDS, $post);
	}

	$body = curl_exec($curl);
	$status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);

	return [$status, (string)$body];
}

/**
 * Ответ админки в JSON; всё остальное (страница ошибки PHP) попадает в сообщение.
 *
 * @param array<string,mixed>|string|null $post
 * @param list<string>                    $errors
 *
 * @return array<string,mixed>|null
 */
function adminJson(string $jar, string $url, array|string|null $post, string $what, array &$errors): ?array {
	[$status, $body] = httpSession($jar, $url, $post);
	$json = json_decode($body, true);

	if (!is_array($json)) {
		$errors[] = $what . ': ответ ' . $status . ' не JSON: ' . mb_substr(trim(strip_tags($body)), 0, 300);

		return null;
	}

	if (isset($json['error'])) {
		$errors[] = $what . ': ' . (is_array($json['error']) ? json_encode($json['error'], JSON_UNESCAPED_UNICODE) : $json['error']);

		return null;
	}

	return $json;
}

/**
 * Вход в админку (common/login и common/login.login с login_token), возвращает user_token.
 *
 * @param list<string> $errors
 */
function adminLogin(string $base, string $jar, array &$errors): string {
	[$status, $body] = httpSession($jar, $base . 'admin/index.php?route=common/login');

	if (!preg_match('/login_token=([A-Za-z0-9]+)/', $body, $match)) {
		$errors[] = 'вход в админку: страница входа ответила ' . $status . ' без login_token';

		return '';
	}

	$json = adminJson($jar, $base . 'admin/index.php?route=common/login.login&login_token=' . $match[1], http_build_query(['username' => 'admin', 'password' => 'admin']), 'вход в админку', $errors);

	if ($json === null) {
		return '';
	}

	if (!preg_match('/user_token=([A-Za-z0-9]+)/', (string)($json['redirect'] ?? ''), $match)) {
		$errors[] = 'вход в админку: нет user_token в ответе';

		return '';
	}

	return $match[1];
}

/**
 * Файлы пакета: относительный путь => содержимое получается по требованию через phar://.
 *
 * @return list<string>
 */
function packageFiles(string $zip): array {
	$files = [];
	$prefix = 'phar://' . $zip . '/';

	foreach (new RecursiveIteratorIterator(new PharData($zip)) as $file) {
		$files[] = substr(str_replace('\\', '/', $file->getPathname()), strlen($prefix));
	}

	return $files;
}

/**
 * Ставит пакет так же, как страница «Расширения → Установщик»: загрузка (marketplace/installer.upload),
 * копирование файлов постранично (installer.install → следующий шаг из ответа) и XML (installer.xml);
 * затем расширение в своём типе (extension/<тип>.install).
 *
 * @param list<string>                                 $dc
 * @param array{path:string,code:string,theme:string}  $package
 * @param list<string>                                 $errors
 *
 * @return list<array{code:string,types:list<string>}>
 */
function installPackage(string $base, string $jar, string $token, array $dc, array $package, bool $enable, array &$errors): array {
	// Типы расширений 4.1.0.4: маршрут extension/<тип> есть у каждого.
	$types = ['analytics', 'captcha', 'currency', 'dashboard', 'feed', 'fraud', 'language', 'marketplace', 'module', 'other', 'payment', 'report', 'shipping', 'theme', 'total'];
	$code = $package['code'];
	$label = $code . ($package['theme'] !== '' ? ' (тема)' : '');
	$admin = $base . 'admin/index.php?route=';
	$zip = $package['path'];

	if (!preg_match('/^[a-z0-9_]+$/', $code)) {
		$errors[] = $label . ': код расширения (имя файла без .ocmod.zip) — строчные латинские буквы, цифры и «_»';

		return [];
	}

	$files = packageFiles($zip);

	// Расширения пакета: admin/controller/<тип>/<код>.php.
	$found = [];

	foreach ($files as $file) {
		if (preg_match('#^admin/controller/([a-z_]+)/([a-z0-9_]+)\.php$#', $file, $match) && in_array($match[1], $types, true)) {
			$found[] = [$match[1], $match[2]];
		}
	}

	if ($package['theme'] !== '') {
		// Для темы ставится только тема с заданным кодом.
		$found = array_values(array_filter($found, fn($item) => $item === ['theme', $package['theme']]));

		if (!$found) {
			$errors[] = $label . ': в пакете нет admin/controller/theme/' . $package['theme'] . '.php';

			return [];
		}
	} elseif (count($found) > 1) {
		// Основное расширение — то, чьё имя заканчивает код пакета (ocn_slider → module/slider).
		$main = array_values(array_filter($found, fn($item) => $item[1] === $code || str_ends_with($code, '_' . $item[1])));
		$found = $main ?: $found;
	}

	fwrite(STDOUT, 'Пакет ' . $label . ': загрузка' . PHP_EOL);

	$upload = adminJson($jar, $admin . 'marketplace/installer.upload&user_token=' . $token, ['file' => new CURLFile($zip, 'application/zip', basename($zip))], $label . ': загрузка', $errors);

	if ($upload === null) {
		return [];
	}

	$id = (int)dbQuery($dc, "SELECT extension_install_id FROM oc_extension_install WHERE code = '" . $code . "'", true);

	if ($id === 0) {
		$errors[] = $label . ': после загрузки нет записи в oc_extension_install';

		return [];
	}

	// Шаги копирования файлов и XML: адрес следующего шага приходит в ответе.
	$url = $admin . 'marketplace/installer.install&user_token=' . $token . '&extension_install_id=' . $id . '&page=1';

	for ($step = 0; $url !== '' && $step < 500; $step++) {
		$json = adminJson($jar, $url, null, $label . ': установка файлов', $errors);

		if ($json === null) {
			return [];
		}

		$url = isset($json['next']) ? html_entity_decode((string)$json['next'], ENT_QUOTES, 'UTF-8') : '';

		if (isset($json['text'])) {
			fwrite(STDOUT, '  ' . $json['text'] . PHP_EOL);
		}
	}

	$installed = [];

	foreach ($found as [$type, $name]) {
		$json = adminJson($jar, $admin . 'extension/' . $type . '.install&user_token=' . $token . '&extension=' . $code . '&code=' . $name, null, $label . ': установка ' . $type . '/' . $name, $errors);

		if ($json === null) {
			continue;
		}

		fwrite(STDOUT, '  расширение ' . $type . '/' . $name . ' установлено' . PHP_EOL);
		$installed[] = $type . '/' . $name;

		if ($enable) {
			// Общий статус включается, только если его читает код расширения.
			$source = (string)file_get_contents('phar://' . $zip . '/admin/controller/' . $type . '/' . $name . '.php');

			if (str_contains($source, $type . '_' . $name . '_status')) {
				dbExec($dc, [[$type . '_' . $name, $type . '_' . $name . '_status', '1']]);
				fwrite(STDOUT, '  включён ' . $type . '_' . $name . '_status' . PHP_EOL);
			} else {
				fwrite(STDOUT, '  у ' . $type . '/' . $name . ' нет общего статуса ' . $type . '_' . $name . '_status, не включался' . PHP_EOL);
			}
		}
	}

	if (!$found) {
		fwrite(STDOUT, '  в пакете нет расширений известных типов, установлены только файлы' . PHP_EOL);
	}

	return [['code' => $code, 'types' => $installed]];
}

/**
 * Выбор пакетов (--copy и --install): файлы в extension/, строки установщика расширений, события, запуски, настройки
 * и права до первого входа в админку, затем вход и отложенная установка модулей.
 *
 * @param list<string> $dc
 * @param list<string> $errors
 * @return list<string> коды установленных пакетов
 * @param list<array{code:string,types:list<string>}> $extra Установлены явно через --package или --theme-zip.
 */
function checkChoice(array $dc, string $target, string $base, string $jar, array $options, array &$errors, array $extra): array {
	$packages = require $target . '/upload/install/ocn_packages.php';
	$codes = array_column($packages, 'code');
	$list = static fn(string $value, array $default): array => match ($value) {
		'', 'default' => $default,
		'all'         => $codes,
		'none'        => [],
		default       => explode(',', $value)
	};
	$copy = $list($options['copy'], $codes);
	$defaults = array_column(array_filter($packages, static fn(array $package): bool => $package['default']), 'code');
	$install = $list($options['install'], array_values(array_intersect($defaults, $copy)));
	$copy = array_unique(array_merge($copy, $install));

	$rows = static fn(string $sql): array => array_filter(explode("\n", dbQuery($dc, $sql, true)), static fn(string $row): bool => $row !== '');
	$extensions = $rows("SELECT CONCAT(extension, '/', type, '/', code) FROM oc_extension");
	$excluded = explode(',', $options['exclude_default']);
	$enabled = $rows("SELECT `key` FROM oc_setting WHERE store_id = 0 AND value = '1' AND `key` LIKE '%_status'");
	$instances = $rows("SELECT code FROM oc_module UNION SELECT code FROM oc_layout_module");

	foreach (['dashboard/map', 'module/banner', 'module/featured', 'payment/cod', 'payment/free_checkout', 'shipping/flat'] as $route) {
		$expected = !in_array($route, $excluded, true);
		[$type, $code] = explode('/', $route);

		if (in_array('opencart/' . $route, $extensions, true) !== $expected || !is_file($target . '/upload/extension/opencart/admin/controller/' . $route . '.php')) {
			$errors[] = 'регистрация или файлы штатного расширения ' . $route;
		}

		if ($type === 'module') {
			if ((bool)preg_grep('/^opencart\.' . $code . '(?:\.|$)/', $instances) !== ($expected && $options['demo'])) {
				$errors[] = 'экземпляры или макеты ' . $route;
			}
		} elseif (in_array($type . '_' . $code . '_status', $enabled, true) !== $expected) {
			$errors[] = 'статус ' . $route;
		}
	}
	$status = $rows("SELECT code FROM oc_extension_install WHERE status = 1");
	$paths = $rows("SELECT DISTINCT i.code FROM oc_extension_path p JOIN oc_extension_install i ON i.extension_install_id = p.extension_install_id");
	$handlers = $rows("SELECT action FROM oc_event UNION ALL SELECT action FROM oc_startup");
	$settings = $rows("SELECT DISTINCT code FROM oc_setting");
	$permission = dbQuery($dc, "SELECT permission FROM oc_user_group WHERE user_group_id = 1", true);
	$queued = [];

	foreach ($packages as $package) {
		$code = $package['code'];
		$route = $code . '/' . $package['type'] . '/' . $package['extension'];
		$copied = in_array($code, $copy, true);
		$installed = in_array($code, $install, true);
		$now = $installed && ($package['in_sql'] ?? $package['default']);

		if ($installed && !$now) {
			$queued[] = $route;
		}

		$actual = [
			'файлы'                => is_dir($target . '/upload/extension/' . $code),
			'статус в установщике' => in_array($code, $status, true),
			'пути'                 => in_array($code, $paths, true)
		];

		foreach ($actual as $what => $value) {
			if ($value !== $copied) {
				$errors[] = $code . ': ' . $what . ' ' . ($value ? 'есть' : 'нет') . ', скопировать — ' . ($copied ? 'да' : 'нет');
			}
		}

		$actual = [
			'oc_extension'     => in_array($route, $extensions, true),
			'права'            => str_contains(str_replace('\\', '', $permission), 'extension/' . $route . '"'),
			'события, запуски' => (bool)preg_grep('#extension/' . $code . '/#', $handlers)
		];

		// У курсов ЦБ и Почты нет событий.
		if (!$package['events'] && !$package['startups']) {
			unset($actual['события, запуски']);
		}

		foreach ($actual as $what => $value) {
			if ($value !== $now) {
				$errors[] = $code . ': до входа в админку ' . $what . ' ' . ($value ? 'есть' : 'нет') . ', ожидалось ' . ($now ? 'есть' : 'нет');
			}
		}

		if (!$now && in_array($package['type'] . '_' . $package['extension'], $settings, true)) {
			$errors[] = $code . ': остались настройки';
		}

		if (!is_file($target . '/upload/system/storage/marketplace/' . $code . '.ocmod.zip')) {
			$errors[] = $code . ': нет архива для установщика';
		}
	}

	$queue = dbQuery($dc, "SELECT value FROM oc_setting WHERE store_id = 0 AND `key` = 'ocn_install_queue'", true);
	$pending = $queue === '' ? [] : json_decode($queue, true);

	if (!is_array($pending) || array_map(static fn(array $item): string => $item['extension'] . '/' . $item['type'] . '/' . $item['code'], $pending) !== $queued) {
		$errors[] = 'состав очереди перед первым входом не соответствует выбранным расширениям';
	}

	$theme = dbQuery($dc, "SELECT value FROM oc_setting WHERE store_id = 0 AND `key` = 'config_theme'", true);
	$expected = in_array('ocn_theme_ai_simple', $install, true) ? 'ai_simple' : 'basic';

	if ($theme !== $expected) {
		$errors[] = 'тема магазина ' . $theme . ', ожидалась ' . $expected;
	}

	// Первый вход: очередь из установщика ставит модули и убирает своё событие.
	$token = adminLogin($base, $jar, $errors);

	if ($token !== '') {
		[$code, $body] = httpSession($jar, $base . 'admin/index.php?route=common/dashboard&user_token=' . $token);

		if ($code === 302 && $queued) {
			[$code, $body] = httpSession($jar, $base . 'admin/index.php?route=common/dashboard&user_token=' . $token);
		}

		if ($code !== 200 || !str_contains($body, 'id="content"') || preg_match('/(Fatal error|Warning:|Notice:|Deprecated:)/', $body)) {
			$errors[] = 'панель администратора ответила ' . $code . ' или с ошибкой PHP';
		}

		$extensions = $rows("SELECT CONCAT(extension, '/', type, '/', code) FROM oc_extension WHERE extension LIKE 'ocn\\_%' AND type != 'language'");
		$wanted = [];

		foreach ($packages as $package) {
			if (in_array($package['code'], $install, true)) {
				$wanted[] = $package['code'] . '/' . $package['type'] . '/' . $package['extension'];
			}
		}

		foreach ($extra as $package) {
			if (!str_starts_with($package['code'], 'ocn_')) continue;
			foreach ($package['types'] as $route) {
				if (!str_starts_with($route, 'language/')) {
					$wanted[] = $package['code'] . '/' . $route;
				}
			}
		}
		$wanted = array_unique($wanted);
		sort($extensions);
		sort($wanted);

		if ($extensions !== $wanted) {
			$errors[] = 'после входа установлено: ' . implode(', ', $extensions) . '; ожидалось: ' . implode(', ', $wanted);
		}

		if (in_array('ocn_backup', array_column($packages, 'code'), true)) {
			$selected = in_array('ocn_backup', $install, true);
			$cron = $rows("SELECT CONCAT(cycle, '/', action, '/', status) FROM oc_cron WHERE code='ocn_backup'");
			$events = $rows("SELECT action FROM oc_event WHERE code='ocn_backup_ocn_menu' AND status=1");
			if ($cron !== ($selected ? ['minute/extension/ocn_backup/cron/backup/0'] : [])
				|| $events !== ($selected ? ['extension/ocn_backup/kit/menu'] : [])) {
				$errors[] = 'ocn_backup: ошибка регистрации меню или расписания';
			}
			$rights = json_decode(hex2bin(dbQuery($dc, "SELECT HEX(permission) FROM oc_user_group WHERE user_group_id=1", true)), true, 512, JSON_THROW_ON_ERROR);
			$backupRights = ['create','download','restore','delete','schedule','history'];
			if (is_file($target . '/upload/extension/ocn_backup/admin/controller/permission/cloud.php')) {
				$backupRights[] = 'cloud';
			}
			foreach ($backupRights as $right) {
				if (in_array('extension/ocn_backup/permission/' . $right, $rights['modify'] ?? [], true) !== $selected) {
					$errors[] = "ocn_backup: проверьте право $right";
				}
			}
			if ($selected) {
				[$status, $editor] = httpSession($jar, $base . 'admin/index.php?route=extension/ocn_backup/module/backup&user_token=' . $token);
				if ($status !== 200 || !str_contains($editor, 'id="ocn-backup"') || !str_contains($editor, 'id="bk-risk"')
					|| preg_match('/Fatal error:|Warning:|Deprecated:/', $editor)) {
					$errors[] = 'ocn_backup: не открывается редактор или отсутствует предупреждение';
				}
			}
		}
		if (in_array('ocn_exchange', array_column($packages, 'code'), true)) {
			// Check before opening the editor, which can repair an incomplete setup.
			$selected = in_array('ocn_exchange', $install, true);
			$tables = $rows("SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name REGEXP '^oc_ocn_exchange_'");
			$expectedTables = array_map(static fn(string $name): string => 'oc_ocn_exchange_' . $name,
				['export', 'snapshot', 'part', 'import', 'input', 'result', 'mutex', 'operation', 'journal', 'profile']);
			if ($selected ? array_diff($expectedTables, $tables) : $tables) {
				$errors[] = 'ocn_exchange: состав таблиц не соответствует выбору при установке';
			}
			$defaults = $rows("SELECT CONCAT(`key`, '=', value) FROM oc_setting WHERE store_id = 0 AND code = 'module_exchange' ORDER BY `key`");
			if ($defaults !== ($selected ? ['module_exchange_file_days=1', 'module_exchange_report_days=30', 'module_exchange_snapshot_days=14', 'module_exchange_status=0'] : [])) {
				$errors[] = 'ocn_exchange: неверные настройки при первом входе';
			}
			$rights = json_decode(hex2bin(dbQuery($dc, "SELECT HEX(permission) FROM oc_user_group WHERE user_group_id = 1", true)), true, 512, JSON_THROW_ON_ERROR);
			foreach (['access' => ['export', 'import', 'operation', 'profile'], 'modify' => ['import', 'operation']] as $kind => $actions) {
				foreach ($actions as $action) {
					if (in_array('extension/ocn_exchange/' . $action, $rights[$kind] ?? [], true) !== $selected) {
						$errors[] = "ocn_exchange: проверьте право $kind для $action";
					}
				}
			}
			$exchangeRoute = 'extension/ocn_exchange/module/exchange';
			if (str_contains($body, 'route=' . $exchangeRoute) !== $selected) {
				$errors[] = 'ocn_exchange: видимость в меню при первом входе не соответствует выбору';
			}
			if ($selected) {
				[$status, $editor] = httpSession($jar, $base . 'admin/index.php?route=' . $exchangeRoute . '&user_token=' . $token);
				if ($status !== 200 || !str_contains($editor, 'id="form-exchange"') || !str_contains($editor, 'id="tab-import"')) {
					$errors[] = 'ocn_exchange: не открывается редактор';
				}
			}
		}

		$edition = readReVersion((string)file_get_contents($target . '/upload/system/startup.php'));
		if (in_array($edition, ['4.1.0.4.RE2','4.1.0.4.RE3','4.1.0.4.RE4','4.1.0.4.RE5'], true)) {
			if (in_array('ocn_updater', $install, true)) {
				[$status, $center] = httpSession($jar, $base . 'admin/index.php?route=extension/ocn_updater/other/updater&user_token=' . $token);
				if ($status !== 200 || !str_contains($center, 'id="updater-state"') || !str_contains($center, 'id="updater-checks"')
					|| str_contains($center, 'id="confirm-apply"') || str_contains($center, 'id="confirm-rollback"')) {
					$errors[] = $edition . ': неверное состояние центра обновлений на новой установке';
				}
			}
			[$core, $release] = explode('.RE', $edition, 2);
			$versionLine = 'OpenCart ' . $core . ($options['language'] === 'ru-ru' ? ' · Сборка RE' : ' · Build RE') . $release;
			if (!preg_match('~<footer id="footer">(.*?)</footer>~s', $body, $footer) || !str_contains($footer[1], $versionLine)) {
				$errors[] = $edition . ': версия сборки не видна после входа';
			}
			if ($rows("SELECT value FROM oc_setting WHERE store_id = 0 AND `key` = 'config_icon'") !== ['catalog/ocn-re.png']
				|| !is_file($target . '/upload/image/catalog/ocn-re.png')) {
				$errors[] = $edition . ': неверная иконка по умолчанию';
			}
			if ($rows("SELECT action FROM oc_event WHERE code = 're_no_promotion' AND `trigger` = 'admin/controller/marketplace/promotion/before' AND status = 1") !== ['ocn/fixes.promotion']) {
				$errors[] = $edition . ': неверная регистрация re_no_promotion';
			}
			if ($rows("SELECT action FROM oc_event WHERE code = 're_no_featured' AND `trigger` = 'admin/view/marketplace/marketplace_list/before' AND status = 1") !== ['ocn/fixes.featured']) {
				$errors[] = $edition . ': неверная регистрация re_no_featured';
			}
			if ($rows("SELECT action FROM oc_event WHERE code = 're_footer_version' AND status = 1") !== ['ocn/fixes.footer']) {
				$errors[] = $edition . ': событие версии отсутствует или дублируется';
			}
		}

		if (in_array('ocn_admin', $install, true)) {
			if ($edition === '4.1.0.4.RE2' && (
				$rows("SELECT value FROM oc_setting WHERE store_id = 0 AND `key` = 'other_admin_menu_mode'") !== ['compact']
				|| $rows("SELECT value FROM oc_setting WHERE store_id = 0 AND `key` = 'other_admin_menu_grouped'") !== ['1']
				|| $rows("SELECT action FROM oc_event WHERE code = 'ocn_admin_sidebar' AND status = 1") !== ['extension/ocn_admin/event/sidebar']
			)) {
				$errors[] = $edition . ': проверьте компактное меню OCN и регистрацию события';
			}
			$keys = $rows("SELECT `key` FROM oc_setting WHERE store_id = 0 AND code = 'other_admin' AND value = '1'");
			$triggers = $rows("SELECT `trigger` FROM oc_event WHERE action = 'extension/ocn_admin/event/catalog' AND status = 1");

			if (array_diff(['other_admin_status', 'other_admin_links', 'other_admin_titles', 'other_admin_counts', 'other_admin_forms', 'other_admin_tools', 'other_admin_search', 'other_admin_filemanager'], $keys)) {
				$errors[] = 'ocn_admin: после входа не включены настройки по умолчанию';
			}

			if ($rows("SELECT value FROM oc_setting WHERE store_id = 0 AND code = 'other_admin' AND `key` IN ('other_admin_separator', 'other_admin_translit') ORDER BY `key`") !== ['-', '0']) {
				$errors[] = 'ocn_admin: проверьте исходные настройки имён изображений';
			}

			if (array_diff(['other_admin_lists', 'other_admin_health', 'other_admin_extensions', 'other_admin_telephone'], $keys)) {
				$errors[] = 'ocn_admin: отсутствуют настройки панели, фильтров или телефона';
			}

			foreach (['counts' => 'counts', 'menu_counts' => 'counts.menu', 'appearance' => 'appearance', 'toolbar' => 'toolbar', 'product_editor' => 'forms', 'category_editor' => 'forms', 'filemanager' => 'filemanager'] as $suffix => $handler) {
				if ($rows("SELECT action FROM oc_event WHERE code = 'ocn_admin_" . $suffix . "' AND status = 1") !== ['extension/ocn_admin/event/' . $handler]) {
					$errors[] = 'ocn_admin: неверная регистрация события ' . $suffix;
				}
			}

			foreach (['product_list', 'category_list', 'product_form', 'category_form'] as $view) {
				if (count(array_keys($triggers, 'admin/view/catalog/' . $view . '/after', true)) !== 1) {
					$errors[] = 'ocn_admin: нет события или есть дубли для ' . $view;
				}
			}
		}

		if ($rows("SELECT code FROM oc_event WHERE code = 'ocn_install' UNION ALL SELECT code FROM oc_setting WHERE code = 'ocn_install'")) {
			$errors[] = 'очередь установки модулей не убрана';
		}
	}

	fwrite(STDOUT, 'Выбор пакетов: скопировано ' . count($copy) . ', установлено ' . count($install) . ', из них при входе в админку ' . count($queued) . PHP_EOL);

	return $install;
}

/**
 * Итог проверки: пакеты и версии из oc_extension_install, расширения, error.log, PHP-ошибки на главной.
 *
 * @param list<string>        $dc
 * @param array<string,mixed> $options
 *
 * @return list<string> ошибки
 */
function report(array $dc, string $target, string $base, array $options, bool $strict): array {
	$errors = [];

	fwrite(STDOUT, PHP_EOL . 'Итог' . PHP_EOL);

	$rows = dbQuery($dc, 'SELECT code, version, status FROM oc_extension_install ORDER BY extension_install_id', true);
	fwrite(STDOUT, 'Пакеты (oc_extension_install: код, версия, статус):' . ($rows === '' ? ' нет' : PHP_EOL . preg_replace('/^/m', '  ', $rows)) . PHP_EOL);

	$rows = dbQuery($dc, "SELECT CONCAT(type, '/', code) FROM oc_extension ORDER BY type, code", true);
	fwrite(STDOUT, 'Установлено в типах: ' . ($rows === '' ? 'нет' : str_replace("\n", ', ', $rows)) . PHP_EOL);

	$theme = dbQuery($dc, "SELECT value FROM oc_setting WHERE store_id = 0 AND `key` = 'config_theme'", true);
	fwrite(STDOUT, 'Тема магазина: ' . ($theme === '' ? '?' : $theme) . PHP_EOL);

	[$status, $body] = httpGet($base);
	[$admin] = httpGet($base . 'admin/');
	$php = preg_match('/(Fatal error|Parse error|Warning:|Notice:|Deprecated:)/', $body, $match) ? '«' . $match[1] . '»' : 'нет';
	fwrite(STDOUT, 'Витрина: ' . $status . ', админка: ' . $admin . ', PHP-ошибки на главной: ' . $php . PHP_EOL);

	$file = $target . '/upload/system/storage/logs/error.log';
	$log = is_file($file) ? trim((string)file_get_contents($file)) : '';

	if ($log === '') {
		fwrite(STDOUT, 'error.log: пуст' . PHP_EOL);
	} else {
		fwrite(STDOUT, 'error.log: не пуст (' . strlen($log) . ' байт), начало:' . PHP_EOL . preg_replace('/^/m', '  ', mb_substr($log, 0, 1500)) . PHP_EOL);

		// В прежнем режиме RE журнал только показывается; с пакетами и на апстримном ядре он должен быть пуст.
		if ($strict || $options['vanilla']) {
			$errors[] = 'system/storage/logs/error.log не пуст';
		}
	}

	return $errors;
}
