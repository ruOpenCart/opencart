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
 */

/**
 * Russia and the CIS: Armenia, Azerbaijan, Belarus, Kazakhstan, Kyrgyzstan, Moldova, Russia, Tajikistan,
 * Turkmenistan, Uzbekistan.
 */
const OCN_INSTALL_CIS = [11, 15, 20, 109, 115, 140, 176, 207, 216, 226];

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
 * @return array{countries: string, demo: bool, seo_url: bool, base: string}
 */
function ocn_install_options(array $input, string $language, string $http_server): array {
	$countries = (string)($input['countries'] ?? '');

	if (!in_array($countries, ['cis', 'ru', 'all'], true)) {
		$countries = $language == 'ru-ru' ? 'cis' : 'all';
	}

	$base = '/' . trim((string)parse_url($http_server, PHP_URL_PATH), '/') . '/';

	return [
		'countries' => $countries,
		'demo'      => !isset($input['demo']) || (string)$input['demo'] !== '0',
		'seo_url'   => isset($input['seo_url']) && (string)$input['seo_url'] === '1',
		'base'      => $base == '//' ? '/' : $base
	];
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

	if (is_file($file)) {
		return str_contains((string)file_get_contents($file), '_route_');
	}

	$template = (string)@file_get_contents(DIR_OPENCART . '.htaccess.txt');

	if (!str_contains($template, '_route_')) {
		return false;
	}

	$htaccess = preg_replace('/^RewriteBase\s+\S+/m', 'RewriteBase ' . $base, $template);

	return @file_put_contents($file, $htaccess) !== false;
}

/**
 * @param array{countries: string, demo: bool, seo_url: bool, base: string} $options
 */
function ocn_install_apply(\Opencart\System\Library\DB $db, string $prefix, array $options): void {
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
