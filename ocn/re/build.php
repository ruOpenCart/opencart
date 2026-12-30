<?php
/**
 * Собирает архив русской сборки OpenCart: ocn/re/dist/opencart-<версия>.zip.
 *
 * Ядро берётся из закоммиченного upload/ (HEAD), а не из рабочего дерева: в архив
 * не попадут config.php, кеш, install.lock и живые копии пакетов. Пакет с ключом tree
 * упаковывается из закоммиченного дерева: у сабмодуля — из коммита, что записан в HEAD
 * форка (для релиза дерево должно совпадать с тегом версии из его install.json), у
 * каталога форка — из HEAD. Пакет с ключом url — опубликованный архив (выпуск на GitHub),
 * он скачивается и сверяется по SHA-256 и версии из release.json.
 * Остальные собираются своими build.php. Архивы кладутся в
 * system/storage/marketplace/, откуда их показывает «Расширения → Установщик».
 * Пакет с preinstall сразу разложен в extension/ и записан в установочные SQL, а с
 * enable ещё и включено его расширение (oc_extension, права, события, настройки).
 * Состав архива задан в release.json.
 * Версия — константа OCN_RE_VERSION в upload/system/startup.php.
 *
 * php ocn/re/build.php [--allow-dirty] [--no-package-build] [--no-check]
 *
 *   --allow-dirty       собрать, даже если в исходниках пакетов есть незакоммиченные правки
 *   --no-package-build  не запускать build.php пакетов без tree, взять готовые zip из их dist/
 *   --no-check          не проверять результат (check.php)
 *
 * Справка: php ocn/re/build.php --help
 */

declare(strict_types=1);

require __DIR__ . DIRECTORY_SEPARATOR . 'check.php';
require_once __DIR__ . '/integrity.php';

$reDir = str_replace('\\', '/', realpath(__DIR__));
$root = dirname($reDir, 2);

$options = parseBuildOptions(array_slice($argv, 1));

if ($options['help']) {
	fwrite(STDOUT, helpText());
	exit(0);
}

$config = readReleaseConfig($reDir . '/release.json');
$themeCandidate = (string)getenv('RE_PREVIEW_THEME_SHA256');
$catalogCandidates = array_filter([
    'ocn_admin' => (string)getenv('RE_PREVIEW_ADMIN_SHA256'),
    'ocn_search' => (string)getenv('RE_PREVIEW_SEARCH_SHA256'),
    'ocn_quick_order' => (string)getenv('RE_PREVIEW_QUICK_SHA256')
], static fn(string $hash): bool => $hash !== '');
foreach ($catalogCandidates as $hash) {
    if (!$options['preview-updater'] || !preg_match('/^[a-f0-9]{64}$/D', $hash)) {
        fail('Catalog candidates require SHA-256 and --preview-updater');
    }
}
if ($themeCandidate !== '' && (!$options['preview-updater'] || !preg_match('/^[a-f0-9]{64}$/D', $themeCandidate))) {
    fail('RE_PREVIEW_THEME_SHA256 requires a SHA-256 and --preview-updater');
}
if ($options['preview-updater']) {
    if (!$options['allow-dirty'] || $options['no-check'] || $options['local-ocn'] || $options['prepare-updater']) {
        fail('Use --preview-updater with --allow-dirty and checks enabled');
    }
    foreach ($config['packages'] as &$item) {
        $candidate = $item['code'] === 'ocn_theme_ai_simple' ? $themeCandidate : ($catalogCandidates[$item['code']] ?? '');
        if ($candidate !== '') {
            unset($item['url'], $item['sha256'], $item['version']);
            $item['source'] = $item['code'] === 'ocn_theme_ai_simple' ? 'ocn/theme' : 'ocn/' . substr($item['code'], 4);
            $item['zip'] = 'ocn/re/build/candidates/' . $candidate . '.zip';
            $item['local_hash'] = $candidate;
            if (!is_file($root . '/' . $item['zip']) || hash_file('sha256', $root . '/' . $item['zip']) !== $candidate) {
                fail('Missing or mismatched candidate: ' . $item['code']);
            }
            continue;
        }
        if (!in_array($item['code'], ['ocn_admin','ocn_seo','ocn_updater'], true)) continue;
        unset($item['url'], $item['sha256'], $item['version']);
        $item['source'] = 'ocn/' . substr($item['code'], 4);
        $item['zip'] = $item['source'].'/dist/'.($item['code']==='ocn_updater' ? '1.4.0/' : '').$item['code'].'.ocmod.zip';
        if (!is_file($root . '/' . $item['zip'])) fail('Missing preview package: ' . $item['zip']);
        $item['local_hash'] = hash_file('sha256', $root . '/' . $item['zip']);
    }
    unset($item);
    $options['no-package-build'] = true;
}
if ($options['prepare-updater'] && $options['local-ocn']) fail('Для подготовки Updater не нужен --local-ocn');
if ($options['local-ocn'] || $options['prepare-updater']) {
	if (!$options['allow-dirty'] || $options['no-check']) fail('Локальная сборка требует --allow-dirty и включённых проверок');
	require_once __DIR__ . '/local-packages.php';
	if ($options['prepare-updater']) {
        $config['packages'] = array_values(array_filter($config['packages'], static fn($p) => $p['code'] === 'ocn_admin'));
        if (count($config['packages']) !== 1) fail('Missing Admin');
        // The RE2 bridge preserves its original Admin, independently of fresh installs.
        $config['packages'][0]['version'] = '1.1.0';
        $config['packages'][0]['url'] = 'https://github.com/ruOpenCart/ocn-admin/releases/download/v1.1.0/ocn_admin.ocmod.zip';
        $config['packages'][0]['sha256'] = 'b996dd23171ab22587e222d6b41391b21fe26887231a90d31d03bd5c7a58c4c0';
    } else {
        $config = localPackages($config);
    }
	$options['no-package-build'] = true;
}

