<?php
/**
 * Russian Edition (ruOpenCart): store options chosen at install time.
 *
 * Shared by the web installer (install/model/install/install.php) and install/cli_install.php.
 * Runs after the install SQL is loaded.
 *
 * Options:
 *   countries - which countries stay enabled: cis (Russia and the CIS), ru (Russia only), all.
 *               Empty means cis for ru-ru and all for other languages.
 *   demo      - 1 keeps the demo catalogue, 0 removes it.
 *   seo_url   - 1 creates .htaccess from .htaccess.txt and switches SEO URLs on; 0 leaves them off.
 *   packages  - OCN packages of the release archive, see ocn_install_packages(). copy: the files stay in
 *               extension/, install: the extension is installed. Without both the package stays only as an
 *               archive in "Extensions > Installer". The web form sends packages[<code>][copy|install],
 *               cli_install.php takes --copy and --install.
 */

/**
 * Russia and the CIS: Armenia, Azerbaijan, Belarus, Kazakhstan, Kyrgyzstan, Moldova, Russia, Tajikistan,
 * Turkmenistan, Uzbekistan.
 */
const OCN_INSTALL_CIS = [11, 15, 20, 109, 115, 140, 176, 207, 216, 226];

// Only these stock extensions may be omitted from a new installation.
const OCN_INSTALL_DEFAULT_EXTENSIONS = [
	'dashboard/map',
	'module/banner',
	'module/featured',
	'payment/cod',
	'payment/free_checkout',
	'shipping/flat'
];

/**
 * Tables of the demo catalogue, by name prefix.
 */
const OCN_INSTALL_DEMO_TABLES = [
	'attribute',
	'banner',
	'category',
	'coupon',
	'custom_field',
	'filter',
	'manufacturer',
	'option',
	'product',
	'review',
	'subscription_plan'
];

/**
 * @param array<string, mixed> $input
 * @param string               $http_server store URL, used for RewriteBase in .htaccess
 *
 * @return array{primary: string, bilingual: bool, countries: string, demo: bool, seo_url: bool, base: string, packages: array<string, array{copy: bool, install: bool}>, exclude_default: string[]}
 */
function ocn_install_options(array $input, string $language, string $http_server): array {
	$countries = (string)($input['countries'] ?? '');

	if (!in_array($countries, ['cis', 'ru', 'all'], true)) {
		$countries = $language == 'ru-ru' ? 'cis' : 'all';
	}

	$base = '/' . trim((string)parse_url($http_server, PHP_URL_PATH), '/') . '/';

	// A missing field (including older installer forms) keeps the SQL default.
	$excluded = [];

	foreach (OCN_INSTALL_DEFAULT_EXTENSIONS as $route) {
		if (($input['default_extensions'][$route] ?? '1') === '0') {
			$excluded[] = $route;
		}
	}

	return [
		'primary'   => $language,
		'region'    => $input['region'] ?? 'auto',
		'bilingual' => ($input['bilingual'] ?? '0') === '1',
		'countries' => $countries,
		'demo'      => !isset($input['demo']) || (string)$input['demo'] !== '0',
		'seo_url'   => isset($input['seo_url']) && (string)$input['seo_url'] === '1',
		'base'      => $base == '//' ? '/' : $base,
		'packages'  => ocn_install_packages_choice($input),
		'exclude_default' => $excluded
	];
}

/**
 * Packages offered by the installer. The release build writes ocn_packages.php; a store installed from the
 * repository has no such file and nothing to choose.
 *
 * default   - selected in the web form and by --install default.
 * in_sql    - the install SQL already has the extension installed. Older manifests used default for both.
 * available - the files are in extension/: a repeated installation may find them removed.
 *
 * @return array<string, array<string, mixed>>
 */
