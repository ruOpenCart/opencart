<?php
namespace Opencart\Admin\Controller\Ocn;

/** Russian Edition hooks registered at install time. */
class Fixes extends \Opencart\System\Engine\Controller {
	public function promotion(string &$route, array &$args): void {
		// Respect an earlier redirect by OCN Privacy or another extension.
		if ($route === 'marketplace/promotion') {
			$route = 'ocn/fixes.emptyPromotion';
		}
	}

	public function emptyPromotion(): string {
		return '';
	}

	public function featured(string &$route, array &$data): void {
		$data['promotions'] = [];
	}

	public function footer(string &$route, array &$data): void {
		// The stock controller supplies an empty string outside an authenticated session.
		if (!defined('OCN_RE_VERSION') || empty($data['text_version']) || isset($data['ocn_versions'])) return;
		$data['ocn_versions'] = true;
		$ru = $this->config->get('config_language_admin') === 'ru-ru';
		$edition = str_starts_with(OCN_RE_VERSION, VERSION . '.') ? substr(OCN_RE_VERSION, strlen(VERSION) + 1) : OCN_RE_VERSION;
		$line = 'OpenCart ' . VERSION . ($ru ? ' · Сборка ' : ' · Build ') . $edition;
		if (defined('DIR_EXTENSION')) {
			$file = DIR_EXTENSION . 'ocn_language_russian/install.json';
			if (is_readable($file) && is_file($file) && filesize($file) <= 65536) {
				$meta = json_decode((string)file_get_contents($file), true);
				if (($meta['code'] ?? '') === 'ocn_language_russian' && is_string($meta['version'] ?? null)
					&& preg_match('/^\d+\.\d+\.\d+\.\d+\.RE\d+$/D', $meta['version'])) {
					$line .= ($ru ? ' · Перевод ' : ' · Russian translation ') . $meta['version'];
				}
			}
		}
		$data['text_version'] = str_replace(['Версия ' . VERSION, 'Version ' . VERSION, 'Version: ' . VERSION], $line, $data['text_version']);
		if (!str_contains($data['text_version'], $line)) $data['text_version'] .= ' · ' . $line;
	}

	public function agent(string &$route, array &$args): void {
		if (in_array($route, ['common/login.login', 'common/authorize', 'common/authorize.index'], true)) {
			$this->request->server['HTTP_USER_AGENT'] ??= '';
		}
	}

	public function upgrade(string &$route, array &$args): void {
		if (defined('OCN_RE_VERSION')) {
			// The privacy event may already have redirected the route.
			$requested = $this->request->get['route'] ?? $route;
			$route = in_array($requested, ['tool/upgrade', 'tool/upgrade.index'], true) ? 'ocn/fixes.notice' : 'ocn/fixes.blocked';
		}
	}

	public function notice(): void {
		$this->load->language('ocn/upgrade');
		$this->document->setTitle($this->language->get('heading_title'));
		$data['version'] = OCN_RE_VERSION;
		foreach (['header', 'column_left', 'footer'] as $part) {
			$data[$part] = $this->load->controller('common/' . $part);
		}
		$this->response->setOutput($this->load->view('ocn/upgrade', $data));
	}

	public function blocked(): void {
		$this->load->language('ocn/upgrade');
		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode(['error' => $this->language->get('text_re_upgrade')]));
	}

	// The stock listener is also used for currency edits. Only replace its settings binding.
	public function currency(string &$route, array &$args, &$output): void {
		if (($args[0] ?? '') !== 'config' || (int)($args[2] ?? 0) !== 0 || empty($args[1]['config_currency'])) {
			return;
		}

		$engine = $args[1]['config_currency_engine'] ?? $this->config->get('config_currency_engine');
		$this->load->model('setting/extension');
		$extension = $this->model_setting_extension->getExtensionByCode('currency', $engine);
		if ($extension) {
			$this->load->controller('extension/' . $extension['extension'] . '/currency/' . $extension['code'] . '.currency', $args[1]['config_currency']);
		}
	}

	// The loader has already read en-gb. startup/language.after applies the selected language next.
	public function fallback(string &$route, string &$prefix, string &$code, array &$output): void {
		static $default;
		if ($default === null) {
			$this->load->model('setting/setting');
			$default = $this->model_setting_setting->getValue('config_language_admin');
		}

		if ($default && $default !== 'en-gb' && $default !== ($code ?: $this->config->get('config_language_admin'))) {
			$output = $this->language->load($route, $prefix, $default);
		}
	}
}
