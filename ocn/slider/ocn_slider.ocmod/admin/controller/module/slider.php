<?php
namespace Opencart\Admin\Controller\Extension\OcnSlider\Module;
use Opencart\System\Library\Extension\OcnSlider\Slider as SliderData;
require_once DIR_EXTENSION . 'ocn_slider/system/library/slider.php';
/**
 * Class Slider
 *
 * @package Opencart\Admin\Controller\Extension\OcnSlider\Module
 */
class Slider extends \Opencart\System\Engine\Controller {
	private const ROUTE = 'extension/ocn_slider/module/slider';
	private const MODULE = 'ocn_slider.slider';
	// AI Simple 4.1.6.0 kept this slider's history under "slider:<module_id>"; the package adopts those rows.
	private const HISTORY_KIND = 'slider';
	private const HISTORY_SOURCE = ['type' => 'module', 'code' => self::MODULE];
	private const SETUP = ['legacy_kinds' => [self::HISTORY_KIND]];

	/**
	 * Index
	 *
	 * @return void
	 */
	public function index(): void {
		$this->load->language('extension/ocn_slider/module/slider');
		$this->load->language('extension/ocn_slider/kit/settings_history');

		if ($this->user->hasPermission('modify', self::ROUTE)) {
			// Finishes the setup after files were replaced in place, for example over a 4.1.6.0 package.
			$this->load->model('extension/ocn_slider/kit/setup');
			$this->model_extension_ocn_slider_kit_setup->ensure(self::SETUP);
		}

		$this->document->setTitle($this->language->get('heading_title'));

		$data['breadcrumbs'] = [];

		$data['breadcrumbs'][] = [
			'text' => $this->language->get('text_home'),
			'href' => $this->url->link('common/dashboard', 'user_token=' . $this->session->data['user_token'])
		];

		$data['breadcrumbs'][] = [
			'text' => $this->language->get('text_extension'),
			'href' => $this->url->link('marketplace/extension', 'user_token=' . $this->session->data['user_token'] . '&type=module')
		];

		if (!isset($this->request->get['module_id'])) {
			$data['breadcrumbs'][] = [
				'text' => $this->language->get('heading_title'),
				'href' => $this->url->link('extension/ocn_slider/module/slider', 'user_token=' . $this->session->data['user_token'])
			];
		} else {
			$data['breadcrumbs'][] = [
				'text' => $this->language->get('heading_title'),
				'href' => $this->url->link('extension/ocn_slider/module/slider', 'user_token=' . $this->session->data['user_token'] . '&module_id=' . $this->request->get['module_id'])
			];
		}

		if (!isset($this->request->get['module_id'])) {
			$data['save'] = $this->url->link('extension/ocn_slider/module/slider.save', 'user_token=' . $this->session->data['user_token']);
		} else {
			$data['save'] = $this->url->link('extension/ocn_slider/module/slider.save', 'user_token=' . $this->session->data['user_token'] . '&module_id=' . $this->request->get['module_id']);
		}

		$data['back'] = $this->url->link('marketplace/extension', 'user_token=' . $this->session->data['user_token'] . '&type=module');

		$module_info = [];

		if (isset($this->request->get['module_id'])) {
			$this->load->model('setting/module');

			$module_info = $this->model_setting_module->getModule((int)$this->request->get['module_id']);

			if (!is_array($module_info)) {
				$module_info = [];
			}
		}

		$data['preview'] = $this->url->link('extension/ocn_slider/module/slider.preview', 'user_token=' . $this->session->data['user_token']);
		$this->load->model('extension/ocn_slider/kit/version');
		$data['version_panel'] = $this->model_extension_ocn_slider_kit_version->panel(self::ROUTE);
		$data['module_id'] = (int)($this->request->get['module_id'] ?? 0);
		$data['code'] = $this->config->get('config_language_admin');
		$data['name'] = html_entity_decode($module_info['name'] ?? '', ENT_QUOTES, 'UTF-8');
		$data += SliderData::prepare(['slide' => []] + $module_info, 0, fn() => '');
		foreach (['status', 'arrows', 'dots', 'autoplay', 'pause'] as $key) {
			$data[$key] = (int)($module_info[$key] ?? 1);
		}
		$this->load->model('localisation/language');
		$data['languages'] = $this->model_localisation_language->getLanguages();
		$this->load->model('tool/image');
		$data['placeholder'] = $this->model_tool_image->resize('no_image.png', 100, 100);
		$rows = array_values(array_filter($module_info['slide'] ?? [], 'is_array'));
		usort($rows, static fn($a, $b) => ($a['sort_order'] ?? 0) <=> ($b['sort_order'] ?? 0));
		foreach ($rows as $row) {
			$row += ['enabled' => 1, 'align' => 'left', 'valign' => 'bottom', 'overlay' => 0];
			foreach (['image' => 'thumb', 'mobile_image' => 'mobile_thumb'] as $key => $thumb) {
				$path = html_entity_decode($row[$key] ?? '', ENT_QUOTES, 'UTF-8');
				$row[$thumb] = $path && is_file(DIR_IMAGE . $path) ? $this->model_tool_image->resize($path, 100, 100) : $data['placeholder'];
			}
			$data['slides'][] = $this->decode($row);
		}
		$data['slide_next'] = count($rows);
		$data['script_revision'] = filemtime(DIR_EXTENSION . 'ocn_slider/admin/view/javascript/slider.js');
		$kit = DIR_EXTENSION . 'ocn_slider/admin/view/';
		$data['preview_revision'] = filemtime($kit . 'javascript/kit/preview-panel.js');
		$data['settings_history_revision'] = filemtime($kit . 'javascript/kit/settings-history.js');
		$data['settings_history_url'] = $this->url->link(self::ROUTE . '.settingsHistory', 'user_token=' . $this->session->data['user_token']);
		$this->document->addStyle('../extension/ocn_slider/admin/view/stylesheet/slider.css?v=' . filemtime($kit . 'stylesheet/slider.css'));
		$this->document->addStyle('../extension/ocn_slider/admin/view/stylesheet/kit/settings-history.css?v=' . filemtime($kit . 'stylesheet/kit/settings-history.css'));

		$data['header'] = $this->load->controller('common/header');
		$data['column_left'] = $this->load->controller('common/column_left');
		$data['footer'] = $this->load->controller('common/footer');
		$this->response->setOutput($this->load->view('extension/ocn_slider/module/slider', $data));
	}

