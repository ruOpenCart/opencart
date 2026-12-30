<?php
/**
 * Проверки собранной русской сборки. build.php вызывает их сам перед упаковкой zip.
 * Отдельно — по распакованной копии последней сборки:
 *
 * php ocn/re/check.php [--release|--local-ocn] [--archive] [каталог] [путь к ZIP]
 * Для --release сравнение ZIP с проверенным каталогом обязательно.
 *
 * Что проверяется:
 *   - обязательные файлы на месте, удалённые по release.json — отсутствуют;
 *   - нет локальных файлов: config.php, install.lock, .git, кеш, логи, файлы dev-сервера темы;
 *   - версия: OCN_RE_VERSION, VERSION ядра и первый заголовок CHANGELOG.md согласованы;
 *   - архивы пакетов OCN лежат в system/storage/marketplace, код в install.json совпадает;
 *   - синтаксис всех .php.
 */

declare(strict_types=1);

require_once __DIR__ . '/package-control.php';
require_once __DIR__ . '/integrity.php';

if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === __FILE__) {
	$reDir = str_replace('\\', '/', realpath(__DIR__));
	$release = in_array('--release', $argv, true);
	$local = in_array('--local-ocn', $argv, true);
	if ($local && $release) fail('Локальная сборка не предназначена для выпуска');
	$args = array_values(array_diff(array_slice($argv, 1), ['--release', '--local-ocn', '--archive']));
	$staging = isset($args[0]) ? rtrim(str_replace('\\', '/', $args[0]), '/') : $reDir . '/build/staging' . ($local ? '-local' : '');

	if (!is_dir($staging . '/upload')) {
		fail('Нет ' . $staging . '/upload. Сначала соберите: php ocn/re/build.php');
	}

	$config = readReleaseConfig($reDir . '/release.json');
	if ($local) {
		require_once __DIR__ . '/local-packages.php';
		$config = localPackages($config);
	}
	$version = readReVersion((string)@file_get_contents($staging . '/upload/system/startup.php'));
	$errors = runChecks($staging, $config, $version, STDOUT, $release);
	if ($release || in_array('--archive', $argv, true)) {
		$archive = $args[1] ?? $reDir . '/dist/' . $config['name'] . '-' . $version . ($local ? '-local.zip' : '.zip');
		try {
			verifyReArchive($staging, $archive);
			fwrite(STDOUT, "Содержимое архива совпадает с проверенным каталогом: $archive\n");
		} catch (Throwable $error) {
			$errors[] = $error->getMessage();
		}
	}

	if ($errors) {
		fail("Проверки не прошли:\n  " . implode("\n  ", $errors));
	}

	exit(0);
}

/**
 * @param resource $out
 * @return list<string> ошибки
 */