function ocn_install_packages(): array {
	$packages = [];

	if (is_file(__DIR__ . '/ocn_packages.php')) {
		foreach (require(__DIR__ . '/ocn_packages.php') as $package) {
			$package['available'] = is_file(DIR_OPENCART . 'extension/' . $package['code'] . '/install.json');

			// The published beta.2 uses trait constants despite declaring PHP 8.1.
			// Restrict only this package version, for both web and CLI selections.
			if ($package['available'] && $package['code'] === 'ocn_notifications' && PHP_VERSION_ID < 80200) {
				$meta = json_decode(file_get_contents(DIR_OPENCART . 'extension/ocn_notifications/install.json'), true);
				if (($meta['version'] ?? '') === '1.0.0-beta.2') {
					$package['available'] = false;
					$package['unavailable_reason'] = [
						'ru-ru' => 'Для Notifications 1.0.0-beta.2 требуется PHP 8.2 или новее.',
						'en-gb' => 'Notifications 1.0.0-beta.2 requires PHP 8.2 or later.'
					];
				}
			}

			$packages[$package['code']] = $package;
		}
	}

	return $packages;
}

/**
 * Reads a --copy or --install list: all, none, default or package codes separated by commas.
 *
 * @param array<string, array<string, mixed>> $packages
 *
 * @return list<string>|null null for default
 */
function ocn_install_packages_list(string $value, array $packages): ?array {
	if ($value == '' || $value == 'default') {
		return null;
	}

	if ($value == 'all') {
		return array_keys($packages);
	}

	return $value == 'none' ? [] : array_values(array_filter(array_map('trim', explode(',', $value))));
}

/**
 * @param array<string, mixed> $input
 *
 * @return list<string> codes in --copy and --install that the archive does not have
 */
function ocn_install_packages_unknown(array $input): array {
	$packages = ocn_install_packages();
	$codes = [];

	foreach (['copy', 'install'] as $key) {
		$codes = array_merge($codes, ocn_install_packages_list((string)($input[$key] ?? ''), $packages) ?? []);
	}

	return array_values(array_diff(array_unique($codes), array_keys($packages)));
}

/**
 * What to do with each package. An installed package is always copied, a package without files can be neither.
 *
 * @param array<string, mixed> $input
 *
 * @return array<string, array{copy: bool, install: bool}>
 */
function ocn_install_packages_choice(array $input): array {
	$packages = ocn_install_packages();
	$choice = [];

	if (isset($input['packages']) && is_array($input['packages'])) {
		// Web form
		foreach ($packages as $code => $package) {
			$install = !empty($input['packages'][$code]['install']);

			$choice[$code] = [
				'copy'    => $install || !empty($input['packages'][$code]['copy']),
				'install' => $install
			];
		}
	} else {
		$copy = ocn_install_packages_list((string)($input['copy'] ?? ''), $packages);
		$install = ocn_install_packages_list((string)($input['install'] ?? ''), $packages);

		foreach ($packages as $code => $package) {
			$copied = $copy === null || in_array($code, $copy, true);
			$installed = $install === null ? $package['default'] && $copied : in_array($code, $install, true);

			$choice[$code] = [
				'copy'    => $copied || $installed,
				'install' => $installed
			];
		}
	}

	foreach ($packages as $code => $package) {
		if (!$package['available']) {
			$choice[$code] = ['copy' => false, 'install' => false];
		}
	}

	return $choice;
}

/**
 * Apache and LiteSpeed read .htaccess, so SEO URLs can be switched on at install time.
 *
 * @param array<string, mixed> $server
 */
function ocn_install_seo_url_default(array $server): bool {
	return (bool)preg_match('/apache|litespeed/i', (string)($server['SERVER_SOFTWARE'] ?? ''));
}

/**
 * Creates .htaccess from .htaccess.txt with the store path as RewriteBase.
 * An existing .htaccess is kept and counts only if it has the OpenCart rewrite rule.
 */
function ocn_install_htaccess(string $base): bool {
	$file = DIR_OPENCART . '.htaccess';
	// A commented example, RewriteCond or log line is not a storefront rewrite.
	$rule = '~^[ \t]*RewriteRule[ \t]+\S+[ \t]+[^\s#]*[?&]_route_=[^\s#]+~mi';

	if (is_file($file)) {
		return (bool)preg_match($rule, (string)file_get_contents($file));
	}

	$template = (string)@file_get_contents(DIR_OPENCART . '.htaccess.txt');

	if (!preg_match($rule, $template)) {
		return false;
	}

	$htaccess = preg_replace('/^RewriteBase\s+\S+/m', 'RewriteBase ' . $base, $template);

	return @file_put_contents($file, $htaccess) !== false;
}

