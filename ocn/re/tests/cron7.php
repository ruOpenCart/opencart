<?php
// Isolated DB fixture, invoked only by cron7.ps1. Never use store credentials.
declare(strict_types=1);

use Opencart\System\Engine\Registry;
use Opencart\System\Library\DB;
use Opencart\System\Library\ReScheduler;

if (PHP_SAPI !== 'cli' || !getenv('RE_CRON7_PASS')) exit(2);
const DB_PREFIX = 'test_';
const DB_DATABASE = 're_schedule_fixture';
require '/registry.php';
require '/library/db.php';
require '/library/db/mysqli.php';
require '/library/re_scheduler.php';

function check(bool $ok, string $label): void {
	if (!$ok) throw new RuntimeException($label);
}
function denied(callable $call, string $label): void {
	try {
		$call();
	} catch (RuntimeException $e) {
		check($label === $e->getMessage(), $label);
		return;
	}
	throw new RuntimeException("Missing rejection: $label");
}
$connect = static fn(): DB => new DB('mysqli', 'db', 'fixture', getenv('RE_CRON7_PASS'), DB_DATABASE, '3306');
$db = $connect();
$other = $connect();
echo $db->query('SELECT VERSION() AS server')->row['server'] . ' · PHP ' . PHP_VERSION . PHP_EOL;
$db->query('CREATE TABLE test_cron (cron_id INT PRIMARY KEY, code VARCHAR(64), action VARCHAR(128), cycle VARCHAR(20), status TINYINT, date_added DATETIME, date_modified DATETIME)');
$db->query('CREATE TABLE test_extension (extension VARCHAR(64), `type` VARCHAR(32), code VARCHAR(32))');
$db->query('CREATE TABLE test_setting (store_id INT, code VARCHAR(128), `key` VARCHAR(128), `value` TEXT, serialized TINYINT DEFAULT 0)');
$db->query('CREATE TABLE test_notification (title VARCHAR(128), text TEXT, status TINYINT, date_added DATETIME)');
$db->query("INSERT INTO test_extension VALUES ('opencart','currency','ecb'),('ocn_currency_cbr','currency','cbr')");
foreach (['currency','gdpr','subscription','test'] as $index => $name) {
	$id = $index + 1;
	$db->query("INSERT INTO test_cron VALUES ($id,'$name','cron/$name','day',1,NOW(), NOW() - INTERVAL 2 DAY)");
}
$registry = new Registry();
$config = new class {
	public string $engine = 'ecb';
	public string $language = 'ru-ru';
	public function get(string $key): mixed {
		return match ($key) {
			'config_language_admin' => $this->language,
			'config_currency_engine' => $this->engine,
			'application' => 'Catalog',
			default => true
		};
	}
};
$loader = new class {
	public array $calls = [];
	public ?Closure $nested = null;
	public bool $succeed = false;
	public function controller(string $route, int $id, mixed ...$args): void {
		$this->calls[] = $id;
		if ($this->nested) {
			$call = $this->nested;
			$this->nested = null;
			$call();
		}
		if (!$this->succeed && $id !== 4) throw new RuntimeException('private detail');
	}
};
$registry->set('db', $db);
$registry->set('config', $config);
$registry->set('load', $loader);
$registry->set('log', new class {
	public function write(string $text): void { check(!str_contains($text, 'private'), 'unsafe log'); }
});
$scheduler = new ReScheduler($registry);
$job = static fn(int $id = 1): array => $scheduler->overview()['jobs'][$id - 1];
$edit = static function (int $id, array $values) use ($db): void {
	$runs = json_decode($db->query("SELECT history FROM test_re_cron_history WHERE cron_id=$id")->row['history'], true);
	$runs[0] = $values + $runs[0];
	$json = $db->escape(json_encode($runs, JSON_THROW_ON_ERROR));
	$db->query("UPDATE test_re_cron_history SET history='$json' WHERE cron_id=$id");
};
$due = static fn() => $db->query('UPDATE test_cron SET date_modified=NOW() - INTERVAL 2 DAY WHERE cron_id=1');
$notifications = static fn() => $db->query('SELECT * FROM test_notification WHERE status=0')->rows;
$loader->nested = static function () use ($scheduler, $job, $other): void {
	$key = 're.cron.' . substr(hash('sha256', DB_DATABASE . '/' . DB_PREFIX . '/1'), 0, 48);
	check(!$other->query("SELECT GET_LOCK('$key',0) AS acquired")->row['acquired'], 'parallel connection not blocked');
	denied(fn() => $scheduler->run(1, $job()['revision']), 'busy');
};
$scheduler->scheduled();
$scheduler->scheduled();
check($loader->calls === [1,2,3,4] && count($notifications()) === 3, 'run once, continue after error');
check(!str_contains(json_encode($notifications()), 'private') && str_contains($notifications()[0]['text'], 'Ошибка'), 'localized safe notification');
check(!$job(2)['retry_allowed'] && !$job(3)['retry_allowed'], 'mail and subscriptions excluded');
denied(fn() => $scheduler->retry(2, $job(2)['revision'], true), 'unsupported');
$date = $job()['date_modified'];
foreach ([1=>300, 2=>900] as $attempt=>$delay) {
	check($job()['retry_attempt'] === $attempt && abs($job()['next'] - time() - $delay) <= 3, 'retry schedule');
	$edit(1, ['retry_at'=>time()-1]);
	$scheduler->scheduled();
}
$scheduler->scheduled();
check(!$job()['retry_at'] && $date === $job()['date_modified'] && $loader->calls === [1,2,3,4,1,1], 'bounded retries and normal cycle');
check(count($notifications()) === 3, 'deduplicate unread errors');
echo "PASS lock, nested run, failure isolation, notifications and safe retry limits\n";
$db->query('UPDATE test_notification SET status=1');
$config->language = 'en-gb';
$due();
$scheduler->scheduled();
check(str_contains($notifications()[0]['text'], 'failed'), 'new notification after read in English');
$revision = $job()['revision'];
$scheduler->retry(1, $revision, false);
denied(fn() => $scheduler->retry(1, $revision, true), 'stale');
check(!$job()['retry_enabled'] && !$job()['retry_at'], 'cancelled');
$scheduler->retry(1, $job()['revision'], true);
check(!$job()['retry_at'], 'no revival');
check(!$scheduler->run(1, $job()['revision']) && !$job()['retry_at'], 'manual failures not retried');
$due();
$scheduler->scheduled();
$scheduler->toggle(1, $job()['revision'], false);
$scheduler->toggle(1, $job()['revision'], true);
check(!$job()['retry_at'], 'disable cancels retry');
$config->engine = 'fixer';
check(!$job()['retry_allowed'], 'paid API excluded');
$config->engine = 'ecb';
$db->query("INSERT INTO test_extension VALUES ('foreign','currency','ecb')");
check(!$job()['retry_allowed'], 'ambiguous currency route excluded');
$config->engine = 'cbr';
$loader->succeed = true;
$db->query("INSERT INTO test_setting SET store_id=0, code='currency_cbr', `key`='currency_cbr_error', `value`=CONCAT('1|',NOW() + INTERVAL 1 SECOND,'|private')");
$due();
$scheduler->scheduled();
check($job()['retry_attempt'] === 1, 'CBR swallowed failure');
$db->query("DELETE FROM test_setting WHERE code='currency_cbr'");
$edit(1, ['retry_at'=>time()-1]);
$scheduler->scheduled();
check($job()['state'] === 'success' && !$job()['retry_at'], 'recovery');
$before = $loader->calls;
$edit(3, ['state'=>'running']);
$scheduler->scheduled();
check($loader->calls === $before && $job(3)['state'] === 'error', 'abandoned subscription not replayed');
check(!str_contains(serialize($scheduler->overview()), 'private'), 'safe overview');
echo "PASS RU/EN, read state, manual exclusion, cancellation, provider checks, CBR recovery, interrupted subscription\n";
