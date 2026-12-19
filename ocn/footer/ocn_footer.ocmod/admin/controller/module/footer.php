<?php
namespace Opencart\Admin\Controller\Extension\OcnFooter\Module;

use Opencart\System\Library\Extension\OcnFooter\FooterLink;

require_once dirname(__DIR__, 3) . '/system/library/footer_link.php';

/**
 * Class Footer
 *
 * @package Opencart\Admin\Controller\Extension\OcnFooter\Module
 */
class Footer extends \Opencart\System\Engine\Controller {
	private const ROUTE = 'extension/ocn_footer/module/footer';
	private const MODULE = 'ocn_footer.footer';
	private const EVENT = 'ocn_footer_storefront';
	// AI Simple 4.1.6.0 kept this module's history under "footer:<module_id>"; the package adopts those rows.
	private const HISTORY_KIND = 'footer';
	private const HISTORY_SOURCE = ['type' => 'module', 'code' => self::MODULE];
	private const SETUP = ['legacy_kinds' => [self::HISTORY_KIND]];
	private const SECTIONS = ['about', 'information', 'service', 'extra', 'account', 'contacts'];
	private const FIELDS = ['about_title' => 100, 'about' => 1000, 'link_title' => 100, 'link' => 1024, 'contacts_title' => 100, 'copyright' => 250];

	public function index(): void {
		$this->load->language(self::ROUTE);
		$this->load->language('extension/ocn_footer/kit/preview_panel');
		$this->load->language('extension/ocn_footer/kit/settings_history');
		$this->document->setTitle($this->language->get('heading_title'));

		if ($this->user->hasPermission('modify', self::ROUTE)) {
			// Moves the data of the Footer built into AI Simple, then finishes the setup after files were replaced in place.
			$this->load->model('extension/ocn_footer/migrate');
			$this->model_extension_ocn_footer_migrate->run();
			$this->load->model('extension/ocn_footer/kit/setup');
			$this->model_extension_ocn_footer_kit_setup->ensure(self::SETUP);
			$this->events();
		}

		$view = dirname(__DIR__, 2) . '/view/';
		$this->document->addStyle('../extension/ocn_footer/admin/view/stylesheet/footer.css?v=' . filemtime($view . 'stylesheet/footer.css'));
		$data['editor_version'] = filemtime($view . 'javascript/footer.js');
		$this->document->addStyle('../extension/ocn_footer/admin/view/stylesheet/kit/preview-panel.css?v=' . filemtime($view . 'stylesheet/kit/preview-panel.css'));
		$data['preview_version'] = filemtime($view . 'javascript/kit/preview-panel.js');
		$this->document->addStyle('../extension/ocn_footer/admin/view/stylesheet/kit/settings-history.css?v=' . filemtime($view . 'stylesheet/kit/settings-history.css'));
		$data['settings_history_version'] = filemtime($view . 'javascript/kit/settings-history.js');

		$this->load->model('setting/module');
		$this->load->model('extension/ocn_footer/footer');
		$this->load->model('localisation/language');
		$id = (int)($this->request->get['module_id'] ?? 0);
		$setting = $id && $this->model_extension_ocn_footer_footer->isFooter($id) ? $this->model_setting_module->getModule($id) : [];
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
		$data['sections'] = $setting['sections'] ?? ['information', 'service', 'extra', 'account'];
		$data['section_order'] = array_unique(array_merge($data['sections'], self::SECTIONS));
		$data['fields'] = self::FIELDS;
		$data['description'] = $setting['description'] ?? [];
		$data['logo'] = $setting['logo'] ?? 0;
		$data['store_name'] = $this->config->get('config_name');
		$data['store_logo'] = HTTP_CATALOG . 'image/' . $this->config->get('config_logo');
		$data['lang'] = $this->language->get('code');
		$data['languages'] = [];
		foreach ($this->model_localisation_language->getLanguages() as $language) {
			$base = $language['extension'] ? 'extension/' . $language['extension'] . '/' : '';
			$language['image'] = HTTP_CATALOG . $base . 'catalog/language/' . $language['code'] . '/' . $language['code'] . '.png';
			$data['languages'][] = $language;
		}

		$this->load->model('extension/ocn_footer/kit/version');
		$data['version_panel'] = $this->model_extension_ocn_footer_kit_version->panel(self::ROUTE);
		$data['settings_history_url'] = $this->url->link(self::ROUTE . '.settingsHistory', $token);

		$data['header'] = $this->load->controller('common/header');
		$data['column_left'] = $this->load->controller('common/column_left');
		$data['footer'] = $this->load->controller('common/footer');
		$this->response->setOutput($this->load->view(self::ROUTE, $data));
	}