	// OpenCart encodes request strings before storage. Twig escapes editor values on output.
	private function decode(array $row): array {
		array_walk_recursive($row, static function (&$value) {
			if (is_string($value)) $value = html_entity_decode($value, ENT_QUOTES, 'UTF-8');
		});
		return $row;
	}

	public function preview(): void {
		$this->load->language('extension/ocn_slider/module/slider');
		if (!$this->user->hasPermission('modify', self::ROUTE)) {
			$this->response->setOutput($this->language->get('error_permission'));
			return;
		}
		$this->load->model('tool/image');
		$this->load->model('localisation/language');
		$post = $this->request->post;
		$id = (int)($post['preview_language_id'] ?? $this->config->get('config_language_id'));
		$code = $this->config->get('config_language_admin');
		foreach ($this->model_localisation_language->getLanguages() as $language) {
			if ((int)$language['language_id'] === $id) $code = $language['code'];
		}
		$dir = DIR_EXTENSION . 'ocn_slider/catalog/';
		$data = SliderData::prepare($post, $id, fn($path, $w, $h) => $this->model_tool_image->resize($path, $w, $h));
		$data['module'] = 0;
		$data['preview'] = ($post['preview_device'] ?? '') === 'mobile' ? 'mobile' : '';
		$_ = [];
		require $dir . 'language/en-gb/module/slider.php';
		if ($code !== 'en-gb' && is_file($dir . 'language/' . $code . '/module/slider.php')) {
			require $dir . 'language/' . $code . '/module/slider.php';
		}
		$this->template->addPath('extension/ocn_slider_preview', $dir . 'view/template/');
		$html = $data['slides'] ? $this->template->render('extension/ocn_slider_preview/module/slider', $data + $_) : $this->language->get('error_image');
		$base = htmlspecialchars(HTTP_CATALOG, ENT_QUOTES, 'UTF-8');
		$this->response->addHeader('Content-Type: text/html; charset=utf-8');
		$this->response->addHeader('Cache-Control: no-store');
		$this->response->setOutput('<!doctype html><html lang="' . $code . '"><head><meta charset="utf-8"><base href="' . $base . '">'
			. '<link rel="stylesheet" href="extension/ocn_slider/catalog/view/stylesheet/slider.css">'
			. '<link rel="stylesheet" href="' . htmlspecialchars(HTTP_SERVER, ENT_QUOTES, 'UTF-8') . 'view/stylesheet/fonts/fontawesome/css/all.min.css">'
			. '<style>*{box-sizing:border-box}body{margin:0;font:16px/1.5 system-ui;color:#1e293b}a{pointer-events:none}</style></head><body>'
			. $html . '<script src="extension/ocn_slider/catalog/view/javascript/slider.js"></script></body></html>');
	}

	public function settingsHistory(): void {
		$this->load->model('extension/ocn_slider/kit/settings_history');
		$this->model_extension_ocn_slider_kit_settings_history->handle(self::HISTORY_KIND, self::HISTORY_SOURCE);
	}

	public function release(): void {
		$this->load->model('extension/ocn_slider/kit/version');
		$this->model_extension_ocn_slider_kit_version->endpoint(self::ROUTE);
	}

	/** Called by Extensions > Modules after OpenCart registered the module and granted the route to the user's group. */
	public function install(): void {
		if ($this->user->hasPermission('modify', 'extension/module')) {
			$this->load->model('extension/ocn_slider/kit/setup');
			$this->model_extension_ocn_slider_kit_setup->install(self::SETUP);
		}
	}

