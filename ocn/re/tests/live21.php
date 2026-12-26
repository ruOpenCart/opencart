<?php
declare(strict_types=1);
// No mock transport or target ZIP mounts. Run through live21.py on disposable RE1 only.
const OCN_TEST_LIBRARY = true;
require __DIR__ . '/stable-upgrade.php';
const UPDATER_SHA = '7bcfce032a1773f5c346e01d7c7cf6c3fe26b177d5f776bc006c1461b2eb734d';
const BASELINE = '/tmp/re21-before.json';

function fingerprints(mysqli $db): array {
    $result = ['core' => hash_file('sha256', 'system/startup.php')];
    foreach (['setting', 'module', 'layout_module', 'event', 'extension', 'user_group'] as $table) {
        $result[$table] = hash('sha256', serialize($db->query("SELECT * FROM oc_$table ORDER BY 1")->fetch_all()));
    }
    return $result;
}

function executeLive(mysqli $db, string $code, string $operation): void {
    $last = (int)$db->query('SELECT MAX(id) FROM oc_ocn_update_log')->fetch_row()[0];
    perform($code, $operation);
    $rows = $db->query("SELECT issue FROM oc_ocn_update_log WHERE id>$last AND operation='$operation' AND code='$code'")->fetch_all();
    if ($rows === [['rate_limit']]) {
        fwrite(STDERR, "GitHub rate limit at $operation $code. Resume only after quota reset.\n");
        exit(75);
    }
    check($rows === [['']], "$operation $code: " . ($rows[0][0] ?? 'not logged'));
}

function refreshLive(mysqli $db, array $expected): void {
    $since = $db->query('SELECT UTC_TIMESTAMP()')->fetch_row()[0];
    request(UPDATER . '.refresh', [], '', 303);
    $rows = $db->query("SELECT code,report FROM oc_ocn_releases WHERE checked >= '$since'")->fetch_all(MYSQLI_ASSOC);
    $reports = array_column($rows, 'report', 'code');
    foreach ($expected as $code => $digest) {
        $repo = str_replace('_', '-', $code);
        $report = json_decode($reports[$code] ?? '{}', true, 16, JSON_THROW_ON_ERROR);
        check(($report['version'] ?? '') === '1.0.1'
            && ($report['asset'] ?? '') === "https://github.com/ruOpenCart/$repo/releases/download/v1.0.1/$code.ocmod.zip"
            && ($report['sha256'] ?? '') === $digest, "Unexpected live catalog entry for $code");
    }
    echo "PASS live catalog: 21 versions, public URLs and SHA-256\n";
}

