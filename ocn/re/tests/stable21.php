<?php
declare(strict_types=1);

namespace OcnUpdater {
    // Keep all requests inside this process. Components, Schema and Tree run unmodified.
    function curl_init(string $url): object {
        global $responses;
        if (!isset($responses[$url])) throw new \RuntimeException('Unexpected request');
        return (object)['body' => $responses[$url]];
    }

    function curl_setopt_array(object $handle, array $options): bool {
        $handle->write = $options[CURLOPT_WRITEFUNCTION];
        return true;
    }

    function curl_getinfo(object $handle, int $key): int {
        return 200;
    }

    function curl_exec(object $handle): bool {
        return ($handle->write)($handle, $handle->body) === strlen($handle->body);
    }
}

namespace {
    use OcnUpdater\{Components, Github, Package, Tree};

    if (PHP_SAPI !== 'cli' || __DIR__ !== '/fixtures' || getenv('STABLE_TEST') !== '1') exit(2);
    define('OCN_TEST_LIBRARY', true);
    require '/input/test.php';
    require 'admin/config.php';

    // beta.2 is not a stable catalog target. Seed it only as a source, on the disposable database.
    function seedBeta(mysqli $db, string $code): void {
        $archive = Tree::archive($code);
        $beta = "/fixtures/1.0.1-beta.2/$code.ocmod.zip";
        $old = new Package($archive, $code, '1.0.0');
        $new = new Package($beta, $code, '1.0.1-beta.2');
        check(!$old->xml && !$new->xml, "$code XML");
        Tree::apply(['code'=>$code, 'before'=>base64_encode(file_get_contents($archive)),
            'after'=>base64_encode(file_get_contents($beta))], $old, $new, false);
        $id = (int)$db->query("SELECT extension_install_id FROM oc_extension_install WHERE code='$code'")->fetch_row()[0];
        $db->query("UPDATE oc_extension_install SET version='1.0.1-beta.2' WHERE extension_install_id=$id");
        $db->query("DELETE FROM oc_extension_path WHERE extension_install_id=$id");
        $paths = [$code=>true];
        foreach ($new->files as $name => $_) {
            for ($path = "$code/$name"; !isset($paths[$path]); $path = dirname($path)) $paths[$path] = true;
        }
        $stmt = $db->prepare('INSERT INTO oc_extension_path(extension_install_id,path) VALUES(?,?)');
        foreach (array_keys($paths) as $path) $stmt->execute([$id, $path]);
    }

    function state(mysqli $db): array {
        $result = [];
        foreach (['setting', 'module', 'layout_module', 'event', 'extension', 'user_group'] as $table) {
            $rows = $db->query("SELECT * FROM oc_$table ORDER BY 1")->fetch_all();
            $result[$table] = hash('sha256', serialize($rows));
        }
        return $result;
    }

    try {
        $curl = curl_init();
        $token = null;
        check(preg_match('/login_token=([A-Za-z0-9]+)/', request('common/login'), $match) === 1, 'login');
        $reply = api('common/login.login', ['login_token' => $match[1]], http_build_query(['username' => 'admin', 'password' => DB_PASSWORD]));
        $token = params($reply['redirect'] ?? '')['user_token'] ?? '';
        check($token !== '', 'Token');
        request('common/dashboard', [], null, 302);
        request('common/dashboard');
        installPackage('updater', 'other');

        require DIR_SYSTEM . 'library/db.php';
        require DIR_SYSTEM . 'library/db/mysqli.php';
        require DIR_EXTENSION . 'ocn_updater/system/library/components.php';
        $db = new mysqli(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE);
        $service = new Components(new \Opencart\System\Library\DB(DB_DRIVER, DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, (string)DB_PORT));
        $responses = $targets = [];
        $catalog = array_fill_keys((new Github)->sources(), ['error'=>'missing']);
        foreach (glob('/fixtures/1.0.1/*.ocmod.zip') as $file) {
            $code = basename($file, '.ocmod.zip');
            check(isset($catalog[$code]), 'Unknown package');
            $repo = str_replace('_', '-', $code);
            $base = "https://github.com/ruOpenCart/$repo/releases";
            $url = "$base/download/v1.0.1/$code.ocmod.zip";
            $sha = $targets[$code] = hash_file('sha256', $file);
            $catalog[$code] = ['version'=>'1.0.1', 'url'=>"$base/tag/v1.0.1", 'asset'=>$url, 'sha256'=>$sha];
            $responses[$url] = file_get_contents($file);
            $responses["https://api.github.com/repos/ruOpenCart/$repo/releases/latest"] = json_encode([
                'draft'=>false, 'prerelease'=>false, 'tag_name'=>'v1.0.1', 'assets'=>[['name'=>basename($file),
                'size'=>filesize($file), 'state'=>'uploaded', 'digest'=>"sha256:$sha", 'browser_download_url'=>$url]]]);
        }
        check(count($targets) === 21, 'Expected 21 targets');
        $responses['https://opencart.name/updates/v1.json'] = json_encode([
            'format'=>1, 'generated_at'=>gmdate('Y-m-d\TH:i:s\Z'), 'packages'=>$catalog]);
        $revision = static fn($code) => array_column($service->listing(), null, 'code')[$code]['revision'];
        foreach (['1.0.0', '1.0.1-beta.2'] as $source) {
            if ($source !== '1.0.0') {
                foreach ($targets as $code => $_) seedBeta($db, $code);
            }
            $service->refresh();
            $baseline = state($db);
            foreach ($targets as $code => $digest) {
                $original[$code] = hash_file('sha256', Tree::archive($code));
                if ($source !== '1.0.0') check($original[$code] === hash_file('sha256', "/fixtures/$source/$code.ocmod.zip"), "$code fixture");
                verifyPackage($db, $code, $source, $original[$code]);
                $service->preview($code, $revision($code));
                $service->update($code, $revision($code));
                verifyPackage($db, $code, '1.0.1', $digest);
            }
            check(state($db) === $baseline, 'Data after update');
            foreach (array_reverse($targets) as $code => $_) {
                $service->restore($code, $revision($code));
                verifyPackage($db, $code, $source, $original[$code]);
            }
            check(state($db) === $baseline, 'Data after rollback');
            echo "PASS $source to 1.0.1 and back, 21 package trees, ZIPs, registry, settings, modules, layouts, events and permissions\n";
        }
    } catch (Throwable $e) {
        fwrite(STDERR, ($code ?? '') . ' ' . get_class($e) . ' ' . basename($e->getFile()) . ':' . $e->getLine() . ' '
            . ($e instanceof RuntimeException ? $e->getMessage() : '') . PHP_EOL);
        exit(1);
    }
}