$commit = runGit($root, ['rev-parse', 'HEAD']);
$commitTime = (int)runGit($root, ['show', '-s', '--format=%ct', 'HEAD']);
$version = readReVersion(runGit($root, ['show', 'HEAD:upload/system/startup.php'], false));

if ($version === '') {
	fail('В upload/system/startup.php (HEAD) нет константы OCN_RE_VERSION.');
}

fwrite(STDOUT, "Сборка {$version}, коммит " . substr($commit, 0, 10) . PHP_EOL);

// Исходники пакетов собираются из рабочего дерева, поэтому они должны совпадать с коммитом.
$dirty = dirtyPackages($root, $config['packages']);

if ($dirty) {
	$message = "Исходники пакетов не совпадают с HEAD:\n  " . implode("\n  ", $dirty);

	if (!$options['allow-dirty']) {
		fail($message . "\nЗакоммитьте правки или соберите с --allow-dirty (не для релиза).");
	}

	fwrite(STDERR, $message . "\nПродолжаю: --allow-dirty." . PHP_EOL);
}

$buildDir = $reDir . '/build';
$staging = $buildDir . ($options['prepare-updater'] ? '/updater-base' : ($options['preview-updater'] ? '/staging-preview' : ($options['local-ocn'] ? '/staging-local' : '/staging'))) . $options['test-suffix'];
$distDir = $reDir . '/dist';

removeTree($staging);
makeDir($staging . '/upload');
if (!$options['prepare-updater']) makeDir($distDir);

// 1. Ядро из HEAD.
$count = exportUpload($root, $staging . '/upload', $config['remove']);
fwrite(STDOUT, "Ядро: {$count} файлов из HEAD:upload" . PHP_EOL);

// 2. Пакеты OCN.
$choices = [];

foreach ($config['packages'] as $package) {
	if (isset($package['tree'])) {
		// Пакет из закоммиченного дерева сабмодуля, записанного в форке: не зависит от рабочего дерева.
		[$zip, $problem] = buildTreePackage($root, $package, $buildDir . '/packages', $commitTime);

		if ($problem !== '') {
			if (!$options['allow-dirty']) {
				fail($problem . "\nДля релиза пакет должен совпадать с тегом. Собрать всё равно: --allow-dirty.");
			}

			fwrite(STDERR, $problem . "\nПродолжаю: --allow-dirty." . PHP_EOL);
			$dirty[] = $problem;
		}
	} elseif (isset($package['url'])) {
		// Опубликованный архив: скачан и сверен по SHA-256.
		$zip = downloadPackage($package, $buildDir . '/packages');
	} else {
		if ($package['code'] === 'ocn_updater' && !$options['no-package-build']) {
			// The RE1 bridge replaces the core and Admin, not the other OCN packages.
			writeIntegrityManifest($staging . '/upload', $version);
			$manifest = $staging . '/upload/system/ocn-integrity.json';
			writeFile($manifest, updaterIntegrity((string)file_get_contents($manifest)));
		}
		$zip = buildScriptPackage($root, $package, $options['no-package-build']);
	}

	$target = $staging . '/upload/system/storage/marketplace/' . $package['code'] . '.ocmod.zip';

	if (!copy($zip, $target) || (isset($package['local_hash']) && hash_file('sha256', $target) !== $package['local_hash'])) {
		fail('Не удалось скопировать ' . $zip);
	}

	// Пакет сразу установлен: файлы в extension/<код>, записи в установочных SQL.
	if (!empty($package['preinstall'])) {
		$install = readPackageInstall($zip);

		if ($install === null) {
			fail('В архиве ' . $zip . ' нет читаемого install.json');
		}

		$modifications = [];
		$paths = preinstallPackage($staging . '/upload', $package['code'], $zip, $modifications);
		$patched = registerPackageInSql($staging . '/upload/install', $package['code'], $install, $paths, $commitTime, $modifications);
		fwrite(STDOUT, 'Пакет ' . $package['code'] . ' предустановлен: путей ' . count($paths) . ', модификаторов ' . count($modifications) . ', SQL: ' . implode(', ', $patched) . PHP_EOL);

		// Расширение пакета сразу включено: как после «Установить» в списке расширений.
		if (isset($package['enable'])) {
			$rows = enablePackageInSql($staging . '/upload', $package['code'], $package['enable']);
			fwrite(STDOUT, 'Расширение ' . $package['enable']['type'] . '/' . $package['enable']['code'] . ' включено: ' . $rows . PHP_EOL);
		}

		if (isset($package['choice'])) {
			$choices[] = installerChoice($staging . '/upload', $package);
		}
	}
}

// Список пакетов для шага 3 установщика и ключей --copy, --install (install/ocn_install.php).
writeFile($staging . '/upload/install/ocn_packages.php', "<?php\n// Russian Edition: packages offered by the installer. Written by the release build.\nreturn " . var_export($choices, true) . ";\n");

writeIntegrityManifest($staging . '/upload', $version);

if ($options['prepare-updater']) {
	fwrite(STDOUT, "Основа Updater (ядро HEAD и Admin 1.1.0 из RE2): $staging/upload\n");
	exit(0);
}

// 3. Файлы в корне архива, тоже из HEAD.
foreach ($config['files'] as $name => $source) {
	writeFile($staging . '/' . $name, runGit($root, ['show', 'HEAD:' . $source], false));
}

// 4. Проверки.
if (!$options['no-check']) {
	fwrite(STDOUT, PHP_EOL);
	$errors = runChecks($staging, $config, $version, STDOUT, !$options['allow-dirty']);

	if ($errors) {
		fail("Проверки не прошли:\n  " . implode("\n  ", $errors));
	}
}

