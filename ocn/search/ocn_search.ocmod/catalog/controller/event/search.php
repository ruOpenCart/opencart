<?php
namespace Opencart\Catalog\Controller\Extension\OcnSearch\Event;

use Opencart\System\Library\Extension\OcnSearch\Search as Settings;

require_once DIR_EXTENSION . 'ocn_search/system/library/search.php';

/**
 * Class Search
 *
 * Storefront events registered in the database when the package is installed. They do not depend on the theme:
 *   model/catalog/product.getProducts|getTotalProducts/before  the results page of product/search uses this package's search;
 *   view/product/search/before and /after                      the notice "Showing results for ..." after a correction;
 *   view/common/header/after                                    styles and the script of the suggestions.
 *
 * @package Opencart\Catalog\Controller\Extension\OcnSearch\Event
 */
class Search extends \Opencart\System\Engine\Controller {
	/** @var array<string, int>|null */
	private ?array $settings = null;

	/**
	 * Sends the results page of the stock search to this package's model. Searches made elsewhere, other filters and the
	 * arguments of third-party extensions stay with the original model.
	 */
	public function products(string &$route, array &$args): void {
		$data = $args[0] ?? [];

		if (!$this->settings()['status']
			|| ($this->request->get['route'] ?? '') !== 'product/search'
			|| !isset($data['filter_description'], $data['filter_search'])
			|| $data['filter_search'] !== ($this->request->get['search'] ?? null)
			|| !in_array($route, ['catalog/product.getProducts', 'catalog/product.getTotalProducts'], true)
			|| array_diff_key($data, array_flip(['filter_search', 'filter_tag', 'filter_description', 'filter_category_id', 'filter_sub_category', 'sort', 'order', 'start', 'limit']))) {
			return;
		}

		$length = oc_strlen(trim(html_entity_decode($data['filter_search'], ENT_QUOTES, 'UTF-8')));

		if ($length < 2 || $length > 128) {
			return;
		}

		$route = 'extension/ocn_search/search.' . ($route === 'catalog/product.getProducts' ? 'smartProducts' : 'smartTotal');
	}

	/** Gives the template of the results page the corrected query; a theme that shows it itself uses the same variables. */
	public function viewBefore(string &$route, array &$data, string &$code, string &$output): void {
		$correction = (string)$this->config->get('ocn_search_correction');

		if ($correction !== '' && empty($data['ocn_search_correction'])) {
			$this->load->language('extension/ocn_search/search');

			$data['ocn_search_correction'] = $correction;
			$data['text_ocn_search_corrected'] = $this->language->get('text_corrected');
		}
	}

	/** The stock template has no place for the notice: put it before the title of the results unless the theme already shows one. */
	public function viewAfter(string &$route, array &$data, string &$output): void {
		$correction = (string)$this->config->get('ocn_search_correction');

		if ($correction === '' || str_contains($output, 'ocn-search-correction')) {
			return;
		}

		$this->load->language('extension/ocn_search/search');

		$notice = '<p class="ocn-search-correction" role="status"><i class="fa-solid fa-wand-magic-sparkles" aria-hidden="true"></i><span>'
			. htmlspecialchars($this->language->get('text_corrected'), ENT_QUOTES, 'UTF-8') . ' <bdi>' . htmlspecialchars($correction, ENT_QUOTES, 'UTF-8') . '</bdi></span></p>';

		// After the search form, before the heading of the results; then before the list or the sort controls.
		$form = strpos($output, 'id="button-search"');
		$offset = $form === false ? 0 : $form;

		foreach (['<h2', 'id="display-control"', 'id="product-list"'] as $anchor) {
			$position = strpos($output, $anchor, $offset);

			if ($position !== false) {
				if ($anchor !== '<h2') {
					$position = (int)strrpos(substr($output, 0, $position), '<');
				}

				$output = substr($output, 0, $position) . $notice . "\n" . substr($output, $position);

				return;
			}
		}
	}

	/** Adds the styles and the script of the suggestions to the head of every page, unless the theme runs its own. */
	public function header(string &$route, array &$data, string &$output): void {
		$settings = $this->settings();

		if (!$settings['status'] || !$settings['suggest'] || str_contains($output, 'data-ocn-search') || !str_contains($output, '</head>')) {
			return;
		}

		$this->load->language('extension/ocn_search/search');

		$labels = [];

		foreach (['recent', 'clear', 'categories', 'brands', 'all', 'empty', 'products', 'corrected', 'sku'] as $key) {
			$labels[$key] = $this->language->get('text_' . $key);
		}

		$language = 'language=' . $this->config->get('config_language');
		$view = DIR_EXTENSION . 'ocn_search/catalog/view/';
		$css = 'extension/ocn_search/catalog/view/stylesheet/search.css?v=' . (int)@filemtime($view . 'stylesheet/search.css');
		$js = 'extension/ocn_search/catalog/view/javascript/search.js?v=' . (int)@filemtime($view . 'javascript/search.js');

		$attributes = [
			'data-ocn-search' => '',
			'data-url'        => html_entity_decode($this->url->link('extension/ocn_search/search.suggest', $language), ENT_QUOTES, 'UTF-8'),
			'data-results'    => html_entity_decode($this->url->link('product/search', $language), ENT_QUOTES, 'UTF-8'),
			'data-history'    => (string)$settings['history'],
			'data-labels'     => (string)json_encode($labels, JSON_UNESCAPED_UNICODE)
		];

		$tag = '';

		foreach ($attributes as $name => $value) {
			$tag .= ' ' . $name . ($value === '' ? '' : '="' . htmlspecialchars($value, ENT_QUOTES, 'UTF-8') . '"');
		}

		$assets = '<link href="' . $css . '" type="text/css" rel="stylesheet"/>' . "\n" . '<script src="' . $js . '" defer' . $tag . '></script>' . "\n";

		$output = substr_replace($output, $assets, (int)strpos($output, '</head>'), 0);
	}

	/**
	 * @return array<string, int>
	 */
	private function settings(): array {
		if ($this->settings === null) {
			$this->load->model('setting/setting');

			$this->settings = Settings::fromStored($this->model_setting_setting->getSetting(Settings::GROUP, 0));
		}

		return $this->settings;
	}
}
