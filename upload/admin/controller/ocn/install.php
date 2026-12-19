<?php
namespace Opencart\Admin\Controller\Ocn;
/**
 * Class Install
 *
 * Russian Edition: installs the extensions chosen in the store installer. Their own install code needs a
 * signed-in administrator, so install/ocn_install.php queues them and adds the event that calls this class
 * before the dashboard. The event and the queue are removed before the first extension is installed.
 *
 * @package Opencart\Admin\Controller\Ocn
 */
class Install extends \Opencart\System\Engine\Controller {
	/**
	 * Index
	 *
	 * Called using admin/controller/common/dashboard/before
	 *
	 * @param string            $route
	 * @param array<int, mixed> $args
	 *
	 * @return void
	 */
	public function index(string &$route = '', array &$args = []): void {
		$queue = $this->config->get('ocn_install_queue');

		if (!is_array($queue) || !$this->user->isLogged()) {
			return;
		}

		// Wait for an administrator who may install every extension of the queue.
		foreach ($queue as $item) {
			if (!$this->user->hasPermission('modify', 'extension/' . $item['type'])) {
				return;
			}
		}

		// Two tabs opened at once: only one of them gets the queue.
		$this->db->query("DELETE FROM `" . DB_PREFIX . "setting` WHERE `store_id` = '0' AND `code` = 'ocn_install' AND `key` = 'ocn_install_queue'");

		if (!$this->db->countAffected()) {
			return;
		}

		$this->load->model('setting/event');

		$this->model_setting_event->deleteEventByCode('ocn_install');

		$get = $this->request->get;

		foreach ($queue as $item) {
			$error = '';

			$this->request->get['extension'] = $item['extension'];
			$this->request->get['code'] = $item['code'];

			$this->response->setOutput('');

			try {
				// The same code as "Install" in the list of extensions.
				$this->load->controller('extension/' . $item['type'] . '.install');

				$json = json_decode($this->response->getOutput(), true);

				if (!isset($json['success'])) {
					$error = is_string($json['error'] ?? null) ? $json['error'] : 'no answer';
				}
			} catch (\Throwable $e) {
				$error = $e->getMessage() . ' in ' . $e->getFile() . ' on line ' . $e->getLine();
			}

			if ($error) {
				$this->log->write('Russian Edition: ' . $item['extension'] . ' was not installed after the store installation: ' . $error);
			}
		}

		$this->request->get = $get;

		// Permissions, events and the menu of the new extensions start working with the next request.
		$this->response->redirect($this->url->link('common/dashboard', 'user_token=' . $this->session->data['user_token'], true));
	}
}
