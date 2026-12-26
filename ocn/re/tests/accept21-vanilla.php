<?php
declare(strict_types=1);
const OCN_TEST_LIBRARY = true;
require '/input/test.php';
require 'admin/config.php';
check(DB_HOSTNAME === 'db' && HTTP_SERVER === 'http://localhost/admin/', 'Disposable shop only');

function uploadArchive(mysqli $db, string $package, string $path): void {
    $reply = api('marketplace/installer.upload', [], ['file' => new CURLFile($path, 'application/zip', basename($path))]);
    check(!empty($reply['success']), "$package upload");
    $id = (int)$db->query("SELECT extension_install_id FROM oc_extension_install WHERE code='$package'")->fetch_row()[0];
    check($id > 0, "$package registry");
    $route = 'marketplace/installer.install';
    $query = ['extension_install_id' => $id, 'page' => 1];
    for ($step=0; $step<100; $step++) {
        $reply = api($route, $query);
        if (!empty($reply['success'])) return;
        $query = params($reply['next'] ?? '');
        $route = $query['route'] ?? '';
        check(in_array($route, ['marketplace/installer.install','marketplace/installer.xml'], true)
            && (int)($query['extension_install_id'] ?? 0) === $id, 'Unexpected installer step');
    }
    throw new RuntimeException("$package installer limit");
}

$curl = curl_init();
$token = null;
$db = new mysqli(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE);
$ai = getenv('AI_SIMPLE') === '1';
check(preg_match('/login_token=([A-Za-z0-9]+)/', request('common/login'), $match) === 1, 'Login');
$reply = api('common/login.login', ['login_token'=>$match[1]], http_build_query(['username'=>'admin','password'=>DB_PASSWORD]));
$token = params($reply['redirect'] ?? '')['user_token'] ?? '';
check($token !== '', 'Authentication');
$language = '/fixtures/ocn_language_russian.ocmod.zip';
$theme = '/fixtures/ocn_theme_ai_simple.ocmod.zip';
$all = array_diff(glob('/fixtures/*.ocmod.zip'), [$theme, $language]);
check(count($all) === 21, 'Expected 21 candidates');
foreach ($ai ? [$theme] : [$language, ...$all] as $archive) {
    $zip = new ZipArchive();
    check($zip->open($archive) === true, basename($archive));
    $manifest = json_decode($zip->getFromName('install.json'), true, 64, JSON_THROW_ON_ERROR);
    $zip->close();
    $code = $manifest['code'];
    check((bool)preg_match('/^ocn_[a-z_]+$/D', $code), 'Code');
    echo "Installing $code ", $manifest['version'], "\n";
    uploadArchive($db, $code, $archive);
    $route = match ($code) {
        'ocn_language_russian' => 'language/russian',
        'ocn_theme_ai_simple' => 'theme/ai_simple',
        default => $manifest['ocn']['menu']['route']
    };
    [$kind, $handler] = array_slice(explode('/', $route), -2);
    check(!empty(api("extension/$kind.install", ['extension'=>$code,'code'=>$handler])['success']), "Installing $code");
}
if ($ai) {
    check(!empty(api('extension/ocn_theme_ai_simple/theme/ai_simple.save', ['store_id'=>0],
        http_build_query(['theme_default'=>1,'theme_ai_simple_status'=>1]))['success']), 'Enable AI Simple');
    toggleTheme($db, true);
}
check((int)$db->query("SELECT COUNT(*) FROM oc_extension_install WHERE version='1.0.1' AND status=1")->fetch_row()[0] === 21, '21 registered');
check((int)$db->query("SELECT COUNT(*) FROM oc_language WHERE code IN ('ru-ru','en-gb') AND status=1")->fetch_row()[0] === 2, 'Locales');
echo "PASS original OpenCart installation, 21 packages, RU/EN\n";