// 5. Архив.
$zipPath = $distDir . '/' . $config['name'] . '-' . $version . ($options['preview-updater'] ? ($catalogCandidates ? '-preview-catalog' : ($themeCandidate !== '' ? '-preview-theme' : '-preview')) : ($options['local-ocn'] ? '-local' : '')) . $options['test-suffix'] . '.zip';
$temporary = $zipPath . '.' . bin2hex(random_bytes(8)) . '.zip';
register_shutdown_function(static function () use ($temporary): void {
	if (is_file($temporary)) unlink($temporary);
	if (is_file($temporary . '.sha256')) unlink($temporary . '.sha256');
});
$entries = writeZipFromDir($staging, $temporary, $commitTime);
if (!$options['no-check']) {
	try {
		verifyReArchive($staging, $temporary);
	} catch (Throwable $error) {
		fail('Проверка итогового ZIP: ' . $error->getMessage());
	}
}
try {
	$digest = replaceReArchive($temporary, $zipPath);
} catch (Throwable $error) {
	fail($error->getMessage());
}

fwrite(STDOUT, PHP_EOL . 'Архив: ' . $zipPath . PHP_EOL);
fwrite(STDOUT, 'Файлов: ' . $entries . ', размер: ' . round(filesize($zipPath) / 1048576, 1) . ' МБ' . PHP_EOL);
fwrite(STDOUT, 'SHA-256: ' . $digest . PHP_EOL);

if ($dirty) {
	fwrite(STDOUT, 'Тестовая сборка. До выпуска устраните расхождения:' . PHP_EOL . '  ' . implode(PHP_EOL . '  ', $dirty) . PHP_EOL);
}

exit(0);

// ---------------------------------------------------------------------------

/**
 * Пакет из дерева $package['tree'] в $package['source'], закоммиченного в HEAD форка.
 * Если source — сабмодуль, дерево берётся из того коммита сабмодуля, что записан в форке,
 * и для релиза тег с версией из install.json должен указывать на то же дерево.
 * Если source — обычный каталог форка, дерево берётся из HEAD форка.
 *
 * @param array<string, mixed> $package
 * @return array{0:string,1:string} путь к zip и описание расхождения с тегом (пусто, если его нет)
 */
function buildTreePackage(string $root, array $package, string $outDir, int $timestamp): array {
	$source = $package['source'];
	$tree = trim($package['tree'], '/');
	$link = runGit($root, ['ls-tree', 'HEAD', '--', $source]);
	$submodule = str_starts_with($link, '160000 ');

	if (!$submodule && !str_starts_with($link, '040000 ')) {
		fail($source . ' в HEAD нет: ни сабмодуля, ни каталога.');
	}

	$commit = $submodule ? (preg_split('/\s+/', $link)[2] ?? '') : runGit($root, ['rev-parse', 'HEAD']);
	$repo = $submodule ? $root . '/' . $source : $root;
	$prefix = $submodule ? $tree : $source . '/' . $tree;
	$stage = $outDir . '/' . $package['code'];

	removeTree($stage);
	makeDir($stage);
	exportTree($repo, $commit, $prefix, $stage, []);

	// Standalone OCN builders bundle the notices from the same repository revision.
	if ($package['code'] !== 'ocn_language_russian') {
		foreach (['LICENSE', 'LICENSE.ru.txt'] as $license) {
			$file = $submodule ? $license : $source . '/' . $license;
			writeFile($stage . '/system/library/licenses/' . $license, runGit($repo, ['show', $commit . ':' . $file], false));
		}
	}

	$install = json_decode((string)file_get_contents($stage . '/install.json'), true);
	$version = is_array($install) ? (string)($install['version'] ?? '') : '';

	if ($version === '' || ($install['code'] ?? '') !== $package['code']) {
		fail($source . '/' . $tree . '/install.json: нет версии или код не ' . $package['code']);
	}

	// Дерево пакета из сабмодуля должно совпадать с деревом под тегом этой версии.
	// Пакет в каталоге форка версионируется вместе с форком.
	$problem = '';

	if ($submodule) {
		// SemVer-пакеты ставят тег v<версия>, языковой пакет — <версия> без префикса.
		$tag = '';
		$tagged = '';

		foreach (['v' . $version, $version] as $candidate) {
			if (runGit($repo, ['tag', '--list', $candidate]) === $candidate) {
				$tag = $candidate;
				$tagged = runGit($repo, ['rev-parse', 'refs/tags/' . $candidate . '^{commit}']);
				break;
			}
		}

		if ($tagged === '') {
			$problem = $source . ': нет тега v' . $version . ' или ' . $version . ' (версия из install.json)';
		} elseif (runGit($repo, ['rev-parse', $tagged . ':' . $tree]) !== runGit($repo, ['rev-parse', $commit . ':' . $tree])) {
			$problem = $source . ': ' . $tree . ' в коммите ' . substr($commit, 0, 10) . ' отличается от тега ' . $tag;
		}
	}

	$zip = $outDir . '/' . $package['code'] . '.ocmod.zip';
	writeZipFromDir($stage, $zip, $timestamp);

	fwrite(STDOUT, PHP_EOL . 'Пакет ' . $package['code'] . ' ' . $version . ' из ' . $source . '@' . substr($commit, 0, 10) . ':' . $tree . PHP_EOL);

	return [$zip, $problem];
}

/**
 * Пакет, опубликованный архивом (выпуск на GitHub): скачивается по $package['url'] в
 * build/packages/<код>.ocmod.zip и сверяется с $package['sha256'] и версией
 * $package['version'] из release.json. Архив из прошлой сборки с тем же хешем
 * не скачивается заново, поэтому повторная сборка обходится без сети.
 *
 * @param array<string, mixed> $package
 */
