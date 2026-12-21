<?php
// HTTP regression for the local, single-language RE demo with OCN SEO enabled.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;
$port = (int)($argv[1] ?? 4360);
if ($port < 1024 || $port > 65535) throw new InvalidArgumentException('Invalid port');
$base = 'http://localhost:' . $port;

$cases = [
	'/' => [200, '/'],
	'/?route=common/home' => [301, '/'],
	'/iphone' => [200, '/iphone'],
	'/iphone?route=common/home' => [301, '/iphone'],
	'/iphone?language=en-gb' => [301, '/iphone'],
	'/IPHONE/?utm_source=test' => [301, '/iphone?utm_source=test'],
	'/iphone/macbook' => [404],
	'/iphone/ru-ru' => [404],
	'/contact/iphone' => [404],
	'/desktops/iphone' => [301, '/iphone'],
	'/desktops/mac' => [200, '/desktops/mac'],
	'/desktops?product_id=40' => [301, '/desktops'],
	'/desktops?page=0' => [301, '/desktops'],
	'/desktops?page=1' => [301, '/desktops'],
	'/desktops?page=02' => [301, '/desktops?page=2'],
	'/desktops?page=2' => [200, '/desktops?page=2'],
	'/desktops?page=999' => [404],
	'/desktops?filter=1' => [200, '/desktops', true],
	'/desktops?ocf_stock=1' => [200, '/desktops', true],
	'/desktops?page=2&limit=1' => [200, '/desktops', true],
	'/index.php?route=product/category&path=999999' => [404],
	'/index.php?route=product/product&product_id=777777' => [404],
	'/information?information_id=999999' => [404],
];

$failed = 0;
foreach ($cases as $path => $case) {
	$headers = [];
	$curl = curl_init($base . $path);
	curl_setopt_array($curl, [
		CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 45, CURLOPT_FOLLOWLOCATION => false,
		CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$headers): int {
			if (str_contains($line, ':')) {
				[$name, $value] = explode(':', $line, 2);
				$headers[strtolower($name)] = trim($value);
			}
			return strlen($line);
		}
	]);
	$body = (string)curl_exec($curl);
	$status = curl_getinfo($curl, CURLINFO_HTTP_CODE);
	$doc = new DOMDocument();
	$doc->loadHTML($body ?: '<html></html>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
	$canonical = (new DOMXPath($doc))->query('//link[@rel="canonical"]/@href');
	$ok = $status === $case[0] && !preg_match('/Fatal error:|Warning:/', $body);
	if ($case[0] === 301) {
		$ok = $ok && ($headers['location'] ?? '') === $base . $case[1];
	} else {
		$ok = $ok && $canonical->length === (int)isset($case[1])
			&& (!isset($case[1]) || $canonical->item(0)->value === $base . $case[1])
			&& str_contains($headers['x-robots-tag'] ?? '', 'noindex') === ($case[2] ?? ($case[0] === 404));
	}
	if (!$ok) {
		$failed++;
		fwrite(STDERR, "Unexpected HTTP $status or SEO headers on $path\n");
	}
}
echo count($cases) . " routes, $failed failures\n";
exit((int)($failed !== 0));
