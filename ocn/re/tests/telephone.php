<?php
// php ocn/re/tests/telephone.php [path/to/RE/upload]
declare(strict_types=1);

use Opencart\System\Engine\{Config, Registry};
use Opencart\Admin\Controller\Extension\OcnAdmin\Event\Telephone as Settings;
use Opencart\Catalog\Controller\Extension\OcnAdmin\Event\Telephone as Storefront;

$base = dirname(__DIR__, 3);
$upload = $argv[1] ?? "$base/upload";
$module = isset($argv[1]) ? "$upload/extension/ocn_admin" : "$base/ocn/admin/ocn_admin.ocmod";
foreach (['config', 'registry', 'controller'] as $file) {
	require_once "$upload/system/engine/$file.php";
}
foreach (['admin', 'catalog'] as $app) {
	require_once "$module/$app/controller/event/telephone.php";
}

$registry = new Registry();
$registry->set('config', $config = new Config());
$registry->set('request', $request = new stdClass());
$settings = new Settings($registry);
$storefront = new Storefront($registry);
$args = [];

for ($mask = 0; $mask < 16; $mask++) {
	$config->set('other_admin_status', $mask & 1);
	$config->set('other_admin_telephone', ($mask >> 1) & 1);
	$display = ($mask >> 2) & 1;
	$required = ($mask >> 3) & 1;
	$expected = ($mask & 3) === 3 && !$display ? 0 : $required;
	$config->set('config_telephone_display', $display);
	$config->set('config_telephone_required', $required);

	$request->post = ['config_telephone_required' => (string)$required, 'config_email' => 'shop@example.invalid'];
	if ($display) {
		$request->post['config_telephone_display'] = '1';
	}
	$route = 'setting/setting.save';
	$settings->save($route, $args);
	if ((int)$request->post['config_telephone_required'] !== $expected || $request->post['config_email'] !== 'shop@example.invalid') {
		throw new RuntimeException("Settings mismatch: $mask");
	}

	$route = 'checkout/register.save';
	$storefront->index($route, $args);
	if ((int)$config->get('config_telephone_required') !== $expected || $config->get('config_telephone_display') !== $display) {
		throw new RuntimeException("Storefront mismatch: $mask");
	}
}
echo "Telephone settings and legacy checkout flags: 16 combinations passed.\n";
