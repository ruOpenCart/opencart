<?php
namespace Opencart\Admin\Controller\Extension\OcnSecurity\Other;

use Opencart\System\Library\Extension\OcnSecurity\Security as Settings;

require_once DIR_EXTENSION . 'ocn_security/system/library/security.php';

/**
 * Class Security
 *
 * Settings of the password reset protection (Extensions > Extensions > Other).
 *
 * @package Opencart\Admin\Controller\Extension\OcnSecurity\Other
 */
class Security extends \Opencart\System\Engine\Controller {
	private const ROUTE = 'extension/ocn_security/other/security';
	// AI Simple 4.1.6.0 had no settings, no installation record and no history for this module, so there is nothing to adopt.
	private const HISTORY_KIND = 'security';
	private const HISTORY_SOURCE = ['type' => 'setting', 'group' => Settings::GROUP, 'stores' => false];
	private const SETUP = ['legacy_kinds' => []];

	/**
	 * Index
	 *
	 * @return void
	 */
	public function index(): void {
		$this->load->language('extension/ocn_security/other/security');
		$this->load->language('extension/ocn_security/kit/settings_history');

		if ($this->user->hasPermission('modify', self::ROUTE)) {
			// Finishes the setup after files were replaced in place: the event, the default settings, the menu.
			$this->load->model('extension/ocn_security/kit/setup');
			$this->model_extension_ocn_security_kit_setup->ensure(self::SETUP);
			$this->setup();
		}

		$this->document->setTitle($this->language->get('heading_title'));

		$token = 'user_token=' . $this->session->data['user_token'];

		$data['breadcrumbs'] = [];

		$data['breadcrumbs'][] = [
			'text' => $this->language->get('text_home'),
			'href' => $this->url->link('common/dashboard', $token)
		];

		$data['breadcrumbs'][] = [
			'text' => $this->language->get('text_extension'),
			'href' => $this->url->link('marketplace/extension', $token . '&type=other')
		];

		$data['breadcrumbs'][] = [
			'text' => $this->language->get('heading_title'),
			'href' => $this->url->link(self::ROUTE, $token)
		];

		$data['save'] = $this->url->link(self::ROUTE . '.save', $token);
		$data['back'] = $this->url->link('marketplace/extension', $token . '&type=other');

		$this->load->model('setting/setting');

		$data += Settings::fromStored($this->model_setting_setting->getSetting(Settings::GROUP, 0));

		$this->load->model('extension/ocn_security/kit/version');
		$data['version_panel'] = $this->model_extension_ocn_security_kit_version->panel(self::ROUTE);

		$view = DIR_EXTENSION . 'ocn_security/admin/view/';
		$data['script_revision'] = filemtime($view . 'javascript/security.js');
		$data['settings_history_revision'] = filemtime($view . 'javascript/kit/settings-history.js');
		$data['settings_history_url'] = $this->url->link(self::ROUTE . '.settingsHistory', $token);
		$data['ranges'] = Settings::RANGES;
		$this->document->addStyle('../extension/ocn_security/admin/view/stylesheet/security.css?v=' . filemtime($view . 'stylesheet/security.css'));
		$this->document->addStyle('../extension/ocn_security/admin/view/stylesheet/kit/settings-history.css?v=' . filemtime($view . 'stylesheet/kit/settings-history.css'));

		$data['header'] = $this->load->controller('common/header');
		$data['column_left'] = $this->load->controller('common/column_left');
		$data['footer'] = $this->load->controller('common/footer');

		$this->response->setOutput($this->load->view('extension/ocn_security/other/security', $data));
	}

	/**
	 * Save
	 *
	 * @return void
	 */
	public function save(): void {
		$this->load->language('extension/ocn_security/other/security');

		$json = [];

		if (!$this->user->hasPermission('modify', self::ROUTE)) {
			$json['error']['warning'] = $this->language->get('error_permission');
		}

		$post = $this->request->post;
		$settings = [Settings::GROUP . '_status' => !empty($post['status']) ? '1' : '0'];

		foreach (Settings::RANGES as $key => [$min, $max]) {
			$settings[Settings::GROUP . '_' . $key] = is_scalar($post[$key] ?? null) ? trim((string)$post[$key]) : '';
		}

		foreach (Settings::invalid($settings) as $key) {
			$json['error'][$key] = sprintf($this->language->get('error_range'), Settings::RANGES[$key][0], Settings::RANGES[$key][1]);
		}

		if (!$json) {
			$this->load->model('setting/setting');
			$this->load->model('extension/ocn_security/kit/settings_history');

			$before = $this->model_extension_ocn_security_kit_settings_history->read(self::HISTORY_KIND, 0, self::HISTORY_SOURCE);

			// Whole numbers only: strings are stored as typed, without a leading zero.
			foreach (array_keys(Settings::RANGES) as $key) {
				$settings[Settings::GROUP . '_' . $key] = (string)(int)$settings[Settings::GROUP . '_' . $key];
			}

			$this->model_setting_setting->editSetting(Settings::GROUP, $settings, 0);
			$this->model_extension_ocn_security_kit_settings_history->record(self::HISTORY_KIND, 0, $before, self::HISTORY_SOURCE);

			$json['success'] = $this->language->get('text_success');
		}

		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($json));
	}

	public function settingsHistory(): void {
		$this->load->model('extension/ocn_security/kit/settings_history');
		$this->model_extension_ocn_security_kit_settings_history->handle(self::HISTORY_KIND, self::HISTORY_SOURCE + [
			// A restored copy must pass the same checks as the form.
			'validate' => fn(array $data, int $id): array => Settings::invalid($data) ? [$this->language->get('error_restore')] : []
		]);
	}

	public function release(): void {
		$this->load->model('extension/ocn_security/kit/version');
		$this->model_extension_ocn_security_kit_version->endpoint(self::ROUTE);
	}

	/**
	 * Called by Extensions > Extensions > Other after OpenCart registered the extension and granted the route to the user's group.
	 *
	 * @return void
	 */
	public function install(): void {
		if ($this->user->hasPermission('modify', 'extension/other')) {
			$this->load->model('extension/ocn_security/kit/setup');
			$this->model_extension_ocn_security_kit_setup->install(self::SETUP);
			$this->setup();
		}
	}

	/**
	 * Uninstall
	 *
	 * OpenCart has already deleted the settings. The counters in the cache directory expire by themselves.
	 *
	 * @return void
	 */
	public function uninstall(): void {
		if ($this->user->hasPermission('modify', 'extension/other')) {
			$this->load->model('setting/event');
			$this->model_setting_event->deleteEventByCode(Settings::EVENT);
			$this->load->model('extension/ocn_security/kit/setup');
			$this->model_extension_ocn_security_kit_setup->uninstall();
		}
	}

	/**
	 * The storefront event and the default settings. Idempotent: install() and every open of the editor run it.
	 */
	private function setup(): void {
		$this->load->model('setting/event');

		if (!$this->model_setting_event->getEventByCode(Settings::EVENT)) {
			$this->model_setting_event->addEvent([
				'code'        => Settings::EVENT,
				'description' => 'OCN Security: password reset protection',
				'trigger'     => Settings::TRIGGER,
				'action'      => Settings::ACTION,
				'status'      => 1,
				'sort_order'  => 0
			]);
		}

		$this->load->model('setting/setting');

		// The protection was always on in AI Simple, so a store without settings starts with it on.
		if (!$this->model_setting_setting->getSetting(Settings::GROUP, 0)) {
			$this->model_setting_setting->editSetting(Settings::GROUP, array_map('strval', Settings::defaultSettings()), 0);
		}
	}
}
