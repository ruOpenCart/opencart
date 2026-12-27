<?php
// Use only inside the disposable RE2 and upstream acceptance containers.
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || __FILE__ !== '/tmp/accept21-forms.php' || getcwd() !== '/var/www/html'
    || !in_array(getenv('APP_PORT'), ['80','4410','4412','4420','4422'], true)) exit(2);
require 'admin/config.php';
if (DB_HOSTNAME !== 'db' || !in_array(parse_url(HTTP_SERVER, PHP_URL_HOST), ['localhost','127.0.0.1'], true)
    || (int)getenv('APP_PORT') !== (parse_url(HTTP_SERVER, PHP_URL_PORT) ?? 80)) exit(2);
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, (int)DB_PORT);
$p = DB_PREFIX;
$sid = bin2hex(random_bytes(13));
$token = bin2hex(random_bytes(16));
$user = (int)$db->query("SELECT user_id FROM {$p}user WHERE user_group_id=1 AND status=1 LIMIT 1")->fetch_row()[0];
$data = $db->real_escape_string(json_encode(['user_id'=>$user, 'user_token'=>$token]));
$db->query("INSERT INTO {$p}session (session_id,data,expire) VALUES ('$sid','$data',UTC_TIMESTAMP()+INTERVAL 15 MINUTE)");
function check(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
}
function httpEditor(string $route, string $lang, int $module, ?array $post=null): string {
    global $token,$sid;
    $url = "http://127.0.0.1/admin/index.php?route=$route&user_token=$token&store_id=0";
    if ($module) $url .= "&module_id=$module";
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER=>true, CURLOPT_TIMEOUT=>30, CURLOPT_COOKIE=>"OCSESSID=$sid; language=$lang",
        CURLOPT_HTTPHEADER=>['X-Requested-With: XMLHttpRequest'], CURLOPT_PROXY=>'']);
    if ($post !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
    $body = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    check($status === 200 && is_string($body) && !preg_match('/Fatal error:|(?:Notice|Warning|Deprecated):[^\n]* on line \d+/', strip_tags($body)), "HTTP $status or PHP error");
    return $body;
}
function fields(string $html): array {
    $doc = new DOMDocument();
    $doc->loadHTML('<?xml encoding="utf-8"?>' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    $xpath = new DOMXPath($doc);
    $form = $xpath->query('//form[contains(@action,".save")]')->item(0);
    check((bool)$form, 'Missing form');
    $pairs = [];
    $id = $form->getAttribute('id');
    foreach ($xpath->query("(.//* | //*[@form='$id'])[@name and not(@disabled) and not(ancestor::template)]", $form) as $item) {
        $name = $item->getAttribute('name');
        if (!$name || !in_array($item->nodeName, ['select','textarea','input'],true)) continue;
        $type = $item->getAttribute('type');
        if (in_array($type,['checkbox','radio'],true) && !$item->hasAttribute('checked')) continue;
        if (in_array($type,['file','button','submit'],true)) continue;
        $values = [$item->nodeName === 'textarea' ? $item->textContent : $item->getAttribute('value')];
        if ($item->nodeName === 'select') {
            $values = [];
            $options = $xpath->query('.//option[@selected]', $item);
            if (!$options->length && !$item->hasAttribute('multiple')) $options = $xpath->query('(.//option)[1]', $item);
            foreach ($options as $opt) $values[] = $opt->hasAttribute('value') ? $opt->getAttribute('value') : $opt->textContent;
        }
        foreach ($values as $value) $pairs[] = urlencode($name) . '=' . urlencode($value);
    }
    parse_str(implode('&',$pairs),$post);
    return $post;
}
try {
    if (getenv('APP_PORT') === '4422' && getenv('AI_SIMPLE') === '1') {
        $mod = (int)$db->query("SELECT modification_id FROM {$p}modification WHERE code='ocn_theme_ai_simple'")->fetch_row()[0];
        check($mod > 0, 'AI Simple modification');
        foreach (["enable&modification_id=$mod", 'refresh'] as $op) {
            $result = json_decode(httpEditor("marketplace/modification.$op",'en-gb',0), true);
            check(!empty($result['success']), "OCMOD $op");
        }
        check(is_file('extension/ocmod/system/engine/loader.php'), 'AI Simple OCMOD cache');
    }
    if (!$db->query("SELECT 1 FROM {$p}language WHERE code='ru-ru'")->num_rows) {
        $result = json_decode(httpEditor('localisation/language.save','en-gb',0,[
            'name'=>'Русский','code'=>'ru-ru','locale'=>'ru-ru,ru','extension'=>'ocn_language_russian','sort_order'=>2,'status'=>1
        ]),true);
        check(!empty($result['success']), 'Unable to add Russian storefront via OpenCart language editor');
    }
    $languages = array_column($db->query("SELECT language_id FROM {$p}language")->fetch_all(),0);
    $category = (int)$db->query("SELECT category_id FROM {$p}category WHERE status=1 ORDER BY category_id LIMIT 1")->fetch_row()[0];
    [$product,$image] = $db->query("SELECT product_id,image FROM {$p}product WHERE product_id=43 AND status=1 AND image<>''")->fetch_row();
    $rows = $db->query("SELECT e.extension,e.type,e.code,i.version FROM {$p}extension e
        JOIN {$p}extension_install i ON i.code=e.extension
        WHERE e.extension <> 'ocn_updater' AND i.version IN ('1.0.1','1.0.2')")->fetch_all(MYSQLI_ASSOC);
    check(count($rows) === 21,'Expected 21 packages, got ' . count($rows));
    $failed = [];
    foreach ($rows as ['extension'=>$code, 'type'=>$type, 'code'=>$name, 'version'=>$version]) {
        $route = "extension/$code/$type/$name";
        $multi = in_array($name,['wall','popular','slider','benefits','collections','footer','promotions'],true);
        $module = $multi ? (int)($db->query("SELECT module_id FROM {$p}module WHERE name IN ('Accept21-$name-ru-ru','Accept21-$name-en-gb') LIMIT 1")->fetch_row()[0] ?? 0) : 0;
        foreach (['ru-ru'=>'Автор не несёт никакой ответственности','en-gb'=>'The author accepts no liability whatsoever'] as $lang=>$risk) {
            try {
                $html = httpEditor($route,$lang,$module);
                check(str_contains($html,$risk) && str_contains($html,'OCN Kit') && str_contains($html,$version), 'Locale or version');
                $post = fields($html);
                $post['close'] = '0';
                if ($multi) {
                    $post['name'] = "Accept21-$name-$lang";
                    $post['status'] = '1';
                    $desc = array_fill_keys($languages, ['title'=>$post['name'],'terms'=>'Acceptance']);
                    if ($name === 'benefits') {
                        $post['items'] = [['icon'=>'truck','description'=>$desc]];
                        $post['item_count'] = 1;
                    } elseif ($name === 'collections') {
                        $post['tabs'] = [['source'=>'latest','limit'=>4]];
                        $post['tab_count'] = 1;
                    } elseif ($name === 'popular') {
                        $post['blocks'] = [['category_id'=>$category,'status'=>1]];
                    } elseif ($name === 'promotions') {
                        $post['description'] = $desc;
                        $post['product_ids'] = [$product];
                    } elseif ($name === 'slider') {
                        $post['slide'] = [['image'=>$image,'enabled'=>1,'description'=>$desc]];
                    }
                } else {
                    $group = $type . '_' . $name;
                    $key = $group . '_status';
                    $input = in_array($name,['security','search'],true) ? 'status' : $key;
                    $post[$input] = in_array($name,['privacy','feedback','quick_order','restock','filters','menu_builder','search','security'],true) && $lang === 'en-gb' ? '1' : '0';
                    unset($post['module_feedback_purge']);
                    if ($name === 'privacy') $post['other_privacy_consent_status'] = '0';
                    if ($name === 'quick_order') {
                        $doc = new DOMDocument();
                        $doc->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
                        $xpath = new DOMXPath($doc);
                        foreach (['module_quick_order_order_status_id','module_quick_order_information_id'] as $choice) {
                            $post[$choice] = $xpath->evaluate("string(//select[@name='$choice']/option[number(@value)>0][1]/@value)");
                            check((int)$post[$choice] > 0, "Missing option $choice");
                        }
                    }
                    // Exercise a non-secret field without contacting a payment, shipping or analytics provider.
                    $field = match ($name) {
                        'cbr'=>'currency_cbr_markup', 'yandex'=>'captcha_yandex_invisible',
                        'metrika'=>'analytics_metrika_verification', 'yml'=>'feed_yml_name',
                        'cdek','pochta'=>$group . '_sort_order', default=>null
                    };
                    if ($field !== null) {
                        $input = $key = $field;
                        $post[$input] = $name === 'yandex' ? (string)(int)($lang === 'en-gb') : ($lang === 'en-gb' ? '2' : '3');
                    }
                }
                $reply = httpEditor("$route.save",$lang,$module,$post);
                $json = json_decode($reply,true);
                check(!empty($json['success']), 'Save ' . json_encode($json['error'] ?? array_keys($json ?? []), JSON_UNESCAPED_UNICODE));
                if ($multi) {
                    $id = (int)($json['module_id'] ?? 0);
                    check($id && (!$module || $id === $module), 'Instance id');
                    $module = $id;
                    $saved = $db->query("SELECT name FROM {$p}module WHERE module_id=$id")->fetch_row()[0] ?? null;
                    check($saved === $post['name'], 'Persisted instance');
                } else {
                    $saved = $db->query("SELECT value FROM {$p}setting WHERE store_id=0 AND code='$group' AND `key`='$key'")->fetch_row()[0] ?? null;
                    check($saved === $post[$input], "Persisted $key");
                }
                $again = fields(httpEditor($route,$lang,$module));
                check($multi ? ($again['name'] ?? '') === $post['name'] : ($again[$input] ?? null) === $post[$input], 'Round trip');
            } catch (Throwable $e) {
                $failed[] = "$lang $code " . $e->getMessage();
                break;
            }
        }
    }
    if ($failed) throw new RuntimeException(implode("\n",$failed));
    echo "PASS 21 editors, RU/EN open/save/DB/reopen\n";
} finally {
    $db->query("DELETE FROM {$p}session WHERE session_id='$sid'");
}
