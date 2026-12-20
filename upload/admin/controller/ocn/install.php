<?php
namespace Opencart\Admin\Controller\Ocn;

use Opencart\System\Engine\Action;
use Opencart\System\Library\Response;

/**
 * Runs before the dashboard. The original installer writes a plain list. After
 * the first attempt the same setting holds a checkpoint, including unfinished work.
 */
class Install extends \Opencart\System\Engine\Controller {
	private const QUEUE = "`store_id` = 0 AND `code` = 'ocn_install' AND `key` = 'ocn_install_queue'";
	private string $confirmed = '';
	private string $message = '';

	public function index(string &$route = '', array &$args = []): void {
		$token = $this->session->data['user_token'] ?? '';

		if ($route !== 'common/dashboard' || !$this->user->isLogged() || !$token || $token !== ($this->request->get['user_token'] ?? null)) {
			return;
		}

		// Named locks survive the implicit commits of CREATE TABLE in package installers.
		$lock = 'ocn_install_' . sha1(DB_DATABASE . ':' . DB_PREFIX);
		$locked = false;
		$redirect = false;

		try {
			$locked = (int)$this->db->query("SELECT GET_LOCK('" . $lock . "', 0) AS acquired")->row['acquired'] === 1;

			if (!$locked) {
				$this->notice('busy');
				return;
			}

			$redirect = $this->process();
		} catch (\Throwable $e) {
			$this->failure('queue', $e);
			$this->notice('error');
		} finally {
			if ($locked) {
				$this->db->query("SELECT RELEASE_LOCK('" . $lock . "')");
			}
		}

		// Refresh permissions and events once per attempt. Never redirect on a status page.
		if ($redirect) {
			$this->response->redirect($this->url->link('common/dashboard', 'user_token=' . $token, true));
		}
	}

	private function process(): bool {
		// A parallel request may have loaded stale config before it acquired the lock.
		$row = $this->db->query("SELECT `value` FROM `" . DB_PREFIX . "setting` WHERE " . self::QUEUE)->row;

		if (!$row) {
			return false;
		}

		$state = json_decode($row['value'], true, 16, JSON_THROW_ON_ERROR);
		$first = array_is_list($state);

		if ($first) {
			$state = ['pending' => $state, 'done' => []];
		} elseif (!is_array($state['pending'] ?? null) || !is_array($state['done'] ?? null) || empty($state['attempt'])) {
			throw new \RuntimeException('Invalid installation checkpoint');
		}

		foreach ($state['pending'] as $item) {
			if (!preg_match('/^ocn_[a-z0-9_]+$/D', $item['extension']) || !preg_match('/^[a-z0-9_]+$/D', $item['code']) ||
				!preg_match('/^[a-z_]+$/D', $item['type']) || !is_file(dirname(__DIR__) . '/extension/' . $item['type'] . '.php')) {
				throw new \RuntimeException('Unexpected package route');
			}

			foreach (['access', 'modify'] as $permission) {
				if (!$this->user->hasPermission($permission, 'extension/' . $item['type'])) {
					$this->notice('permission');
					return false;
				}
			}
		}

		if (!$state['pending']) {
			$this->load->model('setting/event');
			$this->model_setting_event->deleteEventByCode('ocn_install');
			$this->db->query("DELETE FROM `" . DB_PREFIX . "setting` WHERE " . self::QUEUE);
			$this->notice('success', $state);
			return false;
		}

		$this->load->model('setting/extension');
		$this->load->model('user/user_group');

		// A terminated process may have left the core registration behind.
		if (isset($state['running'])) {
			$this->undoRegistration($state['running']);
			unset($state['running']);
			$this->save($state);
		}

		$retry = $this->request->post['ocn_retry'] ?? '';

		if (!$first && (($this->request->server['REQUEST_METHOD'] ?? '') !== 'POST' ||
			!is_string($retry) || !hash_equals($state['attempt'], $retry))) {
			$this->notice('pending', $state);
			return false;
		}

		$state['attempt'] = bin2hex(random_bytes(16));
		$this->save($state);

		foreach ($state['pending'] as $id => $item) {
			$owner = $this->model_setting_extension->getExtensionByCode($item['type'], $item['code']);

			if ($owner && $owner['extension'] !== $item['extension']) {
				$this->log->write('Russian Edition: extension code already in use for ' . $item['extension']);
				continue;
			}

			// A package installed manually in the meantime must not run a second time.
			if (!$owner) {
				$state['running'] = $this->snapshot($item);
				$this->save($state);

				try {
					$this->installPackage($item);
				} catch (\Throwable $e) {
					$this->failure($item['extension'], $e);
					$this->undoRegistration($state['running']);
					unset($state['running']);
					$this->save($state);
					continue;
				}
			}

			unset($state['running'], $state['pending'][$id]);
			$state['done'][] = $item['extension'];
			$this->save($state);
		}

		return true;
	}

	private function save(array $state): void {
		$value = json_encode($state, JSON_THROW_ON_ERROR);
		$this->db->query("UPDATE `" . DB_PREFIX . "setting` SET `value` = '" . $this->db->escape($value) . "' WHERE " . self::QUEUE);

		if ($this->db->countAffected() !== 1) {
			throw new \RuntimeException('Installation checkpoint not saved');
		}
	}

