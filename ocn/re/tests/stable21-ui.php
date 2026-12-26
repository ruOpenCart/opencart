<?php
// Run via stdin inside a disposable RE2 --install=all shop, after service.php has set up both locales.
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || getenv('RE_SERVICE_TEST') !== '1') exit(2);
require 'admin/config.php';
if (!in_array(HTTP_SERVER, ['http://localhost:4386/admin/', 'http://localhost:4396/admin/'], true)) exit(2);
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, (int)DB_PORT);
$p = DB_PREFIX;
$sid = bin2hex(random_bytes(13));
$token = bin2hex(random_bytes(16));
$user = (int)$db->query("SELECT user_id FROM {$p}user WHERE user_group_id=1 AND status=1 LIMIT 1")->fetch_row()[0];
$data = $db->real_escape_string(json_encode(['user_id'=>$user, 'user_token'=>$token]));
$db->query("INSERT INTO {$p}session (session_id,data,expire) VALUES ('$sid','$data',UTC_TIMESTAMP()+INTERVAL 15 MINUTE)");
try {
    $rows = $db->query("SELECT extension,type,code FROM {$p}extension WHERE extension IN
        (SELECT code FROM {$p}extension_install WHERE version='1.0.1')")->fetch_all(MYSQLI_ASSOC);
    if (count(array_unique(array_column($rows, 'extension'))) !== 21) throw new RuntimeException('Expected 21 installed candidates');
    $failed = [];
    foreach (['ru-ru'=>'Автор не несёт никакой ответственности', 'en-gb'=>'The author accepts no liability whatsoever'] as $lang=>$warning) {
        foreach ($rows as ['extension'=>$code, 'type'=>$type, 'code'=>$name]) {
            $route = "extension/$code/$type/$name";
            $ch = curl_init("http://127.0.0.1/admin/index.php?route=$route&user_token=$token");
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER=>true, CURLOPT_TIMEOUT=>30, CURLOPT_COOKIE=>"OCSESSID=$sid; language=$lang"]);
            $html = (string)curl_exec($ch);
            $issues = [];
            // English validation messages in the editor also start with "Warning:".
            if (curl_getinfo($ch, CURLINFO_RESPONSE_CODE) !== 200 ||
                preg_match('/Fatal error:|(?:Warning|Deprecated|Notice):[^\n]* on line \d+/', strip_tags($html))) $issues[] = 'HTTP/PHP';
            if (!str_contains($html, $warning)) $issues[] = 'warning';
            $dom = new DOMDocument();
            $dom->loadHTML('<?xml encoding="utf-8"?>' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
            $xpath = new DOMXPath($dom);
            $slug = str_replace('_', '-', substr($code, 4));
            foreach (['module'=>['1.0.1', "ocn-$slug", "ai-simple/modules/$slug"], 'kit'=>['0.2.0', 'ocn-kit', 'ocn/kit']] as $key=>[$version,$repo,$doc]) {
                $tr = "//tr[@data-component='$key']";
                if ($xpath->evaluate("string($tr/td/strong)") !== $version || !$xpath->evaluate("string($tr/th/span/@title)")) $issues[] = "$key/version";
                foreach (["https://github.com/ruOpenCart/$repo", "https://opencart.name/projects/$doc"] as $href) {
                    if (!$xpath->query("$tr//a[@href='$href' and @target='_blank' and @rel='noopener noreferrer' and string-length(@aria-label)>0]")->length) $issues[] = $href;
                }
            }
            if ($issues) $failed[] = "$lang $code " . implode(', ', $issues);
        }
        echo "$lang " . count($rows) . " editors checked\n";
    }
    if ($failed) throw new RuntimeException(implode("\n", $failed));
    echo "PASS warnings, package versions, Kit, tooltips, GitHub and documentation links\n";
} finally {
    $db->query("DELETE FROM {$p}session WHERE session_id='$sid'");
}
