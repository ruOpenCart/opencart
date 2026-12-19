<?php
namespace Opencart\Catalog\Controller\Extension\OcnCollections\Event;

/**
 * Remembers the products a customer opened, newest first, up to 12 per store.
 *
 * The event catalog/controller/product/product/before is registered in the database when the module is installed.
 * The session key and its shape are the same as in AI Simple 4.1.6.0, so a store keeps the history of its visitors.
 * Repeating the same product is harmless: the list holds each product once.
 */
class Viewed extends \Opencart\System\Engine\Controller {
	public function index(string &$route, array &$args): void {
		if (strcasecmp($route, 'product/product') !== 0) {
			return;
		}

		$product_id = filter_var($this->request->get['product_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

		if (!$product_id) {
			return;
		}

		$this->load->model('catalog/product');

		// Only products the customer can really open: enabled, available and assigned to this store.
		if (!$this->model_catalog_product->getProduct($product_id)) {
			return;
		}

		$store_id = (int)$this->config->get('config_store_id');
		$recent = $this->session->data['ocn_viewed'][$store_id] ?? [];

		$this->session->data['ocn_viewed'][$store_id] = array_slice(array_unique([$product_id, ...array_map('intval', array_values((array)$recent))]), 0, 12);
	}
}
