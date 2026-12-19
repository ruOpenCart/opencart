<?php
namespace Opencart\Install\Controller\Common;
/**
 * Class Header
 *
 * @package Opencart\Install\Controller\Common
 */
class Header extends \Opencart\System\Engine\Controller {
	/**
	 * Index
	 *
	 * @return string
	 */
	public function index(): string {
		$this->load->language('common/header');

		$data['title'] = $this->document->getTitle();
		$data['description'] = $this->document->getDescription();
		$data['base'] = HTTP_SERVER;
		$data['links'] = $this->document->getLinks();
		$data['styles'] = $this->document->getStyles();
		$data['scripts'] = $this->document->getScripts();

		$data['language'] = $this->load->controller('common/language');

		// Russian Edition: язык страницы, версия сборки и шаги установки в шапке.
		$code = (string)($this->request->get['language'] ?? $this->config->get('language_code'));
		$route = (string)($this->request->get['route'] ?? $this->config->get('action_default'));

		$data['lang'] = substr($code, 0, 2);
		$data['edition'] = defined('OCN_RE_VERSION') ? 'Russian Edition ' . OCN_RE_VERSION : '';
		$data['home'] = $this->url->link('install/step_1', 'language=' . $code);
		$data['text_close'] = $this->language->get('text_close');
		$data['text_request_error'] = $this->language->get('text_request_error');
		$data['text_steps'] = $this->language->get('text_steps');

		$current = preg_match('#^install/step_(\d)#', $route, $match) ? (int)$match[1] : 0;

		$data['steps'] = [];

		if ($current) {
			foreach (['text_step_license', 'text_step_check', 'text_step_config', 'text_step_finish'] as $index => $key) {
				$data['steps'][] = [
					'text'    => $this->language->get($key),
					'active'  => $index + 1 <= $current,
					'current' => $index + 1 == $current
				];
			}
		}

		return $this->load->view('common/header', $data);
	}
}