function downloadPackage(array $package, string $outDir): string {
	$zip = $outDir . '/' . $package['code'] . '.ocmod.zip';
	$sha256 = strtolower($package['sha256']);

	makeDir($outDir);

	if (!is_file($zip) || hash_file('sha256', $zip) !== $sha256) {
		fwrite(STDOUT, PHP_EOL . 'Скачиваю ' . $package['url'] . PHP_EOL);

		$curl = curl_init($package['url']);
		curl_setopt_array($curl, [
			CURLOPT_RETURNTRANSFER  => true,
			CURLOPT_FOLLOWLOCATION  => true,
			CURLOPT_PROTOCOLS       => CURLPROTO_HTTPS,
			CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
			CURLOPT_CONNECTTIMEOUT  => 20,
			CURLOPT_TIMEOUT         => 300,
			CURLOPT_FAILONERROR     => true
		]);

		// PHP под Windows часто без файла корневых сертификатов: берём системное хранилище.
		// Проверка сертификата остаётся включённой.
		if (PHP_OS_FAMILY === 'Windows' && defined('CURLSSLOPT_NATIVE_CA') && !ini_get('curl.cainfo')) {
			curl_setopt($curl, CURLOPT_SSL_OPTIONS, CURLSSLOPT_NATIVE_CA);
		}
		$data = curl_exec($curl);

		if (!is_string($data)) {
			fail('Не удалось скачать ' . $package['url'] . ': ' . curl_error($curl));
		}

		if (hash('sha256', $data) !== $sha256) {
			fail('SHA-256 архива ' . $package['url'] . ' не совпадает с release.json: ' . hash('sha256', $data));
		}

		writeFile($zip, $data);
	}

	$install = readPackageInstall($zip);

	if (($install['code'] ?? '') !== $package['code'] || ($install['version'] ?? '') !== $package['version']) {
		fail($package['url'] . ': в install.json код «' . ($install['code'] ?? '') . '», версия «' . ($install['version'] ?? '') . '», в release.json ' . $package['code'] . ' ' . $package['version']);
	}

	fwrite(STDOUT, PHP_EOL . 'Пакет ' . $package['code'] . ' ' . $package['version'] . ' из ' . $package['url'] . ', SHA-256 сверен' . PHP_EOL);

	return $zip;
}


/**
 * Пакет, который собирает свой build.php в рабочем дереве.
 *
 * @param array<string, mixed> $package
 */
function buildScriptPackage(string $root, array $package, bool $noBuild): string {
	if (!$noBuild) {
		$args = [];

		if (($package['version'] ?? '') === 'git-tag') {
			$args[] = '--version=' . runGit($root . '/' . $package['source'], ['describe', '--tags']);
		}

		fwrite(STDOUT, PHP_EOL . "== {$package['build']} " . implode(' ', $args) . PHP_EOL);
		runPhp($root, $package['build'], $args);
	}

	$zip = $root . '/' . $package['zip'];

	if (!is_file($zip)) {
		fail('Нет архива пакета: ' . $package['zip']);
	}

	return $zip;
}

// ---------------------------------------------------------------------------

function helpText(): string {
	return <<<TXT
Сборка архива русской сборки OpenCart.

  php ocn/re/build.php [--allow-dirty] [--no-package-build] [--no-check]

  --allow-dirty       собрать, даже если в исходниках пакетов есть незакоммиченные правки
  --no-package-build  не запускать build.php пакетов без tree, взять готовые zip из их dist/
  --no-check          не проверять результат
  --local-ocn         только с --allow-dirty, проверить и взять ZIP всех пакетов из dist, результат в *-local.zip
  --preview-updater   с --allow-dirty, локальные Admin, SEO и Updater. Для отдельной проверки темы задайте RE_PREVIEW_THEME_SHA256 и поместите ZIP в ocn/re/build/candidates/<sha256>.zip
                      RE_PREVIEW_{ADMIN,SEARCH,QUICK}_SHA256 добавляют пакеты в отдельный архив preview-catalog
  --prepare-updater   с --allow-dirty, только ядро и Admin из release.json в build/updater-base/upload
  --test-suffix=NAME  отдельные временные каталог и ZIP, требуется --allow-dirty

Результат: ocn/re/dist/opencart-<версия>.zip, распакованная копия — ocn/re/build/staging/.

TXT;
}

/**
 * @param list<string> $args
 * @return array{help:bool,allow-dirty:bool,no-package-build:bool,no-check:bool,local-ocn:bool,prepare-updater:bool,preview-updater:bool,test-suffix:string}
 */
function parseBuildOptions(array $args): array {
	$options = ['help' => false, 'allow-dirty' => false, 'no-package-build' => false, 'no-check' => false, 'local-ocn' => false, 'prepare-updater' => false, 'preview-updater' => false, 'test-suffix' => ''];

	foreach ($args as $arg) {
		if (preg_match('/^--test-suffix=([a-z0-9][a-z0-9-]{0,31})$/D', $arg, $match)) {
			$options['test-suffix'] = '-test-' . $match[1];
			continue;
		}
		$key = ltrim($arg, '-');

		if ($arg === '-h') {
			$key = 'help';
		}

		if (!str_starts_with($arg, '-') || !array_key_exists($key, $options)) {
			fail('Неизвестный аргумент: ' . $arg . "\n" . helpText());
		}

		$options[$key] = true;
	}

	if ($options['test-suffix'] !== '' && (!$options['allow-dirty'] || $options['no-check'] || $options['prepare-updater'])) {
		fail('--test-suffix requires --allow-dirty and checks, without --prepare-updater');
	}
	return $options;
}

/**
 * Пакеты, чьи исходники в рабочем дереве отличаются от HEAD.
 *
 * @param list<array{code:string,source:string,build:string,zip:string}> $packages
 * @return list<string>
 */
