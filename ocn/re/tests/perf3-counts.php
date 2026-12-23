<?php
// Only for an isolated, disposable RE2 test store on MariaDB.
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || getenv('RE_PERF_TEST') !== '1') exit(2);
require 'config.php';
if (HTTP_SERVER !== 'http://localhost:4398/' || DB_HOSTNAME !== 'db' || DB_PREFIX !== 'oc_') exit(2);
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli(DB_HOSTNAME,DB_USERNAME,DB_PASSWORD,DB_DATABASE,(int)DB_PORT);
if (!str_contains($db->server_info, 'MariaDB')) exit(2);
$sql = "SELECT c.parent_id,c.category_id,cd.name,(SELECT COUNT(DISTINCT p.product_id)
    FROM oc_category_path cp
    JOIN oc_category_to_store cs ON cs.category_id=cp.category_id AND cs.store_id=0
    JOIN oc_product_to_category pc ON pc.category_id=cp.category_id
    JOIN oc_product_to_store ps ON ps.product_id=pc.product_id AND ps.store_id=0
    JOIN oc_product p ON p.product_id=ps.product_id AND p.status=1 AND p.date_available<=NOW()
    JOIN oc_product_description pd ON pd.product_id=p.product_id AND pd.language_id=2
    WHERE cp.path_id=c.category_id) AS total FROM oc_category c
    JOIN oc_category_description cd ON cd.category_id=c.category_id AND cd.language_id=2
    JOIN oc_category_to_store s ON s.category_id=c.category_id AND s.store_id=0
    WHERE c.status=1 AND c.parent_id IN (20,25,57,17,24,33,34)
    ORDER BY c.sort_order,LCASE(cd.name)";
$times=[];
for ($i=0;$i<=9;$i++) {
    $start=hrtime(true);
    $rows=$db->query($sql)->fetch_all();
    if ($i) $times[]=(hrtime(true)-$start)/1e6;
}
sort($times);
printf("Median %.2f ms, %d rows, sha256 %s\n",$times[4],count($rows),hash('sha256',serialize($rows)));
