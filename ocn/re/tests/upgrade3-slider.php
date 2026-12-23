<?php
declare(strict_types=1);

// Only run through docker exec -i in the dedicated disposable RE1 → RE2 fixture.
if (PHP_SAPI !== 'cli' || getenv('RE_UPGRADE_TEST') !== '1') exit(2);
require 'config.php';
if (HTTP_SERVER !== 'http://localhost:4394/' || DB_PREFIX !== 'oc_') exit(2);
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, (int)DB_PORT);
$db->set_charset('utf8mb4');
$rows = static fn(string $sql): array => $db->query($sql)->fetch_all(MYSQLI_ASSOC);
$check = static function (bool $ok, string $message): void {
	if (!$ok) throw new RuntimeException($message);
};
$snapshot = static fn(): array => [
	'settings' => $rows("SELECT code,store_id,`key`,value,serialized FROM oc_setting WHERE code='module_slider' ORDER BY store_id,`key`"),
	'instances' => $rows("SELECT * FROM oc_module WHERE code='ocn_slider.slider' ORDER BY module_id"),
	'layouts' => $rows("SELECT layout_id,code,position,sort_order FROM oc_layout_module WHERE code LIKE 'ocn_slider.slider.%' ORDER BY layout_id,code,position,sort_order"),
	'history' => $rows("SELECT * FROM oc_ocn_settings_history WHERE package='ocn_slider' ORDER BY record_id")
];
$ref = '/tmp/re3-state.json';
$op = getenv('UPGRADE_STEP');
$current = $rows("SELECT version,extension_install_id FROM oc_extension_install WHERE code='ocn_slider'")[0];
$installed = (bool)$rows("SELECT 1 FROM oc_extension WHERE extension='ocn_slider' AND type='module' AND code='slider'");
if ($op === 'seed') {
	$check($installed && $current['version'] === '1.0.0' && !file_exists($ref), 'Wrong starting version or repeated test');
	$id = (int)$rows("SELECT module_id FROM oc_module WHERE code='ocn_slider.slider' AND name='RE slider updated'")[0]['module_id'];
	$check($id > 0, 'Missing slider');
	$db->query("INSERT INTO oc_setting SET code='module_slider', `key`='module_slider_fixture', value='RE3', store_id=0, serialized=0");
	$db->query("INSERT INTO oc_layout_module SET layout_id=1, code='ocn_slider.slider.$id', position='content_top', sort_order=37");
	$before = $snapshot();
	$check(count(array_unique(array_column($before['history'], 'category'))) >= 2, 'Expected both backup and history');
	$check((bool)file_put_contents($ref, json_encode($before, JSON_THROW_ON_ERROR)), 'Cannot save fixture');
	echo 'Baseline ', json_encode(array_map('count', $before)), PHP_EOL;
	exit;
}
$pending = $rows("SELECT 1 FROM oc_ocn_retention WHERE target='ocn_slider/module/slider'");
if ($op === 'upgrade') {
	$check($current['version'] === '1.0.0' && !$installed && count($pending) === 1 && !array_filter($snapshot()), 'Invalid retained state');
	$zip = new ZipArchive();
	$old = new ZipArchive();
	$src = '/tmp/re3-slider.zip';
	$check(hash_file('sha256', $src) === '0db5da5118ad10f5f2138e1775ff0b8468f64260ae7041c131107a769af7dcb5', 'Unexpected slider archive');
	$dest = DIR_STORAGE . 'marketplace/ocn_slider.ocmod.zip';
	$check($zip->open($src) === true && $old->open($dest) === true, 'Missing test packages');
	$meta = json_decode($zip->getFromName('install.json'), true, flags: JSON_THROW_ON_ERROR);
	$check($meta['code'] === 'ocn_slider' && $meta['version'] === '1.0.1-beta.2', 'Unexpected test target');
	for ($i = 0; $i < $old->numFiles; $i++) {
		$check($zip->locateName($old->getNameIndex($i)) !== false, 'Fixture does not handle removed paths');
	}
	$insert = $db->prepare('INSERT INTO oc_extension_path SET extension_install_id=?, path=?');
	for ($i = 0; $i < $zip->numFiles; $i++) {
		$file = $zip->getNameIndex($i);
		$check(preg_match('~^[a-zA-Z0-9_./-]+$~D', $file) && !str_contains($file, '..') && !str_starts_with($file, '/'), 'Unsafe ZIP entry');
		if ($old->locateName($file) === false) {
			$path = 'ocn_slider/' . $file;
			$insert->bind_param('is', $current['extension_install_id'], $path);
			$insert->execute();
		}
	}
	$old->close();
	$check($zip->extractTo(DIR_EXTENSION . 'ocn_slider') && copy($src, $dest), 'Cannot install test files');
	$db->query("UPDATE oc_extension_install SET version='1.0.1-beta.2' WHERE code='ocn_slider'");
	echo "OK snapshot kept with no active data, replaced package files and registry\n";
	exit;
}
$check($op === 'verify' && $installed && !$pending && $current['version'] === '1.0.1-beta.2', 'Unexpected restore status');
$check(json_decode(file_get_contents($ref), true, flags: JSON_THROW_ON_ERROR) === $snapshot(), 'Restored state mismatch');
echo "OK restored settings, slider instances, layouts, Kit history and backups after package change\n";