function dirtyPackages(string $root, array $packages): array {
	$dirty = [];

	foreach ($packages as $package) {
		// Пакет tree берётся из коммита, записанного в форке, url — из опубликованного архива:
		// рабочее дерево не важно.
		if (isset($package['tree']) || isset($package['url'])) {
			continue;
		}

		$source = $package['source'];
		$tree = runGit($root, ['ls-tree', 'HEAD', '--', $source]);

		if (str_starts_with($tree, '160000 ')) {
			// Сабмодуль: тот же коммит, что записан в форке, и без своих правок.
			$recorded = preg_split('/\s+/', $tree)[2] ?? '';
			$actual = runGit($root . '/' . $source, ['rev-parse', 'HEAD']);

			if ($recorded !== $actual) {
				$dirty[] = $source . ': сабмодуль на ' . substr($actual, 0, 10) . ', в HEAD записан ' . substr($recorded, 0, 10);
			}

			if (runGit($root . '/' . $source, ['status', '--porcelain']) !== '') {
				$dirty[] = $source . ': незакоммиченные правки в сабмодуле';
			}

			continue;
		}

		if (runGit($root, ['status', '--porcelain', '--untracked-files=all', '--', $source]) !== '') {
			$dirty[] = $source . ': незакоммиченные или новые файлы';
		}
	}

	return $dirty;
}

/**
 * Выгружает upload/ из HEAD в $target без файлов из списка remove.
 *
 * @param list<string> $remove пути относительно upload/
 */
function exportUpload(string $root, string $target, array $remove): int {
	return exportTree($root, 'HEAD', 'upload', $target, $remove);
}

/**
 * Выгружает каталог $prefix из коммита $rev репозитория $root в $target без файлов из списка remove.
 * Содержимое берётся из объектов git как есть, без перевода концов строк.
 *
 * @param list<string> $remove пути относительно $prefix
 */
function exportTree(string $root, string $rev, string $prefix, string $target, array $remove): int {
	$list = runGit($root, ['ls-tree', '-r', '-z', '--full-tree', $rev, '--', $prefix], false);
	$items = [];

	foreach (explode("\0", rtrim($list, "\0")) as $line) {
		[$meta, $path] = explode("\t", $line, 2);
		[$mode, $type, $sha] = explode(' ', $meta);

		if ($type !== 'blob' || $mode === '120000') {
			fail('В ' . $prefix . '/ неожиданный объект (' . $mode . ' ' . $type . '): ' . $path);
		}

		$relative = substr($path, strlen($prefix) + 1);

		if (isRemoved($relative, $remove)) {
			continue;
		}

		$items[] = [$sha, $relative];
	}

	$process = proc_open(['git', '-C', $root, 'cat-file', '--batch'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => STDERR], $pipes);

	if (!is_resource($process)) {
		fail('Не удалось запустить git cat-file.');
	}

	foreach ($items as [$sha, $relative]) {
		fwrite($pipes[0], $sha . "\n");
		fflush($pipes[0]);

		$header = fgets($pipes[1]);

		if ($header === false || !preg_match('/^[0-9a-f]+ blob (\d+)$/', rtrim($header), $match)) {
			fail('git cat-file вернул неожиданный ответ для ' . $relative);
		}

		$size = (int)$match[1];
		$data = $size > 0 ? stream_get_contents($pipes[1], $size) : '';

		if ($data === false || strlen($data) !== $size) {
			fail('Не удалось прочитать ' . $relative);
		}

		fread($pipes[1], 1);
		writeFile($target . '/' . $relative, $data);
	}

	fclose($pipes[0]);
	fclose($pipes[1]);

	if (proc_close($process) !== 0) {
		fail('git cat-file завершился с ошибкой.');
	}

	return count($items);
}

/**
 * @param list<string> $remove
 */
function isRemoved(string $relative, array $remove): bool {
	foreach ($remove as $path) {
		$path = trim($path, '/');

		if ($relative === $path || str_starts_with($relative, $path . '/')) {
			return true;
		}
	}

	return false;
}

/**
 * Раскладывает архив пакета так же, как «Расширения → Установщик»
 * (admin/controller/marketplace/installer.php, метод install): файлы в extension/<код>/,
 * image/ — в image/, system/storage/ — в storage. Уже существующий файл ядра не
 * перезаписывается. Возвращает пути для oc_extension_path в том же виде, что пишет установщик.
 * Файлы ocmod/*.ocmod.xml, как и у установщика, не копируются: их XML попадает в
 * $modifications и потом в oc_modification выключенным (метод add установщика).
 *
 * @param array<string,string> $modifications XML модификаторов пакета по коду
 * @return list<string>
 */
function preinstallPackage(string $upload, string $code, string $zip, array &$modifications = []): array {
	$prefixLength = strlen('phar://' . str_replace('\\', '/', (string)realpath($zip))) + 1;
	$entries = [];

	foreach (new RecursiveIteratorIterator(new PharData($zip)) as $item) {
		$entries[substr(str_replace('\\', '/', $item->getPathname()), $prefixLength)] = $item;
	}

	ksort($entries, SORT_STRING);

	if (is_dir($upload . '/extension/' . $code)) {
		fail('Каталог extension/' . $code . ' уже есть в ядре.');
	}

	$paths = [];

	foreach ($entries as $destination => $item) {
		if (in_array('..', explode('/', $destination), true)) {
			fail('Недопустимый путь в архиве пакета: ' . $destination);
		}

		if (str_starts_with($destination, 'ocmod/')) {
			if (str_ends_with($destination, '.ocmod.xml')) {
				// Код модификатора установщик берёт из имени файла.
				$modifications[basename($destination, '.ocmod.xml')] = $item->getContent();
			}

			continue;
		}

		$path = $code . '/' . $destination;
		$base = $upload . '/extension/';
		$prefix = '';

		if (str_starts_with($destination, 'image/')) {
			$path = $destination;
			$base = $upload . '/';
		}

		if (str_starts_with($destination, 'system/storage/')) {
			$path = substr($destination, strlen('system/storage/'));
			$base = $upload . '/system/storage/';
			$prefix = 'system/storage/';
		}

		$current = '';

		foreach (explode('/', dirname($path)) as $directory) {
			$current = $current === '' ? $directory : $current . '/' . $directory;

			if (!is_dir($base . $current)) {
				makeDir($base . $current);
				$paths[] = $prefix . $current;
			}
		}

		if (!is_file($base . $path)) {
			writeFile($base . $path, $item->getContent());
			$paths[] = $prefix . $path;
		}
	}

	return $paths;
}

