<?php
// Render only the acceptance fixtures created by accept21-forms.php on disposable shops.
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || __FILE__ !== '/tmp/accept21-front.php' || getcwd() !== '/var/www/html'
    || !in_array(getenv('APP_PORT'), ['80','4410','4412','4420','4422'], true)) exit(2);
require 'admin/config.php';
$port = getenv('APP_PORT');
$host = parse_url(HTTP_CATALOG, PHP_URL_HOST);
if (DB_HOSTNAME !== 'db' || !in_array($host, ['127.0.0.1','localhost'], true)
    || (int)$port !== (parse_url(HTTP_CATALOG, PHP_URL_PORT) ?? 80)) exit(2);
$ai = getenv('AI_SIMPLE') === '1';
$db = new mysqli(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, (int)DB_PORT);
$p = DB_PREFIX;
function verify(bool $ok, string $reason): void {
    if (!$ok) throw new RuntimeException($reason);
}

function page(string $lang, string $route, array $params = []): string {
    global $host, $port, $ai;
    $url = HTTP_CATALOG . 'index.php?' . http_build_query(['route'=>$route,'language'=>$lang] + $params);
    $ch = curl_init();
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER=>true, CURLOPT_TIMEOUT=>30, CURLOPT_COOKIEFILE=>'',
        CURLOPT_CONNECT_TO=>["$host:$port:127.0.0.1:80"], CURLOPT_PROXY=>'']);
    for ($i=0; $i<5; $i++) {
        verify(str_starts_with($url, HTTP_CATALOG), "External redirect $route");
        curl_setopt($ch, CURLOPT_URL, $url);
        $html = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if (!in_array($status,[301,302,307,308],true)) break;
        $url = (string)curl_getinfo($ch, CURLINFO_REDIRECT_URL);
    }
    verify($status === 200 && is_string($html) && str_contains($html, '</html>'), "$lang $route HTTP $status");
    verify(!preg_match('/Fatal error:|(?:Warning|Notice|Deprecated):[^\n]* on line \d+/', strip_tags($html)), "$lang $route PHP diagnostic");
    verify(str_contains($html, 'extension/ocn_theme_ai_simple/catalog/view/javascript/appearance.js') === $ai, "$lang $route theme");
    verify(str_contains(strtolower($html), 'lang="' . substr($lang,0,2)), "$lang $route locale");
    return $html;
}

$layout = (int)$db->query("SELECT layout_id FROM {$p}layout_route WHERE route='common/home' AND store_id=0")->fetch_row()[0];
verify($layout > 0, 'Home layout');
$position = -100;
$ids = [];
$discount = 0;
try {
    $markers = ['slider'=>'data-ocn-slider','wall'=>'ocn-wall__','popular'=>'ocn-popular__',
        'benefits'=>'ocn-benefits__','collections'=>'ocn-collections','footer'=>'ocn-footer','promotions'=>'ocnp-hero'];
    foreach ($markers as $name=>$marker) {
        $id = (int)($db->query("SELECT MAX(module_id) FROM {$p}module WHERE name='Accept21-$name-en-gb'")->fetch_row()[0] ?? 0);
        verify($id > 0, "$name instance");
        if ($name === 'promotions') {
            $setting = json_decode($db->query("SELECT setting FROM {$p}module WHERE module_id=$id")->fetch_row()[0], true, 64, JSON_THROW_ON_ERROR);
            $product = (int)($setting['product_ids'][0] ?? 0);
            verify($product > 0, 'Missing offer item');
            $db->query("INSERT INTO {$p}product_discount
                (product_id,customer_group_id,quantity,priority,type,price,special,date_start,date_end)
                VALUES ($product,1,1,0,'P',40,1,'2020-01-01','2099-01-01')");
            $discount = (int)$db->insert_id;
        }
        $db->query("INSERT INTO {$p}layout_module (layout_id,code,position,sort_order) VALUES ($layout,'ocn_$name.$name.$id','content_top',$position)");
        $ids[] = (int)$db->insert_id;
        $position++;
    }
    foreach (['en-gb','ru-ru'] as $lang) {
        $home = page($lang, 'common/home');
        $missing = [];
        foreach ($markers as $name=>$marker) if (!str_contains($home,$marker)) $missing[] = $name;
        verify(!$missing, "$lang missing modules: " . implode(', ', $missing));
        page($lang,'product/category',['path'=>20]);
        verify(str_contains(page($lang,'product/product',['product_id'=>43]), 'MacBook'), "$lang product");
        verify(str_contains(page($lang,'product/search',['search'=>'MacBook']), 'MacBook'), "$lang search");
        page($lang,'checkout/cart');
        page($lang,'information/contact');
        echo "PASS $lang " . ($ai ? 'AI Simple' : 'Basic') . " home, seven instances, category, product, search, cart and contact\n";
    }
    foreach (glob(DIR_LOGS . '*.log') as $log) {
        verify(!preg_match('/PHP (?:Warning|Notice|Deprecated|Fatal error)|Uncaught (?:Error|Exception)/i', file_get_contents($log)), 'PHP diagnostics in ' . basename($log));
    }
} finally {
    if ($discount) $db->query("DELETE FROM {$p}product_discount WHERE product_discount_id=$discount");
    if ($ids) $db->query("DELETE FROM {$p}layout_module WHERE layout_module_id IN (" . implode(',', $ids) . ")");
}
