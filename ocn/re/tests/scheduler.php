<?php
declare(strict_types=1);

use Opencart\System\Engine\Registry;
use Opencart\System\Library\DB;
use Opencart\System\Library\ReScheduler;

define('DB_PREFIX', 'test_');
define('DB_DATABASE', 'fixture');
require __DIR__ . '/../../../upload/system/engine/registry.php';
require __DIR__ . '/../../../upload/system/library/db.php';
require __DIR__ . '/../../../upload/system/library/re_scheduler.php';

function check(bool $condition): void {
	if (!$condition) {
		throw new RuntimeException('Scheduler assertion failed on line ' . debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0]['line']);
	}
}

function rejected(callable $action, string $reason): void {
	try {
		$action();
	} catch (RuntimeException $e) {
		check($e->getMessage() === $reason);
		return;
	}
	throw new RuntimeException("Expected $reason");
}

// No live shop, real orders or external calls.
$db = new class extends DB {
	public array $jobs = [];
	public array $history = [];
	public bool $busy = false;
	public function __construct() {}
	public function escape(string $value): string { return addslashes($value); }
	public function query(string $sql) {
		$rows = [];
		if (str_contains($sql, 'GET_LOCK')) {
			$rows[] = ['acquired' => (int)!$this->busy];
			$this->busy = true;
		} elseif (str_contains($sql, 'RELEASE_LOCK')) {
			$this->busy = false;
		} elseif (preg_match('/INSERT INTO test_re_cron_history SET cron_id=(\d+).*history=\'(.+)\'/m', $sql, $match)) {
			$id = (int)$match[1];
			$this->history[$id] = ['cron_id' => $id, 'history' => stripslashes($match[2]), 'updated' => time()];
		} elseif (str_contains($sql, 'FROM test_re_cron_history')) {
			$rows = array_values($this->history);
			if (preg_match('/WHERE cron_id=(\d+)/', $sql, $match)) {
				$rows = isset($this->history[$match[1]]) ? [$this->history[$match[1]]] : [];
			}
		} elseif (preg_match('/UPDATE test_cron SET (\w+)=(.+) WHERE cron_id=(\d+)/', $sql, $match)) {
			$this->jobs[$match[3]][$match[1]] = $match[2] === 'NOW()' ? date('Y-m-d H:i:s') : $match[2];
		} elseif (str_contains($sql, 'FROM test_cron')) {
			$rows = array_values($this->jobs);
			if (preg_match('/WHERE cron_id=(\d+)/', $sql, $match)) {
				$rows = isset($this->jobs[$match[1]]) ? [$this->jobs[$match[1]]] : [];
			}
		} elseif (!preg_match('/^(SELECT 1 FROM information_schema|CREATE TABLE|DELETE h FROM)/', $sql)) {
			throw new RuntimeException("Unexpected query $sql");
		}
		return (object)['rows' => $rows, 'row' => $rows[0] ?? [], 'num_rows' => count($rows)];
	}
};

foreach (['cron/subscription', 'extension/test/cron/demo', 'cron/broken', 'cron/missing', 'common/home', 'cron/cron'] as $index => $route) {
	$id = $index + 1;
	$db->jobs[$id] = [
		'cron_id' => $id, 'code' => basename($route), 'action' => $route, 'cycle' => 'hour',
		'status' => (int)($index > 0), 'date_added' => '2020-01-01 00:00:00', 'date_modified' => '2020-01-01 00:00:00'
	];
}
$registry = new Registry();
$registry->set('db', $db);
$registry->set('config', new class {
	public function get(string $key): string { return 'Catalog'; }
});
$registry->set('log', new class {
	public function write(string $line): void { check(!str_contains($line, 'private')); }
});
$loader = new class {
	public array $calls = [];
	public function controller(string $route, ...$args) {
		$this->calls[] = $route;
		check(count($args) === 5);
		return match ($route) {
			'cron/broken' => throw new RuntimeException('private'),
			'cron/missing' => new Exception('private'),
			default => null
		};
	}
};
$registry->set('load', $loader);
$service = new ReScheduler($registry);
$job = static fn(int $id): array => $service->overview()['jobs'][$id - 1];
check(!$service->overview()['heartbeat'] && $job(1)['state'] === 'idle' && !$job(1)['next']);
$service->scheduled();
$service->scheduled();
check($loader->calls === ['extension/test/cron/demo', 'cron/broken', 'cron/missing']);
check($service->overview()['heartbeat'] > 0 && $job(2)['state'] === 'success' && $job(2)['next'] > time());
check($job(3)['state'] === 'error' && $job(4)['state'] === 'error' && !str_contains(serialize($db->history), 'private'));
$revision = $job(1)['revision'];
rejected(fn() => $service->run(1, $revision), 'disabled');
$service->toggle(1, $revision, true);
rejected(fn() => $service->run(1, $revision), 'stale');
$db->busy = true;
rejected(fn() => $service->run(1, $job(1)['revision']), 'busy');
$db->busy = false;
check($service->run(1, $job(1)['revision']));
check(!$service->run(4, $job(4)['revision']));
$service->toggle(1, $job(1)['revision'], false);
check(!$job(1)['status'] && !$db->busy);
$revision = $job(2)['revision'];
check($service->run(2, $revision));
rejected(fn() => $service->run(2, $revision), 'stale');
for ($i = 0; $i < 52; $i++) {
	check($service->run(2, $job(2)['revision']));
}
$recent = json_decode($db->history[2]['history'], true);
check(count($recent) === 50 && $recent[0]['manual'] && is_int($recent[0]['duration']) && count($service->overview()['runs']) === 50);
$recent[0]['state'] = 'running';
$recent[0]['started'] = time() - 901;
$db->history[2]['history'] = json_encode($recent);
check($job(2)['state'] === 'stuck');
check($service->run(2, $job(2)['revision']));
check(json_decode($db->history[2]['history'], true)[1]['error'] === 'Interrupted');
echo "OK: scheduled and manual dispatch, disabled subscriptions, lock, revision, safe errors, bounded history and interruption\n";
