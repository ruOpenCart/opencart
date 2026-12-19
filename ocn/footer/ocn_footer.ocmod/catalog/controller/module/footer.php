<?php
namespace Opencart\Catalog\Controller\Extension\OcnFooter\Module;

use Opencart\System\Library\Extension\OcnFooter\FooterLink;

require_once dirname(__DIR__, 3) . '/system/library/footer_link.php';

/**
 * Class Footer
 *
 * The module prints nothing at its layout position. Layout modules run before common/footer, so it only
 * hands the settings of the first enabled instance to the footer through the config key "ocn_footer".
 * The footer is drawn by the theme (AI Simple reads the key) or, on other themes, by the event
 * catalog/view/common/footer/after (extension/ocn_footer/event/footer).
 *
 * @package Opencart\Catalog\Controller\Extension\OcnFooter\Module
 */
class Footer extends \Opencart\System\Engine\Controller {
	public function index(array $setting): string {
		// Layout modules run before common/footer. Use the first enabled one only.
		if ($this->config->get('ocn_footer')) {
			return '';
		}

		$language_id = (int)$this->config->get('config_language_id');
		$description = $setting['description'][$language_id] ?? [];
		$this->load->language('extension/ocn_footer/module/footer');
		$data = ['sections' => $setting['sections'] ?? []];
		foreach (['about_title', 'about', 'link', 'link_title', 'contacts_title', 'copyright'] as $field) {
			$data[$field] = $this->plain($description[$field] ?? '');
		}
		if (!FooterLink::valid($data['link'])) {
			$data['link'] = '';
		}
		$data['about_title'] = $data['about_title'] ?: $this->plain($this->config->get('config_name'));
		$data['contacts_title'] = $data['contacts_title'] ?: $this->language->get('text_ocn_footer_contacts');
		$data['copyright'] = str_replace('{year}', date('Y'), $data['copyright']);
		$data['phone'] = $this->plain($this->config->get('config_telephone'));
		$data['email'] = $this->plain($this->config->get('config_email'));
		$data['address'] = $this->plain($this->config->get('config_address'));
		$logo = $this->config->get('config_logo');
		$data['logo'] = !empty($setting['logo']) && $logo && is_file(DIR_IMAGE . $logo) ? 'image/' . $logo : '';
		$this->config->set('ocn_footer', $data);
		return '';
	}

	private function plain(?string $text): string {
		return trim(html_entity_decode($text ?? '', ENT_QUOTES, 'UTF-8'));
	}
}
