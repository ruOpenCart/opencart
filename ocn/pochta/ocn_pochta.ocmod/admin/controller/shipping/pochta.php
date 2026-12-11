<?php
namespace Opencart\Admin\Controller\Extension\OcnPochta\Shipping;
/**
 * Class Pochta
 *
 * Russian Post delivery (Extensions > Shipping): postal code of sending, the kinds of parcels,
 * the declared value, the parcel and the price.
 *
 * @package Opencart\Admin\Controller\Extension\OcnPochta\Shipping
 */
class Pochta extends \Opencart\System\Engine\Controller {
	/**
	 * Index
	 *
	 * @return void
	 */
	public function index(): void {
		$this->load->language('extension/ocn_pochta/shipping/pochta');

		$this->document->setTitle($this->language->get('heading_title'));

		$token = 'user_token=' . $this->session->data['user_token'];

		$data['breadcrumbs'] = [];

		$data['breadcrumbs'][] = [
			'text' => $this->language->get('text_home'),
			'href' => $this->url->link('common/dashboard', $token)
		];

		$data['breadcrumbs'][] = [
			'text' => $this->language->get('text_extension'),
			'href' => $this->url->link('marketplace/extension', $token . '&type=shipping')
		];

		$data['breadcrumbs'][] = [
			'text' => $this->language->get('heading_title'),
			'href' => $this->url->link('extension/ocn_pochta/shipping/pochta', $token)
		];

		$data['save'] = $this->url->link('extension/ocn_pochta/shipping/pochta.save', $token);
		$data['back'] = $this->url->link('marketplace/extension', $token . '&type=shipping');

		$config = $this->getPackageConfig();

		foreach ($config['ocn_pochta_settings'] as $key => $value) {
			$data[$key] = $this->config->has($key) ? $this->config->get($key) : $value;
		}

		$data['kinds'] = [];

		foreach (array_keys($config['ocn_pochta_kinds']) as $kind) {
			$data['kinds'][] = [
				'kind'   => $kind,
				'name'   => $this->language->get('text_kind_' . $kind),
				'help'   => $this->language->get('help_kind_' . $kind),
				'status' => $data['shipping_pochta_kind_' . $kind]
			];
		}

		$this->load->model('localisation/tax_class');

		$data['tax_classes'] = $this->model_localisation_tax_class->getTaxClasses();

		$this->load->model('localisation/geo_zone');

		$data['geo_zones'] = $this->model_localisation_geo_zone->getGeoZones();

		$data['header'] = $this->load->controller('common/header');
		$data['column_left'] = $this->load->controller('common/column_left');
		$data['footer'] = $this->load->controller('common/footer');

		$this->response->setOutput($this->load->view('extension/ocn_pochta/shipping/pochta', $data));
	}

	/**
	 * Save. The postal code of sending is checked by the calculator.
	 *
	 * @return void
	 */
	public function save(): void {
		$this->load->language('extension/ocn_pochta/shipping/pochta');

		$json = [];

		$warning = '';

		if (!$this->user->hasPermission('modify', 'extension/ocn_pochta/shipping/pochta')) {
			$json['error']['warning'] = $this->language->get('error_permission');
		}

		$post = $this->request->post;

		$config = $this->getPackageConfig();

		$setting = [];

		foreach ($config['ocn_pochta_settings'] as $key => $value) {
			$setting[$key] = trim((string)($post[$key] ?? ''));
		}

		foreach (array_merge(['status', 'declared', 'period'], array_map(fn(string $kind): string => 'kind_' . $kind, array_keys($config['ocn_pochta_kinds']))) as $key) {
			$setting['shipping_pochta_' . $key] = !empty($post['shipping_pochta_' . $key]) ? '1' : '0';
		}

		foreach (['sort_order', 'tax_class_id', 'geo_zone_id'] as $key) {
			$setting['shipping_pochta_' . $key] = (string)(int)$setting['shipping_pochta_' . $key];
		}

		if (!preg_match('/^[1-9]\d{5}$/', $setting['shipping_pochta_from'])) {
			$json['error']['from'] = $this->language->get('error_from');
		}

		foreach (['weight', 'length', 'width', 'height'] as $key) {
			if (!preg_match('/^\d{1,6}$/', $setting['shipping_pochta_' . $key]) || !(int)$setting['shipping_pochta_' . $key]) {
				$json['error'][$key] = $this->language->get('error_' . $key);
			}
		}

		foreach (['markup_percent', 'markup_fixed', 'free_total'] as $key) {
			$value = str_replace(',', '.', $setting['shipping_pochta_' . $key]);

			if ($value === '') {
				$value = '0';
			}

			if (!is_numeric($value) || ($key == 'free_total' && (float)$value < 0)) {
				$json['error'][$key] = $this->language->get('error_number');
			}

			$setting['shipping_pochta_' . $key] = $value;
		}

		// A postal code the calculator does not know: a parcel to the same office is refused.
		if (!isset($json['error'])) {
			$tariff = new \Opencart\System\Library\Extension\OcnPochta\Tariff($this->cache);

			if ($tariff->calculate($config['ocn_pochta_kinds']['parcel']['plain'], $setting['shipping_pochta_from'], $setting['shipping_pochta_from'], 1000) === null) {
				if ($tariff->getErrorCode() == 'tariff') {
					$json['error']['from'] = sprintf($this->language->get('error_from_unknown'), explode('; ', $tariff->getError())[0]);
				} else {
					$warning = sprintf($this->language->get('error_connection'), $tariff->getError());
				}
			}
		}

		if (!isset($json['error'])) {
			$this->load->model('setting/setting');

			$this->model_setting_setting->editSetting('shipping_pochta', $setting);

			$json['success'] = $this->language->get('text_success') . ($warning !== '' ? ' ' . $warning : '');
		}

		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($json));
	}

	/**
	 * Install: the settings by default; the method is off until it is turned on.
	 *
	 * @return void
	 */
	public function install(): void {
		if (!$this->user->hasPermission('modify', 'extension/shipping')) {
			return;
		}

		$this->load->model('setting/setting');

		$this->model_setting_setting->editSetting('shipping_pochta', $this->getPackageConfig()['ocn_pochta_settings']);
	}

	/**
	 * Kinds and settings of the package.
	 *
	 * @return array<string, mixed>
	 */
	private function getPackageConfig(): array {
		$_ = [];

		require DIR_EXTENSION . 'ocn_pochta/system/config/pochta.php';

		return $_;
	}
}
