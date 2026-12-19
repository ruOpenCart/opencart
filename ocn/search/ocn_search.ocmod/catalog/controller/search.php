<?php
namespace Opencart\Catalog\Controller\Extension\OcnSearch;

use Opencart\System\Library\Extension\OcnSearch\Search as Settings;

require_once DIR_EXTENSION . 'ocn_search/system/library/search.php';

/**
 * Class Search
 *
 * Suggestions under the search field: products, categories and brands as JSON.
 *
 * @package Opencart\Catalog\Controller\Extension\OcnSearch
 */
class Search extends \Opencart\System\Engine\Controller {
	/**
	 * GET extension/ocn_search/search.suggest with `language` and `search`; optional `category_id`, `sub_category`, `description`.
	 * A query of 2 to 128 characters is searched; an empty or unsuitable query, or switched off suggestions, give empty lists.
	 */
	public function suggest(): void {
		$data = ['products' => [], 'categories' => [], 'manufacturers' => [], 'correction' => ''];
		$input = $this->request->get['search'] ?? '';
		$search = is_string($input) ? trim((string)preg_replace('/\s+/u', ' ', $input)) : '';
		$length = oc_strlen($this->text($search));
		$this->load->model('setting/setting');
		$settings = Settings::fromStored($this->model_setting_setting->getSetting(Settings::GROUP, 0));

		$category = filter_var($this->request->get['category_id'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);

		if ($settings['status'] && $settings['suggest'] && $category !== false && $length >= 2 && $length <= 128) {
			$this->load->model('extension/ocn_search/search');
			$this->load->model('tool/image');

			$model = $this->model_extension_ocn_search_search;
			$prices = $this->customer->isLogged() || !$this->config->get('config_customer_price');

			$filters = [
				'filter_search'       => $search,
				'filter_category_id'  => $category,
				'filter_sub_category' => !empty($this->request->get['sub_category']),
				'filter_description'  => !empty($this->request->get['description'])
			];

			foreach ($model->suggestProducts($search, $settings['limit'], $prices, $filters) as $product) {
				$image = $this->text($product['image'] ?? '');

				if (!$image || !is_file(DIR_IMAGE . $image)) {
					$image = 'placeholder.png';
				}

				$data['products'][] = [
					'product_id' => (int)$product['product_id'],
					'name'       => $this->text($product['name']),
					'model'      => $this->text($product['model']),
					'sku'        => $this->text($product['matched_sku'] ?? ''),
					'thumb'      => $this->model_tool_image->resize($image, 96, 96),
					'price'      => $prices ? $this->price((float)($product['discount'] ?: $product['price']), (int)$product['tax_class_id']) : '',
					'special'    => $prices && (float)$product['special'] ? $this->price((float)$product['special'], (int)$product['tax_class_id']) : '',
					'stock'      => $this->text($product['stock']),
					'href'       => $this->link('product/product', 'product_id', $product['product_id'])
				];
			}

			$data['correction'] = $model->correction($filters);
			$term = $data['correction'] !== '' ? htmlspecialchars($data['correction'], ENT_COMPAT, 'UTF-8') : $search;

			// A chosen category narrows the search to its products: categories and brands would only distract.
			foreach ($category ? [] : $model->suggestCategories($term) as $item) {
				$data['categories'][] = [
					'name' => $this->text($item['name']),
					'href' => $this->link('product/category', 'path', $item['path'])
				];
			}

			foreach ($category ? [] : $model->suggestManufacturers($term) as $manufacturer) {
				$data['manufacturers'][] = [
					'name' => $this->text($manufacturer['name']),
					'href' => $this->link('product/manufacturer.info', 'manufacturer_id', $manufacturer['manufacturer_id'])
				];
			}
		}

		$this->response->addHeader('Content-Type: application/json; charset=utf-8');
		$this->response->addHeader('Cache-Control: private, no-store');
		$this->response->setOutput(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
	}

	private function text(string $value): string {
		return html_entity_decode($value, ENT_QUOTES, 'UTF-8');
	}

	private function link(string $route, string $key, string $id): string {
		return $this->text($this->url->link($route, ['language' => $this->config->get('config_language'), $key => $id], true));
	}

	private function price(float $amount, int $tax_class_id): string {
		$amount = $this->tax->calculate($amount, $tax_class_id, $this->config->get('config_tax'));

		return $this->text($this->currency->format($amount, $this->session->data['currency']));
	}
}
