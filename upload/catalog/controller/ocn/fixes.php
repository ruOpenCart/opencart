<?php
namespace Opencart\Catalog\Controller\Ocn;

class Fixes extends \Opencart\System\Engine\Controller {
	/** Normalize only the API payload. The stock controller still checks the cart and address. */
	public function shipping(string &$route, array &$args): void {
		if (!is_array($this->request->post['shipping_method'] ?? null)) {
			unset($this->request->post['shipping_method']);
			return;
		}

		$method = &$this->request->post['shipping_method'];
		foreach (['name', 'code'] as $field) {
			if (!is_string($method[$field] ?? null) || trim($method[$field]) === '') {
				unset($method[$field]);
			}
		}

		// OpenCart 4.1.0.4 tests empty() before casting to float/int. A decimal zero
		// and a zero-padded class ID round-trip through both checks without changing the amount.
		$cost = $method['cost'] ?? null;
		if (!is_numeric($cost) || !is_finite((float)$cost) || (float)$cost < 0) {
			unset($method['cost']);
		} elseif ((float)$cost == 0) {
			$method['cost'] = '0.00';
		}

		$tax = $method['tax_class_id'] ?? null;
		if ((!is_int($tax) && !is_string($tax)) || !preg_match('/^\d{1,10}$/D', (string)$tax) || (int)$tax > 2147483647) {
			unset($method['tax_class_id']);
		} elseif ((int)$tax === 0) {
			$method['tax_class_id'] = '00';
		}
	}

	public function fallback(string &$route, string &$prefix, string &$code, array &$output): void {
		$default = $this->config->get('config_language_catalog');
		if ($default && $default !== 'en-gb' && $default !== ($code ?: $this->config->get('config_language'))) {
			$output = $this->language->load($route, $prefix, $default);
		}
	}
}
