<?php
/**
 * Живые копии пакетов OCN для магазина разработки: upload/extension/<код> из жёстких ссылок на файлы пакета.
 *
 * php ocn/dev/link.php [--check] [<код>...]
 *
 * Пакеты: все из ocn/re/release.json (каталог <source>/<tree> или <source>/<код>.ocmod, так тема и русификатор)
 * и каждый каталог ocn/<имя>/ocn_*.ocmod. Магазин в Docker видит upload/ через bind-монтирование, а ocn/ —
 * нет, поэтому файлы пакета попадают в магазин жёсткими ссылками. Git при checkout, merge и rebase пишет
 * изменённые файлы заново, и ссылка рвётся: в живой копии остаётся старый файл. Скрипт идемпотентен:
 * создаёт недостающие ссылки, заменяет разорванные и чужие файлы, удаляет из живой копии файлы и пустые
 * каталоги, которых нет в пакете. Файлы пакета не меняются.
 *
 * --check  только показать расхождения, ничего не меняя; код выхода 1, если они есть.
 * <код>    ограничиться этими пакетами, например ocn_slider ocn_theme_ai_simple.
 */

declare(strict_types=1);

$root = str_replace('\\', '/', dirname(__DIR__, 2));
$check = false;
$only = [];

foreach (array_slice($argv, 1) as $arg) {
	if ($arg === '--check') {
		$check = true;
	} elseif ($arg === '--help' || $arg === '-h') {
		fwrite(STDOUT, "php ocn/dev/link.php [--check] [<код>...]\n");
		exit(0);
	} elseif (preg_match('/^ocn_[a-z0-9_]+$/', $arg)) {
		$only[] = $arg;
	} else {
		fwrite(STDERR, "Неизвестный аргумент: {$arg}\nphp ocn/dev/link.php [--check] [<код>...]\n");
		exit(2);
	}
}

$packages = findPackages($root);

if ($only) {
	$unknown = array_diff($only, array_keys($packages));

	if ($unknown) {
		fwrite(STDERR, 'Нет пакетов: ' . implode(', ', $unknown) . PHP_EOL);
		exit(2);
	}

	$packages = array_intersect_key($packages, array_flip($only));
}

$total = ['linked' => 0, 'ok' => 0, 'added' => 0, 'relinked' => 0, 'removed' => 0];
$problems = 0;

foreach ($packages as $code => $source) {
	$label = str_pad($code, 22) . ' ' . substr($source, strlen($root) + 1);

	if (!is_file($source . '/install.json')) {
		// Сабмодуль без выгруженных файлов: git submodule update --init.
		fwrite(STDOUT, $label . ': нет файлов пакета (сабмодуль не выгружен?), пропущен' . PHP_EOL);
		$problems++;
		continue;
	}

	$result = syncPackage($source, $root . '/upload/extension/' . $code, $check);

	foreach ($result as $key => $value) {
		$total[$key] += $value;
	}

	$changes = $result['added'] + $result['relinked'] + $result['removed'];
	$problems += $check ? $changes : 0;

	if ($changes === 0) {
		fwrite(STDOUT, $label . ': в порядке, файлов ' . $result['ok'] . PHP_EOL);
	} else {
		$verb = $check ? ['нет', 'не связано', 'лишних'] : ['создано', 'перевязано', 'удалено'];
		fwrite(STDOUT, $label . ': ' . $verb[0] . ' ' . $result['added'] . ', ' . $verb[1] . ' ' . $result['relinked'] . ', ' . $verb[2] . ' ' . $result['removed'] . ' (файлов в пакете ' . $result['linked'] . ')' . PHP_EOL);
	}
}

fwrite(STDOUT, PHP_EOL . 'Пакетов: ' . count($packages) . ', файлов: ' . $total['linked'] . '. ');

if ($check) {
	fwrite(STDOUT, $problems ? 'Расхождения: нет ' . $total['added'] . ', не связано ' . $total['relinked'] . ', лишних ' . $total['removed'] . '. Исправить: php ocn/dev/link.php' . PHP_EOL : 'Все живые копии связаны.' . PHP_EOL);
	exit($problems ? 1 : 0);
}