	/** OpenCart has already deleted the slider instances and their layout assignments. */
	public function uninstall(): void {
		if ($this->user->hasPermission('modify', 'extension/module')) {
			$this->load->model('extension/ocn_slider/kit/setup');
			$this->model_extension_ocn_slider_kit_setup->uninstall();
		}
	}

	public function save(): void {
		$this->load->language('extension/ocn_slider/module/slider');
		$post = $this->request->post;
		$errors = [];
		$settings = ['name' => trim((string)($post['name'] ?? '')), 'slide' => []];
		if (!$this->user->hasPermission('modify', self::ROUTE)) {
			$errors['warning'] = $this->language->get('error_permission');
		}
		if (!oc_validate_length($settings['name'], 3, 64)) $errors['name'] = $this->language->get('error_name');
		foreach (SliderData::CHOICES as $key => $values) {
			$value = $post[$key] ?? $values[0];
			if (!in_array($value, $values, true)) $errors['warning'] ??= $this->language->get('error_settings');
			$settings[$key] = $value;
		}
		foreach (SliderData::SIZES as $key => [$default, $min, $max]) {
			$value = (int)($post[$key] ?? $default);
			if ($key === 'interval' && empty($post['autoplay']) && !$value) $value = $default;
			if ($value < $min || $value > $max) {
				if (in_array($key, ['width','height','interval'])) $errors[$key] = $this->language->get('error_' . $key);
				$errors['warning'] ??= $this->language->get('error_settings');
			}
			$settings[$key] = $value;
		}
		foreach (['status','arrows','dots','autoplay','pause','keyboard','progress','loop','shadow','full_width'] as $key) {
			$settings[$key] = (int)!empty($post[$key]);
		}
		foreach ($post['slide'] ?? [] as $slide) {
			if (!is_array($slide)) continue;
			$row = ['sort_order' => (int)($slide['sort_order'] ?? 0), 'description' => []];
			foreach (['image','mobile_image','link','link2','icon','icon2','color','background','button_color'] as $key) {
				$row[$key] = trim((string)($slide[$key] ?? ''));
			}
			foreach (['image','mobile_image'] as $key) {
				$path = html_entity_decode($row[$key], ENT_QUOTES, 'UTF-8');
				if (($path !== '' || $key === 'image') && !is_file(DIR_IMAGE . $path)) $errors['warning'] ??= $this->language->get('error_image');
			}
			foreach (['link','link2'] as $key) {
				if (oc_strlen($row[$key]) > 1024 || preg_match('~^(?!https?://)[a-z][a-z0-9+.-]*:~i', $row[$key])) $errors['warning'] ??= $this->language->get('error_link');
			}
			foreach (['enabled','hide_mobile','hide_tablet','hide_desktop'] as $key) $row[$key] = (int)!empty($slide[$key]);
			$row['align'] = in_array($slide['align'] ?? '', ['center','right'], true) ? $slide['align'] : 'left';
			$row['valign'] = in_array($slide['valign'] ?? '', ['top','center'], true) ? $slide['valign'] : 'bottom';
			$row['overlay'] = max(0, min(100, (int)($slide['overlay'] ?? 0)));
			foreach ($slide['description'] ?? [] as $id => $description) {
				foreach (['title','subtitle','text','button','button2'] as $key) {
					$text = trim((string)($description[$key] ?? ''));
					if (oc_strlen($text) > ($key === 'text' ? 2000 : 255)) $errors['warning'] ??= $this->language->get($key === 'text' ? 'error_text' : 'error_title');
					$row['description'][(int)$id][$key] = $text;
				}
			}
			$settings['slide'][] = $row;
		}
		if (!$settings['slide']) $errors['warning'] ??= $this->language->get('error_image');
		$id = (int)($post['module_id'] ?? $this->request->get['module_id'] ?? 0);
		$this->load->model('setting/module');
		if ($id && !in_array($id, array_column($this->model_setting_module->getModulesByCode(self::MODULE), 'module_id'))) {
			$errors['warning'] = $this->language->get('error_permission');
		}
		if ($errors) {
			$json = ['error' => $errors];
		} else {
			$this->load->model('extension/ocn_slider/kit/settings_history');
			$before = $this->model_extension_ocn_slider_kit_settings_history->read(self::HISTORY_KIND, $id, self::HISTORY_SOURCE);
			if ($id) $this->model_setting_module->editModule($id, $settings);
			else $id = $this->model_setting_module->addModule(self::MODULE, $settings);
			$this->model_extension_ocn_slider_kit_settings_history->record(self::HISTORY_KIND, $id, $before, self::HISTORY_SOURCE);
			$json = ['module_id' => $id, 'success' => $this->language->get('text_success')];
		}
		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($json));
	}
}