	private function installPackage(array $item): void {
		$get = $this->request->get;
		$response = $this->response;
		$route = 'extension/' . $item['extension'] . '/' . $item['type'] . '/' . $item['code'] . '.install';
		$trigger = 'controller/' . $route . '/after';
		$this->confirmed = '';
		$this->event->register($trigger, new Action('ocn/install.confirm'));

		try {
			// Match the native installer request for packages checking their calling route.
			$this->request->get['route'] = 'extension/' . $item['type'] . '.install';
			$this->request->get['extension'] = $item['extension'];
			$this->request->get['code'] = $item['code'];
			$this->response = new Response();
			$this->load->controller('extension/' . $item['type'] . '.install');
			$json = json_decode($this->response->getOutput(), true);
			$owner = $this->model_setting_extension->getExtensionByCode($item['type'], $item['code']);

			// Core can report success even if the nested install method was not callable.
			if (!isset($json['success']) || isset($json['error']) || $this->confirmed !== $route || ($owner['extension'] ?? '') !== $item['extension']) {
				throw new \RuntimeException('Incomplete package installation');
			}
		} finally {
			$this->event->unregister($trigger, 'ocn/install.confirm');
			$this->request->get = $get;
			$this->response = $response;
		}
	}

	public function confirm(string &$route, array &$args, mixed &$output): void {
		if (!$output instanceof \Throwable && $output !== false && !(is_array($output) && isset($output['error']))) {
			$this->confirmed = $route;
		}
	}

	private function snapshot(array $item): array {
		$group = (int)$this->user->getGroupId();
		$permission = $this->model_user_user_group->getUserGroup($group)['permission'];
		$before = [];
		$prefix = 'extension/' . $item['extension'] . '/';

		foreach (['access', 'modify'] as $type) {
			$before[$type] = array_values(array_filter($permission[$type] ?? [], static fn(string $path): bool => str_starts_with($path, $prefix)));
		}

		$events = $this->db->query("SELECT MAX(`event_id`) AS last_id FROM `" . DB_PREFIX . "event`")->row;

		return $item + ['group' => $group, 'before' => $before, 'last_event' => (int)$events['last_id']];
	}

	// Never call uninstall(): it can delete user data and settings. Only undo newly
	// registered routes, permissions and handlers for the failed package.
	private function undoRegistration(array $item): void {
		$extension = $this->db->escape($item['extension']);
		$type = $this->db->escape($item['type']);
		$code = $this->db->escape($item['code']);
		$route = 'extension/' . $item['extension'] . '/' . $item['type'] . '/' . $item['code'];

		$this->db->query("DELETE FROM `" . DB_PREFIX . "extension` WHERE `extension` = '" . $extension . "' AND `type` = '" . $type . "' AND `code` = '" . $code . "'");
		$this->db->query("DELETE FROM `" . DB_PREFIX . "event` WHERE `event_id` > " . (int)$item['last_event'] . " AND LOCATE('extension/" . $extension . "/', `action`) = 1");

		if (isset($item['before'])) {
			$group = (int)$item['group'];
			$current = $this->model_user_user_group->getUserGroup($group)['permission'];
			foreach (['access', 'modify'] as $kind) {
				foreach (array_diff($current[$kind] ?? [], $item['before'][$kind]) as $path) {
					if (str_starts_with($path, 'extension/' . $item['extension'] . '/')) {
						$this->model_user_user_group->removePermission($group, $kind, $path);
					}
				}
			}
			return;
		}

		// Checkpoints from earlier RE builds tracked only the main route.
		foreach ($item['added'] as $permission) {
			$this->model_user_user_group->removePermission((int)$item['group'], $permission, $route);
		}
	}

	private function failure(string $package, \Throwable $error): void {
		// Exception messages may contain SQL, database credentials or a user token.
		$this->log->write('Russian Edition: ' . $package . ' failed, ' . get_class($error) . ' in ' . basename($error->getFile()) . ':' . $error->getLine());
	}

	private function notice(string $status, array $state = []): void {
		$this->load->language('ocn/install', 'ocn_install');
		$escape = static fn(string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
		$text = $this->language->get('ocn_install_' . $status);
		$level = $status === 'success' ? 'success' : ($status === 'busy' ? 'info' : 'warning');
		$html = '<div class="container-fluid" id="ocn-install-result"><div class="alert alert-' . $level . '" role="alert">' . $escape($text);

		if (!empty($state['done'])) {
			$html .= '<div>' . $escape($this->language->get('ocn_install_done') . ' ' . implode(', ', $state['done'])) . '</div>';
		}

		if ($status === 'pending') {
			$html .= '<div>' . $escape($this->language->get('ocn_install_remaining') . ' ' . implode(', ', array_column($state['pending'], 'extension'))) . '</div>';
			$url = $this->url->link('common/dashboard', 'user_token=' . $this->session->data['user_token'], true);
			$html .= '<form action="' . $escape($url) . '" method="post" class="mt-2"><input type="hidden" name="ocn_retry" value="' . $escape($state['attempt']) . '"/>';
			$html .= '<button type="submit" class="btn btn-primary">' . $escape($this->language->get('ocn_install_retry')) . '</button></form>';
		}

		$this->message = $html . '</div></div>';
		$this->event->register('view/common/dashboard/after', new Action('ocn/install.banner'));
	}

	public function banner(string &$route, array &$data, string &$output): void {
		$marker = '<div id="content">';
		$output = str_replace($marker, $marker . $this->message, $output);
	}
}
