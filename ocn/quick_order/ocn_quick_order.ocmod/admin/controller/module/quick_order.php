<?php
namespace Opencart\Admin\Controller\Extension\OcnQuickOrder\Module;

/**
 * Class QuickOrder
 *
 * Settings of the "Buy in one click" button (Extensions > Extensions > Modules). One group of settings per store.
 *
 * @package Opencart\Admin\Controller\Extension\OcnQuickOrder\Module
 */
class QuickOrder extends \Opencart\System\Engine\Controller {
	private const ROUTE = 'extension/ocn_quick_order/module/quick_order';
	// AI Simple 4.1.6.0 kept this module's history under "quick_order:<store_id>"; the package adopts those rows.
	private const HISTORY_KIND = 'quick_order';
	private const HISTORY_SOURCE = ['type' => 'setting', 'group' => 'module_quick_order', 'stores' => true];
	private const SETUP = ['legacy_kinds' => [self::HISTORY_KIND]];
	// Puts the button and the dialog on the product page of any theme: the style and the script before the page is built
	// (the header does not wait for the template), the markup after the template.
	private const EVENTS = [
		'ocn_quick_order_assets' => ['catalog/controller/product/product/before', 'extension/ocn_quick_order/event/button.assets'],
		'ocn_quick_order_product' => ['catalog/view/product/product/after', 'extension/ocn_quick_order/event/button.inject']
	];

	private function storeId(): int {
		$id = filter_var($this->request->get['store_id'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 2147483647]]);

		if ($id === false) {
			return -1;
		}

		if ($id === 0) {
			return 0;
		}

		$this->load->model('setting/store');

