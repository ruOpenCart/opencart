<?php
namespace Opencart\Catalog\Controller\Extension\OcnQuickOrder\Event;

use DomainException;

/**
 * Class Button
 *
 * Puts the "Buy in one click" button and its dialog on the product page of any theme: the standard one and AI Simple.
 * Both templates keep the purchase form with the id "form-product"; the button is added right after it.
 *
 * @package Opencart\Catalog\Controller\Extension\OcnQuickOrder\Event
 */
class Button extends \Opencart\System\Engine\Controller {
	private const ROUTE = 'extension/ocn_quick_order/module/quick_order';

	/**
	 * Event: before the product page controller. The header is built before the template, so the style and the script
	 * are registered here, while the document is still open.
	 *
	 * @param string            $route
	 * @param array<int, mixed> $args
	 *
	 * @return void
	 */
	public function assets(string &$route, array &$args): void {
		if (!$this->config->get('module_quick_order_status')) {
			return;
		}

		$path = 'extension/ocn_quick_order/catalog/view/';
		$this->document->addStyle($path . 'stylesheet/quick_order.css?v=' . $this->revision('stylesheet/quick_order.css'));
		$this->document->addScript($path . 'javascript/quick_order.js?v=' . $this->revision('javascript/quick_order.js'));
	}

	/**
	 * Event: after the template of the product page.
	 *
	 * @param string               $route
	 * @param array<string, mixed> $data
	 * @param string               $output
	 *
	 * @return void
	 */
	public function inject(string &$route, array &$data, string &$output): void {
		$id = (int)($data['product_id'] ?? 0);

		if ($id < 1 || !$this->config->get('module_quick_order_status') || str_contains($output, 'id="ocn-quick-order-open"')
			|| !preg_match('~<form\b[^>]*\bid="form-product"[^>]*>.*?</form>~s', $output, $match, PREG_OFFSET_CAPTURE)) {
			return;
		}

		$this->load->model(self::ROUTE);

		try {
			$form = $this->model_extension_ocn_quick_order_module_quick_order->form($id);
		} catch (DomainException) {
			return;
		}

		// Prefixed, so keys such as heading_title do not overwrite those of the page.
		$this->load->language(self::ROUTE, 'ocn_quick_order');
		$text = $this->language->all('ocn_quick_order');
		$params = ['language' => $this->config->get('config_language')];
		$form['quote'] = $this->url->link(self::ROUTE . '.quote', $params);
		$form['submit'] = $this->url->link(self::ROUTE . '.submit', $params);
		$form['policy'] = $this->url->link('information/information', $params + ['information_id' => $form['information_id']]);

		$block = $this->load->view(self::ROUTE . '_button', $text) . $this->load->view(self::ROUTE, $form + $text);
		$end = $match[0][1] + strlen($match[0][0]);
		$output = substr($output, 0, $end) . $block . substr($output, $end);
	}

	private function revision(string $file): int {
		return (int)@filemtime(DIR_EXTENSION . 'ocn_quick_order/catalog/view/' . $file);
	}
}