/**
 * @param array{primary: string, bilingual: bool, countries: string, demo: bool, seo_url: bool, base: string, packages: array, exclude_default: string[]} $options
 */
function ocn_install_apply(\Opencart\System\Library\DB $db, string $prefix, array $options): void {
	if (!empty($options['bilingual'])) {
		require_once __DIR__ . '/ocn_languages.php';
		ocn_install_second_language($db, $prefix, $options['primary']);
	}

	// Run the index DDL before the RE settings and event writes.
	require_once DIR_SYSTEM . 'library/re_index.php';
	(new \Opencart\System\Library\ReIndex($db, $prefix))->set(true);

	// The retention controller requires all three events to be enabled.
	foreach ([
		['re_retention_ui', 'Show OCN data retention options', 'admin/view/marketplace/extension/after', 'ocn/retention.ui', 100],
		['re_retention_before', 'Check OCN data retention before uninstall', 'admin/controller/extension/*/before', 'ocn/retention.before', 1],
		['re_retention_after', 'Finish OCN data retention after uninstall', 'admin/controller/extension/*/after', 'ocn/retention.after', 100],
	] as [$code, $description, $trigger, $action, $order]) {
		$db->query("INSERT INTO `" . $prefix . "event` SET `code` = '$code', `description` = '$description', `trigger` = '$trigger', `action` = '$action', `status` = 1, `sort_order` = $order");
	}

	// Runtime fixes can be turned off individually in Extensions > Events.
	$events = [
		['re_no_promotion', 'Skip OpenCart recommendations in extension lists', 'admin/controller/marketplace/promotion/before', 'promotion', 100],
		['re_no_featured', 'Hide featured placements in the OpenCart marketplace', 'admin/view/marketplace/marketplace_list/before', 'featured', 100],
		['re_footer_version', 'Show Russian Edition version in the admin footer', 'admin/view/common/footer/before', 'footer', 1],
		['re_login_agent', 'Allow missing browser identification at login', 'admin/controller/common/*/before', 'agent', 10],
		['re_upgrade', 'Protect Russian Edition from stock OpenCart updates', 'admin/controller/tool/upgrade*/before', 'upgrade', 100],
		['re_checkout_queue', 'Queue stock checkout refreshes before shipping and payment requests', 'catalog/view/checkout/checkout/before', 'checkoutQueue', 10],
		['re_shipping', 'Validate delivery cost and allow zero cost and tax class', 'catalog/controller/api/shipping_method/before', 'shipping', 10],
		['re_admin_language', 'Use default admin language for missing extension translations', 'admin/language/extension/*/after', 'fallback', -1],
		['re_catalog_language', 'Use default store language for missing extension translations', 'catalog/language/extension/*/after', 'fallback', -1]
	];
	foreach ($events as [$code, $description, $trigger, $method, $order]) {
		$db->query("INSERT INTO `" . $prefix . "event` SET `code` = '$code', `description` = '$description', `trigger` = '$trigger', `action` = 'ocn/fixes.$method', `status` = 1, `sort_order` = $order");
	}
	$db->query("UPDATE `" . $prefix . "event` SET `action` = 'ocn/fixes.currency' WHERE `code` = 'admin_currency_setting' AND `action` = 'event/currency'");

	$db->query("UPDATE `" . $prefix . "setting` SET `value` = 'catalog/ocn-re.png' WHERE `store_id` = 0 AND `key` = 'config_icon' AND `value` = 'catalog/opencart.ico'");
	ocn_install_packages_apply($db, $prefix, $options['packages']);

	// Keep the stock package, files, permissions and settings for later installation.
	foreach (array_intersect(OCN_INSTALL_DEFAULT_EXTENSIONS, $options['exclude_default'] ?? []) as $route) {
		[$type, $code] = explode('/', $route);
		$setting = $type . '_' . $code;

		$db->query("DELETE FROM `" . $prefix . "extension` WHERE `extension` = 'opencart' AND `type` = '" . $type . "' AND `code` = '" . $code . "'");
		$db->query("UPDATE `" . $prefix . "setting` SET `value` = '0' WHERE `store_id` = '0' AND `code` = '" . $setting . "' AND `key` = '" . $setting . "_status'");

		if ($type === 'module') {
			$db->query("DELETE FROM `" . $prefix . "layout_module` WHERE `code` = 'opencart." . $code . "' OR `code` LIKE 'opencart." . $code . ".%'");
			$db->query("DELETE FROM `" . $prefix . "module` WHERE `code` = 'opencart." . $code . "'");
		}
	}

	// SEO URLs only with a working .htaccess, otherwise every link would end in 404.
	if ($options['seo_url'] && ocn_install_htaccess($options['base'])) {
		$db->query("UPDATE `" . $prefix . "setting` SET `value` = '1' WHERE `store_id` = '0' AND `key` = 'config_seo_url'");
	}

	// Countries
	if ($options['countries'] == 'all') {
		$db->query("UPDATE `" . $prefix . "country` SET `status` = '1'");
	} else {
		$enabled = $options['countries'] == 'ru' ? [176] : OCN_INSTALL_CIS;

		$db->query("UPDATE `" . $prefix . "country` SET `status` = IF(`country_id` IN (" . implode(',', $enabled) . "), '1', '0')");
	}

	// The default country must stay enabled.
	$query = $db->query("SELECT c.`status` FROM `" . $prefix . "setting` s LEFT JOIN `" . $prefix . "country` c ON (c.`country_id` = s.`value`) WHERE s.`store_id` = '0' AND s.`key` = 'config_country_id'");

	if (empty($query->row['status'])) {
		$zone = $db->query("SELECT `zone_id` FROM `" . $prefix . "zone` WHERE `country_id` = '176' AND `code` = 'RU-MOW'");

		$db->query("UPDATE `" . $prefix . "setting` SET `value` = '176' WHERE `store_id` = '0' AND `key` = 'config_country_id'");
		$db->query("UPDATE `" . $prefix . "setting` SET `value` = '" . (int)($zone->row['zone_id'] ?? 0) . "' WHERE `store_id` = '0' AND `key` = 'config_zone_id'");
	}

	// Region is independent of the selected UI language. Keep demo prices nominal.
	$profiles = [
		'ru' => ['RU', 'RUB', 'Europe/Moscow', 1],
		'de' => ['DE', 'EUR', 'Europe/Berlin', 1],
		'us' => ['US', 'USD', 'America/New_York', 3]
	];
	if (isset($profiles[$options['region'] ?? 'auto'])) {
		[$iso, $currency, $timezone, $unit] = $profiles[$options['region']];
		$country = (int)$db->query("SELECT country_id FROM `{$prefix}country` WHERE iso_code_2='$iso'")->row['country_id'];
		$rate = (float)$db->query("SELECT value FROM `{$prefix}currency` WHERE code='$currency'")->row['value'];
		if (!$country || $rate <= 0) throw new \RuntimeException('Invalid regional seed');
		$db->query("UPDATE `{$prefix}country` SET status=1 WHERE country_id=$country");
		$db->query("UPDATE `{$prefix}currency` SET value=value/$rate, status=IF(code='$currency',1,0)");
		$settings = [
			'config_country_id'=>$country, 'config_zone_id'=>0, 'config_currency'=>$currency,
			'config_timezone'=>$timezone, 'config_weight_class_id'=>$unit, 'config_length_class_id'=>$unit
		];
		foreach ($settings as $key=>$value) {
			$db->query("UPDATE `{$prefix}setting` SET value='$value' WHERE `key`='$key' AND store_id=0");
		}
	}

	// The maintenance panel is restricted to administrators on fresh installs.
	$group = $db->query("SELECT permission FROM `{$prefix}user_group` WHERE user_group_id = 1")->row;
	$rights = json_decode($group['permission'], true, 512, JSON_THROW_ON_ERROR);
	foreach (['access', 'modify'] as $scope) {
		$rights[$scope][] = 'ocn/tools';
	}
	$db->query("UPDATE `{$prefix}user_group` SET permission = '" . $db->escape(json_encode($rights, JSON_THROW_ON_ERROR)) . "' WHERE user_group_id = 1");

	// Demo catalogue
	if (!$options['demo']) {
		$tables = $db->query("SHOW TABLES LIKE '" . $db->escape(str_replace(['\\', '_', '%'], ['\\\\', '\\_', '\\%'], $prefix)) . "%'");

		foreach ($tables->rows as $row) {
			$table = substr((string)reset($row), strlen($prefix));

			foreach (OCN_INSTALL_DEMO_TABLES as $demo) {
				if ($table == $demo || str_starts_with($table, $demo . '_')) {
					$db->query("DELETE FROM `" . $prefix . $table . "`");

					break;
				}
			}
		}

		$db->query("DELETE FROM `" . $prefix . "seo_url` WHERE `key` IN ('product_id', 'path', 'manufacturer_id')");
		$db->query("DELETE FROM `" . $prefix . "module` WHERE `code` IN ('opencart.banner', 'opencart.featured')");
		$db->query("DELETE FROM `" . $prefix . "layout_module` WHERE `code` LIKE 'opencart.banner.%' OR `code` LIKE 'opencart.featured.%'");
	}
}

