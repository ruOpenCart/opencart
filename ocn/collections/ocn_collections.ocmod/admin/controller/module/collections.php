<?php
namespace Opencart\Admin\Controller\Extension\OcnCollections\Module;

/**
 * Class Collections
 *
 * @package Opencart\Admin\Controller\Extension\OcnCollections\Module
 */
class Collections extends \Opencart\System\Engine\Controller {
	private const ROUTE = 'extension/ocn_collections/module/collections';
	private const MODULE = 'ocn_collections.collections';
	private const SOURCES = ['featured', 'latest', 'bestseller', 'special', 'viewed', 'same_category'];
	// AI Simple 4.1.6.0 kept this module's history under "collections:<module_id>"; the package adopts those rows.
	private const HISTORY_KIND = 'collections';
	private const HISTORY_SOURCE = ['type' => 'module', 'code' => self::MODULE];
	private const SETUP = ['legacy_kinds' => [self::HISTORY_KIND]];
	// Remembers the products a customer opened for the "Recently viewed" tab.
	private const EVENT = 'ocn_collections_viewed';
	private const TRIGGER = 'catalog/controller/product/product/before';
	private const ACTION = 'extension/ocn_collections/event/viewed';

	public function index(): void {
		$this->load->language(self::ROUTE);
		$this->document->setTitle($this->language->get('heading_title'));
		$this->load->language('extension/ocn_collections/kit/preview_panel');
		$this->load->language('extension/ocn_collections/kit/settings_history');

		if ($this->user->hasPermission('modify', self::ROUTE)) {
			// Moves the data of the Collections built into AI Simple, then finishes the setup after files were replaced in place.
			$this->load->model('extension/ocn_collections/migrate');
			$this->model_extension_ocn_collections_migrate->run();
			$this->load->model('extension/ocn_collections/kit/setup');
			$this->model_extension_ocn_collections_kit_setup->ensure(self::SETUP);
			$this->registerEvent();
		}

		$view = dirname(__DIR__, 2) . '/view/';
		$this->document->addStyle('../extension/ocn_collections/admin/view/stylesheet/collections.css?v=' . filemtime($view . 'stylesheet/collections.css'));
		$data['editor_version'] = filemtime($view . 'javascript/collections.js');
		$this->document->addStyle('../extension/ocn_collections/admin/view/stylesheet/kit/preview-panel.css?v=' . filemtime($view . 'stylesheet/kit/preview-panel.css'));
		$data['preview_version'] = filemtime($view . 'javascript/kit/preview-panel.js');

		$this->load->model('setting/module');
		$this->load->model('extension/ocn_collections/collections');
		$this->load->model('localisation/language');
		$id = (int)($this->request->get['module_id'] ?? 0);
		$setting = $id && $this->model_extension_ocn_collections_collections->isCollections($id) ? $this->model_setting_module->getModule($id) : [];
		$token = 'user_token=' . $this->session->data['user_token'];
		$query = $token . ($id ? '&module_id=' . $id : '');
		$data['save'] = $this->url->link(self::ROUTE . '.save', $query);
		$data['back'] = $this->url->link('marketplace/extension', $token . '&type=module');
		$data['breadcrumbs'] = [
			['text' => $this->language->get('text_home'), 'href' => $this->url->link('common/dashboard', $token)],
			['text' => $this->language->get('text_extension'), 'href' => $data['back']],
			['text' => $this->language->get('heading_title'), 'href' => $this->url->link(self::ROUTE, $query)]
		];

		$data['module_id'] = $id;
		$data['status'] = $setting['status'] ?? 1;
		$data['name'] = $setting['name'] ?? '';
		$data['titles'] = $setting['title'] ?? [];
		$data['tabs'] = $setting['tabs'] ?? [['source' => 'latest', 'limit' => 4, 'title' => [], 'products' => []]];
		$data['autocomplete'] = $this->url->link('catalog/product.autocomplete', $token);
		$data['product_names'] = [];
		$this->load->model('catalog/product');
		foreach ($data['tabs'] as $tab) {
			foreach ($tab['products'] ?? [] as $product_id) {
				if (!isset($data['product_names'][$product_id])) {
					$product = $this->model_catalog_product->getProduct((int)$product_id);
					$data['product_names'][$product_id] = $product['name'] ?? '#' . (int)$product_id;
				}
			}
		}
		$data['lang'] = $this->language->get('code');
		$data['languages'] = [];
		foreach ($this->model_localisation_language->getLanguages() as $language) {
			$base = $language['extension'] ? 'extension/' . $language['extension'] . '/' : '';
			$language['image'] = HTTP_CATALOG . $base . 'catalog/language/' . $language['code'] . '/' . $language['code'] . '.png';
			$data['languages'][] = $language;
		}
		foreach (self::SOURCES as $source) {
			$data['sources'][$source] = $this->language->get('source_' . $source);
		}

		$this->load->model('extension/ocn_collections/kit/version');
		$data['version_panel'] = $this->model_extension_ocn_collections_kit_version->panel(self::ROUTE);
		$data['settings_history_url'] = $this->url->link(self::ROUTE . '.settingsHistory', 'user_token=' . $this->session->data['user_token']);
		$data['settings_history_version'] = filemtime($view . 'javascript/kit/settings-history.js');
		$this->document->addStyle('../extension/ocn_collections/admin/view/stylesheet/kit/settings-history.css?v=' . filemtime($view . 'stylesheet/kit/settings-history.css'));

		$data['header'] = $this->load->controller('common/header');
		$data['column_left'] = $this->load->controller('common/column_left');
		$data['footer'] = $this->load->controller('common/footer');
		$this->response->setOutput($this->load->view(self::ROUTE, $data));
	}

