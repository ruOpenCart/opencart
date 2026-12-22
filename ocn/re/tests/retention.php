<?php
declare(strict_types=1);

// Destructive integration test. Only for a disposable RE installation with --install=all.
// From upload/: docker exec -i -e OCN_RETENTION_TEST=1 <temporary-web> php < retention.php
if (PHP_SAPI !== 'cli' || getenv('OCN_RETENTION_TEST') !== '1') {
	exit(2);
}
require 'admin/config.php';
if (HTTP_SERVER !== 'http://localhost:4386/admin/' || HTTP_CATALOG !== 'http://localhost:4386/') {
	exit(2);
}

function verify(bool $ok, string $message): void {
	if (!$ok) {
		throw new RuntimeException($message);
	}
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, (int)DB_PORT);
$db->set_charset('utf8mb4');
$p = DB_PREFIX;
$rows = static fn(string $sql): array => $db->query($sql)->fetch_all(MYSQLI_ASSOC);
$admin = $rows("SELECT user_id,ip FROM {$p}user WHERE status=1 AND user_group_id=1 ORDER BY user_id LIMIT 1")[0] ?? null;
verify((bool)$admin, 'Missing fixture administrator');
verify(count($rows("SELECT code FROM {$p}event WHERE status=1 AND code IN ('re_retention_before','re_retention_after','re_retention_ui')")) === 3, 'Enable all three retention events first');
$installed = static fn(string $ext, string $type, string $code): bool =>
	count($rows("SELECT 1 FROM {$p}extension WHERE extension='$ext' AND type='$type' AND code='$code'")) === 1;
verify($installed('ocn_slider', 'module', 'slider') && $installed('ocn_seo', 'other', 'seo'), 'Expected --install=all');
$layout = (int)($rows("SELECT layout_id FROM {$p}layout ORDER BY layout_id LIMIT 1")[0]['layout_id'] ?? 0);
verify($layout > 0 && is_file(DIR_IMAGE . 'no_image.png'), 'Missing test layout or image');
$user = (int)$admin['user_id'];
$sid = bin2hex(random_bytes(13));
$token = bin2hex(random_bytes(16));
$session = json_encode(['user_id' => $user, 'user_token' => $token], JSON_THROW_ON_ERROR);
$_ = [];
require DIR_LANGUAGE . 'ru-ru/ocn/retention.php';
$denied = $_['error_confirmation'];
$conflict = $_['error_retention'];

$request = static function (string $route, array $query, ?array $post = null, bool|string $refuse = false) use ($sid, $token, $denied): array {
	$url = 'http://127.0.0.1/admin/index.php?route=' . $route . '&' . http_build_query(['user_token' => $token] + $query);
	$ch = curl_init($url);
	$attachment = false;
	curl_setopt_array($ch, [
		CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_PROXY => '',
		CURLOPT_HEADERFUNCTION => static function ($ch, string $header) use (&$attachment): int {
			if (preg_match('/^Content-Disposition:\s*attachment\b/i', $header)) $attachment = true;
			return strlen($header);
		},
		CURLOPT_HTTPHEADER => ['Host: localhost:4386', 'X-Requested-With: XMLHttpRequest'],
		CURLOPT_COOKIE => "OCSESSID=$sid; language=ru-ru"
	]);
	if ($post !== null) {
		curl_setopt($ch, CURLOPT_POSTFIELDS, ($post['file'] ?? null) instanceof CURLFile ? $post : http_build_query($post));
	}
	$body = curl_exec($ch);
	$status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
	$json = json_decode((string)$body, true);
	$label = $route . ' ' . ($query['code'] ?? '') . ' HTTP ' . $status;
	verify($status === 200 && is_array($json), "$label invalid response");
	if ($route === 'extension/module.snapshots') {
		$action = $post['action'];
		$export = $action === 'export' && !$refuse;
		verify($attachment === $export, "$label $action incorrect attachment status");
		if (!$export) {
			verify(!str_contains((string)$body, 'RE_PRIVATE_FIXTURE'), "$label $action leaked a private value");
		}
		if ($refuse) {
			verify(is_string($json['error'] ?? null) && $json['error'] !== '' && count($json) === 1, "$label $action expected rejection");
			return $json;
		}
		verify(empty($json['error']), "$label $action rejected");
		if (in_array($action, ['list', 'view', 'export', 'preview', 'compare', 'previewRevert'], true)) return $json;
	}
	if ($refuse) {
		verify(($json['error'] ?? null) === ($refuse === true ? $denied : $refuse) && empty($json['success']), "$label expected confirmation refusal");
	} else {
		verify(!empty($json['success']) && empty($json['error']), "$label expected success");
	}
	return $json;
};