fwrite(STDOUT, 'Создано ' . $total['added'] . ', перевязано ' . $total['relinked'] . ', удалено ' . $total['removed'] . ', без изменений ' . $total['ok'] . '.' . PHP_EOL);
exit($problems ? 1 : 0);

// ---------------------------------------------------------------------------

/**
 * Код пакета => каталог его файлов.
 *
 * @return array<string,string>
 */
function findPackages(string $root): array {
	$packages = [];
	$release = json_decode((string)file_get_contents($root . '/ocn/re/release.json'), true);

	foreach ($release['packages'] ?? [] as $package) {
		$code = (string)($package['code'] ?? '');
		$source = (string)($package['source'] ?? '');

		if (!preg_match('/^ocn_[a-z0-9_]+$/', $code) || $source === '') {
			continue;
		}

		$tree = (string)($package['tree'] ?? $code . '.ocmod');
		$packages[$code] = $root . '/' . trim($source, '/') . '/' . $tree;
	}

	foreach (glob($root . '/ocn/*/ocn_*.ocmod', GLOB_ONLYDIR) ?: [] as $dir) {
		$code = basename($dir, '.ocmod');

		if (preg_match('/^ocn_[a-z0-9_]+$/', $code)) {
			$packages[$code] ??= str_replace('\\', '/', $dir);
		}
	}

	ksort($packages);

	return $packages;
}

/**
 * Приводит живую копию к файлам пакета. Возвращает счётчики: linked — файлов в пакете, ok — уже связаны,
 * added — не было, relinked — был другой файл, removed — лишние файлы в живой копии.
 *
 * @return array{linked:int,ok:int,added:int,relinked:int,removed:int}
 */
function syncPackage(string $source, string $target, bool $check): array {
	$count = ['linked' => 0, 'ok' => 0, 'added' => 0, 'relinked' => 0, 'removed' => 0];
	$files = [];
	$dirs = [];

	$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);

	foreach ($iterator as $item) {
		$relative = str_replace('\\', '/', substr($item->getPathname(), strlen($source) + 1));

		if ($item->isDir()) {
			$dirs[$relative] = true;
		} else {
			$files[$relative] = true;
		}
	}

	ksort($files);

	foreach (array_keys($files) as $relative) {
		$from = $source . '/' . $relative;
		$to = $target . '/' . $relative;
		$count['linked']++;

		if (is_file($to) && !is_link($to) && sameFile($from, $to)) {
			$count['ok']++;
			continue;
		}

		$exists = file_exists($to) || is_link($to);
		$count[$exists ? 'relinked' : 'added']++;

		if ($check) {
			continue;
		}

		if ($exists) {
			removePath($to);
		}

		if (!is_dir(dirname($to)) && !mkdir(dirname($to), 0777, true) && !is_dir(dirname($to))) {
			fail('Не удалось создать ' . dirname($to));
		}

		if (!@link($from, $to)) {
			fail('Не удалось связать ' . $to . ' с ' . $from . ' (жёсткие ссылки работают только в пределах одного диска).');
		}
	}

	if (!is_dir($target)) {
		return $count;
	}

	// Лишнее в живой копии: файлы, которых нет в пакете, и каталоги, оставшиеся пустыми.
	$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($target, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);

	foreach ($iterator as $item) {
		$path = $item->getPathname();
		$relative = str_replace('\\', '/', substr($path, strlen($target) + 1));

		if ($item->isDir() && !$item->isLink()) {
			if (!isset($dirs[$relative]) && !$check && !(new FilesystemIterator($path))->valid()) {
				rmdir($path);
			}
		} elseif (!isset($files[$relative])) {
			$count['removed']++;

			if (!$check) {
				removePath($path);
			}
		}
	}

	return $count;
}

function sameFile(string $a, string $b): bool {
	$x = @stat($a);
	$y = @stat($b);

	return $x !== false && $y !== false && $x['ino'] !== 0 && $x['dev'] === $y['dev'] && $x['ino'] === $y['ino'];
}

function removePath(string $path): void {
	if (is_dir($path) && !is_link($path)) {
		$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);

		foreach ($iterator as $item) {
			$item->isDir() && !$item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
		}

		rmdir($path);
	} elseif (!unlink($path)) {
		fail('Не удалось удалить ' . $path);
	}
}

function fail(string $message): never {
	fwrite(STDERR, $message . PHP_EOL);
	exit(2);
}
