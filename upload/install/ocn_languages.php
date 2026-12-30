<?php
/**
 * Fresh installs only. Import localised rows from the second bundled seed.
 * Both seeds share entity IDs. Never replay settings, users, events or packages.
 */
function ocn_install_second_language(\Opencart\System\Library\DB $db, string $prefix, string $primary): void {
	$secondary = $primary === 'ru-ru' ? 'en-gb' : 'ru-ru';
	$file = new \SplFileObject(__DIR__ . '/opencart-' . $secondary . '.sql');
	$sql = '';
	$table = '';

	foreach ($file as $line) {
		$line = rtrim((string)$line, "\r\n");

		if (str_starts_with($line, 'INSERT INTO ')) {
			if (!preg_match('/^INSERT INTO `oc_([a-z_]+)` \([^)]*`language_id`/', $line, $match)) {
				$table = '';
				continue;
			}

			$table = $match[1];
			$sql = '';
			$line = str_replace('INSERT INTO `oc_', 'INSERT INTO `' . $prefix, $line);
		}

		if (!$table) {
			continue;
		}

		// Banner image IDs are global auto-increments, unlike the shared banner IDs.
		if ($table === 'banner_image') {
			$line = preg_replace('/^((?:VALUES )?\s*\()\d+,/', '$1NULL,', $line);
		}

		$sql .= $line;

		if (str_ends_with($line, ');')) {
			$db->query($sql);
			$table = '';
		}
	}

	if ($table || (int)$db->query("SELECT COUNT(*) AS total FROM `{$prefix}language` WHERE status = 1")->row['total'] !== 2) {
		throw new \RuntimeException('Incomplete language data');
	}

	$db->query("UPDATE `{$prefix}language` SET sort_order = IF(code = '" . $db->escape($primary) . "', 1, 2)");

	// Keep the region list of the primary seed. Only the RU seed defines these IDs.
	if ($secondary === 'en-gb') {
		$regions = [
			10001 => 'Republic of Crimea',
			10002 => 'Sevastopol',
			10003 => "Donetsk People's Republic",
			10004 => "Luhansk People's Republic",
			10005 => 'Zaporizhzhia Region',
			10006 => 'Kherson Region'
		];

		foreach ($regions as $id => $name) {
			$db->query("INSERT INTO `{$prefix}zone_description` (zone_id, language_id, name) SELECT zone_id, 1, '" . $db->escape($name) . "' FROM `{$prefix}zone` WHERE zone_id = " . $id);
		}
	} else {
		$db->query("DELETE zd FROM `{$prefix}zone_description` zd LEFT JOIN `{$prefix}zone` z ON z.zone_id = zd.zone_id WHERE zd.language_id = 2 AND z.zone_id IS NULL");

		$db->query("INSERT INTO `{$prefix}extension` (`extension`, `type`, `code`) VALUES ('ocn_language_russian', 'language', 'russian')");
		$db->query("INSERT INTO `{$prefix}setting` (store_id, code, `key`, value, serialized) VALUES (0, 'language_russian', 'language_russian_status', '1', 0)");

		$group = $db->query("SELECT permission FROM `{$prefix}user_group` WHERE user_group_id = 1")->row;
		$permission = json_decode($group['permission'], true, 512, JSON_THROW_ON_ERROR);

		foreach (['access', 'modify'] as $right) {
			$permission[$right][] = 'extension/ocn_language_russian/language/russian';
		}

		$db->query("UPDATE `{$prefix}user_group` SET permission = '" . $db->escape(json_encode($permission, JSON_THROW_ON_ERROR)) . "' WHERE user_group_id = 1");
	}

	$meta = [];
	foreach ([1 => 'Your Store', 2 => 'Мой магазин'] as $id => $title) {
		$meta[$id] = ['meta_title' => $title, 'meta_description' => '', 'meta_keyword' => ''];
	}

	$settings = [
		'config_description'  => json_encode($meta, JSON_THROW_ON_ERROR),
		'config_account_id'   => '2',
		'config_affiliate_id' => '2',
		'config_checkout_id'  => '6',
		'config_cookie_id'    => '7'
	];

	foreach ($settings as $key => $value) {
		$db->query("UPDATE `{$prefix}setting` SET value = '" . $db->escape($value) . "' WHERE store_id = 0 AND `key` = '$key'");
	}
}
