<?php
namespace Opencart\Admin\Controller\Ocn;

class Tools extends \Opencart\System\Engine\Controller {
	private const ROUTE = 'ocn/tools';

	public function index(): void {
		$this->load->language(self::ROUTE);
		$this->document->setTitle($this->language->get('heading_title'));
		$modify = $this->user->hasPermission('modify', self::ROUTE);
		$post = $this->request->post;
		$action = $modify ? ($post['op'] ?? '') : '';
		$data = ['modify' => $modify, 'action' => $this->url->link(self::ROUTE, 'user_token=' . $this->session->data['user_token'])];
		$prefix = DB_PREFIX;
		$groups = [];

		foreach (glob(DIR_CACHE . 'cache.*') ?: [] as $file) {
			if (!is_link($file) && is_file($file) && preg_match('/^cache\.([a-zA-Z0-9_-]+)\./', basename($file), $match)) {
				$groups[$match[1]][] = $file;
			}
		}

		try {
			if ($action === 'clear' && isset($groups[$post['group']])) {
				foreach ($groups[$post['group']] as $file) {
					if (is_file($file) && !unlink($file)) throw new \RuntimeException();
				}
				unset($groups[$post['group']]);
			} elseif ($action === 'profile') {
				foreach (['admin','catalog'] as $side) {
					$path = DIR_CACHE . 're5.profile.' . $side;
					if (is_file($path)) unlink($path);
				}
				if (!touch(DIR_CACHE . 're5.timer')) throw new \RuntimeException();
			} elseif ($action === 'stop') {
				if (is_file(DIR_CACHE . 're5.timer')) unlink(DIR_CACHE . 're5.timer');
			} elseif ($action === 'defer') {
				$this->load->model('setting/setting');
				$this->model_setting_setting->editSetting('re_tools', ['re_tools_defer' => empty($post['defer']) ? 0 : 1]);
			} elseif ($action === 'images') {
				$this->images((int)($post['cursor'] ?? 0));
				return;
			} elseif ($action === 'preview' || $action === 'move') {
				$this->domain($data, $post);
			}

			if ($action && $action !== 'preview') $this->response->redirect($data['action']);
		} catch (\Throwable $error) {
			$data['failed'] = true;
		}

		foreach ($groups as $name => $files) {
			$data['groups'][] = ['name' => $name, 'count' => count($files), 'kb' => round(array_sum(array_map('filesize', $files)) / 1024, 1)];
		}

		$data['defer'] = $this->config->get('re_tools_defer');
		$data['store'] = HTTP_CATALOG;
		$data['cron'] = $this->db->query("SELECT code, cycle, date_modified FROM `{$prefix}cron` WHERE status = 1 ORDER BY date_modified LIMIT 100")->rows;
		$data['active'] = is_file(DIR_CACHE . 're5.timer') && filemtime(DIR_CACHE . 're5.timer') > time() - 300;

		foreach (['admin','catalog'] as $side) {
			$path = DIR_CACHE . 're5.profile.' . $side;
			if (is_file($path)) $data['profiles'][$side] = json_decode(file_get_contents($path), true);
		}

		foreach (['header','column_left','footer'] as $part) $data[$part] = $this->load->controller('common/' . $part);
		$this->response->setOutput($this->load->view(self::ROUTE, $data));
	}

	private function images(int $cursor): void {
		$this->load->model('tool/image');
		$rows = $this->db->query("SELECT product_id, image FROM `" . DB_PREFIX . "product` WHERE product_id > " . max(0, $cursor) . " ORDER BY product_id LIMIT 10")->rows;

		foreach ($rows as $row) {
			$file = $row['image'];
			$cursor = (int)$row['product_id'];
			if (!$file || !str_starts_with($file, 'catalog/') || str_contains($file, '..') || !preg_match('/\.(jpeg|jpg|png|gif|webp)$/i', $file)) continue;
			foreach (['product','thumb','popup'] as $kind) {
				$w = (int)$this->config->get('config_image_' . $kind . '_width');
				$h = (int)$this->config->get('config_image_' . $kind . '_height');
				if (min($w,$h) < 1 || max($w,$h) > 4096) continue;
				$target = DIR_IMAGE . 'cache/' . substr($file, 0, strrpos($file, '.')) . "-{$w}x{$h}." . pathinfo($file, PATHINFO_EXTENSION);
				if (is_file($target) && str_starts_with((string)realpath($target), DIR_IMAGE . 'cache/') && !is_link($target)) unlink($target);
				$this->model_tool_image->resize($file, $w, $h);
			}
		}

		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode(['cursor' => $cursor, 'done' => count($rows) < 10]));
	}

	private function domain(array &$data, array $post): void {
		if (!$this->user->hasPermission('modify', 'setting/setting') || !$this->user->hasPermission('modify', 'setting/store')) throw new \RuntimeException();
		$apply = $post['op'] === 'move';
		$from = rtrim(HTTP_CATALOG, '/') . '/';
		$to = rtrim(trim((string)($post['target'] ?? '')), '/') . '/';
		if (!preg_match('~^https://[a-z0-9.-]+(?::[0-9]+)?/(?:[a-z0-9_-]+/)*$~iD', $to) || !filter_var($to, FILTER_VALIDATE_URL) || $from === $to || str_starts_with($to, $from)) throw new \RuntimeException();
		$old = $this->db->escape($from);
		$new = $this->db->escape($to);
		$changes = [];
		if ($apply) $this->db->query('START TRANSACTION');
		try {
			foreach (['store'=>'url','product_description'=>'description','category_description'=>'description','information_description'=>'description','article_description'=>'description'] as $table => $field) {
				if ($table !== 'store' && !$this->user->hasPermission('modify', ($table === 'article_description' ? 'cms/' : 'catalog/') . explode('_', $table)[0])) throw new \RuntimeException();
				$name = DB_PREFIX . $table;
				$where = "INSTR(BINARY `$field`, '$old') > 0";
				$stats = $this->db->query("SELECT COUNT(*) AS total, BIT_XOR(CRC32(`$field`)) AS fingerprint FROM `$name` WHERE $where" . ($apply ? ' FOR UPDATE' : ''))->row;
				$changes[$table] = $stats;
			}

			$key = hash('sha256', json_encode([$from,$to,$changes]));
			if (!$apply) {
				$this->session->data['re_domain'] = $key;
				$data['changes'] = $changes;
				$data['target'] = $to;
				return;
			}
			if (empty($post['confirm']) || ($this->session->data['re_domain'] ?? '') !== $key) throw new \RuntimeException();
			unset($this->session->data['re_domain']);
			foreach ($changes as $table => $stats) {
				if (!$stats['total']) continue;
				$field = $table === 'store' ? 'url' : 'description';
				$this->db->query("UPDATE `" . DB_PREFIX . "$table` SET `$field` = REPLACE(`$field`, '$old', '$new') WHERE INSTR(BINARY `$field`, '$old') > 0");
			}
			$this->db->query('COMMIT');
			foreach (['store','product','category','information','article'] as $group) $this->cache->delete($group);
		} catch (\Throwable $e) {
			if ($apply) $this->db->query('ROLLBACK');
			throw $e;
		}
	}
}