		return $this->model_setting_store->getStore($id) ? $id : -1;
	}

	/** Called by Extensions > Modules after OpenCart registered the module and granted the route to the user's group. */
	public function install(): void {
		if (!$this->user->hasPermission('modify', 'extension/module')) {
			return;
		}

		$this->load->model('extension/ocn_quick_order/kit/setup');
		$this->model_extension_ocn_quick_order_kit_setup->install(self::SETUP);
		$this->setup();
		$this->registerEvent();
		$this->load->model('extension/ocn_quick_order/migrate');
		$this->model_extension_ocn_quick_order_migrate->run();
	}

	/**
	 * OpenCart has already removed the extension record and the settings "module_quick_order".
	 *
	 * The log of requests (table ocn_quick_order: hashes of phones and IP addresses, numbers of orders) and the orders
	 * themselves stay. The log is dropped only if the owner ticked "Delete the request log when the module is removed"
	 * in the editor beforehand; that flag lives outside "module_quick_order", which OpenCart wipes.
	 */
	public function uninstall(): void {
		if (!$this->user->hasPermission('modify', 'extension/module')) {
			return;
		}

		$this->load->model('setting/event');

		foreach (array_keys(self::EVENTS) as $code) {
			$this->model_setting_event->deleteEventByCode($code);
		}

		$this->load->model('extension/ocn_quick_order/kit/setup');
		$this->model_extension_ocn_quick_order_kit_setup->uninstall();
		$this->load->model('extension/ocn_quick_order/quick_order');
		$this->model_extension_ocn_quick_order_quick_order->uninstall();
	}

	public function index(): void {
		$this->load->language(self::ROUTE);
		$this->load->language('extension/ocn_quick_order/kit/preview_panel');
		$this->load->language('extension/ocn_quick_order/kit/settings_history');
		$this->document->setTitle($this->language->get('heading_title'));

		$id = $this->storeId();
		$token = 'user_token=' . $this->session->data['user_token'];
		$query = $token . '&store_id=' . $id;
		$data['back'] = $this->url->link('marketplace/extension', $token . '&type=module');

		if ($id < 0) {
			$this->session->data['error'] = $this->language->get('error_store');
			$this->response->redirect($data['back']);

			return;
		}

		if ($this->user->hasPermission('modify', self::ROUTE)) {
			// Moves the data of the Quick Order built into AI Simple, then finishes the setup after files were replaced in place.
			$this->load->model('extension/ocn_quick_order/migrate');
			$this->model_extension_ocn_quick_order_migrate->run();
			$this->load->model('extension/ocn_quick_order/kit/setup');
			$this->model_extension_ocn_quick_order_kit_setup->ensure(self::SETUP);
			$this->setup();
			$this->registerEvent();
		}

		$view = dirname(__DIR__, 2) . '/view/';
		$this->document->addStyle('../extension/ocn_quick_order/admin/view/stylesheet/quick_order.css?v=' . filemtime($view . 'stylesheet/quick_order.css'));
		$data['editor_version'] = filemtime($view . 'javascript/quick_order.js');
		$this->document->addStyle('../extension/ocn_quick_order/admin/view/stylesheet/kit/preview-panel.css?v=' . filemtime($view . 'stylesheet/kit/preview-panel.css'));
		$data['preview_version'] = filemtime($view . 'javascript/kit/preview-panel.js');
		$this->document->addStyle('../extension/ocn_quick_order/admin/view/stylesheet/kit/settings-history.css?v=' . filemtime($view . 'stylesheet/kit/settings-history.css'));
		$data['settings_history_version'] = filemtime($view . 'javascript/kit/settings-history.js');

		$data['breadcrumbs'] = [
			['text' => $this->language->get('text_home'), 'href' => $this->url->link('common/dashboard', $token)],
			['text' => $this->language->get('text_extension'), 'href' => $data['back']],
			['text' => $this->language->get('heading_title'), 'href' => $this->url->link(self::ROUTE, $query)]
		];
		$data['save'] = $this->url->link(self::ROUTE . '.save', $query);
		$data['settings_history_url'] = $this->url->link(self::ROUTE . '.settingsHistory', $query);

		$this->load->model('setting/store');
		$data['store_id'] = $id;
		$stores = array_merge([['store_id' => 0, 'name' => $this->language->get('text_default')]], $this->model_setting_store->getStores());

		foreach ($stores as $store) {
			$data['stores'][] = [
				'store_id' => (int)$store['store_id'],
				'name' => html_entity_decode($store['name'], ENT_QUOTES, 'UTF-8'),
				'href' => $this->url->link(self::ROUTE, $token . '&store_id=' . (int)$store['store_id'])
			];
		}

		$this->load->model('setting/setting');
		$settings = $this->model_setting_setting->getSetting('module_quick_order', $id);
		$this->load->model('extension/ocn_quick_order/quick_order');
		$data['choices'] = $this->model_extension_ocn_quick_order_quick_order->choices($id);
		$data['status'] = !empty($settings['module_quick_order_status']);
		$data['order_status_id'] = (int)($settings['module_quick_order_order_status_id'] ?? $data['choices']['default_status']);
		$data['information_id'] = (int)($settings['module_quick_order_information_id'] ?? 0);
		$data['privacy'] = $data['choices']['privacy'];
		$data['purge'] = $this->model_extension_ocn_quick_order_quick_order->purge();
		$data['log_total'] = $this->model_extension_ocn_quick_order_quick_order->logTotal();

		$this->load->model('extension/ocn_quick_order/kit/version');
		$data['version_panel'] = $this->model_extension_ocn_quick_order_kit_version->panel(self::ROUTE);

		$data['header'] = $this->load->controller('common/header');
		$data['column_left'] = $this->load->controller('common/column_left');
		$data['footer'] = $this->load->controller('common/footer');

		$this->response->setOutput($this->load->view(self::ROUTE, $data));
	}

	private function allowed(): bool {
		$this->load->language(self::ROUTE);
		$this->response->addHeader('Content-Type: application/json');
		$this->response->addHeader('Cache-Control: no-store');
		$token = $this->request->get['user_token'] ?? '';

		if (($this->request->server['REQUEST_METHOD'] ?? '') !== 'POST' || !is_string($token) || !$token
			|| !hash_equals($this->session->data['user_token'] ?? '', $token)
			|| !$this->user->hasPermission('access', self::ROUTE) || !$this->user->hasPermission('modify', self::ROUTE)) {
			$this->response->setOutput(json_encode(['error' => ['warning' => $this->language->get('error_permission')]]));

			return false;
		}

		return true;
	}

	public function settingsHistory(): void {
		if (!$this->allowed()) {
			return;
		}

		$id = $this->storeId();

		if ($id < 0 || (string)$id !== ($this->request->post['id'] ?? null)) {
			$this->response->setOutput(json_encode(['error' => $this->language->get('error_store')]));

			return;
		}

		$this->load->model('extension/ocn_quick_order/kit/settings_history');
		$this->load->model('extension/ocn_quick_order/quick_order');
		$this->model_extension_ocn_quick_order_kit_settings_history->handle(self::HISTORY_KIND, self::HISTORY_SOURCE + [
			// A restored copy must pass the same checks as the form.
			'validate' => fn(array $data, int $store_id): array => $this->model_extension_ocn_quick_order_quick_order->validate($data, $store_id) ? [$this->language->get('error_save')] : []
		]);
	}

	public function release(): void {
		$this->load->model('extension/ocn_quick_order/kit/version');
		$this->model_extension_ocn_quick_order_kit_version->endpoint(self::ROUTE);
	}

	public function save(): void {
		if (!$this->allowed()) {
			return;
		}

		$id = $this->storeId();
		$post = $this->request->post;

		if ($id < 0) {
			$this->response->setOutput(json_encode(['error' => ['warning' => $this->language->get('error_store')]]));

			return;
		}

		$settings = [
			'module_quick_order_status' => $post['module_quick_order_status'] ?? null,
			'module_quick_order_order_status_id' => $post['module_quick_order_order_status_id'] ?? 0,
			'module_quick_order_information_id' => $post['module_quick_order_information_id'] ?? 0
		];

		$this->load->model('extension/ocn_quick_order/quick_order');
		$model = $this->model_extension_ocn_quick_order_quick_order;
		$errors = $model->validate($settings, $id);

		if ($errors) {
			$this->response->setOutput(json_encode(['error' => $errors]));

			return;
		}

		$model->ensureTable();
		$this->load->model('extension/ocn_quick_order/kit/settings_history');
		$history = $this->model_extension_ocn_quick_order_kit_settings_history;
		$before = $history->read(self::HISTORY_KIND, $id, self::HISTORY_SOURCE);
		$this->load->model('setting/setting');
		$this->model_setting_setting->editSetting('module_quick_order', $settings, $id);
		$history->record(self::HISTORY_KIND, $id, $before, self::HISTORY_SOURCE);
		// One flag for the whole shop, kept outside "module_quick_order" (OpenCart wipes that group on removal).
		$model->setPurge(!empty($post['purge']));

		$json = ['success' => $this->language->get('text_success')];

		if (!empty($post['close'])) {
			$json['redirect'] = $this->url->link('marketplace/extension', 'user_token=' . $this->session->data['user_token'] . '&type=module', true);
		}

		$this->response->setOutput(json_encode($json));
	}

	/** Table and the "Awaiting callback" status. Both are idempotent: install() and every open of the editor run them. */
	private function setup(): void {
		$this->load->model('extension/ocn_quick_order/quick_order');
		$this->model_extension_ocn_quick_order_quick_order->ensureTable();
		$this->model_extension_ocn_quick_order_quick_order->ensureCallbackStatus();
	}

	/** Idempotent: install() and every open of the editor run it. */
	private function registerEvent(): void {
		$this->load->model('setting/event');

		foreach (self::EVENTS as $code => [$trigger, $action]) {
			if (!$this->model_setting_event->getEventByCode($code)) {
				$this->model_setting_event->addEvent([
					'code'        => $code,
					'description' => 'OCN Quick Order: button and dialog on the product page',
					'trigger'     => $trigger,
					'action'      => $action,
					'status'      => 1,
					'sort_order'  => 10
				]);
			}
		}
	}
}