function runChecks(string $staging, array $config, string $version, $out, bool $release = false): array {
	$upload = $staging . '/upload';
	$errors = [];
	if (!verifyIntegrityManifest($upload, $version)) {
		$errors[] = 'Эталон system/ocn-integrity.json отсутствует или не совпадает с кодом сборки';
	}

	// Обязательные и удалённые файлы.
	foreach ($config['required'] as $path) {
		if (!file_exists($upload . '/' . $path)) {
			$errors[] = 'нет обязательного файла: ' . $path;
		}
	}

	foreach ($config['remove'] as $path) {
		if (file_exists($upload . '/' . $path)) {
			$errors[] = 'должен быть удалён: ' . $path;
		}
	}

	foreach (array_keys($config['files']) as $name) {
		if (!is_file($staging . '/' . $name)) {
			$errors[] = 'нет файла в корне архива: ' . $name;
		}
	}

	// Локальные файлы, которым не место в релизе.
	$php = [];
	$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($upload, FilesystemIterator::SKIP_DOTS));

	foreach ($iterator as $item) {
		if (!$item->isFile()) {
			continue;
		}

		$relative = substr(str_replace('\\', '/', $item->getPathname()), strlen($upload) + 1);
		$reason = forbiddenReason($relative);

		if ($reason !== '') {
			$errors[] = $reason . ': ' . $relative;
		}

		if (str_ends_with($relative, '.php')) {
			$php[] = $relative;
		}
	}

	// Версии.
	$core = readCoreVersion((string)@file_get_contents($upload . '/index.php'));
	$admin = readCoreVersion((string)@file_get_contents($upload . '/admin/index.php'));
	$changelog = (string)@file_get_contents($staging . '/CHANGELOG.md');

	if ($version === '' || !preg_match('/^\d+\.\d+\.\d+\.\d+\.RE\d+$/', $version)) {
		$errors[] = 'OCN_RE_VERSION не задана или не в формате 4.1.0.4.RE1: «' . $version . '»';
	} elseif ($core === '' || !str_starts_with($version, $core . '.RE')) {
		$errors[] = 'OCN_RE_VERSION ' . $version . ' не соответствует VERSION ядра «' . $core . '»';
	}

	if ($admin !== $core) {
		$errors[] = 'VERSION в index.php (' . $core . ') и admin/index.php (' . $admin . ') различаются';
	}

	if (!preg_match('/^## (\S+)/m', $changelog, $match) || $match[1] !== $version) {
		$errors[] = 'первый заголовок CHANGELOG.md должен быть «## ' . $version . '»';
	}

	// Пакеты.
	foreach ($config['packages'] as $package) {
		$zip = $upload . '/system/storage/marketplace/' . $package['code'] . '.ocmod.zip';

		if (!is_file($zip)) {
			$errors[] = 'нет архива пакета: ' . $package['code'];
			continue;
		}

		if (isset($package['local_hash']) && hash_file('sha256', $zip) !== $package['local_hash']) {
			$errors[] = $package['code'] . ': архив отличается от проверенного локального ZIP';
			continue;
		}
		if (isset($package['url']) && hash_file('sha256', $zip) !== strtolower($package['sha256'])) {
			$errors[] = $package['code'] . ': SHA-256 установочного ZIP не совпадает с release.json';
			continue;
		}

		$install = readPackageInstall($zip);

		if ($install === null) {
			$errors[] = 'в архиве ' . $package['code'] . ' нет читаемого install.json';
			continue;
		}

		if ($package['code'] !== 'ocn_language_russian') {
			$archive = new PharData($zip);
			foreach (['LICENSE', 'LICENSE.ru.txt'] as $license) {
				// The pinned Notifications beta includes the original GPL. RE already ships its Russian translation.
				if ($license === 'LICENSE.ru.txt' && $package['code'] === 'ocn_notifications'
					&& ($package['version'] ?? '') === '1.0.0-beta.2'
					&& ($package['sha256'] ?? '') === '4bcd57d52b2ff418b361865279a605d487f85cc729e8c72d0b7fd5dc2e05d521'
					&& is_file($upload . '/install/language/ru-ru/install/LICENSE.ru.txt')) {
					continue;
				}
				if (!isset($archive['system/library/licenses/' . $license])) {
					$errors[] = $package['code'] . ': отсутствует ' . $license;
				}
			}
		}

		if (($install['code'] ?? '') !== $package['code']) {
			$errors[] = 'код в install.json архива ' . $package['code'] . ': «' . ($install['code'] ?? '') . '»';
		}

		if (isset($package['url']) && ($install['version'] ?? '') !== $package['version']) {
			$errors[] = $package['code'] . ': версия ZIP не совпадает с release.json';
		}

		if ($release && $package['code'] !== 'ocn_language_russian') {
			if (empty($package['prerelease']) && !preg_match('/^(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)(?:\+[a-zA-Z0-9-]+(?:\.[a-zA-Z0-9-]+)*)?$/D', (string)($install['version'] ?? ''))) {
				$errors[] = $package['code'] . ': для выпуска нужна стабильная версия, сейчас ' . ($install['version'] ?? '?');
			}
			if (!isset($package['url'])) {
				$errors[] = $package['code'] . ': для выпуска нужен опубликованный ZIP с версией и SHA-256';
			}
		}

		fwrite($out, 'Пакет ' . $package['code'] . ' ' . ($install['version'] ?? '?') . PHP_EOL);

		if (!empty($package['preinstall'])) {
			$errors = array_merge($errors, checkPreinstalled($upload, $package['code'], (string)($install['version'] ?? '')));
			try {
				$source = isset($package['build']) && !isset($package['local_hash'])
					? dirname(__DIR__, 2) . '/' . $package['source'] . '/' . $package['code'] . '.ocmod' : null;
				verifyInstalledFiles($upload, $package['code'], $zip, $source);
				if ($package['code'] === 'ocn_updater') {
					verifyUpdaterBridge($upload, $version);
				}
			} catch (Throwable $error) {
				$errors[] = $package['code'] . ': ' . $error->getMessage();
			}
		}

		if (isset($package['enable'])) {
			$errors = array_merge($errors, checkEnabled($upload, $package['code'], $package['enable']['type'], $package['enable']['code']));

			// Тема магазина по умолчанию.
			if (!empty($package['enable']['default'])) {
				foreach (glob($upload . '/install/opencart-*.sql') ?: [] as $file) {
					if (!str_contains((string)file_get_contents($file), "(0, 'config', 'config_theme', '" . $package['enable']['code'] . "', 0)")) {
						$errors[] = basename($file) . ': config_theme не ' . $package['enable']['code'];
					}
				}
			}
		}
	}

	// Синтаксис PHP.
	$broken = 0;

	foreach ($php as $relative) {
		$code = (string)file_get_contents($upload . '/' . $relative);

		try {
			PhpToken::tokenize($code, TOKEN_PARSE);
		} catch (ParseError $e) {
			$errors[] = 'синтаксис: ' . $relative . ':' . $e->getLine() . ' ' . $e->getMessage();
			$broken++;
		}
	}

	fwrite($out, 'PHP: ' . count($php) . ' файлов, с ошибками синтаксиса: ' . $broken . PHP_EOL);
	fwrite($out, 'Версия: ' . $version . ', ядро ' . $core . PHP_EOL);
	fwrite($out, ($errors ? 'Ошибок: ' . count($errors) : 'Проверки пройдены.') . PHP_EOL);

	return $errors;
}

