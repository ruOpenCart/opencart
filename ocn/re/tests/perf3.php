<?php
// Only for an isolated, disposable RE2 test store on MariaDB.
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || getenv('RE_PERF_TEST') !== '1') exit(2);
require 'config.php';
if (HTTP_SERVER !== 'http://localhost:4398/' || DB_HOSTNAME !== 'db' || DB_PREFIX !== 'oc_') exit(2);
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli(DB_HOSTNAME,DB_USERNAME,DB_PASSWORD,DB_DATABASE,(int)DB_PORT);
if (!str_contains($db->server_info, 'MariaDB')) exit(2);
if ($db->query('SELECT COUNT(*) FROM oc_product')->fetch_row()[0] != 19) exit(2);
$db->begin_transaction();
try {
    foreach (['product','product_description','product_to_store','product_to_category'] as $table) {
        $columns = array_column($db->query("SHOW COLUMNS FROM oc_$table")->fetch_all(MYSQLI_ASSOC),'Field');
        $expr = [];
        foreach ($columns as $col) {
            $expr[] = match ($col) {
                'product_id' => '10000+seq',
                'model','name','meta_title' => "CONCAT('Fixture ', seq)",
                'sort_order' => 'seq',
                default => "p.`$col`"
            };
        }
        $db->query("INSERT INTO oc_$table SELECT " . implode(',', $expr) . " FROM oc_$table p CROSS JOIN seq_1_to_10000 WHERE p.product_id=43" . ($table === 'product_to_category' ? ' AND p.category_id=18' : ''));
        if ($db->affected_rows !== 10000) throw new RuntimeException($table);
    }
    $db->query("INSERT INTO oc_product_discount (product_id, customer_group_id, quantity, priority, price, type, special, date_start,date_end) SELECT 10000+seq,1,1,1,10,'F',1,'2020-01-01','2035-01-01' FROM seq_1_to_10000");
    $db->query("INSERT INTO oc_seo_url (store_id,language_id,`key`,value,keyword,sort_order) SELECT 0,2,'product_id',10000+seq,CONCAT('fixture-',seq),1 FROM seq_1_to_10000");
    $db->commit();
} catch (Throwable $e) {
    $db->rollback();
    throw $e;
}
echo "OK 10000 products, discounts and URLs\n";
