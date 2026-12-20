<?php
namespace Opencart\Catalog\Controller\Ocn;

class Fixes extends \Opencart\System\Engine\Controller {
	/** Stock checkout loads must finish before the next request writes the same session. */
	public function checkoutQueue(string &$route, array &$data): void {
		if (!in_array($this->config->get('config_theme'), ['basic', 'default'], true) || empty($data['payment_method'])) {
			return;
		}

		// A wrapping Russian footer can exceed the fixed space reserved by the stock stylesheet.
		if (isset($data['header']) && str_contains($data['header'], 'id="container"') && !str_contains($data['header'], 'id="re-checkout-layout"')) {
			$style = <<<'HTML'
<style id="re-checkout-layout">
#container { margin-bottom: 0; }
#container > footer { position: static; }
#checkout-checkout :is(#content, #column-left, #column-right) { padding-bottom: 2rem; }
</style>
HTML;
			$data['header'] = str_replace('</head>', $style . '</head>', $data['header']);
		}

		// The standalone patch can already have queued these fragments.
		if (str_contains($data['payment_method'], 'function ocnCheckoutLoad(')) {
			return;
		}

		$loads = [
			"$('#checkout-confirm').load('index.php?route=checkout/confirm.confirm&" => "ocnCheckoutLoad('#checkout-confirm', 'index.php?route=checkout/confirm.confirm&",
			"$('#cart').load('index.php?route=common/cart.info&" => "ocnCheckoutLoad('#cart', 'index.php?route=common/cart.info&"
		];

		$changed = false;

		foreach (['register', 'payment_address', 'shipping_address', 'shipping_method', 'payment_method'] as $part) {
			if (!empty($data[$part]) && is_string($data[$part])) {
				$html = strtr($data[$part], $loads);
				$changed = $changed || $html !== $data[$part];
				$data[$part] = $html;
			}
		}

		if ($changed) {
			$data['payment_method'] .= <<<'HTML'
<script>
// The stock Chain waits for done(). A .load() alone returns the element immediately.
function ocnCheckoutLoad(selector, url) {
    chain.attach(function() {
        var done = $.Deferred();
        var target = $(selector);

        if (target.length) {
            // The completion callback runs on both success and HTTP failure.
            target.load(url, function() { done.resolve(); });
        } else {
            done.resolve();
        }

        return done.promise();
    });
}
</script>
HTML;
		}
	}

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
