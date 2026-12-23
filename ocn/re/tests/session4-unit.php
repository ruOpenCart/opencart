<?php
// php ocn/re/tests/session4-unit.php [upload directory]
declare(strict_types=1);

use Opencart\System\Engine\Registry;
use Opencart\System\Library\Session\ReDb;

define('DB_PREFIX', 'fixture_');
$root = $argv[1] ?? dirname(__DIR__, 3) . '/upload';
foreach (['engine/registry','library/session/db','library/session/re_db'] as $file) {
	require "$root/system/$file.php";
}

$db = new class {
	public array $initial = [];
	public int $writes = 0;

	public function escape(string $value): string {
		return $value;
	}

	public function query(string $sql): object {
		if (str_starts_with($sql, 'REPLACE INTO `fixture_session`')) $this->writes++;
		return (object)['num_rows'=>1, 'row'=>['data'=>json_encode($this->initial)]];
	}
};
$registry = new Registry();
$registry->set('db', $db);
$registry->set('config', new class {
	public function get(string $key): string {
		return ['config_currency'=>'RUB', 'config_language_catalog'=>'ru-ru', 'session_expire'=>'3600'][$key];
	}
});
$session = new ReDb($registry);
$empty = ['currency'=>'RUB', 'language'=>'ru-ru', 'compare'=>[], 'wishlist'=>[]];

foreach ([
	[[], [], 0],
	[[], $empty, 0],
	[$empty, $empty, 0],
	[[], ['currency'=>'USD'], 1],
	[[], ['language'=>'en-gb'], 1],
	[[], ['compare'=>[42]], 1],
	[[], ['wishlist'=>[42]], 1],
	[[], ['ocn_consent_shown'=>['contact'=>true]], 1],
	[[], ['custom'=>false], 1],
	[[], ['custom'=>null], 1],
	[[], ['custom'=>0], 1],
	[['customer_id'=>123], $empty, 1],
	[['customer_token'=>'test'], [], 1],
	[['language'=>'en-gb'], $empty, 1],
	[['currency'=>'USD'], $empty, 1],
] as $n => [$before, $after, $expected]) {
	$db->initial = $before;
	$db->writes = 0;
	if ($session->read('test') !== $before || !$session->write('test', $after) || $db->writes !== $expected) {
		throw new RuntimeException("Unexpected session handling in case $n");
	}
}
echo "Session adapter OK\n";