/**
 * The install SQL has every package copied and some already installed. Takes away what was not chosen.
 * An extension that the SQL does not install runs its own install code, which needs a signed-in administrator:
 * such extensions are queued for admin/controller/ocn/install.php, called on the first visit to the dashboard.
 *
 * @param array<string, array{copy: bool, install: bool}> $choice
 */
function ocn_install_packages_apply(\Opencart\System\Library\DB $db, string $prefix, array $choice): void {
	$queue = [];

	foreach (ocn_install_packages() as $code => $package) {
		if (!isset($choice[$code])) {
			continue;
		}

		$in_sql = $package['in_sql'] ?? $package['default'];

		if ($in_sql && !$choice[$code]['install']) {
			ocn_install_package_off($db, $prefix, $package);
		}

		if (!$in_sql && $choice[$code]['install']) {
			$queue[] = [
				'type'      => $package['type'],
				'extension' => $code,
				'code'      => $package['extension']
			];
		}

		if (!$choice[$code]['copy']) {
			ocn_install_package_remove($db, $prefix, $code);
		}
	}

	if ($queue) {
		$db->query("INSERT INTO `" . $prefix . "setting` SET `store_id` = '0', `code` = 'ocn_install', `key` = 'ocn_install_queue', `value` = '" . $db->escape((string)json_encode($queue)) . "', `serialized` = '1'");
		$db->query("INSERT INTO `" . $prefix . "event` SET `code` = 'ocn_install', `description` = 'Russian Edition: installs the extensions chosen in the installer on the first visit, then removes itself', `trigger` = 'admin/controller/common/dashboard/before', `action` = 'ocn/install', `status` = '1', `sort_order` = '0'");
	}
}

