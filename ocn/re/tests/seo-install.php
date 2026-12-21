<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;
$root = dirname(__DIR__, 3);
require $root . '/upload/install/ocn_install.php';
define('DIR_OPENCART', __DIR__ . '/../build/seo-install-' . bin2hex(random_bytes(6)) . '/');
function verifySeo(bool $ok, string $name): void {
	if (!$ok) throw new RuntimeException($name);
}
foreach (['Apache/2.4'=>true, 'LiteSpeed'=>true, 'nginx'=>false, ''=>false] as $name=>$expected) {
	verifySeo(ocn_install_seo_url_default(['SERVER_SOFTWARE'=>$name]) === $expected, $name);
}
if (!mkdir(DIR_OPENCART, 0700, true)) throw new RuntimeException('Test directory');
$file = DIR_OPENCART . '.htaccess';
try {
	copy($root . '/upload/.htaccess.txt', $file . '.txt');
	verifySeo(ocn_install_htaccess('/shop/'), 'new rules');
	verifySeo(str_contains(file_get_contents($file), 'RewriteBase /shop/'), 'shop base');
	$rule = 'RewriteRule ^(.*)$ index.php?_route_=$1 [L,QSA]';
	foreach ([[$rule,true], ["# $rule",false], ["RewriteCond %{QUERY_STRING} _route_=abc",false], ["RewriteEngine On\n  $rule\n# custom",true]] as [$content,$expected]) {
		file_put_contents($file, $content);
		verifySeo(ocn_install_htaccess('/shop/') === $expected, 'existing rules');
		verifySeo(file_get_contents($file) === $content, 'must preserve existing file');
	}
	echo "Installer SEO defaults and .htaccess preservation OK\n";
} finally {
	foreach ([$file, $file . '.txt'] as $path) if (is_file($path)) unlink($path);
	rmdir(DIR_OPENCART);
}
