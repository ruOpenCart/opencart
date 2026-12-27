<?php
declare(strict_types=1);
// Runs only from upgrade10.py in the isolated disposable shop.
if (PHP_SAPI !== 'cli' || __DIR__ !== '/input' || getcwd() !== '/var/www/html' || getenv('STABLE_TEST') !== '1') exit(2);
const OCN_TEST_LIBRARY = true;
require '/input/library.php';

function bridge(string $action): void {
    $page = dom(request(UPDATER));
    $form = '//section[@aria-labelledby="updater-actions"]//form[contains(@action,"updater.' . $action . '")]';
    $revision = $page->evaluate('string(' . $form . '//input[@name="revision"]/@value)');
    check(strlen($revision) === 64 && $page->query($form . '//input[@name="confirm" and not(@disabled)]')->length === 1, "Missing $action");
    request(UPDATER . '.' . $action, [], http_build_query(['revision'=>$revision,'confirm'=>'1']), 303);
    $page = dom(request(UPDATER));
    check($page->query('//*[@id="content"]//*[@role="alert" and contains(@class,"alert-success")]')->length > 0, "$action failed");
}

function state(mysqli $db): array {
    $state = [];
    foreach (['product','product_description','product_to_category','order','order_product','order_total',
              'order_history','module','layout_module','setting','extension_install','extension_path','extension','event','modification'] as $table) {
        $rows = $db->query("SELECT * FROM oc_$table")->fetch_all();
        $serialized = array_map('serialize', $rows);
        sort($serialized, SORT_STRING);
        $state[$table] = hash('sha256', serialize($serialized));
    }
    check($db->query("SELECT value FROM oc_setting WHERE `key`='config_maintenance'")->fetch_row()[0] === '0', 'Maintenance');
    check($db->query("SELECT value FROM oc_setting WHERE `key`='config_owner'")->fetch_row()[0] === 'QA RE10', 'Store owner');
    return $state;
}

function compare(array $before, array $after, string $stage, bool $complete = false): void {
    $diff = array_keys(array_diff_assoc($before, $after) + array_diff_assoc($after, $before));
    if (!$complete) $diff = array_diff($diff, ['setting','extension_install','extension_path','extension','event','modification']);
    check(!$diff, $stage . ' unexpected changes ' . implode(', ', array_slice($diff, 0, 6)));
    echo "PASS $stage\n";
}

function filesOnDisk(): array {
    $files = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator('.', FilesystemIterator::SKIP_DOTS)) as $f) {
        $name = substr($f->getPathname(), 2);
        if (str_starts_with($name,'system/storage/') && !str_starts_with($name,'system/storage/marketplace/')) continue;
        $files[$name] = hash_file('sha256', $f->getPathname());
    }
    echo count($files), " shop files\n";
    return $files;
}

function targets(): void {
    $zip = new ZipArchive();
    check($zip->open('/input/re2.zip') === true, 'RE2 ZIP');
    $patch = require 'extension/ocn_updater/system/library/patch.php';
    foreach ($patch as $path=>$change) {
        check(hash_file('sha256',$path) === $change['to'], "Target $path");
        // The upgraded shop retains the old package set. Only Admin belongs to the bridge.
        if ($path !== 'system/ocn-integrity.json') {
            check(hash('sha256',$zip->getFromName('upload/' . $path)) === $change['to'], "Archive $path");
        }
    }
    $zip->close();
    echo count($patch), " target hashes OK\n";
}

function catalog(string $version): void {
    file_put_contents('/tmp/target', $version);
    request(UPDATER . '.refresh', [], '', 303);
}

function seedOrder(mysqli $db, string $label): void {
    $db->query("INSERT INTO oc_order SET total=123.45,order_status_id=1,date_added=NOW(),date_modified=NOW()");
    $id = $db->insert_id;
    $db->query("INSERT INTO oc_order_product SET order_id=$id,product_id=40,name='$label',quantity=1,total=123.45");
    $db->query("INSERT INTO oc_order_total SET order_id=$id,code='total',value=123.45");
    $db->query("INSERT INTO oc_order_history SET order_id=$id,order_status_id=1,date_added=NOW()");
}

