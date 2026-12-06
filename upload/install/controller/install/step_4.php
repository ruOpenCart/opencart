<?php
namespace Opencart\Install\Controller\Install;
/**
 * Class Step4
 *
 * @package Opencart\Install\Controller\Install
 */
class Step4 extends \Opencart\System\Engine\Controller {
	/**
	 * Index
	 *
	 * @return void
	 */
	public function index(): void {
		$this->load->language('install/step_4');

		$this->document->setTitle($this->language->get('heading_title'));

		$data['heading_title'] = $this->language->get('heading_title');

		$data['text_step_4'] = $this->language->get('text_step_4');
		$data['text_catalog'] = $this->language->get('text_catalog');
		$data['text_admin'] = $this->language->get('text_admin');
		// Russian Edition: links to the ruOpenCart community instead of the opencart.com promotion
		$data['text_forum'] = $this->language->get('text_forum');
		$data['text_forum_description'] = $this->language->get('text_forum_description');
		$data['text_forum_visit'] = $this->language->get('text_forum_visit');

		$data['text_github'] = $this->language->get('text_github');
		$data['text_github_description'] = $this->language->get('text_github_description');
		$data['text_github_visit'] = $this->language->get('text_github_visit');

		$data['error_warning'] = $this->language->get('error_warning');

		$data['footer'] = $this->load->controller('common/footer');
		$data['header'] = $this->load->controller('common/header');

		$this->response->setOutput($this->load->view('install/step_4', $data));
	}
}