/**
 * Предустановленный пакет: файлы в extension/<код>, а в каждом установочном SQL —
 * строка oc_extension_install с версией из архива и пути в oc_extension_path.
 *
 * @return list<string>
 */
function checkPreinstalled(string $upload, string $code, string $version): array {
	$errors = [];

	if (!is_file($upload . '/extension/' . $code . '/install.json')) {
		$errors[] = 'пакет ' . $code . ' не разложен в extension/' . $code;
	}

	foreach (glob($upload . '/install/opencart-*.sql') ?: [] as $file) {
		$sql = (string)file_get_contents($file);
		$name = basename($file);
		$quoted = preg_quote($code, '/');

		if (!preg_match("/\((\d+), \d+, \d+, '(?:[^'\\\\]|\\\\.)*', '(?:[^'\\\\]|\\\\.)*', '" . $quoted . "', '([^']*)'/", $sql, $match)) {
			$errors[] = $name . ': нет oc_extension_install для ' . $code;
			continue;
		}

		if ($match[2] !== $version) {
			$errors[] = $name . ': версия ' . $code . ' «' . $match[2] . '», в архиве «' . $version . '»';
		}

		if (!str_contains($sql, '(' . $match[1] . ", '" . $code . "')")) {
			$errors[] = $name . ': нет oc_extension_path для ' . $code;
		}
	}

	return $errors;
}

