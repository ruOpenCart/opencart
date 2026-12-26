<?php
declare(strict_types=1);
namespace OcnUpdater;

// Only the remote catalog and GitHub requests are simulated. Match the exact public URLs.
function curl_init(string $url): object {
	$packages = array_fill_keys((new Github)->sources(), ['error' => 'missing']);
	foreach (['ocn_admin' => 'ocn-admin', 'ocn_seo' => 'ocn-seo', 'ocn_theme_ai_simple' => 'theme-ai-simple'] as $code => $repo) {
		$base = "https://github.com/ruOpenCart/$repo/releases";
		$asset = "$base/download/v1.1.0/$code.ocmod.zip";
		$bytes = file_get_contents("/input/$code.ocmod.zip");
		$sha = hash('sha256', $bytes);
		$packages[$code] = ['version' => '1.1.0', 'url' => "$base/tag/v1.1.0", 'asset' => $asset, 'sha256' => $sha];
		if ($url === $asset) return (object)['data' => $bytes];
		if ($url === "https://api.github.com/repos/ruOpenCart/$repo/releases/latest") {
			return (object)['data' => json_encode(['draft' => false, 'prerelease' => false, 'tag_name' => 'v1.1.0',
				'assets' => [['name' => "$code.ocmod.zip", 'size' => strlen($bytes), 'state' => 'uploaded',
					'digest' => "sha256:$sha", 'browser_download_url' => $asset]]])];
		}
	}
	if ($url !== 'https://opencart.name/updates/v1.json') throw new \RuntimeException('Unexpected URL');
	return (object)['data' => json_encode(['format' => 1, 'generated_at' => gmdate('Y-m-d\TH:i:s\Z'), 'packages' => $packages])];
}

function curl_setopt_array($curl, $options) {
	$curl->callback = $options[CURLOPT_WRITEFUNCTION];
	return true;
}
function curl_getinfo($curl, $key) {
	return 200;
}
function curl_exec($curl) {
	return ($curl->callback)($curl, $curl->data) === strlen($curl->data);
}