try {
    if (($argv[1] ?? '') === 'setup') {
        setup();
        file_put_contents('/usr/local/etc/php/conf.d/fixture.ini', "auto_prepend_file=/input/transport.php\n");
        exit;
    }
    require 'admin/config.php';
    $db = new mysqli(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE);
    echo 'PHP ', PHP_VERSION, ' DB ', $db->server_info, "\n";
    $curl = curl_init();
    $token = null;
    check(preg_match('/login_token=([A-Za-z0-9]+)/', request('common/login'), $match) === 1, 'Login');
    $reply = api('common/login.login', ['login_token'=>$match[1]], http_build_query(['username'=>'admin','password'=>DB_PASSWORD]));
    $token = params($reply['redirect'] ?? '')['user_token'] ?? '';
    check($token !== '', 'Token');
    request('common/dashboard', [], null, 302);
    request('common/dashboard');
    installPackage('updater','other');
    require_once DIR_EXTENSION . 'ocn_updater/system/library/components.php';
    $db->query("SET SESSION sql_mode=''");
    seedOrder($db, 'Before update');
    $db->query("UPDATE oc_setting SET value='QA RE10' WHERE code='config' AND `key`='config_owner'");
    $db->query("UPDATE oc_product SET quantity=173 WHERE product_id=40");
    check($db->affected_rows === 1, 'Stock seed');
    smoke();
    $before = state($db);
    $original = filesOnDisk();
    bridge('apply');
    targets();
    compare($before, state($db), 'data on RE2');
    // Real shops may receive new orders after the upgrade and before an operator rolls back.
    seedOrder($db, 'After update');
    $db->query('UPDATE oc_product SET quantity=quantity-1 WHERE product_id=40');
    $updated = state($db);
    foreach (['product','order','order_history','order_total','order_product'] as $key) {
        check($updated[$key] !== $before[$key], "Seed $key");
        $before[$key] = $updated[$key];
    }
    bridge('rollback');
    compare($before, state($db), '15 tables after core rollback', true);
    compare($original, filesOnDisk(), 'all persistent files after core rollback', true);
    smoke();
    bridge('apply');
    targets();
    catalog('1.0.1');
    $seo = 'ocn_seo';
    $old = hash_file('sha256', OcnUpdater\Tree::archive($seo));
    perform($seo,'preview');
    perform($seo,'update');
    verifyPackage($db,$seo,'1.1.0',hash_file('sha256','/input/ocn_seo.ocmod.zip'));
    smoke();
    perform($seo,'restore');
    verifyPackage($db,$seo,'1.0.0',$old);
    perform($seo,'preview');
    perform($seo,'update');
    verifyPackage($db,$seo,'1.1.0',hash_file('sha256','/input/ocn_seo.ocmod.zip'));
    $exchange = 'ocn_exchange';
    $previous = '1.0.0';
    foreach (['1.0.1','1.1.0','1.2.0'] as $version) {
        catalog($version);
        $old = hash_file('sha256', OcnUpdater\Tree::archive($exchange));
        $new = hash_file('sha256', "/input/exchange-$version.zip");
        perform($exchange,'preview');
        perform($exchange,'update');
        verifyPackage($db,$exchange,$version,$new);
        perform($exchange,'restore');
        verifyPackage($db,$exchange,$previous,$old);
        perform($exchange,'preview');
        perform($exchange,'update');
        verifyPackage($db,$exchange,$version,$new);
        $previous = $version;
    }
    smoke();
    compare($before, state($db), 'core and component data');
    clearstatcache();
    check(!is_file(DIR_LOGS . 'error.log') || filesize(DIR_LOGS . 'error.log') === 0, 'Unexpected PHP errors');
    echo "PASS upgrade + rollback + reapply, SEO, Exchange\n";
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e) . ' line ' . $e->getLine() . ' ' . ($e instanceof RuntimeException ? $e->getMessage() : '') . PHP_EOL);
    exit(1);
}
