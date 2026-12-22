<?php
// Developer fixture. Use only immediately after a pristine RU installation of the reviewed archive.
if (PHP_SAPI !== 'cli' || getenv('RE_DEMO_REFERENCE') !== '1') exit(2);
require 'admin/config.php';
if (HTTP_SERVER !== 'http://localhost:4386/admin/') exit(2);
require DIR_SYSTEM . 'startup.php';
foreach (['engine/registry','engine/model','library/db','library/db/mysqli'] as $file) require_once DIR_SYSTEM . $file . '.php';
require DIR_EXTENSION . 'ocn_admin/admin/model/service_demo.php';
$r = new \Opencart\System\Engine\Registry();
$db = new \Opencart\System\Library\DB(DB_DRIVER, DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, DB_PORT);
$r->set('db',$db);
$model = new \Opencart\Admin\Model\Extension\OcnAdmin\ServiceDemo($r);
$manifest = [];
foreach (['products'=>'product','categories'=>'category','manufacturers'=>'manufacturer','banners'=>'banner','modules'=>'module'] as $group=>$root) {
	foreach ($db->query("SELECT {$root}_id AS id FROM " . DB_PREFIX . "$root ORDER BY {$root}_id")->rows as $row) $manifest[$group][$row['id']] = '';
}
if (array_map('count',array_values($manifest)) !== [19,38,6,3,4]) throw new RuntimeException('Expected clean RU demo database');
$all = (new ReflectionMethod($model,'collect'))->invoke($model, $manifest, false);
$signature = new ReflectionMethod($model,'signature');
foreach ($all as $group=>$records) {
	foreach ($records as $id=>$data) $manifest[$group][$id] = $signature->invoke($model,$data);
}
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(DIR_IMAGE.'catalog/demo')) as $file) {
	if ($file->isFile() && preg_match('/\.(png|jpg|jpeg|webp|gif)$/iD',$file->getFilename())) {
		$manifest['images'][substr($file->getPathname(),strlen(DIR_IMAGE))] = hash_file('sha256',$file->getPathname());
	}
}
ksort($manifest['images']);
echo json_encode($manifest, JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
