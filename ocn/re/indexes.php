<?php
/**
 * Optional indexes for new and existing OpenCart 4.1.0.4 stores.
 * php ocn/re/indexes.php /absolute/path/to/upload [--apply|--revert]
 * Defaults to a read-only plan. Run under CLI during a maintenance window.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
	exit;
}

$root = isset($argv[1]) ? realpath($argv[1]) : false;
$mode = $argv[2] ?? '--plan';

if (!$root || !is_file($root . '/config.php') || !is_file($root . '/system/startup.php') ||
	!in_array($mode, ['--plan', '--apply', '--revert'], true) || $argc > 3) {
	fwrite(STDERR, "php indexes.php /path/to/upload [--plan|--apply|--revert]\n");
	exit(1);
}

require $root . '/config.php';
if (!defined('DB_PREFIX') || !preg_match('/^[a-zA-Z0-9_]*$/D', DB_PREFIX)) {
	throw new RuntimeException('Expected an installed OpenCart store');
}

$definitions = [
	'category_path' => ['path_id'],
	'product_discount' => ['product_id', 'customer_group_id', 'quantity', 'special'],
	'setting' => ['store_id', 'code'],
	'order' => ['customer_id', 'order_status_id', 'date_added']
];

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, (int)DB_PORT);
$db->query("SET SESSION lock_wait_timeout = 5");
$statements = [];
$quoted = static fn(string $key): string => '`' . $key . '`';

foreach ($definitions as $table => $columns) {
	$name = 'ocn_re_' . $table;
	$table = DB_PREFIX . $table;
	$indexes = [];
	foreach ($db->query('SHOW INDEX FROM ' . $quoted($table)) as $row) {
		if ($row['Key_name'] === $name && ($row['Index_comment'] !== 'OCN RE indexes v1' || !$row['Non_unique'])) {
			throw new RuntimeException("Unmanaged index $name. No changes made.");
		}
		// A prefix index or an invisible index cannot stand in for a full visible key.
		$usable = $row['Sub_part'] === null && ($row['Visible'] ?? 'YES') === 'YES' &&
			($row['Ignored'] ?? 'NO') === 'NO' && $row['Index_type'] === 'BTREE';
		$indexes[$row['Key_name']][(int)$row['Seq_in_index'] - 1] = $usable ? $row['Column_name'] : null;
	}

	foreach ($indexes as &$parts) {
		ksort($parts);
	}
	unset($parts);

	if (isset($indexes[$name]) && $indexes[$name] !== $columns) {
		throw new RuntimeException("Unexpected existing index $name. No changes made.");
	}

	$alter = 'ALTER TABLE ' . $quoted($table);
	if ($mode === '--revert') {
		if (isset($indexes[$name])) {
			$statements[] = $alter . ' DROP INDEX ' . $quoted($name);
		}
		continue;
	}

	foreach ($indexes as $parts) {
		if (array_slice($parts, 0, count($columns)) === $columns) {
			continue 2;
		}
	}
	$statements[] = $alter . ' ADD INDEX ' . $quoted($name) . ' (' . implode(', ', array_map($quoted, $columns)) . ") COMMENT 'OCN RE indexes v1'";
}

foreach ($statements as $statement) {
	echo $statement . PHP_EOL;
	if ($mode !== '--plan') {
		$db->query($statement);
	}
}
echo $mode . ': ' . count($statements) . PHP_EOL;