// Compare all rows, including any demo instances. A setting_id may be reallocated by OpenCart.
$state = static function (string $ext, string $type, string $code) use ($rows, $p): array {
	$base = "$ext.$code";
	return [
		'settings' => $rows("SELECT store_id,code,`key`,value,serialized FROM {$p}setting WHERE code='{$type}_{$code}' ORDER BY store_id,`key`,value"),
		'modules' => $rows("SELECT module_id,name,code,setting FROM {$p}module WHERE code='$base' ORDER BY module_id"),
		'layouts' => $rows("SELECT layout_id,code,position,sort_order FROM {$p}layout_module WHERE code='$base' OR LEFT(code,CHAR_LENGTH('$base.'))='$base.' ORDER BY layout_id,code,position,sort_order"),
		'kit' => $ext === 'opencart' ? [] : $rows("SELECT * FROM {$p}ocn_settings_history WHERE package='$ext' ORDER BY record_id")
	];
};
$keep = ['ocn_risk_ack' => '1', 'ocn_keep' => '1'];
$discard = ['ocn_risk_ack' => '1', 'ocn_keep' => '0'];
$slider = static function (string $link = '') use ($request, $rows, $p): int {
	$editor = 'extension/ocn_slider/module/slider';
	$input = ['name' => 'RE slider', 'status' => 1, 'slide' => [['image' => 'no_image.png', 'enabled' => 1, 'link' => $link]]];
	$id = (int)$request("$editor.save", [], $input)['module_id'];
	verify($id > 0, 'Slider instance missing');
	$request("$editor.save", [], ['module_id' => $id, 'name' => 'RE slider updated'] + $input);
	$request("$editor.settingsHistory", [], ['kind' => 'slider', 'id' => $id, 'action' => 'backup']);
	$records = $rows("SELECT DISTINCT category FROM {$p}ocn_settings_history WHERE package='ocn_slider' AND scope='slider:$id' AND category IN ('backup','history')");
	verify(count($records) === 2, 'Expected real Kit history and backup');
	return $id;
};
$cycle = static function (string $ext, string $type, string $code) use ($db, $rows, $p, $layout, $installed, $request, $state, $keep, $discard, $conflict, $slider): void {
	$args = ['extension' => $ext, 'code' => $code];
	$target = "$ext/$type/$code";
	$base = "$ext.$code";
	$pending = static fn(): bool => (bool)$rows("SELECT 1 FROM {$p}ocn_retention WHERE target='$target'");
	if (!$installed($ext, $type, $code)) {
		$request("extension/$type.install", $args);
	}
	verify($installed($ext, $type, $code), "$target not installed");
	$group = "{$type}_{$code}";
	$db->query("DELETE FROM {$p}setting WHERE code='$group' AND `key`='{$group}_retention_test'");
	$fixture = $db->real_escape_string(json_encode(['label' => "RE 'test' + проверка", 'enabled' => true], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
	$db->query("INSERT INTO {$p}setting SET store_id=0, code='$group', `key`='{$group}_retention_test', value='$fixture', serialized=1");
	if ($ext === 'ocn_slider') {
		$id = $slider();
	} elseif ($type === 'module') {
		$db->query("INSERT INTO {$p}module SET code='$base', name='RE banner', setting='$fixture'");
		$id = $db->insert_id;
	} elseif ($ext === 'ocn_seo') {
		// Installation writes SEO defaults. Prove an existing value wins over the installer.
		$db->query("UPDATE {$p}setting SET value=IF(value='1','0','1') WHERE store_id=0 AND code='other_seo' AND `key`='other_seo_status'");
	}
	if ($type === 'module') {
		$db->query("INSERT INTO {$p}layout_module SET layout_id=$layout, code='$base.$id', position='content_top', sort_order=37");
	}

	if ($ext === 'ocn_slider') {
		$db->query("INSERT INTO {$p}store SET name='Retention test', url='http://localhost:4386/fixture/'");
		$store = $db->insert_id;
		$db->query("INSERT INTO {$p}setting SET store_id=$store, code='$group', `key`='{$group}_retention_test', value='second store', serialized=0");
	}
	$before = $state($ext, $type, $code);
	$request("extension/$type.uninstall", ['extension' => 'different_package'] + $args, $keep, true);
	$request("extension/$type.uninstall", $args, ['ocn_keep' => '2', 'ocn_risk_ack' => '1'], true);
	$request("extension/$type.uninstall", $args, null, true);
	$request("extension/$type.uninstall", $args, ['ocn_keep' => '1'], true);
	verify($installed($ext, $type, $code) && $before === $state($ext, $type, $code), "$target refusal mutated state");
	echo "OK $target refused GET and unconfirmed POST\n";
	$request("extension/$type.uninstall", $args, $keep);
	verify(!$installed($ext, $type, $code) && $pending(), "$target missing snapshot or still installed");
	verify(!array_filter($state($ext, $type, $code)), "$target live state not removed");
	if ($type === 'module') {
		$db->query("INSERT INTO {$p}module SET module_id=$id, code='other.fixture', name='ID collision', setting='$fixture'");
		$request("extension/$type.install", $args, null, $conflict);
		verify(!$installed($ext, $type, $code) && $pending(), "$target conflict lost snapshot or installed");
		verify((bool)$rows("SELECT 1 FROM {$p}module WHERE module_id=$id AND code='other.fixture'"), 'Unrelated instance overwritten');
		$db->query("DELETE FROM {$p}module WHERE module_id=$id AND code='other.fixture'");
		echo "OK $target conflict kept snapshot and unrelated instance\n";
	}
	$request("extension/$type.install", $args);
	verify($installed($ext, $type, $code) && !$pending(), "$target restore did not consume snapshot");
	$after = $state($ext, $type, $code);
	foreach ($before as $table => $expected) {
		verify($expected === $after[$table], "$target changed $table on reinstall");
	}
	echo "OK $target restored " . json_encode(array_map('count', $after)) . "\n";

	if ($type === 'module') {
		$db->query("INSERT INTO {$p}module SET code='$base', name='RE single deletion', setting='$fixture'");
		$single = ['module_id' => $db->insert_id];
		$request('extension/module.delete', $single, ['ocn_keep' => '0'], true);
		$request('extension/module.delete', $single, $keep, true);
		verify(count($state($ext, $type, $code)['modules']) === count($before['modules']) + 1, "$target refused deletion lost instance");
		$request('extension/module.delete', $single, $discard);
		verify($before === $state($ext, $type, $code), "$target single deletion changed siblings");
		echo "OK $target removed only selected instance\n";
	}
	if ($ext === 'ocn_slider') {
		$request("extension/$type.uninstall", $args, $discard);
		verify(!$pending() && !$installed($ext, $type, $code) && !array_filter($state($ext, $type, $code)), 'Unexpected retained data');
		$request("extension/$type.install", $args);
		verify($installed($ext, $type, $code) && !$pending() && !array_filter($state($ext, $type, $code)), 'Discarded settings came back');
		$db->query("DELETE FROM {$p}store WHERE store_id=$store");
		echo "OK $target clean reinstall after discard\n";
	}
};

// Compare selected columns independent of SQL row order and numeric JSON casts in previews.
function projectedRows(array $rows, array $keys, bool $preview): array {
	$result = [];
	foreach ($rows as $row) {
		verify(!array_diff($keys, array_keys($row)), 'Missing preview column');
		if ($preview) verify(count($row) === count($keys), 'Unexpected preview column');
		$result[] = array_map(static fn($key) => (string)$row[$key], $keys);
	}
	sort($result);
	return $result;
}

// Use an actual multipart upload on the disposable web container. Never put the private fixture in a URL.
function uploadSnapshot(callable $call, string $action, array|string $document, array $args = [], bool $deny = false): array {
	$file = tempnam(sys_get_temp_dir(), 're-import-');
	verify($file !== false, 'Could not create temporary snapshot');
	try {
		$json = is_string($document) ? $document : json_encode($document, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
		verify(file_put_contents($file, $json) === strlen($json), 'Incomplete snapshot upload fixture');
		return $call($action, ['file' => new CURLFile($file, 'application/json', 'snapshot.json')] + $args, $deny);
	} finally {
		unlink($file);
	}
}

$manager = static function () use ($request, $db, $rows, $p, $state, $installed, $keep, $layout, $slider): void {
	$call = static fn(string $action, array $args = [], bool $deny = false): array =>
		$request('extension/module.snapshots', [], ['action' => $action] + $args, $deny);
	$target = 'ocn_slider/module/slider';
	$other = 'retention_fixture/module/sample';
	$sample = ['extension' => 'retention_fixture', 'code' => 'sample'];
	$id = $slider('https://example.invalid/RE_PRIVATE_FIXTURE_LINK');
	$db->query("INSERT INTO {$p}setting SET store_id=0, code='module_slider', `key`='module_slider_api_secret', value='RE_PRIVATE_FIXTURE_VALUE', serialized=0");
	$db->query("INSERT INTO {$p}layout_module SET layout_id=$layout, code='ocn_slider.slider.$id', position='content_top', sort_order=38");
	$before = $state('ocn_slider', 'module', 'slider');
	$request('extension/module.uninstall', ['extension' => 'ocn_slider', 'code' => 'slider'], $keep);
	$request('extension/module.uninstall', $sample, $keep);
	$snapshots = static fn(): array => array_column($rows("SELECT target,created,payload FROM {$p}ocn_retention ORDER BY target"), null, 'target');
	$original = $snapshots();
	verify(isset($original[$target], $original[$other]), 'Expected two independent snapshots');
	$items = $call('list')['items'] ?? null;
	verify(is_array($items) && array_is_list($items), 'Expected snapshot list');
	$items = array_column($items, null, 'target');
	foreach ([$target, $other] as $key) {
		$item = $items[$key] ?? [];
		verify(($item['installed'] ?? null) === false && ($item['available'] ?? null) === true && ($item['can_modify'] ?? null) === true, "$key bad snapshot flags");
		verify(is_string($item['revision']) && $item['revision'] !== '' && $item['created'] === $original[$key]['created'] &&
			(int)$item['bytes'] === strlen($original[$key]['payload']), "$key bad snapshot metadata");
	}
	$ref = ['target' => $target, 'revision' => $items[$target]['revision']];
	$ack = ['ocn_risk_ack' => '1'];
	$points = static function () use ($call): array {
		$list = $call('list')['undo'] ?? null;
		verify(is_array($list) && array_is_list($list), 'Missing undo list');
		$points = [];
		foreach ($list as $item) {
			verify(is_string($item['id'] ?? null) && ctype_digit($item['id']), 'Missing undo id');
			$key = $item['target'];
			$prev = $points[$key] ?? [];
			if ($prev) verify((int)end($prev)['id'] > (int)$item['id'], 'Expected newest point first');
			$points[$key][] = $item;
		}
		return $points;
	};
	$point = static function (string $target, array $counts, int $offset = 0) use ($points): array {
		$item = $points()[$target][$offset] ?? [];
		verify(!empty($item['created']) && !empty($item['revision']) && !empty($item['can_modify']), "Missing undo metadata: $target");
		foreach ($counts as $group => $n) {
			verify(($item['counts'][$group] ?? null) === $n, "Wrong undo count: $target $group");
		}
		return ['target' => $target, 'revision' => $item['revision'], 'id' => $item['id']];
	};
	$compare = static function (array $from, string $against = 'current') use ($call): array {
		$result = $call('compare', $from + ['against' => $against])['comparison'] ?? [];
		verify(($result['partial'] ?? null) === false && is_int($result['same'] ?? null) && $result['same'] >= 0, 'Incomplete comparison metadata');
		foreach (['settings', 'modules', 'layouts', 'history'] as $group) {
			$changes = $result['changes'][$group] ?? null;
			verify(is_array($changes) && array_is_list($changes), "Missing comparison group $group");
			foreach ($changes as $entry) {
				verify(is_bool($entry['selectable'] ?? null), 'Missing comparison selection flag');
				verify(!empty($entry['label']) && in_array($entry['change'], ['add', 'remove', 'update'], true), 'Missing comparison label or change');
				verify(!empty($entry['fields']) && array_is_list($entry['fields']), 'Missing field details');
				foreach ($entry['fields'] as $field) {
					verify(!empty($field['name']) && array_key_exists('before', $field) && array_key_exists('after', $field), 'Missing comparison field');
				}
			}
		}
		return $result['changes'];
	};
	$select = static fn(array $selection): array => ['selection' => json_encode($selection, JSON_THROW_ON_ERROR)];
	$revertSelection = static function (array $from, string $against, array $pick) use ($call, $select): array {
		$args = $from + ['against' => $against];
		$diff = $call('compare', $args)['comparison'];
		verify(is_string($diff['ticket'] ?? null) && $diff['ticket'] !== '', 'Missing comparison ticket');
		foreach ($pick as $group => $indices) {
			foreach ($indices as $i) verify($diff['changes'][$group][$i]['selectable'] === true, "Unavailable $group selection");
		}
		return $args + ['ticket' => $diff['ticket']] + $select($pick + ['settings' => [], 'modules' => [], 'layouts' => [], 'history' => []]);
	};
	$previewRemoval = static function (array $args, array $counts) use ($call): array {
		$preview = $call('previewRevert', $args)['preview'] ?? [];
		verify(is_string($preview['ticket'] ?? null) && $preview['ticket'] !== '' && $preview['ticket'] !== $args['ticket'], 'Missing separate preview ticket');
		foreach (['settings', 'modules', 'layouts', 'history'] as $group) {
			verify(array_column($preview['changes'][$group], 'change') === array_fill(0, $counts[$group] ?? 0, 'remove'), "Unexpected $group removal preview");
		}
		return ['ticket' => $preview['ticket']] + $args;
	};
	$stale = $ref;
	$stale['revision'][0] = $stale['revision'][0] === '0' ? '1' : '0';
	foreach (['purge', 'restore', 'export'] as $action) {
		$call($action, $ref, true);
		$call($action, $stale + $ack, true);
	}
	verify($snapshots() === $original && !$installed('ocn_slider', 'module', 'slider'), 'Refusal changed a snapshot or installed the module');
	echo "OK manager rejected missing acknowledgement and stale revisions\n";

	$details = $call('view', $ref)['details'] ?? [];
	$columns = [
		'settings' => ['store_id', 'key'],
		'modules' => ['module_id', 'name'],
		'layouts' => ['layout_id', 'code', 'position', 'sort_order'],
		'history' => ['record_id', 'scope', 'category', 'created']
	];
	foreach ($columns as $name => $keys) {
		$expected = $before[$name === 'history' ? 'kit' : $name];
		verify($expected && isset($details[$name]) &&
			projectedRows($details[$name], $keys, true) === projectedRows($expected, $keys, false), "Wrong manager preview: $name");
	}
	$export = $call('export', $ref + $ack);
	verify(($export['format'] ?? null) === 1 && $export['target'] === $target && $export['created'] === $original[$target]['created'], 'Bad export metadata');
	verify($export['rows'] === json_decode($original[$target]['payload'], true, 32, JSON_THROW_ON_ERROR), 'Incomplete export');
	verify(str_contains($original[$target]['payload'], 'RE_PRIVATE_FIXTURE_VALUE') && str_contains($original[$target]['payload'], 'RE_PRIVATE_FIXTURE_LINK'), 'Secret fixtures missing');
	verify($snapshots() === $original, 'Preview or export modified stored snapshots');
	echo "OK manager redacted previews and complete JSON attachment\n";

	$preview = static function (bool $replace) use ($call, $export, $columns, $details): string {
		$data = uploadSnapshot($call, 'preview', $export)['preview'] ?? [];
		verify(($data['target'] ?? null) === $export['target'] && $data['created'] === $export['created'] &&
			$data['installed'] === false && $data['replace'] === $replace, 'Wrong import target or state');
		verify(is_string($data['version']) && is_string($data['source_version']) &&
			is_string($data['ticket']) && $data['ticket'] !== '', 'Missing preview version or ticket');
		if (isset($export['version'])) verify($data['source_version'] === $export['version'], 'Wrong source version');
		foreach (array_keys($columns) as $name) {
			$changes = $data['changes'][$name] ?? null;
			verify(is_array($changes) && count($changes) === count($details[$name]), "Incomplete $name preview");
			foreach ($changes as $row) {
				verify(!array_intersect(['value', 'setting', 'payload', 'author'], array_keys($row)), "Private $name fields in preview");
				verify(in_array($row['change'] ?? null, ['add', 'update', 'same'], true), "Unexpected $name change");
			}
		}
		verify(projectedRows($data['changes']['settings'], ['store_id', 'key'], false) ===
			projectedRows($details['settings'], ['store_id', 'key'], true), 'Wrong setting names on import');
		return $data['ticket'];
	};
	$foreign = $export;
	$foreign['rows']['setting'][0]['code'] = 'other_seo';
	$foreign['rows']['setting'][0]['key'] = 'other_seo_status';
	foreach (['{', ['format' => 999] + $export, $foreign, ['version' => '999.0.0'] + $export] as $invalid) {
		uploadSnapshot($call, 'preview', $invalid, [], true);
	}
	verify($snapshots() === $original, 'Rejected preview wrote to the database');
	echo "OK multipart preview rejected malformed, foreign and incompatible snapshots\n";

	$replacementTicket = $preview(true);
	$call('purge', $ref + $ack);
	$remaining = $original;
	unset($remaining[$target]);
	verify($snapshots() === $remaining, 'Target purge affected adjacent snapshot');
	uploadSnapshot($call, 'import', $export, ['ticket' => $replacementTicket] + $ack, true);
	$modified = $export;
	$modified['rows']['setting'][0]['value'] = 'RE_PRIVATE_FIXTURE_CHANGED';
	uploadSnapshot($call, 'import', $export, ['ticket' => $preview(false)], true);
	uploadSnapshot($call, 'import', $modified, ['ticket' => $preview(false)] + $ack, true);
	uploadSnapshot($call, 'import', $export, $ack, true);
	verify($snapshots() === $remaining && !$installed('ocn_slider', 'module', 'slider') &&
		!array_filter($state('ocn_slider', 'module', 'slider')), 'Unconfirmed or changed file was applied');
	echo "OK import rejected missing confirmation, changed file and stale or missing ticket\n";

	uploadSnapshot($call, 'import', $export, ['ticket' => $preview(false)] + $ack);
	$original = $snapshots();
	verify(isset($original[$target]) && array_diff_key($original, [$target => true]) === $remaining, 'Import lost adjacent snapshot');
	verify(json_decode($original[$target]['payload'], true, 32, JSON_THROW_ON_ERROR) === $export['rows'], 'Imported data differs from export');
	verify(!$installed('ocn_slider', 'module', 'slider') && !array_filter($state('ocn_slider', 'module', 'slider')), 'Import applied live data before restore');
	$items = array_column($call('list')['items'], null, 'target');
	$ref['revision'] = $items[$target]['revision'];
	echo "OK imported snapshot is ready for restore without changing live data\n";

	$call('purge', ['target' => $other, 'revision' => $items[$other]['revision']] + $ack);
	unset($original[$other]);
	verify($snapshots() === $original && !$installed('retention_fixture', 'module', 'sample'), 'Purge affected another snapshot or installed the fixture');
	$call('restore', $ref + $ack);
	unset($original[$target]);
	verify($installed('ocn_slider', 'module', 'slider') && $snapshots() === $original, 'Restore did not auto-install or consume only its snapshot');
	verify($before === $state('ocn_slider', 'module', 'slider'), 'Manager restored different slider data');
	$request('extension/module.install', $sample);
	verify(!array_filter($state('retention_fixture', 'module', 'sample')), 'Purged fixture data reappeared');
	// Ignore sample points left by a previous lifecycle test on this disposable installation.
	if (isset($points()[$other])) $call('discardUndo', $point($other, []) + $ack);
	// A package can already be installed, e.g. after a stopped restore. Apply settings in place.
	$payload = $db->real_escape_string(json_encode(['setting' => [[
		'store_id' => 0, 'code' => 'module_sample', 'key' => 'module_sample_value', 'value' => 'retained', 'serialized' => 0
	]]], JSON_THROW_ON_ERROR));
	$db->query("INSERT INTO {$p}ocn_retention SET target='$other',payload='$payload',created=NOW()");
	$db->query("INSERT INTO {$p}setting SET store_id=0,code='module_sample',`key`='module_sample_value',value='older',serialized=0");
	$list = array_column($call('list')['items'], null, 'target');
	verify($list[$other]['installed'] && $list[$other]['available'], 'Expected installed fixture');
	$oldId = (int)$db->insert_id;
	$source = $snapshots();
	$call('restore', ['target' => $other, 'revision' => $list[$other]['revision']] + $ack);
	$restored = $state('retention_fixture', 'module', 'sample')['settings'];
	verify(count($restored) === 1 && $restored[0]['value'] === 'retained' && !$snapshots(), 'In-place restore failed');
	echo "OK installed extension restored without reinstall\n";
	$sliderPoint = $point($target, array_map('count', $details));
	$sliderDiff = $compare($sliderPoint);
	foreach ($details as $group => $records) {
		verify($records && count($sliderDiff[$group]) === count($records) &&
			array_unique(array_column($sliderDiff[$group], 'change')) === ['add'], "Wrong slider additions in $group");
	}
	verify($before === $state('ocn_slider', 'module', 'slider') && !$snapshots(), 'Comparison changed slider or consumed a snapshot');
	echo "OK current comparison covers settings, instances, placements and Kit records without private values\n";
	$remove = [];
	foreach (['modules', 'layouts', 'history'] as $group) $remove[$group] = array_keys($sliderDiff[$group]);
	foreach (['layouts', 'history'] as $dependency) {
		$incomplete = $remove;
		unset($incomplete[$dependency]);
		$call('previewRevert', $revertSelection($sliderPoint, 'current', $incomplete), true);
	}
	$args = $previewRemoval($revertSelection($sliderPoint, 'current', $remove), array_map('count', $remove));
	verify($before === $state('ocn_slider', 'module', 'slider') && $point($target, []) === $sliderPoint, 'Preview modified slider data');
	$call('revert', $args + $ack);
	$remainingSlider = ['settings' => $before['settings'], 'modules' => [], 'layouts' => [], 'kit' => []];
	verify($remainingSlider === $state('ocn_slider', 'module', 'slider') && !$snapshots(), 'Selective removal changed unselected slider settings or left dependent rows');
	$revertPoint = $point($target, []);
	verify($revertPoint['id'] !== $sliderPoint['id'], 'Missing automatic point for slider revert');
	$call('rollback', $revertPoint + $ack);
	verify($before === $state('ocn_slider', 'module', 'slider') && $point($target, []) === $sliderPoint && !$snapshots(), 'Slider revert undo did not restore data and history');
	echo "OK selective revert against current, dependencies, preserved settings and full undo\n";
	$undo = $point($other, ['settings' => 1, 'modules' => 0, 'layouts' => 0, 'history' => 0]);
	$obsolete = $undo;
	$obsolete['revision'][0] = $undo['revision'][0] === '0' ? '1' : '0';
	foreach (['rollback', 'discardUndo'] as $action) {
		$call($action, $undo, true);
		$call($action, $obsolete + $ack, true);
	}
	$sampleSettings = static fn(): array => $state('retention_fixture', 'module', 'sample')['settings'];
	verify(!$snapshots() && $sampleSettings() === $restored && $point($other, []) === $undo, 'Refused undo changed data');
	$db->query("UPDATE {$p}setting SET value='later' WHERE code='module_sample'");
	$call('rollback', $undo + $ack, true);
	verify(!$snapshots() && $sampleSettings()[0]['value'] === 'later' && isset($points()[$other]), 'Rollback erased a later edit');
	$db->query("UPDATE {$p}setting SET value='retained' WHERE code='module_sample'");
	// A collision during the write must roll the entire undo back, including earlier deletes.
	verify($oldId > 0, 'Missing old id');
	$db->query("INSERT INTO {$p}setting SET setting_id=$oldId,store_id=0,code='module_sample',`key`='module_sample_unrelated',value='other',serialized=0");
	$withOther = $sampleSettings();
	$call('rollback', $undo + $ack, true);
	verify($sampleSettings() === $withOther && $point($other, []) === $undo && !$snapshots(), 'Failed undo left partial writes');
	$db->query("DELETE FROM {$p}setting WHERE setting_id=$oldId AND `key`='module_sample_unrelated'");
	$db->query("INSERT INTO {$p}setting SET store_id=0,code='module_sample',`key`='module_sample_unrelated',value='other',serialized=0");
	$call('rollback', $undo + $ack);
	verify(count($sampleSettings()) === 2 && in_array('other', array_column($sampleSettings(), 'value'), true), 'Unrelated setting lost');
	$db->query("DELETE FROM {$p}setting WHERE code='module_sample' AND `key`='module_sample_unrelated'");
	echo "OK atomic failed undo and unrelated key preserved\n";
	verify($sampleSettings()[0]['value'] === 'older' && $snapshots() === $source && !isset($points()[$other]), 'Full undo lost old value or source');
	verify($point($target, []) === $sliderPoint, 'Full undo changed another extension point');
	$call('rollback', $undo + $ack, true);
	$list = array_column($call('list')['items'], null, 'target');
	$call('restore', ['target' => $other, 'revision' => $list[$other]['revision']] + $ack);
	$call('discardUndo', $point($other, ['settings' => 1]) + $ack);
	verify($sampleSettings() === $restored && !$snapshots() && !isset($points()[$other]) && $point($target, []) === $sliderPoint, 'Discarding undo changed live or adjacent data');
	echo "OK full undo, confirmation, stale point, later edit conflict and targeted discard\n";
	$busy = uploadSnapshot($call, 'preview', $export)['preview'];
	verify($busy['ticket'] === '' && $busy['changes']['modules'][0]['change'] === 'conflict', 'Occupied module id accepted');
	$legacy = ['format' => 1, 'target' => $other, 'created' => $export['created'], 'rows' => ['setting' => [['store_id' => 0, 'code' => 'module_sample', 'key' => 'module_sample_value', 'value' => 'retained', 'serialized' => 0]]]];
	$legacy['rows']['setting'][] = array_replace($legacy['rows']['setting'][0], ['key' => 'module_sample_demo']);
	foreach (['store_id' => 2147483600, 'key' => 'config_secure'] as $field => $value) {
		$bad = $legacy;
		$bad['rows']['setting'][0][$field] = $value;
		uploadSnapshot($call, 'preview', $bad, [], true);
	}
	$view = uploadSnapshot($call, 'preview', $legacy)['preview'];
	verify(array_column($view['changes']['settings'], 'change') === ['same', 'add'], 'Incorrect legacy diff');
	$db->query("UPDATE {$p}setting SET value='latest' WHERE code='module_sample'");
	uploadSnapshot($call, 'import', $legacy, ['ticket' => $view['ticket']] + $ack, true);
	verify(!$snapshots(), 'Stale preview was accepted');
	foreach ([false, true] as $replace) {
		$view = uploadSnapshot($call, 'preview', $legacy)['preview'];
		verify($view['replace'] === $replace && $view['changes']['settings'][0]['change'] === 'update', 'Incorrect replacement preview');
		uploadSnapshot($call, 'import', $legacy, ['ticket' => $view['ticket']] + $ack);
		verify(json_decode($snapshots()[$other]['payload'], true) === $legacy['rows'], 'Incorrect replacement');
		$legacy['rows']['setting'][0]['value'] = 'changed';
	}
	verify($state('retention_fixture', 'module', 'sample')['settings'][0]['value'] === 'latest', 'Live setting changed');
	$list = array_column($call('list')['items'], null, 'target');
	$call('purge', ['target' => $other, 'revision' => $list[$other]['revision']] + $ack);
	echo "OK legacy diff, live changes, occupied IDs and replacement\n";
	echo "OK manager targeted purge and exact restore with automatic installation\n";

	$call('discardUndo', $sliderPoint + $ack);
	// Two instances, each with its own placement and real Kit records. SQL row order is not part of the API.
	$second = $slider();
	$db->query("INSERT INTO {$p}setting SET store_id=0, code='module_slider', `key`='module_slider_select_test', value='RE_PRIVATE_FIXTURE_SECOND', serialized=0");
	$db->query("INSERT INTO {$p}layout_module SET layout_id=$layout, code='ocn_slider.slider.$second', position='content_bottom', sort_order=39");
	$live = static fn(): array => $state('ocn_slider', 'module', 'slider');
	$expected = $live();
	$request('extension/module.uninstall', ['extension' => 'ocn_slider', 'code' => 'slider'], $keep);
	$reference = static function () use ($call, $target): array {
		$item = array_column($call('list')['items'], null, 'target')[$target] ?? null;
		verify(!empty($item['revision']), 'Missing partial snapshot');
		return ['target' => $target, 'revision' => $item['revision']];
	};
	$index = static function (array $rows, string $field, string $value): int {
		foreach ($rows as $i => $row) {
			if ((string)$row[$field] === $value) return $i;
		}
		throw new RuntimeException("Missing selective fixture $field");
	};
	$original = $snapshots();
	$ref = $reference();
	$details = $call('view', $ref)['details'];
	$pick = [
		'settings' => [$index($details['settings'], 'key', 'module_slider_select_test')],
		'modules' => [$index($details['modules'], 'module_id', (string)$second)],
		'history' => [$index($details['history'], 'scope', "slider:$second")]
	];
	$placement = ['layouts' => [$index($details['layouts'], 'code', "ocn_slider.slider.$second")]];
	$call('restore', $ref + $select($pick), true);
	foreach (['', '{', '{}', '[]', '{"settings":[]}', '{"foreign":[0]}', '{"modules":[-1]}', '{"settings":[0,0]}',
		'{"modules":["0"]}', '{"settings":[0],"history":[999999]}', $select($placement)['selection']] as $bad) {
		$call('restore', $ref + $ack + ['selection' => $bad], true);
	}
	verify($snapshots() === $original && !$installed('ocn_slider', 'module', 'slider') && !array_filter($live()), 'Invalid selection caused installation or writes');
	echo "OK invalid, empty, unconfirmed and orphan selections blocked before installation\n";

	$call('restore', $ref + $ack + $select($pick));
	verify($installed('ocn_slider', 'module', 'slider'), 'Partial restore failed to install slider');
	$partial = $live();
	foreach ($pick as $group => [$offset]) {
		$actual = $partial[$group === 'history' ? 'kit' : $group];
		verify(projectedRows($actual, $columns[$group], false) === projectedRows([$details[$group][$offset]], $columns[$group], true), "Wrong selective $group");
		array_splice($details[$group], $offset, 1);
	}
	verify(!$partial['layouts'] && $partial['settings'][0]['value'] === 'RE_PRIVATE_FIXTURE_SECOND', 'Premature placement or incorrect setting');
	$next = $reference();
	verify($next !== $ref && $call('view', $next)['details'] === $details, 'Incorrect remainder or unchanged revision');
	$call('restore', $ref + $ack + $select($placement), true);
	verify($live() === $partial && $reference() === $next, 'Stale selection changed data');
	$partialUndo = $point($target, ['settings' => 1, 'modules' => 1, 'history' => 1, 'layouts' => 0]);
	$db->query("INSERT INTO {$p}layout_module SET layout_id=$layout, code='ocn_slider.slider.$second', position='content_top', sort_order=77");
	$binding = (int)$db->insert_id;
	$linked = $live();
	$call('rollback', $partialUndo + $ack, true);
	verify($live() === $linked && $reference() === $next, 'Rollback orphaned a new layout link');
	$db->query("DELETE FROM {$p}layout_module WHERE layout_module_id=$binding");
	$call('rollback', $partialUndo + $ack);
	verify($installed('ocn_slider', 'module', 'slider') && !array_filter($live()) && $snapshots() === $original &&
		!isset($points()[$target]), 'Partial undo failed to restore original snapshot or kept restored rows');
	$call('restore', $reference() + $ack + $select($pick));
	$next = $reference();
	verify($live() === $partial && $call('view', $next)['details'] === $details, 'Partial restore after undo changed data');
	echo "OK partial undo after installation and protection of new layout links\n";
	// The remaining placement can reference an instance already restored into this store.
	$remainder = $call('export', $next + $ack);
	$preview = uploadSnapshot($call, 'preview', $remainder)['preview'];
	verify($preview['replace'] && !empty($preview['ticket']), 'Partial export rejected a live instance');
	uploadSnapshot($call, 'import', $remainder, ['ticket' => $preview['ticket']] + $ack);
	$next = $reference();
	verify($live() === $partial && $call('view', $next)['details'] === $details, 'Remainder round trip changed data');
	echo "OK export and import of remaining snapshot with live dependency\n";
	$call('restore', $next + $ack + $select($placement));
	$partial['layouts'] = array_values(array_filter($expected['layouts'], static fn($row) => $row['code'] === "ocn_slider.slider.$second"));
	verify($live() === $partial, 'Restoring a single placement changed unrelated records');
	array_splice($details['layouts'], $placement['layouts'][0], 1);
	$last = $reference();
	verify($last !== $next && $call('view', $last)['details'] === $details, 'Placement left incorrect remainder');
	$layoutPoint = $point($target, ['layouts' => 1, 'modules' => 0]);
	$lastSnapshot = $snapshots();
	$call('restore', $last + $ack + $select(array_map('array_keys', $details)));
	verify(!$snapshots() && $live() === $expected, 'Final selection failed to consume snapshot or restore original data');
	$call('rollback', $layoutPoint + $ack, true);
	$call('rollback', $point($target, array_map('count', $details)) + $ack);
	verify($live() === $partial && $snapshots() === $lastSnapshot, 'Latest undo reversed earlier steps or lost the remainder');
	$call('restore', $reference() + $ack);
	verify(!$snapshots() && $live() === $expected, 'Full restoration after last-step undo changed original data');
	echo "OK latest undo preserves earlier points and restored data\n";
	echo "OK selective settings, instances, layouts, Kit history, stale revision and exact remainder\n";

	// Build a four-step history from a single fixture, independent of the slider's history.
	$policy = static fn(): array => $call('list')['policy'];
	$initial = $policy();
	verify(!empty($initial['can_modify']) && !empty($initial['revision']), 'Missing policy fields');
	$configure = static function (int $limit, int $days) use ($policy, $call, $ack): void {
		$call('policy', ['limit' => $limit, 'days' => $days, 'revision' => $policy()['revision']] + $ack);
		$current = $policy();
		verify((int)$current['limit'] === $limit && (int)$current['days'] === $days, 'Policy not applied');
	};
	$history = static fn(): array => array_column($points()[$other] ?? [], 'id');
	$change = ['limit' => 6, 'days' => 21, 'revision' => $initial['revision']];
	$call('policy', $change, true);
	foreach ([['limit' => 0], ['limit' => 51], ['days' => 0], ['days' => 366]] as $bad) {
		$call('policy', $bad + $change + $ack, true);
	}
	verify($policy() === $initial, 'Invalid policy modified limits');
	$configure(6, 21);
	$call('policy', $change + $ack, true);
	try {
		$entries = [];
		foreach (range(1, 4) as $n) {
			$entries[] = ['store_id' => 0, 'code' => 'module_sample', 'key' => "module_sample_step_$n", 'value' => "step$n", 'serialized' => 0];
		}
		$payload = $db->real_escape_string(json_encode(['setting' => $entries], JSON_THROW_ON_ERROR));
		$db->query("INSERT INTO {$p}ocn_retention SET target='$other',payload='$payload',created=NOW()");
		$step = static function () use ($call, $other, $select, $ack): void {
			$item = array_column($call('list')['items'], null, 'target')[$other];
			$call('restore', ['target' => $other, 'revision' => $item['revision']] + $select(['settings' => [0]]) + $ack);
		};
		$step();
		$first = $history();
		$afterFirst = [$sampleSettings(), $snapshots()];
		$step();
		$stalePoint = $point($other, []);
		$step();
		$step();
		$four = $history();
		verify(count($four) === 4 && $four[3] === $first[0] && !$snapshots(), 'Missing four-step history');
		$call('rollback', $stalePoint + $ack, true);
		$older = $point($other, ['settings' => 1], 2);
		$newest = $point($other, []);
		$otherId = $point($target, [])['id'];
		$compareState = static fn(): array => [$snapshots(), $sampleSettings(), $live(), $points(),
			$rows("SELECT id, target, created, counts, SHA2(payload,256) AS digest FROM {$p}ocn_retention_undo ORDER BY id")];
		$prior = $compareState();
		$call('compare', $stalePoint + ['against' => 'current'], true);
		$call('compare', $older + ['against' => $older['id']], true);
		$call('compare', $older + ['against' => ''], true);
		$call('compare', $older + ['against' => $otherId], true);
		$call('compare', ['id' => $otherId] + $older + ['against' => 'current'], true);
		$forward = $compare($older, $newest['id'])['settings'];
		$reverse = $compare($newest, $older['id'])['settings'];
		verify(array_column($forward, 'change') === ['add', 'add'] && array_column($reverse, 'change') === ['remove', 'remove'],
			'Incorrect point comparison direction or boundaries');
		foreach (['module_sample_step_2', 'module_sample_step_3'] as $key) {
			foreach ([$forward, $reverse] as $diff) {
				verify(count(array_filter($diff, static fn($entry) => str_contains($entry['label'], $key))) === 1, "Missing changed key $key");
			}
		}
		verify($compareState() === $prior, 'Successful or rejected comparison mutated storage');
		// Step 4 exists only in the shop. Step 3 differs between the points but is not selected.
		$step2 = str_contains($forward[0]['label'], 'module_sample_step_2') ? 0 : 1;
		$prepare = static fn(): array => $previewRemoval($revertSelection($older, $newest['id'], ['settings' => [$step2]]), ['settings' => 1]);
		$call('revert', $prepare(), true);
		$swapped = $select(['settings' => [1 - $step2], 'modules' => [], 'layouts' => [], 'history' => []]);
		$call('revert', $swapped + $prepare() + $ack, true);
		$args = $prepare();
		verify($compareState() === $prior, 'Unconfirmed or altered revert changed data');
		$db->query("UPDATE {$p}setting SET value='RE_PRIVATE_FIXTURE_LATER' WHERE code='module_sample' AND `key`='module_sample_step_2'");
		$later = $compareState();
		$call('revert', $args + $ack, true);
		verify($compareState() === $later, 'Stale preview lost subsequent edit');
		$db->query("UPDATE {$p}setting SET value='step2' WHERE code='module_sample' AND `key`='module_sample_step_2'");
		$kept = array_values(array_filter($sampleSettings(), static fn($row) => $row['key'] !== 'module_sample_step_2'));
		$call('revert', $prepare() + $ack);
		verify($sampleSettings() === $kept && !$snapshots() && array_slice($history(), 1) === $four, 'Point revert changed unrelated settings or history');
		$call('rollback', $point($other, []) + $ack);
		verify($compareState() === $prior, 'Undo of point revert lost data or changed other points');
		echo "OK two-point selective revert, confirmation, selection integrity, live conflict and undo\n";
		$db->query("UPDATE {$p}setting SET value='RE_PRIVATE_FIXTURE_EDIT' WHERE code='module_sample' AND `key`='module_sample_step_3'");
		$prior = $compareState();
		$changed = $compare($newest)['settings'];
		$updates = array_values(array_filter($changed, static fn($entry) => $entry['change'] === 'update'));
		verify(count($changed) === 2 && count($updates) === 1 && str_contains($updates[0]['label'], 'module_sample_step_3'), 'Expected current edit and addition');
		$value = array_column($updates[0]['fields'], null, 'name')['value'] ?? [];
		verify(($value['before'] ?? '') === '•••' && ($value['after'] ?? '') === '•••', 'Sensitive change was not masked');
		verify($compare($older, $newest['id'])['settings'] === $forward && $compareState() === $prior, 'Live edit changed historical comparison or comparison mutated data');
		echo "OK bidirectional point comparison, stale revision, foreign IDs, current edits, redaction and read-only storage\n";
		$call('rollback', ['id' => $four[0]] + $older + $ack, true);
		$db->query("UPDATE {$p}setting SET value='edited' WHERE code='module_sample' AND `key`='module_sample_step_3'");
		$edited = $sampleSettings();
		$call('rollback', $older + $ack, true);
		verify($sampleSettings() === $edited && !$snapshots() && $history() === $four, 'Mid-chain conflict partially applied');
		$db->query("UPDATE {$p}setting SET value='step3' WHERE code='module_sample' AND `key`='module_sample_step_3'");
		$call('rollback', $older + $ack);
		verify([$sampleSettings(), $snapshots()] === $afterFirst && $history() === $first, 'Wrong boundary for rollback to older point');
		echo "OK older point, stale chain and atomic mid-chain conflict\n";
		$configure(3, 21);
		$step();
		$step();
		$step();
		$three = $history();
		verify(count($three) === 3 && !in_array($first[0], $three, true), 'Restore failed to trim oldest point');
		$end = $sampleSettings();
		$neighbour = $point($target, [])['id'];
		$call('discardUndo', $point($other, [], 1) + $ack);
		verify($history() === array_slice($three, 0, 1) && $sampleSettings() === $end, 'Discard did not remove selected and older only');
		$configure(1, 21);
		verify($history() === [$three[0]] && count($points()[$target]) === 1 && $point($target, [])['id'] === $neighbour, 'Limit is not per extension');
		$db->query("UPDATE {$p}ocn_retention_undo SET created=DATE_SUB(NOW(), INTERVAL 3 DAY) WHERE target='$other'");
		$configure(1, 2);
		verify(!$history() && $point($target, [])['id'] === $neighbour, 'Wrong age cleanup');
		verify($sampleSettings() === $end && !$snapshots() && $live() === $expected, 'Cleanup altered data');
		echo "OK retention bounds, per-extension limit, expiration and targeted discard\n";
		$configure(5, 30);
		// Full restores from different imports do not share a pending snapshot.
		$baseline = $sampleSettings();
		foreach (['one', 'two'] as $value) {
			$source = json_encode(['setting' => [array_replace($entries[0], ['value' => $value])]], JSON_THROW_ON_ERROR);
			$db->query("INSERT INTO {$p}ocn_retention SET target='$other',payload='" . $db->real_escape_string($source) . "',created=NOW()");
			$step();
		}
		verify(count($history()) === 2, 'Independent full restore points missing');
		$call('rollback', $point($other, []) + $ack);
		$call('rollback', $point($other, []) + $ack);
		verify(!$history() && $sampleSettings() === $baseline, 'Earlier point invalidated by restored snapshot');
		$item = array_column($call('list')['items'], null, 'target')[$other];
		$call('purge', ['target' => $other, 'revision' => $item['revision']] + $ack);
		echo "OK independent full restore history and stale policy\n";
		// A point must also reflect untouched settings, with numeric public fields visible.
		$db->query("INSERT INTO {$p}setting SET store_id=0,code='module_sample',`key`='module_sample_width',value='640',serialized=0");
		$db->query("INSERT INTO {$p}ocn_retention SET target='$other',payload='" . $db->real_escape_string($source) . "',created=NOW()");
		$step();
		$ref = $point($other, []);
		$db->query("UPDATE {$p}setting SET value='900' WHERE code='module_sample' AND `key`='module_sample_width'");
		$diff = $compare($ref)['settings'];
		$width = array_values(array_filter($diff, static fn($row) => str_contains($row['label'], 'module_sample_width')));
		verify(count($width) === 1 && $width[0]['change'] === 'update' && $width[0]['fields'] === [
			['name' => 'value', 'before' => '640', 'after' => '900']
		], 'Missing change to an untouched numeric setting');
		foreach (['update', 'add'] as $action) {
			if ($action === 'add') {
				$db->query("DELETE FROM {$p}setting WHERE code='module_sample' AND `key`='module_sample_width'");
			}
			$prior = $sampleSettings();
			$diff = $compare($ref)['settings'];
			$args = $revertSelection($ref, 'current', ['settings' => [$index($diff, 'label', $width[0]['label'])]]);
			$preview = $call('previewRevert', $args)['preview'];
			$change = $preview['changes']['settings'][0];
			verify($change['change'] === $action && in_array('640', array_column($change['fields'], 'after'), true), 'Wrong direction of live preview');
			$call('revert', ['ticket' => $preview['ticket']] + $args + $ack);
			verify(in_array('640', array_column($sampleSettings(), 'value'), true), 'Did not restore original width');
			$call('rollback', $point($other, []) + $ack);
			verify($sampleSettings() === $prior, 'Could not undo a selective update or insertion');
		}
		echo "OK selective update, insertion and undo of a manually edited setting\n";
		$call('rollback', $ref + $ack);
		$item = array_column($call('list')['items'], null, 'target')[$other];
		$call('purge', ['target' => $other, 'revision' => $item['revision']] + $ack);
		echo "OK numeric field comparison for unrelated live edits\n";
	} finally {
		$configure((int)$initial['limit'], (int)$initial['days']);
	}
};

$insert = $db->prepare("INSERT INTO {$p}session (session_id,data,expire) VALUES (?,?,UTC_TIMESTAMP()+INTERVAL 10 MINUTE)");
$insert->bind_param('ss', $sid, $session);
$insert->execute();
try {
	$cycle('ocn_slider', 'module', 'slider');
	$cycle('opencart', 'module', 'banner');
	$cycle('opencart', 'shipping', 'flat');
	$cycle('opencart', 'payment', 'cod');
	$cycle('ocn_seo', 'other', 'seo');
	$cycle('ocn_menu_builder', 'module', 'menu_builder');
	$cycle('ocn_quick_order', 'module', 'quick_order');

	// A third-party module without Kit, outside the built-in opencart namespace.
	$fixture = DIR_EXTENSION . 'retention_fixture';
	verify(!file_exists($fixture), 'Fixture directory occupied');
	$dir = $fixture . '/admin/controller/module';
	verify(mkdir($dir, 0755, true), 'Cannot create test module');
	$file = $dir . '/sample.php';
	try {
		file_put_contents($file, <<<'PHP'
<?php
namespace Opencart\Admin\Controller\Extension\RetentionFixture\Module;
class Sample extends \Opencart\System\Engine\Controller {
	public function install(): void {}
	public function uninstall(): void {}
}
PHP);
		$cycle('retention_fixture', 'module', 'sample');
		$manager();
		$request('extension/module.uninstall', ['extension' => 'retention_fixture', 'code' => 'sample'], $discard);
	} finally {
		if (is_file($file)) unlink($file);
		rmdir($dir);
		rmdir($fixture . '/admin/controller');
		rmdir($fixture . '/admin');
		rmdir($fixture);
	}
} finally {
	$db->query("DELETE FROM {$p}session WHERE session_id='$sid'");
	$restore = $db->prepare("UPDATE {$p}user SET ip=? WHERE user_id=? AND ip='127.0.0.1'");
	$restore->bind_param('si', $admin['ip'], $user);
	$restore->execute();
	verify(!$rows("SELECT 1 FROM {$p}session WHERE session_id='$sid'"), 'Fixture session still active');
	echo "OK fixture session removed\n";
}
