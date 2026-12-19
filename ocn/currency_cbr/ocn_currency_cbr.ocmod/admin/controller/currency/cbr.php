<?php
namespace Opencart\Admin\Controller\Extension\OcnCurrencyCbr\Currency;

use Opencart\System\Library\Extension\OcnCurrencyCbr\Cbr as Rates;

/**
 * Class Cbr
 *
 * Exchange rates of the Bank of Russia (Extensions > Currency). The rates come from cbr.ru when
 * the refresh button of Localisation > Currencies or of this page is pressed, and by the
 * OpenCart cron while automatic updates are on in the store settings.
 *
 * @package Opencart\Admin\Controller\Extension\OcnCurrencyCbr\Currency
 */
class Cbr extends \Opencart\System\Engine\Controller {
	/**
	 * Index
	 *
	 * @return void
	 */
	public function index(): void {
		$this->load->language('extension/ocn_currency_cbr/currency/cbr');

		$this->document->setTitle($this->language->get('heading_title'));

		$token = 'user_token=' . $this->session->data['user_token'];

		$data['breadcrumbs'] = [];

		$data['breadcrumbs'][] = [
			'text' => $this->language->get('text_home'),
			'href' => $this->url->link('common/dashboard', $token)
		];

		$data['breadcrumbs'][] = [
			'text' => $this->language->get('text_extension'),
			'href' => $this->url->link('marketplace/extension', $token . '&type=currency')
		];

		$data['breadcrumbs'][] = [
			'text' => $this->language->get('heading_title'),
			'href' => $this->url->link('extension/ocn_currency_cbr/currency/cbr', $token)
		];

		$data['save'] = $this->url->link('extension/ocn_currency_cbr/currency/cbr.save', $token);
		$data['refresh'] = $this->url->link('extension/ocn_currency_cbr/currency/cbr.refresh', $token);
		$data['back'] = $this->url->link('marketplace/extension', $token . '&type=currency');

		$data['currency_cbr_status'] = $this->config->get('currency_cbr_status');
		$data['currency_cbr_markup'] = (string)(float)$this->config->get('currency_cbr_markup');

		// Where the store takes its rates from and whether the cron updates them.
		$settings = $this->url->link('setting/setting', $token);

		$data['engine'] = $this->config->get('config_currency_engine') == 'cbr';
		$data['text_engine'] = sprintf($this->language->get('text_engine'), $settings);
		$data['text_auto'] = sprintf($this->language->get($this->config->get('config_currency_auto') ? 'text_auto_on' : 'text_auto_off'), $settings, $this->url->link('marketplace/cron', $token));
		$data['text_state'] = $this->getState();

		$data['header'] = $this->load->controller('common/header');
		$data['column_left'] = $this->load->controller('common/column_left');
		$data['footer'] = $this->load->controller('common/footer');

		$this->response->setOutput($this->load->view('extension/ocn_currency_cbr/currency/cbr', $data));
	}