/**
 * Регистрирует предустановленный пакет в каждом install/opencart-*.sql:
 * строка oc_extension_install (своя версия из install.json, либо новая строка)
 * и oc_extension_path со всеми путями. Без этого установщик расширений не сможет
 * обновить или удалить пакет. Модификаторы пакета — строки oc_modification со status 0,
 * как их записывает установщик: включает их владелец в «Расширения → Модификаторы».
 *
 * @param array<string,mixed> $install
 * @param list<string> $paths
 * @param array<string,string> $modifications XML модификаторов по коду
 * @return list<string> изменённые файлы
 */
function registerPackageInSql(string $installDir, string $code, array $install, array $paths, int $timestamp, array $modifications = []): array {
	$files = glob($installDir . '/opencart-*.sql') ?: [];
	$patched = [];

	foreach ($files as $file) {
		$sql = (string)file_get_contents($file);

		if (!preg_match('/^INSERT INTO `oc_extension_install`.*?\);$/ms', $sql, $match, PREG_OFFSET_CAPTURE)) {
			fail('В ' . basename($file) . ' нет oc_extension_install.');
		}

		[$statement, $offset] = $match[0];
		$string = "'((?:[^'\\\\]|\\\\.)*)'";
		$rowPattern = '/\((\d+), (\d+), (\d+), ' . $string . ', ' . $string . ', ' . $string . ', ' . $string . '/';
		preg_match_all($rowPattern, $statement, $rows, PREG_SET_ORDER);

		$id = 0;
		$maxId = 0;

		foreach ($rows as $row) {
			if ($row[6] === $code) {
				$id = (int)$row[1];
			}
		}

		// Новый id — после всех строк, в том числе дописанных для предыдущих пакетов.
		preg_match_all('/^INSERT INTO `oc_extension_install`.*?\);$/ms', $sql, $statements);
		preg_match_all($rowPattern, implode("\n", $statements[0]), $all, PREG_SET_ORDER);

		foreach ($all as $row) {
			$maxId = max($maxId, (int)$row[1]);
		}

		$append = '';

		if ($id) {
			// Строка уже есть: версия — из пакета, который лежит в архиве.
			$statement = preg_replace_callback($rowPattern, static function (array $row) use ($code, $install): string {
				if ($row[6] !== $code) {
					return $row[0];
				}

				return '(' . $row[1] . ', ' . $row[2] . ', ' . $row[3] . ", '" . $row[4] . "', '" . $row[5] . "', '" . $row[6] . "', " . sqlString((string)($install['version'] ?? '')) ;
			}, $statement);

			$sql = substr_replace($sql, $statement, $offset, strlen($match[0][0]));
		} else {
			$id = $maxId + 1;
			$append .= "\nINSERT INTO `oc_extension_install` (`extension_install_id`, `extension_id`, `extension_download_id`, `name`, `description`, `code`, `version`, `author`, `link`, `status`, `date_added`)\n"
				. 'VALUES (' . $id . ', 0, 0, ' . implode(', ', array_map(static fn(string $key): string => sqlString((string)($install[$key] ?? '')), ['name', 'description']))
				. ', ' . sqlString($code) . ', '
				. implode(', ', array_map(static fn(string $key): string => sqlString((string)($install[$key] ?? '')), ['version', 'author', 'link']))
				. ', 1, ' . sqlString(date('Y-m-d H:i:s', $timestamp)) . ");\n";
		}

		$values = array_map(static fn(string $path): string => '(' . $id . ', ' . sqlString($path) . ')', $paths);
		$append .= "\nINSERT INTO `oc_extension_path` (`extension_install_id`, `path`)\nVALUES " . implode(",\n       ", $values) . ";\n";

		foreach ($modifications as $modificationCode => $xml) {
			$append .= "\nINSERT INTO `oc_modification` (`extension_install_id`, `name`, `description`, `code`, `author`, `version`, `link`, `xml`, `status`, `date_added`)\nVALUES ("
				. $id . ', ' . implode(', ', array_map('sqlString', modificationRow($xml, (string)$modificationCode)))
				. ', 0, ' . sqlString(date('Y-m-d H:i:s', $timestamp)) . ");\n";
		}

		$sql = rtrim($sql, "\r\n") . "\n\n-----------------------------------------------------------\n\n--\n-- " . $code . "\n--\n" . $append;
		writeFile($file, $sql);
		$patched[] = basename($file);
	}

	return $patched;
}

/**
 * События, запуски и настройки включённого расширения: из файла config пакета и прямо из enable.
 *
 * @param array<string,mixed> $enable
 * @return array{0:list<array<string,mixed>>,1:list<array<string,mixed>>,2:array<string,mixed>}
 */
function enableRows(string $upload, string $code, array $enable): array {
	$config = [];

	if (isset($enable['config'])) {
		$configFile = $upload . '/extension/' . $code . '/' . ltrim($enable['config'], '/');

		if (!is_file($configFile)) {
			fail('Нет файла ' . $enable['config'] . ' в пакете ' . $code);
		}

		$config = (static function (string $file): array {
			$_ = [];

			require $file;

			return $_;
		})($configFile);
	}

	$events = array_merge($config[$code . '_events'] ?? [], $enable['events'] ?? []);
	$startups = array_merge($config[$code . '_startups'] ?? [], $enable['startups'] ?? []);
	$settings = array_merge($config[$code . '_settings'] ?? [], $enable['settings'] ?? []);

	return [$events, $startups, $settings];
}

