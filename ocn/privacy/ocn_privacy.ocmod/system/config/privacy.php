<?php
// Events and default settings of the ocn_privacy extension.
// Read by admin/controller/other/privacy.php on install and by ocn/re/build.php,
// which writes the same rows into the install SQL of the Russian Edition.

$_['ocn_privacy_events'] = [
	[
		'code'        => 'ocn_privacy_marketplace',
		'description' => 'Replaces the opencart.com marketplace with a notice while the connection to opencart.com is off.',
		'trigger'     => 'admin/controller/marketplace/marketplace*/before',
		'action'      => 'extension/ocn_privacy/other/privacy.block',
		'status'      => 1,
		'sort_order'  => 0
	],
	[
		'code'        => 'ocn_privacy_promotion',
		'description' => 'Skips the opencart.com promotion block in the extension lists while the connection to opencart.com is off.',
		'trigger'     => 'admin/controller/marketplace/promotion/before',
		'action'      => 'extension/ocn_privacy/other/privacy.promotion',
		'status'      => 1,
		'sort_order'  => 0
	],
	[
		'code'        => 'ocn_privacy_upgrade',
		'description' => 'Replaces the upgrade check against opencart.com with a notice while the connection to opencart.com is off.',
		'trigger'     => 'admin/controller/tool/upgrade*/before',
		'action'      => 'extension/ocn_privacy/other/privacy.block',
		'status'      => 1,
		'sort_order'  => 0
	]
];

$_['ocn_privacy_settings'] = [
	'other_privacy_status'   => '1',
	'other_privacy_opencart' => '0'
];
