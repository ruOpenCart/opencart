<?php
// Run via stdin in an isolated RE2 store after perf3.php with the test port set to 4404.
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || getenv('RE_SQL_TEST') !== '1') exit(2);
require 'config.php';
if (HTTP_SERVER !== 'http://localhost:4404/' || DB_PREFIX !== 'oc_' || DB_HOSTNAME !== 'db') exit(2);
require 'system/startup.php';
require 'system/engine/registry.php';
require 'system/engine/model.php';
require 'system/library/db.php';
require 'system/library/db/mysqli.php';
require 'catalog/model/catalog/product.php';

$db = new \Opencart\System\Library\DB(DB_DRIVER, DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, DB_PORT);
if ($db->query('SELECT COUNT(*) AS total FROM oc_product')->row['total'] != 10019) exit(3);
$registry = new \Opencart\System\Engine\Registry();
$spy = new class($db) {
	public string $last = '';
	public function __construct(private object $db) {}
	public function query(string $sql): object {
		$this->last = $sql;
		return $this->db->query($sql);
	}
	public function escape(string $text): string {
		return $this->db->escape($text);
	}
};
$registry->set('db', $spy);
$registry->set('cache', new class {
	public function get(string $key): bool {return false;}
	public function set(string $key, mixed $value): void {}
});
$config = new class {
	public ?string $fast = null;
	public function get(string $key): mixed {
		return match ($key) {
			'config_language_id' => 2,
			'config_customer_group_id' => 1,
			're_catalog_fast' => $this->fast,
			default => 0
		};
	}
};
$registry->set('config', $config);
$model = new \Opencart\Catalog\Model\Catalog\Product($registry);
$base = ['filter_category_id'=>18,'sort'=>'p.sort_order','limit'=>10];
$run = static function (array $args, ?string $flag) use ($config, $model, $spy): array {
	$config->fast = $flag;
	$start = hrtime(true);
	$items = $model->getProducts($args);
	return [$items, (hrtime(true)-$start)/1e6, str_contains($spy->last, 'AS `re_page`')];
};
$db->query('START TRANSACTION');
try {
	$db->query("INSERT INTO oc_product_reward SET product_id=10007,customer_group_id=1,points=555");
	$db->query("INSERT INTO oc_product_discount SET product_id=10007,customer_group_id=1,quantity=1,priority=1,price=4,type='P',special=0,date_start='2020-01-01',date_end='2035-01-01'");
	$db->query("INSERT INTO oc_review SET product_id=10007,status=1,rating=4");
	$db->query("UPDATE oc_product SET status=0 WHERE product_id=10002");
	$db->query("UPDATE oc_product SET date_available=DATE_ADD(CURDATE(),INTERVAL 1 DAY) WHERE product_id=10004");
	$db->query("INSERT INTO oc_product_filter SET product_id=10007,filter_id=555");
	$cases = [
		[[],true], [['start'=>25],true], [['start'=>41],true], [['order'=>'DESC','start'=>9950],true], [['start'=>10,'order'=>'DESC'],true], [['start'=>9950],true], [['start'=>10030],true],
		[['sort'=>'pd.name','order'=>'DESC'],true], [['sort'=>'p.model'],true], [['sort'=>'rating'],true],
		[['sort'=>'p.date_added'],true], [['sort'=>'p.quantity'],true], [['filter_manufacturer_id'=>999],true],
		[['sort'=>'p.price'],false], [['sort'=>'p.price','order'=>'DESC'],false], [['filter_filter'=>'555'],false], [['filter_sub_category'=>true],false],
		[['limit'=>201],false], [['filter_category_id'=>0],false], [['filter_tag'=>'test'],false],
		[['filter_search'=>'Fixture 777'],false], [['filter_category_id'=>98765],true],
		[['start'=>-1,'limit'=>0],true]
	];
	foreach ($cases as [$args,$eligible]) {
		[$native,,$old] = $run($args + $base, '0');
		[$optimized,,$new] = $run($args + $base, '1');
		if ($native !== $optimized || $old || $new !== $eligible) {
			throw new RuntimeException('Mismatch '.json_encode([$args,$old,$new,array_column($native,'product_id'),array_column($optimized,'product_id')]));
		}
	}
	$sample = array_column($run($base,'1')[0], null, 'product_id');
	if (isset($sample[10002]) || isset($sample[10004])
		|| (int)($sample[10007]['reviews'] ?? 0) !== 1 || (int)($sample[10007]['reward'] ?? 0) !== 555
		|| !isset($sample[10007]['discount'], $sample[10007]['special'])) {
		throw new RuntimeException('Availability, discount, special, reward or review not preserved');
	}
	$times = [[],[]];
	for ($i=0;$i<8;$i++) {
		[$native,$a] = $run($base,'0');
		[$optimized,$b,$fast] = $run($base,null);
		if (!$fast || !$native || $native !== $optimized) throw new RuntimeException('Default differs');
		if ($i) {
			$times[0][]=$a;
			$times[1][]=$b;
		}
	}
	// Native SQL does not break ties. MySQL may return a different subset of
	// identical sort keys on every page. Require stable, contiguous IDs instead.
	$db->query("UPDATE oc_product SET sort_order=-1,model='same' WHERE product_id BETWEEN 10001 AND 10060");
	$db->query("UPDATE oc_product_description SET name='same' WHERE product_id BETWEEN 10001 AND 10060");
	$ids = [];
	foreach ([0,10,20,30,40] as $start) {
		$rows = $run(['start'=>$start]+$base,'1')[0];
		array_push($ids, ...array_map('intval',array_column($rows,'product_id')));
	}
	$expected = array_slice(array_values(array_diff(range(10001,10060),[10002,10004])),0,50);
	if ($ids !== $expected) throw new RuntimeException('Unstable page order');
	sort($times[0]);
	sort($times[1]);
	printf("OK %d cases, median of 7 queries, native %.2f ms, default %.2f ms\n",count($cases),$times[0][3],$times[1][3]);
} finally {
	$db->query('ROLLBACK');
}
