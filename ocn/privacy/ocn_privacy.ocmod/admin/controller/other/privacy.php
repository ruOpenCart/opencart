<?php
namespace Opencart\Admin\Controller\Extension\OcnPrivacy\Other;
/**
 * Class Privacy
 *
 * Connection to opencart.com. While it is off, the admin sends nothing to opencart.com:
 * the marketplace and the upgrade check show a notice instead, the promotion block in the
 * extension lists is skipped.
 *
 * @package Opencart\Admin\Controller\Extension\OcnPrivacy\Other
 */
class Privacy extends \Opencart\System\Engine\Controller {
	/**
	 * Index
	 *
	 * @return void
	 */
	public function index(): void {
		$this->load->language('extension/ocn_privacy/other/privacy');

		$this->document->setTitle($this->language->get('heading_title'));

		$data['breadcrumbs'] = [];

		$data['breadcrumbs'][] = [
			'text' => $this->language->get('text_home'),
			'href' => $this->url->link('common/dashboard', 'user_token=' . $this->session->data['user_token'])
		];

		$data['breadcrumbs'][] = [
			'text' => $this->language->get('text_extension'),
			'href' => $this->url->link('marketplace/extension', 'user_token=' . $this->session->data['user_token'] . '&type=other')
		];

		$data['breadcrumbs'][] = [
			'text' => $this->language->get('heading_title'),
			'href' => $this->url->link('extension/ocn_privacy/other/privacy', 'user_token=' . $this->session->data['user_token'])
		];

		$data['save'] = $this->url->link('extension/ocn_privacy/other/privacy.save', 'user_token=' . $this->session->data['user_token']);
		$data['back'] = $this->url->link('marketplace/extension', 'user_token=' . $this->session->data['user_token'] . '&type=other');

		$data['other_privacy_status'] = $this->config->get('other_privacy_status');
		$data['other_privacy_opencart'] = $this->config->get('other_privacy_opencart');

		$data['header'] = $this->load->controller('common/header');
		$data['column_left'] = $this->load->controller('common/column_left');
		$data['footer'] = $this->load->controller('common/footer');

		$this->response->setOutput($this->load->view('extension/ocn_privacy/other/privacy', $data));
	}

	/**
	 * Save
	 *
	 * @return void
	 */
	public function save(): void {
		$this->load->language('extension/ocn_privacy/other/privacy');

		$json = [];

		if (!$this->user->hasPermission('modify', 'extension/ocn_privacy/other/privacy')) {
			$json['error'] = $this->language->get('error_permission');
		}

		if (!$json) {
			$this->load->model('setting/setting');

			$this->model_setting_setting->editSetting('other_privacy', [
				'other_privacy_status'   => !empty($this->request->post['other_privacy_status']) ? '1' : '0',
				'other_privacy_opencart' => !empty($this->request->post['other_privacy_opencart']) ? '1' : '0'
			]);

			// Promotion blocks fetched while the connection was on stay in the cache for a day.
			$this->cache->delete('promotion');

			$json['success'] = $this->language->get('text_success');
		}

		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($json));
	}

	/**
	 * Install
	 *
	 * Called by Extensions > Extensions > Other after the extension row and permissions are added.
	 *
	 * @return void
	 */
	public function install(): void {
		if (!$this->user->hasPermission('modify', 'extension/other')) {
			return;
		}

		$config = $this->getPackageConfig();

		$this->load->model('setting/event');

		foreach ($config['ocn_privacy_events'] as $event) {
			$this->model_setting_event->deleteEventByCode($event['code']);
			$this->model_setting_event->addEvent($event);
		}

		$this->load->model('setting/setting');

		$this->model_setting_setting->editSetting('other_privacy', $config['ocn_privacy_settings']);
	}

	/**
	 * Uninstall
	 *
	 * The settings are removed by Extensions > Extensions > Other.
	 *
	 * @return void
	 */
	public function uninstall(): void {
		if (!$this->user->hasPermission('modify', 'extension/other')) {
			return;
		}

		$this->load->model('setting/event');

		foreach ($this->getPackageConfig()['ocn_privacy_events'] as $event) {
			$this->model_setting_event->deleteEventByCode($event['code']);
		}
	}

	/**
	 * Event: before a controller that talks to opencart.com. Pages get a notice, AJAX calls a JSON error.
	 *
	 * @param string            $route
	 * @param array<int, mixed> $args
	 *
	 * @return void
	 */
	public function block(string &$route, array &$args): void {
		if (!$this->isBlocked()) {
			return;
		}

		$pos = strrpos($route, '.');
		$method = $pos !== false ? substr($route, $pos + 1) : 'index';

		$route = 'extension/ocn_privacy/other/privacy.' . (in_array($method, ['index', 'info'], true) ? 'notice' : 'error');
	}

	/**
	 * Event: before the promotion block of the extension lists.
	 *
	 * @param string            $route
	 * @param array<int, mixed> $args
	 *
	 * @return void
	 */
	public function promotion(string &$route, array &$args): void {
		if ($this->isBlocked()) {
			$route = 'extension/ocn_privacy/other/privacy.nothing';
		}
	}

	/**
	 * Page shown instead of a page that loads data from opencart.com.
	 *
	 * @return void
	 */
	public function notice(): void {
		$this->load->language('extension/ocn_privacy/other/privacy');

		$this->document->setTitle($this->language->get('text_notice_title'));

		$data['breadcrumbs'] = [];

		$data['breadcrumbs'][] = [
			'text' => $this->language->get('text_home'),
			'href' => $this->url->link('common/dashboard', 'user_token=' . $this->session->data['user_token'])
		];

		$data['text_notice'] = sprintf($this->language->get('text_notice'), $this->url->link('extension/ocn_privacy/other/privacy', 'user_token=' . $this->session->data['user_token']));

		$data['header'] = $this->load->controller('common/header');
		$data['column_left'] = $this->load->controller('common/column_left');
		$data['footer'] = $this->load->controller('common/footer');

		$this->response->setOutput($this->load->view('extension/ocn_privacy/other/privacy_notice', $data));
	}

	/**
	 * Answer to an AJAX call that would go to opencart.com.
	 *
	 * @return void
	 */
	public function error(): void {
		$this->load->language('extension/ocn_privacy/other/privacy');

		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode(['error' => $this->language->get('error_blocked')]));
	}

	/**
	 * Empty promotion block.
	 *
	 * @return string
	 */
	public function nothing(): string {
		return '';
	}

	/**
	 * @return bool
	 */
	private function isBlocked(): bool {
		return (bool)$this->config->get('other_privacy_status') && !$this->config->get('other_privacy_opencart');
	}

	/**
	 * Events and default settings, shared with the release build.
	 *
	 * @return array<string, mixed>
	 */
	private function getPackageConfig(): array {
		$_ = [];

		require(DIR_EXTENSION . 'ocn_privacy/system/config/privacy.php');

		return $_;
	}
}