	public function settingsHistory(): void {
		$this->load->model('extension/ocn_footer/kit/settings_history');
		$this->model_extension_ocn_footer_kit_settings_history->handle(self::HISTORY_KIND, self::HISTORY_SOURCE);
	}

	public function release(): void {
		$this->load->model('extension/ocn_footer/kit/version');
		$this->model_extension_ocn_footer_kit_version->endpoint(self::ROUTE);
	}

	/** Called by Extensions > Modules after OpenCart registered the module and granted the route to the user's group. */
	public function install(): void {
		if ($this->user->hasPermission('modify', 'extension/module')) {
			$this->load->model('extension/ocn_footer/kit/setup');
			$this->model_extension_ocn_footer_kit_setup->install(self::SETUP);
			$this->events();
			$this->load->model('extension/ocn_footer/migrate');
			$this->model_extension_ocn_footer_migrate->run();
		}
	}

	/** OpenCart has already deleted the instances and their layout assignments. */
	public function uninstall(): void {
		if ($this->user->hasPermission('modify', 'extension/module')) {
			$this->load->model('extension/ocn_footer/kit/setup');
			$this->model_extension_ocn_footer_kit_setup->uninstall();
			$this->load->model('setting/event');
			$this->model_setting_event->deleteEventByCode(self::EVENT);
		}
	}

	public function save(): void {
		$this->load->language(self::ROUTE);
		$this->load->model('extension/ocn_footer/footer');
		$this->response->addHeader('Content-Type: application/json');
		$post = $this->request->post;
		$id = (int)($this->request->get['module_id'] ?? $post['module_id'] ?? 0);
		if (!$this->user->hasPermission('modify', self::ROUTE) || ($id && !$this->model_extension_ocn_footer_footer->isFooter($id))) {
			$this->response->setOutput(json_encode(['error' => ['warning' => $this->language->get('error_permission')]]));
			return;
		}

		$errors = [];
		$setting = [
			'name' => $this->value($post['name'] ?? ''),
			'status' => (int)!empty($post['status']),
			'sections' => [],
			'logo' => (int)!empty($post['logo']),
			'description' => []
		];

		if (!oc_validate_length($this->decode($setting['name']), 3, 64)) {
			$errors['name'] = $this->language->get('error_name');
		}

		foreach (is_array($post['sections'] ?? null) ? $post['sections'] : [] as $section) {
			if (in_array($section, self::SECTIONS, true) && !in_array($section, $setting['sections'], true)) {
				$setting['sections'][] = $section;
			}
		}

		$this->load->model('localisation/language');
		foreach ($this->model_localisation_language->getLanguages() as $language) {
			$id_language = (int)$language['language_id'];
			foreach (self::FIELDS as $field => $limit) {
				$value = $this->value($post['description'][$id_language][$field] ?? '');
				$plain = $this->decode($value);
				$key = 'description[' . $id_language . '][' . $field . ']';
				if (oc_strlen($plain) > $limit) {
					$errors[$key] = sprintf($this->language->get('error_length'), $limit);
				} elseif ($field === 'link' && !FooterLink::valid($plain)) {
					$errors[$key] = $this->language->get('error_link');
				}
				$setting['description'][$id_language][$field] = $value;
			}
		}

		if ($errors) {
			$this->response->setOutput(json_encode(['error' => $errors]));
			return;
		}

		$this->load->model('setting/module');
		$this->load->model('extension/ocn_footer/kit/settings_history');
		$before = $this->model_extension_ocn_footer_kit_settings_history->read(self::HISTORY_KIND, $id, self::HISTORY_SOURCE);
		if ($id) {
			$this->model_setting_module->editModule($id, $setting);
		} else {
			$id = $this->model_setting_module->addModule(self::MODULE, $setting);
		}
		$this->model_extension_ocn_footer_kit_settings_history->record(self::HISTORY_KIND, $id, $before, self::HISTORY_SOURCE);
		$json = ['module_id' => $id, 'success' => $this->language->get('text_success')];
		if (!empty($post['close'])) {
			$json['redirect'] = $this->url->link('marketplace/extension', 'user_token=' . $this->session->data['user_token'] . '&type=module', true);
		}
		$this->response->setOutput(json_encode($json));
	}

	/** Storefront event: swaps the standard footer for the package's one. Idempotent, so it also repairs a package copied without installing. */
	private function events(): void {
		$this->load->model('setting/event');

		if (!$this->model_setting_event->getEventByCode(self::EVENT)) {
			$this->model_setting_event->addEvent([
				'code'        => self::EVENT,
				'description' => 'OCN: Footer replaces the standard footer with the footer module placed on the layout',
				'trigger'     => 'catalog/view/common/footer/after',
				'action'      => 'extension/ocn_footer/event/footer',
				'status'      => 1,
				'sort_order'  => 50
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