/**
 * Включённое расширение пакета: в каждом установочном SQL есть строка oc_extension
 * и права группы Administrator на его маршрут.
 *
 * @return list<string>
 */
function checkEnabled(string $upload, string $code, string $type, string $extension): array {
	$errors = [];
	$row = "('" . $code . "', '" . $type . "', '" . $extension . "')";
	$route = str_replace(['\\', '"'], ['\\\\', '\\"'], (string)json_encode('extension/' . $code . '/' . $type . '/' . $extension));

	foreach (glob($upload . '/install/opencart-*.sql') ?: [] as $file) {
		$sql = (string)file_get_contents($file);
		$name = basename($file);

		if (!str_contains($sql, $row)) {
			$errors[] = $name . ': нет oc_extension ' . $row;
		}

		if (substr_count($sql, $route) !== 2) {
			$errors[] = $name . ': права Administrator на ' . $code . '/' . $type . '/' . $extension . ' не в access и modify';
		}
	}

	return $errors;
}

function forbiddenReason(string $relative): string {
	$segments = explode('/', $relative);
	$base = end($segments);

	if (in_array($relative, ['config.php', 'admin/config.php', 'install.lock', '.htaccess'], true)) {
		return 'локальный файл';
	}

	if (in_array('.git', $segments, true) || in_array($base, ['.git', '.env', 'hot', 'dev.json'], true)) {
		return 'файл разработки';
	}

	foreach (['system/storage/cache/', 'system/storage/logs/', 'system/storage/session/', 'system/storage/upload/', 'system/storage/download/', 'image/cache/'] as $dir) {
		if (str_starts_with($relative, $dir) && $base !== 'index.html') {
			return 'данные магазина';
		}
	}

	if (str_starts_with($relative, 'extension/ocmod/') && $base !== 'index.html') {
		return 'кеш окмода';
	}

	return '';
}

/**
 * @return array<string,mixed>|null
 */
function readPackageInstall(string $zip): ?array {
	try {
		$archive = new PharData($zip);

		if (!isset($archive['install.json'])) {
			return null;
		}

		$data = json_decode($archive['install.json']->getContent(), true);
	} catch (Throwable $e) {
		return null;
	}

	return is_array($data) ? $data : null;
}

function readReVersion(string $startup): string {
	return preg_match("/define\('OCN_RE_VERSION',\s*'([^']+)'\)/", $startup, $match) ? $match[1] : '';
}

function readCoreVersion(string $index): string {
	return preg_match("/define\('VERSION',\s*'([^']+)'\)/", $index, $match) ? $match[1] : '';
}

/**
 * @return array{name:string,files:array<string,string>,remove:list<string>,required:list<string>,packages:list<array{code:string,source:string,build:string,zip:string}>}
 */