/**
 * Строка списка пакетов установщика: что показать и что убрать из базы, если пакет не устанавливают.
 * enable означает установку через SQL. choice.default задаёт начальную галочку независимо от способа установки.
 *
 * @param array<string,mixed> $package
 * @return array<string,mixed>
 */
function installerChoice(string $upload, array $package): array {
	$choice = $package['choice'];
	[$events, $startups] = isset($package['enable']) ? enableRows($upload, $package['code'], $package['enable']) : [[], []];

	if (!is_file($upload . '/extension/' . $package['code'] . '/admin/controller/' . $choice['type'] . '/' . $choice['code'] . '.php')) {
		fail('Пакет ' . $package['code'] . ': нет контроллера ' . $choice['type'] . '/' . $choice['code'] . ' из choice.');
	}

	return [
		'code'      => $package['code'],
		'type'      => $choice['type'],
		'extension' => $choice['code'],
		'group'     => $choice['group'],
		'title'     => $choice['title'],
		'help'      => $choice['help'],
		'default'   => $choice['default'] ?? isset($package['enable']),
		'in_sql'    => isset($package['enable']),
		'events'    => array_column($events, 'code'),
		'startups'  => array_column($startups, 'code')
	];
}

/**
 * Включает расширение предустановленного пакета в каждом install/opencart-*.sql так же,
 * как «Расширения → <тип> → Установить» (admin/controller/extension/<тип>.php, метод install):
 * строка oc_extension, права группы Administrator на extension/<пакет>/<тип>/<код>,
 * а ещё события и настройки, которые ставит метод install самого расширения. Их список
 * берётся из файла пакета $enable['config']: <пакет>_events, <пакет>_startups и
 * <пакет>_settings. Пакет без такого файла перечисляет их в самом enable: events,
 * startups, settings. Тема с default ещё и становится темой магазина (config_theme),
 * как после выбора в её настройках.
 *
 * @param array<string,mixed> $enable
 * @return string что добавлено
 */
function enablePackageInSql(string $upload, string $code, array $enable): string {
	$type = $enable['type'];
	$extension = $enable['code'];
	[$events, $startups, $settings] = enableRows($upload, $code, $enable);

	$route = 'extension/' . $code . '/' . $type . '/' . $extension;

	// Обработчики событий и запусков должны быть в пакете: иначе магазин упадёт на первом запросе.
	foreach (array_merge($events, $startups) as $handler) {
		$action = preg_replace('/^(catalog|admin)\//', '', (string)$handler['action']);
		$side = str_starts_with((string)$handler['action'], 'admin/') || str_starts_with((string)($handler['trigger'] ?? ''), 'admin/') ? 'admin' : 'catalog';
		$file = preg_replace('/[.|].*$/', '', $action);

		if (!str_starts_with($file, 'extension/' . $code . '/') || !is_file($upload . '/extension/' . $code . '/' . $side . '/controller/' . substr($file, strlen('extension/' . $code . '/')) . '.php')) {
			fail('Пакет ' . $code . ': нет контроллера для ' . $handler['action']);
		}
	}

	// В SQL права хранятся как JSON внутри строки: \"extension\\/other\".
	$anchor = sqlJson('extension/' . $type) . ',';
	$granted = sqlJson($route) . ',';

	$append = "\nINSERT INTO `oc_extension` (`extension`, `type`, `code`)\nVALUES (" . sqlString($code) . ', ' . sqlString($type) . ', ' . sqlString($extension) . ");\n";

	if ($events) {
		$values = array_map(static fn(array $event): string => '(' . implode(', ', [
			sqlString((string)$event['code']),
			sqlString((string)$event['description']),
			sqlString((string)$event['trigger']),
			sqlString((string)$event['action']),
			(int)$event['status'],
			(int)($event['sort_order'] ?? 0)
		]) . ')', $events);

		$append .= "\nINSERT INTO `oc_event` (`code`, `description`, `trigger`, `action`, `status`, `sort_order`)\nVALUES " . implode(",\n       ", $values) . ";\n";
	}

	if ($startups) {
		$values = array_map(static fn(array $startup): string => '(' . implode(', ', [
			sqlString((string)$startup['description']),
			sqlString((string)$startup['code']),
			sqlString((string)$startup['action']),
			(int)$startup['status'],
			(int)($startup['sort_order'] ?? 0)
		]) . ')', $startups);

		$append .= "\nINSERT INTO `oc_startup` (`description`, `code`, `action`, `status`, `sort_order`)\nVALUES " . implode(",\n       ", $values) . ";\n";
	}

	if ($settings) {
		$values = [];

		foreach ($settings as $key => $value) {
			$serialized = is_array($value);
			$values[] = '(0, ' . sqlString($type . '_' . $extension) . ', ' . sqlString((string)$key) . ', ' . sqlString($serialized ? (string)json_encode($value) : (string)$value) . ', ' . (int)$serialized . ')';
		}

		$append .= "\nINSERT INTO `oc_setting` (`store_id`, `code`, `key`, `value`, `serialized`)\nVALUES " . implode(",\n       ", $values) . ";\n";
	}

	foreach (glob($upload . '/install/opencart-*.sql') ?: [] as $file) {
		$sql = (string)file_get_contents($file);

		if (!str_contains($sql, $granted)) {
			// Права на доступ и на изменение: два вхождения в строке Administrator.
			$sql = str_replace($anchor, $anchor . $granted, $sql, $count);

			if ($count !== 2) {
				fail(basename($file) . ': ' . $anchor . ' встречается ' . $count . ' раз, ожидалось 2 (access и modify).');
			}
		}

		// Тема магазина: штатная basic остаётся установленной, на неё можно вернуться.
		if (!empty($enable['default'])) {
			$sql = str_replace("(0, 'config', 'config_theme', 'basic', 0)", "(0, 'config', 'config_theme', " . sqlString($extension) . ', 0)', $sql, $count);

			if ($count !== 1) {
				fail(basename($file) . ': строка config_theme basic встречается ' . $count . ' раз, ожидалась 1.');
			}
		}

		$sql = rtrim($sql, "\r\n") . "\n" . $append;
		writeFile($file, $sql);
	}

	return 'событий ' . count($events) . ', запусков ' . count($startups) . ', настроек ' . count($settings) . (empty($enable['default']) ? '' : ', тема магазина');
}

