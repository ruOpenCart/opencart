<?php
/**
 * Checks of the kit's libraries that need no OpenCart: php ocn/kit/tests/run.php
 */
use Opencart\System\Library\Extension\OcnKit\Kit\Package;
use Opencart\System\Library\Extension\OcnKit\Kit\Release;
use Opencart\System\Library\Extension\OcnKit\Kit\Version;

const VERSION = '4.1.0.4';
require __DIR__ . '/../src/system/library/kit/package.php';
require __DIR__ . '/../src/system/library/kit/release.php';

$failed = 0;

function same(mixed $expected, mixed $actual, string $label): void {
	global $failed;

	if ($expected !== $actual) {
		$failed++;
		fwrite(STDERR, 'FAIL ' . $label . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true) . PHP_EOL);
	}
}

// SemVer precedence, https://semver.org/#spec-item-11
$order = ['1.0.0-alpha', '1.0.0-alpha.1', '1.0.0-alpha.beta', '1.0.0-beta', '1.0.0-beta.2', '1.0.0-beta.11', '1.0.0-rc.1', '1.0.0', '1.0.1', '1.1.0', '2.0.0'];

for ($i = 0; $i < count($order) - 1; $i++) {
	same(-1, Version::compare($order[$i], $order[$i + 1]), $order[$i] . ' < ' . $order[$i + 1]);
	same(1, Version::compare($order[$i + 1], $order[$i]), $order[$i + 1] . ' > ' . $order[$i]);
}

same(0, Version::compare('1.0.0+build.1', '1.0.0+build.2'), 'build metadata ignored');
same(false, Version::valid('4.1.6.0'), 'four components are not SemVer');
same(false, Version::valid('01.0.0'), 'leading zero');
same(true, Version::valid('1.0.0-beta.1'), 'beta');
same(true, Version::prerelease('1.0.0-beta.1'), 'beta is a pre-release');
same(false, Version::prerelease('1.0.0'), 'stable');

// Numeric comparison for OpenCart and PHP
same(0, Version::compareNumbers('8.1', '8.1.0'), '8.1 = 8.1.0');
same(1, Version::compareNumbers('8.3.6-1ubuntu', '8.1'), 'PHP with a distribution suffix');
same(-1, Version::compareNumbers('4.1.0.3', '4.1.0.4'), '4.1.0.3 < 4.1.0.4');
same(1, Version::compareNumbers('4.1.0.10', '4.1.0.4'), 'numeric, not string comparison');

// Compatibility
$package = Package::fromManifest(['code' => 'ocn_test', 'version' => '1.0.0', 'compatibility' => ['opencart_min' => '4.1.0.4', 'opencart_tested' => ['4.1.0.4'], 'php_min' => '8.1']]);
same('ok', $package->check('4.1.0.4', '8.1.2')['status'], 'tested');
same('untested', $package->check('4.1.0.5', '8.3.0')['status'], 'newer core is untested, not compatible');
same('untested', $package->check('4.2.0.0', '8.3.0')['opencart']['status'], 'future branch is untested');
same('below', $package->check('4.1.0.3', '8.3.0')['status'], 'core below minimum');
same('below', $package->check('4.1.0.4', '8.0.30')['php']['status'], 'PHP below minimum');
same('unknown', Package::fromManifest(['code' => 'ocn_test', 'version' => '1.0.0'])->check('4.1.0.4', '8.1.0')['status'], 'no block');
same('', Package::fromManifest(['code' => 'ocn_test', 'version' => '4.1.6.0'])->version(), 'old number is not a product version');

// Release selection
$release = new Release('ruOpenCart/ocn-test', 'ocn_test.ocmod.zip');
$list = $release->select([
	['draft' => false, 'tag_name' => 'v4.1.6.0', 'prerelease' => true, 'assets' => []],
	['draft' => true, 'tag_name' => 'v1.1.0', 'prerelease' => false, 'assets' => []],
	['draft' => false, 'tag_name' => 'v1.0.0-beta.2', 'prerelease' => false, 'assets' => [['name' => 'ocn_test.ocmod.zip', 'state' => 'uploaded', 'digest' => 'sha256:' . str_repeat('a', 64)]]],
	['draft' => false, 'tag_name' => 'v1.0.0', 'prerelease' => false, 'assets' => [['name' => 'other.zip', 'state' => 'uploaded', 'digest' => 'sha256:' . str_repeat('b', 64)]]],
	['draft' => false, 'tag_name' => 'v1.0.0-beta.10', 'prerelease' => true, 'assets' => []]
]);
same(['1.0.0', '1.0.0-beta.10', '1.0.0-beta.2'], array_map('strval', array_keys($list)), 'SemVer tags only, newest first, drafts skipped');
same(true, $list['1.0.0-beta.2']['beta'], 'pre-release number is a beta even if the page says otherwise');
same(str_repeat('a', 64), $list['1.0.0-beta.2']['digest'], 'digest of the named asset');
same('', $list['1.0.0']['digest'], 'other assets are ignored');
same('missing', Release::reason($list['1.0.0'], '1.0.0-beta.2', false, true, true), 'no digest');
same('', Release::reason($list['1.0.0-beta.2'], '1.0.0-beta.1', false, true, true), 'update allowed');
same('current', Release::reason($list['1.0.0-beta.2'], '1.0.0-beta.2', false, true, true), 'installed');
same('legacy', Release::reason($list['1.0.0-beta.2'], '4.1.6.0', false, true, true), 'old scheme is never compared');

fwrite($failed ? STDERR : STDOUT, ($failed ? $failed . ' failed' : 'All checks passed') . PHP_EOL);
exit($failed ? 1 : 0);
