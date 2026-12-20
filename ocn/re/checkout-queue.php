<?php
// Register the checkout event after deploying the RE controller. Never run the installer on a live store.
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
	exit;
}

$root = isset($argv[1]) ? realpath($argv[1]) : false;
$mode = $argv[2] ?? '--plan';
if (!$root || !is_file($root . '/config.php') || $argc > 3 || !preg_match('/^--(?:plan|apply|revert=([1-9][0-9]*))$/D', $mode, $match)) {
	fwrite(STDERR, "php checkout-queue.php /path/to/upload [--plan|--apply|--revert=EVENT_ID]\n");
	exit(1);
}

require $root . '/config.php';
if (!defined('DB_PREFIX') || !preg_match('/^[a-zA-Z0-9_]*$/D', DB_PREFIX) || DB_DRIVER !== 'mysqli' ||
	!str_contains(file_get_contents($root . '/system/startup.php'), "define('OCN_RE_VERSION', '4.1.0.4.RE1')")) {
	throw new RuntimeException('Expected Russian Edition 4.1.0.4.RE1 with mysqli');
}

if (!isset($match[1])) {
	require_once $root . '/system/engine/controller.php';
	require_once $root . '/catalog/controller/ocn/fixes.php';
	if (!method_exists(\Opencart\Catalog\Controller\Ocn\Fixes::class, 'checkoutQueue')) {
		throw new RuntimeException('Deploy catalog/controller/ocn/fixes.php from the updated RE first');
	}
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, (int)DB_PORT);
$table = DB_PREFIX . 'event';
$code = 're_checkout_queue';
$trigger = 'catalog/view/checkout/checkout/before';
$action = 'ocn/fixes.checkoutQueue';
$description = 'Queue stock checkout refreshes before shipping and payment requests';

// Serialize CLI workers even on stores without a unique index on event code.
$lock = $db->real_escape_string(hash('sha256', DB_DATABASE . '.' . $table . '.' . $code));
if ((int)$db->query("SELECT GET_LOCK('$lock', 5)")->fetch_row()[0] !== 1) {
	throw new RuntimeException('Checkout event migration busy');
}

try {
	$db->begin_transaction();
	$rows = $db->query("SELECT * FROM `$table` WHERE `code` = '$code' OR `action` = '$action' FOR UPDATE")->fetch_all(MYSQLI_ASSOC);
	$row = $rows[0] ?? null;
	if (count($rows) > 1 || ($row && ($row['code'] !== $code || $row['trigger'] !== $trigger || $row['action'] !== $action || (int)$row['sort_order'] !== 10))) {
		throw new RuntimeException('Conflicting or duplicate checkout event. No changes made.');
	}

	if (isset($match[1])) {
		if (!$row || (string)$row['event_id'] !== $match[1] || $row['description'] !== $description || !(int)$row['status']) {
			throw new RuntimeException('Missing or changed event. No changes made.');
		}
		$db->query("DELETE FROM `$table` WHERE `event_id` = " . (int)$row['event_id']);
		$result = 'Removed ' . $code;
	} elseif ($row) {
		$result = 'Unchanged event ' . $row['event_id'] . ((int)$row['status'] ? ' enabled' : ' disabled');
	} elseif ($mode === '--apply') {
		$db->query("INSERT INTO `$table` SET `code` = '$code', `description` = '$description', `trigger` = '$trigger', `action` = '$action', `status` = 1, `sort_order` = 10");
		$result = 'Created ' . $code . '. Rollback: --revert=' . $db->insert_id;
	} else {
		$result = 'Would create ' . $code;
	}
	$db->commit();
	echo $result . PHP_EOL;
} finally {
	$db->close();
}
