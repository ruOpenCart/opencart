<?php
namespace Opencart\Admin\Controller\Marketplace;
/**
 * Class Extension
 *
 * @package Opencart\Admin\Controller\Marketplace
 */
class Extension extends \Opencart\System\Engine\Controller {
	/**
	 * Index
	 *
	 * @return void
	 */
	public function index(): void {
		$this->load->language('marketplace/extension');

		$this->document->setTitle($this->language->get('heading_title'));

		$data['breadcrumbs'] = [];

		$data['breadcrumbs'][] = [
			'text' => $this->language->get('text_home'),
			'href' => $this->url->link('common/dashboard', 'user_token=' . $this->session->data['user_token'])
		];

		$data['breadcrumbs'][] = [
			'text' => $this->language->get('heading_title'),
			'href' => $this->url->link('marketplace/extension', 'user_token=' . $this->session->data['user_token'])
		];

		$data['categories'] = [];

		// Extension
		$this->load->model('setting/extension');

		$files = glob(DIR_APPLICATION . 'controller/extension/*.php');

		foreach ($files as $file) {
			$extension = basename($file, '.php');

			$this->load->language('extension/' . $extension, $extension);

			if ($this->user->hasPermission('access', 'extension/' . $extension)) {
				$data['categories'][] = [
					'code' => $extension,
					'text' => $this->language->get($extension . '_heading_title') . ' (' . count(glob(DIR_EXTENSION . '*/admin/controller/' . $extension . '/*.php')) . ')',
					'href' => $this->url->link('extension/' . $extension, 'user_token=' . $this->session->data['user_token'])
				];
			}
		}

		// Only load a list the current administrator can access.
		$types = array_column($data['categories'], 'code');
		$type = $this->request->get['type'] ?? '';

		if (!in_array($type, $types, true)) {
			$type = in_array('module', $types, true) ? 'module' : ($types[0] ?? '');
		}

		$data['type'] = $type;
		$data['extension'] = $type !== '' ? $this->load->controller('extension/' . $type . '.getList') : '';

		$data['user_token'] = $this->session->data['user_token'];

		$data['header'] = $this->load->controller('common/header');
		$data['column_left'] = $this->load->controller('common/column_left');
		$data['footer'] = $this->load->controller('common/footer');

		$this->response->setOutput($this->load->view('marketplace/extension', $data));
	}
}
