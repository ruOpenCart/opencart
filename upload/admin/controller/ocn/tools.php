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
		$data += json_decode($this->language->get('re_job_labels'), true, 8, JSON_THROW_ON_ERROR);
		$prefix = DB_PREFIX;
		$groups = [];
		$jobs = new \Opencart\System\Library\ReJobs($this->registry);
		$data['can_cancel'] = $modify && $this->user->hasPermission('modify', 'marketplace/cron');
		$data['can_domain'] = $modify && $this->user->hasPermission('modify','setting/setting') && $this->user->hasPermission('modify','setting/store');
		$data['skipped'] = $this->session->data['re_skipped'] ?? null;
		unset($this->session->data['re_skipped']);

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
			} elseif ($action === 'report' && $data['can_cancel']) {
				$this->load->model('setting/setting');
				$this->model_setting_setting->editSetting('re_report', ['re_report_enabled' => (int)!empty($post['enabled'])]);
			} elseif ($action === 'export') {
				$this->response->addHeader('Content-Type: application/json');
				$this->response->addHeader('Content-Disposition: attachment; filename="maintenance.json"');
				$this->response->setOutput(json_encode($jobs->recent(), JSON_THROW_ON_ERROR));
				return;
			} elseif (in_array($action,['images','warm','step','pause','resume','cancel','retry'],true)) {
				if (in_array($action,['cancel','pause'],true) && !$data['can_cancel']) throw new \RuntimeException();
				$jobs->run($action, (int)($post['id'] ?? 0), $this->user->getId());
			} elseif (in_array($action,['preview','move','undo'],true)) {
				$this->domain($data, $post);
			}

			if ($action && $action !== 'preview') $this->response->redirect($data['action']);
		} catch (\Throwable $error) {
			$data['failed'] = true;
		}

		foreach ($groups as $name => $files) {
			$data['groups'][] = ['name' => $name, 'count' => count($files), 'kb' => round(array_sum(array_map('filesize', $files)) / 1024, 1)];
		}

		$data['connection'] = $data['connection'] ?? '';
		$data['report'] = $this->config->get('re_report_enabled');
		$data['jobs'] = [];
		try {
			foreach ($jobs->recent() as $job) {
				$job['stalled'] = in_array($job['state'],['running','queued'],true) && (int)$job['heartbeat'] < time()-900;
				$job['errors'] = json_decode($job['errors'],true);
				$data['jobs'][] = $job;
			}
			if ($data['can_domain']) {
				$data['undo_id'] = $this->db->query("SELECT MAX(batch) AS batch FROM " . $this->history())->row['batch'];
			}
		} catch (\Throwable $error) {
			$data['failed'] = true;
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

	// Explicit opt-in, TLS handshake only. Do not send a request or credentials to the target.
	private function connection(string $target): string {
		$host = (string)parse_url($target, PHP_URL_HOST);
		if ((parse_url($target, PHP_URL_PORT) ?? 443) !== 443 || !function_exists('curl_init')
			|| filter_var($host, FILTER_VALIDATE_IP) || !preg_match('/\.[a-z]{2,63}$/iD', $host)
			|| !filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) return 'unsupported';
		$ips = gethostbynamel($host . '.');
		if (!$ips) return 'dns';
		foreach ($ips as $ip) {
			if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)
				|| preg_match('/^(?:100\.(?:6[4-9]|[7-9]\d|1[01]\d|12[0-7])\.|192\.0\.|198\.1[89]\.|(?:22[4-9]|23\d)\.)/', $ip)) return 'unsupported';
		}
		$ch = curl_init('https://' . $host . '/');
		curl_setopt_array($ch, [
			CURLOPT_PROXY => '', CURLOPT_RESOLVE => [$host . ':443:' . $ips[0]],
			CURLOPT_CONNECT_ONLY => true, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
			CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_TIMEOUT => 5, CURLOPT_RETURNTRANSFER => true
		]);
		return curl_exec($ch) !== false && curl_getinfo($ch, CURLINFO_PRIMARY_IP) === $ips[0] ? 'ok' : 'tls';
	}

	private function history(): string {
		$table = DB_PREFIX . 're6_domain';
		$this->db->query("CREATE TABLE IF NOT EXISTS $table (batch BIGINT UNSIGNED NOT NULL, kind VARCHAR(32) NOT NULL, item INT UNSIGNED NOT NULL, lang INT UNSIGNED NOT NULL, original LONGTEXT NOT NULL, applied LONGTEXT NOT NULL, PRIMARY KEY(batch,kind,item,lang)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
		return $table;
	}

	private function domain(array &$data, array $post): void {
		if (!$data['can_domain']) throw new \RuntimeException();
		$history = $this->history();
		$undo = $post['op'] === 'undo';
		$apply = $post['op'] !== 'preview';
		if ($apply && empty($post['confirm'])) throw new \RuntimeException();
		$from = rtrim(HTTP_CATALOG, '/') . '/';
		$to = rtrim(trim((string)($post['target'] ?? '')), '/') . '/';
		if (!$undo && (!preg_match('~^https://[a-z0-9.-]+(?::[0-9]+)?/(?:[a-z0-9_-]+/)*$~iD', $to) || !filter_var($to, FILTER_VALIDATE_URL) || $from === $to || str_starts_with($to, $from))) throw new \RuntimeException();
		$old = $this->db->escape($from);
		$new = $this->db->escape($to);
		$changes = [];
		$batch = (int)(microtime(true)*1000000);
		$skipped = 0;
		if ($apply) $this->db->query('START TRANSACTION');
		try {
			if ($undo) {
				$batch = (int)($post['batch'] ?? 0);
				if (!$batch || $batch !== (int)$this->db->query("SELECT MAX(batch) AS batch FROM $history FOR UPDATE")->row['batch']) throw new \RuntimeException();
			}
			foreach (['store','product','category','information','article'] as $kind) {
				$store = $kind === 'store';
				if (!$store && !$this->user->hasPermission('modify', ($kind === 'article' ? 'cms/' : 'catalog/') . $kind)) throw new \RuntimeException();
				$table = $kind . ($store ? '' : '_description');
				$name = DB_PREFIX . $table;
				$id = $kind . '_id';
				$field = $store ? 'url' : 'description';
				$lang = $store ? '0' : 'language_id';
				$join = "d.$id=h.item" . ($store ? '' : ' AND d.language_id=h.lang');
				if ($undo) {
					$where = "h.batch=$batch AND h.kind='$kind'";
					$qty = (int)$this->db->query("SELECT COUNT(*) qty FROM $history h WHERE $where")->row['qty'];
					$this->db->query("UPDATE $name d JOIN $history h ON $join SET d.$field=h.original WHERE $where AND BINARY d.$field=BINARY h.applied");
					$skipped += $qty - $this->db->countAffected();
					continue;
				}
				$where = "INSTR(BINARY $field, '$old') > 0";
				$changes[$table] = $this->db->query("SELECT COUNT(*) total,BIT_XOR(CRC32(CONCAT_WS(':',$id,$lang,$field))) fingerprint,MIN($id) example FROM $name WHERE $where" . ($apply ? ' FOR UPDATE' : ''))->row;
			}
			if ($undo) {
				// Remove only restored rows. Keep later edits recoverable for manual review.
				foreach (['store','product','category','information','article'] as $kind) {
					$store = $kind === 'store';
					$name = DB_PREFIX . $kind . ($store ? '' : '_description');
					$field = $store ? 'url' : 'description';
					$join = "d.{$kind}_id=h.item" . ($store ? '' : ' AND d.language_id=h.lang');
					$this->db->query("DELETE h FROM $history h JOIN $name d ON $join WHERE h.batch=$batch AND h.kind='$kind' AND BINARY d.$field=BINARY h.original");
				}
				$this->session->data['re_skipped'] = $skipped;
			} else {
				$key = hash('sha256', json_encode([$from,$to,$changes]));
				if (!$apply) {
					$this->session->data['re_domain'] = $key;
					$data['changes'] = $changes;
					$data['target'] = $to;
				if (!empty($post['connect'])) $data['connection'] = $this->connection($to);
					return;
				}
				if (($this->session->data['re_domain'] ?? '') !== $key) throw new \RuntimeException();
				unset($this->session->data['re_domain']);
				foreach ($changes as $table => $stats) {
					if (!$stats['total']) continue;
					$kind = explode('_',$table)[0];
					$field = $kind === 'store' ? 'url' : 'description';
					$lang = $kind === 'store' ? '0' : 'language_id';
					$name = DB_PREFIX . $table;
					$this->db->query("INSERT INTO $history SELECT $batch,'$kind',{$kind}_id,$lang,$field,REPLACE($field,'$old','$new') FROM $name WHERE INSTR(BINARY $field,'$old')>0");
					$this->db->query("UPDATE $name SET $field=REPLACE($field,'$old','$new') WHERE INSTR(BINARY $field,'$old')>0");
					if ($this->db->countAffected() !== (int)$stats['total']) throw new \RuntimeException();
				}
			}
			$this->db->query('COMMIT');
			foreach (['store','product','category','information','article'] as $group) $this->cache->delete($group);
		} catch (\Throwable $e) {
			if ($apply) $this->db->query('ROLLBACK');
			throw $e;
		}
	}
}