	public function settingsHistory(): void {
		$this->load->model('extension/ocn_collections/kit/settings_history');
		$this->model_extension_ocn_collections_kit_settings_history->handle(self::HISTORY_KIND, self::HISTORY_SOURCE);
	}

	public function release(): void {
		$this->load->model('extension/ocn_collections/kit/version');
		$this->model_extension_ocn_collections_kit_version->endpoint(self::ROUTE);
	}

	/** Called by Extensions > Modules after OpenCart registered the module and granted the route to the user's group. */
	public function install(): void {
		if ($this->user->hasPermission('modify', 'extension/module')) {
			$this->load->model('extension/ocn_collections/kit/setup');
			$this->model_extension_ocn_collections_kit_setup->install(self::SETUP);
			$this->registerEvent();
			$this->load->model('extension/ocn_collections/migrate');
			$this->model_extension_ocn_collections_migrate->run();
		}
	}

	/** OpenCart has already deleted the instances and their layout assignments. */
	public function uninstall(): void {
		if ($this->user->hasPermission('modify', 'extension/module')) {
			$this->load->model('setting/event');
			$this->model_setting_event->deleteEventByCode(self::EVENT);
			$this->load->model('extension/ocn_collections/kit/setup');
			$this->model_extension_ocn_collections_kit_setup->uninstall();
		}
	}