/**
 * Маршрут в виде JSON-строки внутри строки SQL.
 */
function sqlJson(string $route): string {
	return str_replace(['\\', '"'], ['\\\\', '\\"'], (string)json_encode($route));
}

/**
 * Строка SQL в одну строку файла: установщик склеивает строки файла без переводов строки
 * и считает запрос законченным на строке, которая кончается на «);».
 */
function sqlString(string $value): string {
	return "'" . str_replace(['\\', "'", "\r", "\n"], ['\\\\', "\\'", '\\r', '\\n'], $value) . "'";
}

/**
 * Поля строки oc_modification так же, как их берёт из XML установщик
 * (admin/controller/marketplace/installer.php, метод install).
 *
 * @return list<string> name, description, code, author, version, link, xml
 */
function modificationRow(string $xml, string $code): array {
	$dom = new DOMDocument('1.0', 'UTF-8');
	$internal = libxml_use_internal_errors(true);
	$loaded = $dom->loadXML($xml);
	libxml_use_internal_errors($internal);

	if (!$loaded) {
		fail('Модификатор ' . $code . ': XML не читается.');
	}

	$value = static fn(string $tag): string => (string)($dom->getElementsByTagName($tag)->item(0)?->nodeValue ?? '');

	return [
		strip_tags($value('name')),
		nl2br(strip_tags($value('description'))),
		$code,
		$value('author'),
		$value('version'),
		$value('link'),
		$xml
	];
}

/**
 * @param list<string> $args
 */
function runPhp(string $root, string $script, array $args = []): void {
	$process = proc_open(array_merge([PHP_BINARY, $script], $args), [0 => STDIN, 1 => STDOUT, 2 => STDERR], $pipes, $root);

	if (!is_resource($process) || proc_close($process) !== 0) {
		fail('Сборка пакета не удалась: ' . $script);
	}
}

/**
 * Пишет zip из каталога. Записи отсортированы, время у всех — время коммита,
 * поэтому повторная сборка того же коммита даёт тот же архив.
 */
function writeZipFromDir(string $dir, string $zipPath, int $timestamp): int {
	$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
	$files = [];

	foreach ($iterator as $item) {
		if ($item->isFile()) {
			$files[] = substr(str_replace('\\', '/', $item->getPathname()), strlen($dir) + 1);
		}
	}

	sort($files, SORT_STRING);

	if (count($files) > 65535) {
		fail('Слишком много файлов для zip без ZIP64.');
	}

	$writer = new ReZipWriter($zipPath, $timestamp);

	foreach ($files as $name) {
		$data = file_get_contents($dir . '/' . $name);

		if ($data === false) {
			fail('Не удалось прочитать ' . $name);
		}

		$writer->add($name, $data);
	}

	$writer->close();

	return count($files);
}

final class ReZipWriter {
	/** @var resource */
	private $handle;
	private string $central = '';
	private int $offset = 0;
	private int $count = 0;
	private int $dosTime;
	private int $dosDate;

	public function __construct(string $path, int $timestamp) {
		$handle = fopen($path, 'wb');

		if ($handle === false) {
			fail('Не удалось создать ' . $path);
		}

		$this->handle = $handle;
		$time = getdate($timestamp);
		$this->dosTime = ($time['hours'] << 11) | ($time['minutes'] << 5) | intdiv($time['seconds'], 2);
		$this->dosDate = (($time['year'] - 1980) << 9) | ($time['mon'] << 5) | $time['mday'];
	}

	public function add(string $name, string $data): void {
		$size = strlen($data);
		$crc = crc32($data);
		$deflated = $size > 0 ? gzdeflate($data, 9) : false;

		if ($deflated !== false && strlen($deflated) < $size) {
			$method = 8;
			$body = $deflated;
		} else {
			$method = 0;
			$body = $data;
		}

		// Бит 11: имя файла в UTF-8.
		$flags = 0x0800;
		$nameLength = strlen($name);
		$local = pack('VvvvvvVVVvv', 0x04034b50, 20, $flags, $method, $this->dosTime, $this->dosDate, $crc, strlen($body), $size, $nameLength, 0);

		if (fwrite($this->handle, $local . $name . $body) !== strlen($local) + $nameLength + strlen($body)) {
			fail('Не удалось записать zip.');
		}

		$this->central .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, (3 << 8) | 20, 20, $flags, $method, $this->dosTime, $this->dosDate, $crc, strlen($body), $size, $nameLength, 0, 0, 0, 0, 0100644 << 16, $this->offset) . $name;
		$this->offset += strlen($local) + $nameLength + strlen($body);
		$this->count++;
	}

	public function close(): void {
		$eocd = pack('VvvvvVVv', 0x06054b50, 0, 0, $this->count, $this->count, strlen($this->central), $this->offset, 0);

		if (fwrite($this->handle, $this->central . $eocd) !== strlen($this->central) + strlen($eocd)) {
			fail('Не удалось записать zip.');
		}

		fclose($this->handle);
	}
}

function makeDir(string $dir): void {
	if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
		fail('Не удалось создать каталог ' . $dir);
	}
}

function writeFile(string $path, string $data): void {
	makeDir(dirname($path));

	if (file_put_contents($path, $data) === false) {
		fail('Не удалось записать ' . $path);
	}
}

function removeTree(string $dir): void {
	if (!is_dir($dir)) {
		return;
	}

	$iterator = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
		RecursiveIteratorIterator::CHILD_FIRST
	);

	foreach ($iterator as $item) {
		$item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
	}

	rmdir($dir);
}
