<?php
namespace Opencart\Admin\Controller\Extension\OcnSearch\Other;

use Opencart\System\Library\Extension\OcnSearch\Search as Settings;

require_once DIR_EXTENSION . 'ocn_search/system/library/search.php';

/**
 * Class Search
 *
 * Settings of the quick search (Extensions > Extensions > Other).
 *
 * @package Opencart\Admin\Controller\Extension\OcnSearch\Other
 */
class Search extends \Opencart\System\Engine\Controller {
	private const ROUTE = 'extension/ocn_search/other/search';
	// AI Simple 4.1.6.0 kept no history for this module: its three values lived in the theme settings and the migration copies them.
	private const HISTORY_KIND = 'search';
	private const HISTORY_SOURCE = ['type' => 'setting', 'group' => Settings::GROUP, 'stores' => false];
	private const SETUP = ['legacy_kinds' => []];

	public function index(): void {
		$this->load->language(self::ROUTE);
		$this->load->language('extension/ocn_search/kit/settings_history');

		if ($this->user->hasPermission('modify', self::ROUTE)) {
			// Finishes the setup after files were replaced in place: events, settings of AI Simple, defaults, the menu.
			$this->load->model('extension/ocn_search/kit/setup');
			$this->model_extension_ocn_search_kit_setup->ensure(self::SETUP);
			$this->setup();
		}

		$this->document->setTitle($this->language->get('heading_title'));

		$token = 'user_token=' . $this->session->data['user_token'];

		$data['breadcrumbs'] = [
			['text' => $this->language->get('text_home'), 'href' => $this->url->link('common/dashboard', $token)],
			['text' => $this->language->get('text_extension'), 'href' => $this->url->link('marketplace/extension', $token . '&type=other')],
			['text' => $this->language->get('heading_title'), 'href' => $this->url->link(self::ROUTE, $token)]
		];

		$data['save'] = $this->url->link(self::ROUTE . '.save', $token);
		$data['back'] = $this->url->link('marketplace/extension', $token . '&type=other');

		$this->load->model('setting/setting');

		$data += Settings::fromStored($this->model_setting_setting->getSetting(Settings::GROUP, 0));
		$data['limits'] = range(Settings::RANGES['limit'][0], Settings::RANGES['limit'][1]);

		$this->load->model('extension/ocn_search/kit/version');
		$data['version_panel'] = $this->model_extension_ocn_search_kit_version->panel(self::ROUTE);

		$view = DIR_EXTENSION . 'ocn_search/admin/view/';
		$data['script_revision'] = filemtime($view . 'javascript/search.js');
		$data['settings_history_revision'] = filemtime($view . 'javascript/kit/settings-history.js');
		$data['settings_history_url'] = $this->url->link(self::ROUTE . '.settingsHistory', $token);
		$this->document->addStyle('../extension/ocn_search/admin/view/stylesheet/search.css?v=' . filemtime($view . 'stylesheet/search.css'));
		$this->document->addStyle('../extension/ocn_search/admin/view/stylesheet/kit/settings-history.css?v=' . filemtime($view . 'stylesheet/kit/settings-history.css'));

		$data['header'] = $this->load->controller('common/header');
		$data['column_left'] = $this->load->controller('common/column_left');
		$data['footer'] = $this->load->controller('common/footer');

		$this->response->setOutput($this->load->view(self::ROUTE, $data));
	}

	public function save(): void {
		$this->load->language(self::ROUTE);

		$json = [];

		if (!$this->user->hasPermission('modify', self::ROUTE)) {
			$json['error']['warning'] = $this->language->get('error_permission');
		}

		$post = $this->request->post;
		$settings = [];

		foreach (Settings::SWITCHES as $key) {
			$settings[Settings::GROUP . '_' . $key] = !empty($post[$key]) ? '1' : '0';
		}

		foreach (array_keys(Settings::RANGES) as $key) {
			$settings[Settings::GROUP . '_' . $key] = is_scalar($post[$key] ?? null) ? trim((string)$post[$key]) : '';
		}

		foreach (Settings::invalid($settings) as $key) {
			$json['error'][$key] = sprintf($this->language->get('error_range'), Settings::RANGES[$key][0] ?? 0, Settings::RANGES[$key][1] ?? 1);
		}

		if (!$json) {
			$this->load->model('setting/setting');
			$this->load->model('extension/ocn_search/kit/settings_history');

			$before = $this->model_extension_ocn_search_kit_settings_history->read(self::HISTORY_KIND, 0, self::HISTORY_SOURCE);

			foreach (array_keys(Settings::RANGES) as $key) {
				$settings[Settings::GROUP . '_' . $key] = (string)(int)$settings[Settings::GROUP . '_' . $key];
			}

			$this->model_setting_setting->editSetting(Settings::GROUP, $settings, 0);
			$this->model_extension_ocn_search_kit_settings_history->record(self::HISTORY_KIND, 0, $before, self::HISTORY_SOURCE);

			$json['success'] = $this->language->get('text_success');
		}

		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($json));
	}

	public function settingsHistory(): void {
		$this->load->language(self::ROUTE);
		$this->load->model('extension/ocn_search/kit/settings_history');
		$this->model_extension_ocn_search_kit_settings_history->handle(self::HISTORY_KIND, self::HISTORY_SOURCE + [
			// A restored copy must pass the same checks as the form.
			'validate' => fn(array $data, int $id): array => Settings::invalid($data) ? [$this->language->get('error_restore')] : []
		]);
	}

	public function release(): void {
		$this->load->model('extension/ocn_search/kit/version');
		$this->model_extension_ocn_search_kit_version->endpoint(self::ROUTE);
	}

	/** Called by Extensions > Extensions > Other after OpenCart registered the extension and granted the route to the user's group. */
	public function install(): void {
		if ($this->user->hasPermission('modify', 'extension/other')) {
			$this->load->model('extension/ocn_search/kit/setup');
			$this->model_extension_ocn_search_kit_setup->install(self::SETUP);
			$this->setup();
		}
	}

	/** OpenCart has already deleted the settings of the package. The settings of AI Simple stay. The package owns no other data. */
	public function uninstall(): void {
		if ($this->user->hasPermission('modify', 'extension/other')) {
			$this->load->model('setting/event');

			foreach (array_keys(Settings::EVENTS) as $code) {
				$this->model_setting_event->deleteEventByCode($code);
			}

			$this->load->model('extension/ocn_search/kit/setup');
			$this->model_extension_ocn_search_kit_setup->uninstall();
		}
	}

	/** Storefront events, settings of AI Simple and defaults. Idempotent: install() and every open of the editor run it. */
	private function setup(): void {
		$this->load->model('setting/event');

		foreach (Settings::EVENTS as $code => [$trigger, $method]) {
			if (!$this->model_setting_event->getEventByCode($code)) {
				$this->model_setting_event->addEvent([
					'code'        => $code,
					'description' => 'OCN Search: ' . $trigger,
					'trigger'     => $trigger,
					'action'      => 'extension/ocn_search/event/search.' . $method,
					'status'      => 1,
					'sort_order'  => 0
				]);
			}
		}

		$this->load->model('extension/ocn_search/migrate');
		$this->model_extension_ocn_search_migrate->run();

		$this->load->model('setting/setting');

		if (!$this->model_setting_setting->getSetting(Settings::GROUP, 0)) {
			$this->model_setting_setting->editSetting(Settings::GROUP, array_map('strval', Settings::defaultSettings()), 0);
		}
	}
}