	public function save(): void {
		$this->load->language(self::ROUTE);
		$this->load->model('extension/ocn_collections/collections');
		$this->response->addHeader('Content-Type: application/json');
		$post = $this->request->post;
		$id = (int)($this->request->get['module_id'] ?? $post['module_id'] ?? 0);
		if (!$this->user->hasPermission('modify', self::ROUTE) || ($id && !$this->model_extension_ocn_collections_collections->isCollections($id))) {
			$this->response->setOutput(json_encode(['error' => ['warning' => $this->language->get('error_permission')]]));
			return;
		}

		$errors = [];
		$setting = [
			'name' => $this->value($post['name'] ?? ''),
			'status' => (int)!empty($post['status']),
			'title' => [],
			'tabs' => []
		];

		if (!oc_validate_length($this->decode($setting['name']), 3, 64)) {
			$errors['name'] = $this->language->get('error_name');
		}

		$this->load->model('localisation/language');
		$languages = array_column($this->model_localisation_language->getLanguages(), 'language_id');
		foreach ($languages as $language) {
			$title = $this->value($post['title'][$language] ?? '');
			if (oc_strlen($this->decode($title)) > 120) {
				$errors['title[' . $language . ']'] = $this->language->get('error_title');
			}
			$setting['title'][$language] = $title;
		}

		$tabs = is_array($post['tabs'] ?? null) ? array_values($post['tabs']) : [];
		if (!$tabs || (isset($post['tab_count']) && count($tabs) !== (int)$post['tab_count'])) {
			$errors['tabs'] = $this->language->get('error_items');
		}

		$viewed = false;
		foreach ($tabs as $index => $tab) {
			$key = 'tabs[' . $index . ']';
			$source = $tab['source'] ?? '';
			if (!in_array($source, self::SOURCES, true)) {
				$errors[$key . '[source]'] = $this->language->get('error_source');
			} elseif ($source === 'viewed') {
				if ($viewed) {
					$errors[$key . '[source]'] = $this->language->get('error_viewed');
				}
				$viewed = true;
			}

			$limit = filter_var($tab['limit'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 12]]);
			if (!$limit) {
				$errors[$key . '[limit]'] = $this->language->get('error_limit');
			}
			$title = [];
			foreach ($languages as $language) {
				$title[$language] = $this->value($tab['title'][$language] ?? '');
				if (oc_strlen($this->decode($title[$language])) > 120) {
					$errors[$key . '[title][' . $language . ']'] = $this->language->get('error_title');
				}
			}

			$products = [];
			if ($source === 'featured') {
				foreach (is_array($tab['products'] ?? null) ? $tab['products'] : [] as $product) {
					$product_id = filter_var($product, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
					if ($product_id) {
						$products[$product_id] = $product_id;
					}
				}
				$products = array_values($products);
				if (!$products) {
					$errors[$key . '[products]'] = $this->language->get('error_products');
				}
			}
			$setting['tabs'][] = compact('title', 'source', 'limit', 'products');
		}

		if ($errors) {
			$this->response->setOutput(json_encode(['error' => $errors]));
			return;
		}

		$this->load->model('setting/module');
		$this->load->model('extension/ocn_collections/kit/settings_history');
		$before = $this->model_extension_ocn_collections_kit_settings_history->read(self::HISTORY_KIND, $id, self::HISTORY_SOURCE);
		if ($id) {
			$this->model_setting_module->editModule($id, $setting);
		} else {
			$id = $this->model_setting_module->addModule(self::MODULE, $setting);
		}
		$this->model_extension_ocn_collections_kit_settings_history->record(self::HISTORY_KIND, $id, $before, self::HISTORY_SOURCE);
		$json = ['module_id' => $id, 'success' => $this->language->get('text_success')];
		if (!empty($post['close'])) {
			$json['redirect'] = $this->url->link('marketplace/extension', 'user_token=' . $this->session->data['user_token'] . '&type=module', true);
		}
		$this->response->setOutput(json_encode($json));
	}

	/** Idempotent: install() and every open of the editor run it. */
	private function registerEvent(): void {
		$this->load->model('setting/event');

		if (!$this->model_setting_event->getEventByCode(self::EVENT)) {
			$this->model_setting_event->addEvent([
				'code'        => self::EVENT,
				'description' => 'OCN Collections: remember recently viewed products',
				'trigger'     => self::TRIGGER,
				'action'      => self::ACTION,
				'status'      => 1,
				'sort_order'  => 0
			]);
		}
	}

	private function value(mixed $value): string {
		return is_string($value) ? trim($value) : '';
	}

	private function decode(string $value): string {
		return html_entity_decode($value, ENT_QUOTES, 'UTF-8');
	}
}
