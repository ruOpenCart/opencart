<?php
declare(strict_types=1);

// Test worker only. This file is outside the site and has no HTTP entry point.
if (PHP_SAPI !== 'cli' || getenv('OCN_CLOUD_DIR') !== '/var/lib/ocn-cloud/private' ||
    !\OcnBackup\Writers::active('/var/lib/ocn/vault')) exit(2);
umask(0077);
$dir = getenv('OCN_CLOUD_AUTH_DIR') ?: getenv('OCN_CLOUD_DIR');
require '/var/www/html/extension/ocn_backup/system/library/cloud_http.php';
require '/var/www/html/extension/ocn_backup/system/library/cloud_oauth.php';
try {
    $post = json_decode(fgets(STDIN, 4096), true, 8, JSON_THROW_ON_ERROR);
    $auth = new \OcnBackup\CloudOAuth('yandex', $dir, \OcnBackup\CloudHttp::oauth(...));
    if ($auth->connected()) exit(3);
    if (isset($post['code'])) {
        $auth->exchange($post['code'], $post['state']);
        if (!$auth->connected()) exit(4);
        echo "OK";
    } else {
        if (!preg_match('/^[a-f0-9]{32}$/D', $post['id']) ||
            !preg_match('/^[a-zA-Z0-9_-]{16,256}$/D', $post['secret'])) exit(5);
        $config = ['client_id'=>$post['id'], 'client_secret'=>$post['secret'],
            'redirect_uri'=>'https://oauth.yandex.ru/verification_code'];
        $tmp = $dir . '/config.' . bin2hex(random_bytes(10));
        if (!file_put_contents($tmp, json_encode($config, JSON_THROW_ON_ERROR)) ||
            !rename($tmp, $dir . '/yandex.json')) exit(6);
        echo $auth->authorize();
    }
} catch (Throwable) {
    exit(7);
}