/**
 * Takes an installed extension out of the database, as "Uninstall" in the list of extensions does.
 *
 * @param array<string, mixed> $package
 */
function ocn_install_package_off(\Opencart\System\Library\DB $db, string $prefix, array $package): void {
	$type = $db->escape($package['type']);
	$extension = $db->escape($package['extension']);

	$db->query("DELETE FROM `" . $prefix . "extension` WHERE `extension` = '" . $db->escape($package['code']) . "' AND `type` = '" . $type . "' AND `code` = '" . $extension . "'");
	$db->query("DELETE FROM `" . $prefix . "setting` WHERE `code` = '" . $type . "_" . $extension . "'");

	foreach (['event' => $package['events'], 'startup' => $package['startups']] as $table => $codes) {
		foreach ($codes as $code) {
			$db->query("DELETE FROM `" . $prefix . $table . "` WHERE `code` = '" . $db->escape($code) . "'");
		}
	}

	// Permissions
	$route = 'extension/' . $package['code'] . '/' . $package['type'] . '/' . $package['extension'];

	foreach ($db->query("SELECT `user_group_id`, `permission` FROM `" . $prefix . "user_group`")->rows as $row) {
		$permission = json_decode($row['permission'], true);

		if (!is_array($permission)) {
			continue;
		}

		foreach ($permission as $key => $routes) {
			$permission[$key] = array_values(array_diff($routes, [$route]));
		}

		$db->query("UPDATE `" . $prefix . "user_group` SET `permission` = '" . $db->escape((string)json_encode($permission)) . "' WHERE `user_group_id` = '" . (int)$row['user_group_id'] . "'");
	}

	// The store falls back to the theme and the currency rates of the core.
	foreach (['theme' => ['config_theme', 'basic'], 'currency' => ['config_currency_engine', 'ecb']] as $key => [$setting, $default]) {
		if ($package['type'] == $key) {
			$db->query("UPDATE `" . $prefix . "setting` SET `value` = '" . $default . "' WHERE `store_id` = '0' AND `key` = '" . $setting . "' AND `value` = '" . $extension . "'");
		}
	}
}