	/**
	 * Save
	 *
	 * @return void
	 */
	public function save(): void {
		$this->load->language('extension/ocn_currency_cbr/currency/cbr');

		$json = [];

		if (!$this->user->hasPermission('modify', 'extension/ocn_currency_cbr/currency/cbr')) {
			$json['error']['warning'] = $this->language->get('error_permission');
		}

		$markup = str_replace([',', ' '], ['.', ''], trim((string)($this->request->post['currency_cbr_markup'] ?? '0')));

		if ($markup === '') {
			$markup = '0';
		}

		if (!is_numeric($markup) || (float)$markup < -50 || (float)$markup > 50) {
			$json['error']['markup'] = $this->language->get('error_markup');
		}

		if (!$json) {
			$this->load->model('setting/setting');

			$setting = [
				'currency_cbr_status' => !empty($this->request->post['currency_cbr_status']) ? '1' : '0',
				'currency_cbr_markup' => (string)(float)$markup
			];

			// The last update stays.
			foreach (Rates::STATE as $key) {
				$setting[$key] = (string)$this->config->get($key);
			}

			$this->model_setting_setting->editSetting('currency_cbr', $setting);

			$json['success'] = $this->language->get('text_success');
		}

		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($json));
	}

	/**
	 * Refresh button of the page: the rates now, with the result.
	 *
	 * @return void
	 */
	public function refresh(): void {
		$this->load->language('extension/ocn_currency_cbr/currency/cbr');

		$json = [];

		if (!$this->user->hasPermission('modify', 'extension/ocn_currency_cbr/currency/cbr')) {
			$json['error'] = $this->language->get('error_permission');
		} elseif (!$this->config->get('currency_cbr_status')) {
			$json['error'] = $this->language->get('error_status');
		}

		if (!$json) {
			try {
				$result = Rates::update($this->registry, (string)$this->config->get('config_currency'));

				$json['success'] = sprintf($this->language->get('text_updated'), $this->formatDate($result['date']), implode(', ', $result['updated']));

				if ($result['missing']) {
					$json['success'] .= ' ' . sprintf($this->language->get('text_missing'), implode(', ', $result['missing']));
				}
			} catch (\RuntimeException $e) {
				$json['error'] = $this->getError($e->getCode(), $e->getMessage());
			}

			$json['state'] = $this->getState();
		}

		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($json));
	}

	/**
	 * Called by OpenCart while the Bank of Russia is the currency engine: by the refresh button
	 * of Localisation > Currencies and by the event admin_currency_* after a currency is added
	 * or edited and after any settings are saved. Saving the settings of another extension
	 * needs no rates, so only the refresh, a currency form and a new default currency of the
	 * store settings go to cbr.ru; a store whose server cannot reach it saves the rest at once.
	 *
	 * @param string $default code of the default currency
	 *
	 * @return void
	 */
	public function currency(string $default = ''): void {
		if (!$this->config->get('currency_cbr_status')) {
			return;
		}

		$default = $default ?: (string)$this->config->get('config_currency');

		$route = (string)($this->request->get['route'] ?? '');

		if ($route == 'setting/setting.save') {
			// The event of OpenCart 4.1 passes the default currency as it was before the save:
			// its check of the route is written for 4.0. The form has the new one.
			if (!empty($this->request->post['config_currency'])) {
				$default = (string)$this->request->post['config_currency'];
			}

			if ($this->config->get('currency_cbr_date') && $default == $this->config->get('currency_cbr_default')) {
				return;
			}
		} elseif ($route != 'localisation/currency.refresh' && $route != 'localisation/currency.save') {
			return;
		}

		try {
			Rates::update($this->registry, $default);
		} catch (\RuntimeException $e) {
			$this->log->write('Bank of Russia rates: ' . $e->getCode() . ' ' . $e->getMessage());
		}
	}

	/**
	 * Install: the settings by default.
	 *
	 * @return void
	 */
	public function install(): void {
		if ($this->user->hasPermission('modify', 'extension/currency')) {
			$_ = [];

			require DIR_EXTENSION . 'ocn_currency_cbr/system/config/cbr.php';

			$this->load->model('setting/setting');

			$this->model_setting_setting->editSetting('currency_cbr', $_['ocn_currency_cbr_settings']);
		}
	}

	/**
	 * Uninstall: if the store still takes its rates from the Bank of Russia, the engine goes back to
	 * the European Central Bank (when it is installed), so the currency page keeps working.
	 *
	 * @return void
	 */
	public function uninstall(): void {
		if (!$this->user->hasPermission('modify', 'extension/currency') || $this->config->get('config_currency_engine') != 'cbr') {
			return;
		}

		$this->load->model('setting/extension');

		foreach ($this->model_setting_extension->getExtensionsByType('currency') as $extension) {
			if ($extension['code'] == 'ecb') {
				$this->load->model('setting/setting');

				$this->model_setting_setting->editValue('config', 'config_currency_engine', 'ecb');

				break;
			}
		}
	}

	/**
	 * The last update or its error, as a line for the page.
	 *
	 * @return string
	 */
	private function getState(): string {
		$this->load->language('extension/ocn_currency_cbr/currency/cbr');

		$lines = [];

		// Read again: an update in this request has written them.
		$this->load->model('setting/setting');

		$state = $this->model_setting_setting->getSetting('currency_cbr');

		if (!empty($state['currency_cbr_date'])) {
			$lines[] = sprintf($this->language->get('text_state'), $this->formatDate((string)$state['currency_cbr_date']), date($this->language->get('datetime_format'), strtotime((string)$state['currency_cbr_time'])), htmlspecialchars((string)$state['currency_cbr_updated'], ENT_QUOTES, 'UTF-8'));
		} else {
			$lines[] = $this->language->get('text_state_none');
		}

		if (!empty($state['currency_cbr_error'])) {
			[$code, $time, $detail] = array_pad(explode('|', (string)$state['currency_cbr_error'], 3), 3, '');

			$lines[] = sprintf($this->language->get('text_state_error'), date($this->language->get('datetime_format'), strtotime($time)), $this->getError((int)$code, $detail));
		}

		return implode('<br/>', $lines);
	}

	/**
	 * Text of an error of the update.
	 *
	 * @param int    $code
	 * @param string $detail
	 *
	 * @return string
	 */
	private function getError(int $code, string $detail): string {
		$keys = [
			Rates::ERROR_CONNECT => 'error_connect',
			Rates::ERROR_HTTP    => 'error_http',
			Rates::ERROR_FORMAT  => 'error_format',
			Rates::ERROR_DEFAULT => 'error_default'
		];

		return sprintf($this->language->get($keys[$code] ?? 'error_format'), htmlspecialchars($detail, ENT_QUOTES, 'UTF-8'));
	}

	/**
	 * Date of the rates as the admin language writes dates.
	 *
	 * @param string $date Y-m-d
	 *
	 * @return string
	 */
	private function formatDate(string $date): string {
		return date($this->language->get('date_format_short'), strtotime($date));
	}
}