try {
    $stage = $argv[1] ?? '';
    check(in_array($stage, ['setup', 'before', 'update', 'restore'], true), 'Stage');
    check(!ini_get('auto_prepend_file') && !is_file('/input/transport.php'), 'Mock transport present');
    $password = getenv('RE_INSPECT');
    check(is_string($password) && strlen($password) >= 12, 'Disposable login');
    if ($stage === 'setup') {
        check(hash_file('sha256', '/input/ocn_updater.ocmod.zip') === UPDATER_SHA, 'Unexpected Updater');
        setup();
        foreach (['config.php', 'admin/config.php'] as $file) {
            $config = str_replace('http://localhost/', 'http://127.0.0.1:4386/', file_get_contents($file));
            check((bool)file_put_contents($file, $config), 'Config');
        }
    }
    require 'admin/config.php';
    check(HTTP_SERVER === 'http://127.0.0.1:4386/admin/' && DB_HOSTNAME === 'db', 'Isolated shop only');
    $db = new mysqli(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE);
    if ($stage === 'setup') {
        $stmt = $db->prepare("UPDATE oc_user SET password=? WHERE username='admin'");
        $stmt->execute([password_hash($password, PASSWORD_DEFAULT)]);
        check($stmt->affected_rows === 1, 'Fixture login');
        exit;
    }
    $expected = json_decode(file_get_contents('/input/expected.json'), true, 4, JSON_THROW_ON_ERROR);
    check(count($expected) === 21, '21 targets required');
    foreach ($expected as $code => $digest) {
        check((bool)preg_match('/^ocn_[a-z0-9_]+$/D', $code) && (bool)preg_match('/^[a-f0-9]{64}$/D', $digest), 'Input');
    }
    $curl = curl_init();
    $token = null;
    check(preg_match('/login_token=([A-Za-z0-9]+)/', request('common/login'), $match) === 1, 'Login');
    $reply = api('common/login.login', ['login_token' => $match[1]], http_build_query(['username' => 'admin', 'password' => $password]));
    $token = params($reply['redirect'] ?? '')['user_token'] ?? '';
    check($token !== '', 'Login failed');
    if ($stage === 'before') {
        request('common/dashboard', [], null, 302);
        request('common/dashboard');
        installPackage('updater', 'other');
    }
    require_once DIR_EXTENSION . 'ocn_updater/system/library/components.php';
    if ($stage === 'before') {
        verifyPackage($db, 'ocn_updater', '1.0.0', UPDATER_SHA);
        smoke();
        refreshLive($db, $expected);
        $state = ['data' => fingerprints($db)];
        foreach ($expected as $code => $_) {
            $state['zip'][$code] = hash_file('sha256', \OcnUpdater\Tree::archive($code));
            verifyPackage($db, $code, '1.0.0', $state['zip'][$code]);
        }
        check((bool)file_put_contents(BASELINE, json_encode($state, JSON_THROW_ON_ERROR)), 'Baseline');
        echo "PASS original RE1 and stable Updater\n";
        exit;
    }
    $state = json_decode(file_get_contents(BASELINE), true, 8, JSON_THROW_ON_ERROR);
    $restore = $stage === 'restore';
    foreach ($restore ? array_reverse($expected, true) : $expected as $code => $digest) {
        $done = array_column($db->query("SELECT operation FROM oc_ocn_update_log WHERE issue='' AND code='$code'
            AND operation IN ('preview','update','restore') ORDER BY id")->fetch_all(), 0);
        if (!$restore) {
            if (!$done) executeLive($db, $code, 'preview');
            if (!in_array('update', $done, true)) executeLive($db, $code, 'update');
            verifyPackage($db, $code, '1.0.1', $digest);
            $old = $db->query("SELECT previous FROM oc_ocn_snapshots WHERE code='$code' AND slot='last'")->fetch_row();
            check(($old[0] ?? '') === '1.0.0', "$code rollback point");
        } else {
            executeLive($db, $code, 'restore');
            verifyPackage($db, $code, '1.0.0', $state['zip'][$code]);
            check(!$db->query("SELECT slot FROM oc_ocn_snapshots WHERE code='$code'")->num_rows, "$code stale rollback point");
        }
        $actions = array_column($db->query("SELECT operation FROM oc_ocn_update_log WHERE issue='' AND code='$code'
            AND operation IN ('preview','update','restore') ORDER BY id")->fetch_all(), 0);
        check($actions === ($restore ? ['preview','update','restore'] : ['preview','update']), "$code activity");
    }
    smoke();
    checkEvents($db);
    $diff = array_diff_assoc(fingerprints($db), $state['data']);
    check(!$diff, 'Changed shop state: ' . implode(', ', array_keys($diff)));
    check(!$db->query("SELECT code FROM oc_ocn_snapshots WHERE slot='pending'")->num_rows, 'Interrupted operation');
    echo "PASS $stage, 21 ZIPs and trees, journal, settings, events, modules, layouts, permissions, editors and storefront\n";
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e) . ' line ' . $e->getLine() . ' ' . ($e instanceof RuntimeException ? $e->getMessage() : '') . PHP_EOL);
    exit(1);
}