/**
 * Removes the files of a package, as "Uninstall" in "Extensions > Installer" does: the archive stays there and
 * can be installed later. If some files cannot be removed, the package stays copied.
 */
function ocn_install_package_remove(\Opencart\System\Library\DB $db, string $prefix, string $code): void {
	$install = $db->query("SELECT `extension_install_id` FROM `" . $prefix . "extension_install` WHERE `code` = '" . $db->escape($code) . "'");

	if (!preg_match('/^ocn_[a-z0-9_]+$/', $code) || !$install->num_rows) {
		return;
	}

	$extension_install_id = (int)$install->row['extension_install_id'];
	$directory = DIR_OPENCART . 'extension/' . $code;
	$files = [];

	if (is_dir($directory)) {
		$iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);

		foreach ($iterator as $file) {
			$files[] = $file->getPathname();
		}

		$files[] = $directory;

		foreach ($files as $file) {
			if (!is_writable(dirname($file))) {
				return;
			}
		}
	}

	// Files outside extension/, unless another package has the same path.
	$paths = $db->query("SELECT p.`path` FROM `" . $prefix . "extension_path` p WHERE p.`extension_install_id` = '" . $extension_install_id . "' AND (p.`path` LIKE 'image/%' OR p.`path` LIKE 'system/storage/%') AND NOT EXISTS (SELECT 1 FROM `" . $prefix . "extension_path` o WHERE o.`path` = p.`path` AND o.`extension_install_id` != p.`extension_install_id`) ORDER BY p.`path` DESC");

	foreach ($paths->rows as $row) {
		if (!in_array('..', explode('/', $row['path']), true)) {
			$files[] = DIR_OPENCART . $row['path'];
		}
	}

	foreach ($files as $file) {
		if (is_dir($file) && !is_link($file)) {
			@rmdir($file);
		} elseif (is_file($file) || is_link($file)) {
			@unlink($file);
		}
	}

	$db->query("DELETE FROM `" . $prefix . "extension_path` WHERE `extension_install_id` = '" . $extension_install_id . "'");
	$db->query("DELETE FROM `" . $prefix . "modification` WHERE `extension_install_id` = '" . $extension_install_id . "'");
	$db->query("UPDATE `" . $prefix . "extension_install` SET `status` = '0' WHERE `extension_install_id` = '" . $extension_install_id . "'");
}

function ocn_install_valid_languages(array $input, string $default): bool {
	$primary = $input['primary_language'] ?? $default;

	return in_array($primary, ['ru-ru', 'en-gb'], true)
		&& in_array($input['region'] ?? 'auto', ['auto','de','ru','us'], true)
		&& in_array($input['bilingual'] ?? '0', ['0', '1'], true)
		&& is_file(__DIR__ . '/opencart-' . $primary . '.sql')
		&& (empty($input['bilingual']) || is_file(__DIR__ . '/opencart-' . ($primary === 'ru-ru' ? 'en-gb' : 'ru-ru') . '.sql'));
}