function readReleaseConfig(string $path): array {
	$data = json_decode((string)@file_get_contents($path), true);

	if (!is_array($data)) {
		fail('Не удалось прочитать ' . $path);
	}

	foreach (['name', 'files', 'remove', 'required', 'packages'] as $key) {
		if (!isset($data[$key])) {
			fail('В release.json нет ключа ' . $key);
		}
	}

	foreach ($data['packages'] as $package) {
		// Пакет из закоммиченного дерева (tree), опубликованный архив (url)
		// или из рабочего дерева своим build.php (build).
		if (isset($package['tree'])) {
			$keys = ['code', 'source', 'tree'];
		} elseif (isset($package['url'])) {
			$keys = ['code', 'url', 'version', 'sha256'];

			if (!str_starts_with((string)$package['url'], 'https://') || !preg_match('/^[0-9a-f]{64}$/i', (string)($package['sha256'] ?? ''))) {
				fail('В release.json у пакета ' . $package['code'] . ' url не https или sha256 не 64 шестнадцатеричных знака.');
			}
		} else {
			$keys = ['code', 'source', 'build', 'zip'];
		}

		foreach ($keys as $key) {
			if (!isset($package[$key]) || !is_string($package[$key]) || $package[$key] === '') {
				fail('В release.json у пакета нет поля ' . $key);
			}
		}

		if (isset($package['prerelease']) && ($package['prerelease'] !== true || !isset($package['url'])
			|| !preg_match('/^\d+\.\d+\.\d+-(?:alpha|beta|rc)\.[1-9]\d*$/D', $package['version'] ?? '')
			|| ($package['choice']['default'] ?? null) !== false || isset($package['enable']))) {
			fail('Предварительный пакет ' . $package['code'] . ' должен быть доступен только по явному выбору.');
		}

		// Выбор в установщике: группа, расширение пакета, название и пояснение на языках установщика.
		if (isset($package['choice'])) {
			$choice = $package['choice'];

			if (empty($package['preinstall'])) {
				fail('В release.json choice у пакета ' . $package['code'] . ' без preinstall.');
			}

			if (array_key_exists('default', $choice) && !is_bool($choice['default'])) {
				fail('В release.json choice.default пакета ' . $package['code'] . ' должно быть true или false.');
			}

			foreach (['group', 'type', 'code'] as $key) {
				if (!is_string($choice[$key] ?? null) || !preg_match('/^[a-z0-9_]+$/', $choice[$key])) {
					fail('В release.json у choice пакета ' . $package['code'] . ' нет поля ' . $key);
				}
			}

			foreach (['title', 'help'] as $key) {
				foreach (['ru-ru', 'en-gb'] as $language) {
					if (!is_string($choice[$key][$language] ?? null) || $choice[$key][$language] === '') {
						fail('В release.json у choice пакета ' . $package['code'] . ' нет ' . $key . ' для ' . $language);
					}
				}
			}

			if (isset($package['enable']) && [$package['enable']['type'] ?? '', $package['enable']['code'] ?? ''] !== [$choice['type'], $choice['code']]) {
				fail('В release.json у пакета ' . $package['code'] . ' choice и enable про разные расширения.');
			}
		}

		// Включённое расширение пакета: только у предустановленного.
		if (isset($package['enable'])) {
			if (empty($package['preinstall'])) {
				fail('В release.json enable у пакета ' . $package['code'] . ' без preinstall.');
			}

			// config — файл пакета с событиями и настройками. Пакет без такого файла
			// перечисляет их прямо в enable: events, startups, settings.
			foreach (['type', 'code', 'config'] as $key) {
				if ($key === 'config' && !isset($package['enable'][$key])) {
					continue;
				}

				if (!isset($package['enable'][$key]) || !is_string($package['enable'][$key]) || !preg_match('/^[a-z0-9_\/.]+$/', $package['enable'][$key])) {
					fail('В release.json у enable пакета ' . $package['code'] . ' нет поля ' . $key);
				}
			}

			foreach (['events', 'startups', 'settings'] as $key) {
				if (isset($package['enable'][$key]) && !is_array($package['enable'][$key])) {
					fail('В release.json у enable пакета ' . $package['code'] . ' поле ' . $key . ' не список.');
				}
			}

			if (!empty($package['enable']['default']) && $package['enable']['type'] !== 'theme') {
				fail('В release.json default у enable пакета ' . $package['code'] . ' допустим только для темы.');
			}
		}
	}

	return $data;
}

/**
 * @param list<string> $args
 */
function runGit(string $cwd, array $args, bool $trim = true): string {
	$process = proc_open(array_merge(['git', '-C', $cwd], $args), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

	if (!is_resource($process)) {
		fail('Не удалось запустить git.');
	}

	$stdout = (string)stream_get_contents($pipes[1]);
	$stderr = (string)stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);

	if (proc_close($process) !== 0) {
		fail('git ' . implode(' ', $args) . ":\n" . trim($stderr));
	}

	return $trim ? trim($stdout) : $stdout;
}

function fail(string $message): never {
	fwrite(STDERR, $message . PHP_EOL);
	exit(1);
}
