<?php
// A fixture prefix scoped to the model. config.php still supplies the real connection, unchanged.
declare(strict_types=1);
namespace Opencart\Catalog\Model\Catalog;

const DB_PREFIX = 're3qa_';
if (PHP_SAPI !== 'cli' || getenv('RE_UPGRADE_TEST') !== '1') exit(2);
require 'config.php';
if (HTTP_SERVER !== 'http://localhost:4394/' || \DB_PREFIX !== 'oc_') exit(2);
require 'system/engine/registry.php';
require 'system/engine/model.php';
require 'system/library/db.php';
require 'system/library/db/mysqli.php';
require 'catalog/model/catalog/product.php';

$db = new \Opencart\System\Library\DB(DB_DRIVER, DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, DB_PORT);
$registry = new \Opencart\System\Engine\Registry();
$registry->set('db', $db);
$registry->set('cache', new class {
	public function get(string $key): bool { return false; }
	public function set(string $key, mixed $value): void {}
});
$config = new class {
	public string $mode = 'and';
	public function get(string $key): mixed {
		return match ($key) {
			'config_language_id', 'config_customer_group_id' => 1,
			'config_product_filters' => $this->mode,
			default => 0
		};
	}
};
$registry->set('config', $config);
foreach (['product', 'product_to_store', 'product_description', 'product_filter', 'product_to_category', 'category_to_store', 'review', 'product_reward'] as $table) {
	$db->query("CREATE TEMPORARY TABLE re3qa_$table LIKE oc_$table");
}
// MySQL cannot read the same temporary table twice in the two discount subqueries.
$db->query('CREATE VIEW re3qa_product_discount AS SELECT * FROM oc_product_discount WHERE 0');
try {
	$db->query("INSERT INTO re3qa_product SET product_id=990101, status=1, date_available=CURDATE()");
	$db->query("INSERT INTO re3qa_product_to_store SET product_id=990101, store_id=0");
	$db->query("INSERT INTO re3qa_product_description SET product_id=990101, name='Prefix fixture', language_id=1");
	$db->query("INSERT INTO re3qa_product_filter SET product_id=990101, filter_id=555");
	$db->query("INSERT INTO re3qa_product_to_category SET product_id=990101, category_id=111");
	$db->query("INSERT INTO re3qa_category_to_store SET category_id=111, store_id=0");
	$model = new Product($registry);
	foreach ([['and', '555', 1], ['and', '555,556', 0], ['or', '555,556', 1]] as [$mode, $filters, $expected]) {
		$config->mode = $mode;
		$args = ['filter_category_id' => 111, 'filter_filter' => $filters];
		$items = $model->getProducts($args);
		$count = $model->getTotalProducts($args);
		echo "Filters $mode $filters rows=" . count($items) . " count=$count\n";
		if (count($items) !== $expected || $count !== $expected || ($expected && (int)$items[0]['product_id'] !== 990101)) {
			throw new \RuntimeException('Filter failed for the test prefix');
		}
	}
} finally {
	$db->query('DROP VIEW re3qa_product_discount');
}
