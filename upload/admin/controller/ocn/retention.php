<?php
namespace Opencart\Admin\Controller\Ocn;

/**
 * RE events around the stock extension list. Keep the snapshot outside setting:
 * disabled credentials and status flags must not be loaded on every request.
 */
class Retention extends \Opencart\System\Engine\Controller {
	private const PACKAGES = [
		'ocn_language_russian' => 'language/russian', 'ocn_theme_ai_simple' => 'theme/ai_simple',
		'ocn_currency_cbr' => 'currency/cbr', 'ocn_captcha_yandex' => 'captcha/yandex',
		'ocn_metrika' => 'analytics/metrika', 'ocn_yml' => 'feed/yml',
		'ocn_cdek' => 'shipping/cdek', 'ocn_pochta' => 'shipping/pochta',
		'ocn_privacy' => 'other/privacy', 'ocn_seo' => 'other/seo', 'ocn_security' => 'other/security',
		'ocn_admin' => 'other/admin', 'ocn_search' => 'other/search', 'ocn_updater' => 'other/updater',
		'ocn_wall' => 'module/wall', 'ocn_popular' => 'module/popular', 'ocn_slider' => 'module/slider',
		'ocn_benefits' => 'module/benefits', 'ocn_collections' => 'module/collections',
		'ocn_footer' => 'module/footer', 'ocn_menu_builder' => 'module/menu_builder',
		'ocn_feedback' => 'module/feedback', 'ocn_quick_order' => 'module/quick_order',
		'ocn_promotions' => 'module/promotions', 'ocn_filters' => 'module/filters',
		'ocn_restock' => 'module/restock', 'ocn_exchange' => 'module/exchange',
		'ocn_backup' => 'module/backup'
	];

	private const FIELDS = [
		'setting' => 'store_id,code,key,value,serialized',
		'module' => 'module_id,name,code,setting',
		'layout_module' => 'layout_id,code,position,sort_order',
		'ocn_settings_history' => 'record_id,package,scope,category,author,created,payload'
	];

	private function enabled(): bool {
		$events = $this->db->query("SELECT code, action, `trigger` FROM " . DB_PREFIX . "event WHERE status=1 AND code IN ('re_retention_ui','re_retention_before','re_retention_after')")->rows;
		$required = [
			'ui' => 'admin/view/marketplace/extension/after',
			'before' => 'admin/controller/extension/*/before',
			'after' => 'admin/controller/extension/*/after'
		];
		foreach ($events as $event) {
			$key = substr($event['code'], strlen('re_retention_'));
			if (($required[$key] ?? '') === $event['trigger'] && $event['action'] === 'ocn/retention.' . $key) {
				unset($required[$key]);
			}
		}

		return !$required;
	}

	private function messages(): array {
		$_ = [];
		$lang = str_starts_with((string)$this->config->get('config_language_admin'), 'ru') ? 'ru-ru' : 'en-gb';
		require DIR_LANGUAGE . $lang . '/ocn/retention.php';

		return $_;
	}

	public function ui(string &$route, array &$data, string &$output): void {
		if ($route !== 'marketplace/extension' || !$this->enabled()) {
			return;
		}

		$packages = [];
		foreach (self::PACKAGES as $name => $path) {
			[$type, $code] = explode('/', $path);
			$packages[$name] = compact('type', 'code');
		}

		$attr = static fn(array $values): string => htmlspecialchars(json_encode($values, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), ENT_QUOTES, 'UTF-8');
		$script = '<script src="view/javascript/ocn/retention.js" data-text="' . $attr($this->messages()) . '" data-packages="' . $attr($packages) . '"></script>';
		$pos = strripos($output, '</body>');
		$output = substr_replace($output, $script, $pos === false ? strlen($output) : $pos, 0);
	}

	public function before(string &$route, array &$args): void {
		// Only the stock parent controller may invoke a package's destructive callback.
		if (preg_match('~^extension/[^/]+/[^/]+/[^/]+\.uninstall$~iD', $route)
			&& ($this->request->get['route'] ?? '') === $route && $this->enabled()) {
			$route = 'ocn/retention.denied';
			return;
		}

		if (!preg_match('~^extension/([a-z_]+)\.(install|uninstall|delete)$~iD', $route, $match)) {
			return;
		}

		$type = strtolower($match[1]);
		$action = strtolower($match[2]);
		if (($action === 'delete' && $type !== 'module') || !is_file(DIR_APPLICATION . 'controller/extension/' . $type . '.php') || !$this->enabled()) {
			return;
		}

		$post = $this->request->post;
		$keep = $post['ocn_keep'] ?? null;
		if ($action !== 'install' && (($this->request->server['REQUEST_METHOD'] ?? '') !== 'POST'
			|| ($post['ocn_risk_ack'] ?? null) !== '1' || !in_array($keep, ['0', '1'], true))) {
			$route = 'ocn/retention.denied';
			return;
		}

		if ($action === 'delete') {
			if ($keep !== '0') {
				$route = 'ocn/retention.denied';
			}
			return;
		}

		$package = $this->request->get['extension'] ?? '';
		$code = $this->request->get['code'] ?? '';
		if (!is_string($package) || !is_string($code) || !preg_match('/^[a-z0-9_-]{1,64}$/iD', $package)
			|| !preg_match('/^[a-z0-9_-]{1,64}$/iD', $code) || !$this->user->hasPermission('modify', 'extension/' . $type)) {
			$route = 'ocn/retention.denied';
			return;
		}

		$known = (self::PACKAGES[$package] ?? '') === "$type/$code";

		try {
			$key = "$package/$type/$code";
			$lock = 're.' . substr(hash('sha256', DB_DATABASE . DB_PREFIX . "$type/$code"), 0, 48);
			if ((int)$this->db->query("SELECT GET_LOCK('$lock', 0) AS locked")->row['locked'] !== 1) {
				throw new \RuntimeException('Extension is busy');
			}
			$current = $this->db->query("SELECT extension,code FROM " . DB_PREFIX . "extension WHERE type='$type' AND code='$code'")->rows;
			if ($action === 'uninstall' && (count($current) !== 1 || $current[0]['extension'] !== $package || $current[0]['code'] !== $code)) {
				$this->db->query("SELECT RELEASE_LOCK('$lock')");
				$route = 'ocn/retention.denied';
				return;
			}

			$this->registry->set('ocn_retention', (object)compact('route', 'key', 'lock', 'package', 'type', 'code', 'action', 'keep'));

			if ($action === 'uninstall' && $keep === '1') {
				$this->capture($key, $package, $type, $code, $known);
			} elseif ($action === 'install' && $this->exists('ocn_retention')) {
				$snapshot = $this->db->query("SELECT payload FROM " . DB_PREFIX . "ocn_retention WHERE target='$key'")->row;
				if ($snapshot) {
					if ($current) {
						throw new \RuntimeException('Already installed with pending snapshot');
					}
					$rows = json_decode($snapshot['payload'], true, 32, JSON_THROW_ON_ERROR);
					$this->preflight($rows);
					$this->registry->get('ocn_retention')->rows = $rows;
				}
			}
		} catch (\Throwable $e) {
			$this->failure($e);
			$state = $this->registry->get('ocn_retention');
			if ($state) {
				$this->registry->unset('ocn_retention');
				$this->db->query("SELECT RELEASE_LOCK('$state->lock')");
			}
			$route = 'ocn/retention.failed';
		}
	}

	public function denied(): void {
		$this->error('error_confirmation');
	}

	public function failed(): void {
		$this->error('error_retention');
	}

	private function error(string $key): void {
		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode(['error' => $this->messages()[$key]]));
	}

	private function failure(\Throwable $e): void {
		// Database exceptions may contain credentials from the settings payload.
		$this->log->write('RE retention: ' . get_class($e) . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
	}

	private function exists(string $table): bool {
		return (bool)$this->db->query("SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='" . DB_PREFIX . $table . "'")->num_rows;
	}

	/** Commit before the extension callback, which may run DDL and implicitly commit. */
	private function capture(string $key, string $package, string $type, string $code, bool $known): void {
		$p = DB_PREFIX;
		$this->db->query("CREATE TABLE IF NOT EXISTS {$p}ocn_retention (
			target VARCHAR(196) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
			payload LONGTEXT NOT NULL, created DATETIME NOT NULL
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

		$where = ['setting' => "code='{$type}_{$code}'"];
		if ($type === 'module') {
			$base = "$package.$code";
			$where['module'] = "code='$base'";
			$where['layout_module'] = "code='$base' OR LEFT(code, CHAR_LENGTH('$base.'))='$base.'";
		}
		if ($known && $package !== 'ocn_theme_ai_simple' && $this->exists('ocn_settings_history')) {
			$where['ocn_settings_history'] = "package='$package'";
		}

		$this->db->query('START TRANSACTION WITH CONSISTENT SNAPSHOT');
		try {
			$rows = [];
			foreach ($where as $table => $filter) {
				$fields = str_replace(',', '`,`', self::FIELDS[$table]);
				$rows[$table] = $this->db->query("SELECT `$fields` FROM {$p}{$table} WHERE $filter")->rows;
			}
			$payload = json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
			// A pending snapshot must never be silently overwritten.
			$this->db->query("INSERT INTO {$p}ocn_retention SET target='$key', payload='" . $this->db->escape($payload) . "', created=NOW()");
			$stored = $this->db->query("SELECT payload FROM {$p}ocn_retention WHERE target='$key'")->row;
			if (($stored['payload'] ?? null) !== $payload) {
				throw new \RuntimeException('Incomplete snapshot');
			}
			$this->db->query('COMMIT');
		} catch (\Throwable $e) {
			$this->db->query('ROLLBACK');
			throw $e;
		}
	}

	private function preflight(array $rows): void {
		if (!isset($rows['setting']) || array_diff_key($rows, self::FIELDS)) {
			throw new \RuntimeException('Unknown snapshot format');
		}
		foreach (['module' => 'module_id', 'ocn_settings_history' => 'record_id'] as $table => $id) {
			$ids = array_map('intval', array_column($rows[$table] ?? [], $id));
			if ($ids && $this->db->query("SELECT 1 FROM " . DB_PREFIX . "$table WHERE $id IN (" . implode(',', $ids) . ") LIMIT 1")->num_rows) {
				throw new \RuntimeException('Occupied identifier');
			}
		}
		foreach (['setting' => ['store', 'store_id'], 'layout_module' => ['layout', 'layout_id']] as $source => [$table, $id]) {
			$ids = array_unique(array_filter(array_map('intval', array_column($rows[$source] ?? [], $id))));
			if ($ids && $this->db->query("SELECT $id FROM " . DB_PREFIX . "$table WHERE $id IN (" . implode(',', $ids) . ")")->num_rows !== count($ids)) {
				throw new \RuntimeException('Missing store or layout');
			}
		}
	}

	public function after(string &$route, array &$args, &$output): void {
		$state = $this->registry->get('ocn_retention');
		if (!$state || $state->route !== $route) {
			return;
		}
		$this->registry->unset('ocn_retention');

		try {
			$json = json_decode($this->response->getOutput(), true);
			$ok = !empty($json['success']) && empty($json['error']);
			$p = DB_PREFIX;
			$installed = $this->db->query("SELECT extension FROM {$p}extension WHERE type='$state->type' AND code='$state->code'")->row;
			if ($state->action === 'uninstall') {
				// A stock validation failure (e.g. default language) left the installation intact.
				if (!$ok && $installed && $state->keep === '1') {
					$this->db->query("DELETE FROM {$p}ocn_retention WHERE target='$state->key'");
				} elseif ($ok && !$installed && $state->keep === '0' && $this->exists('ocn_retention')) {
					$this->db->query("DELETE FROM {$p}ocn_retention WHERE target='$state->key'");
				}
			} elseif ($ok && isset($state->rows) && ($installed['extension'] ?? '') === $state->package) {
				$this->restore($state);
			}
		} catch (\Throwable $e) {
			$this->failure($e);
			$this->failed();
		} finally {
			$this->db->query("SELECT RELEASE_LOCK('$state->lock')");
		}
	}

	private function restore(object $state): void {
		$p = DB_PREFIX;
		$this->db->query('START TRANSACTION');
		try {
			// Installation may have written defaults. Do not touch another store or an unrelated setting.
			foreach ($state->rows as $table => $records) {
				$fields = explode(',', self::FIELDS[$table]);
				foreach ($records as $row) {
					if (array_keys($row) !== $fields) {
						throw new \RuntimeException('Snapshot columns changed');
					}
					if ($table === 'setting') {
						$key = $this->db->escape($row['key']);
						$store = (int)$row['store_id'];
						$this->db->query("DELETE FROM {$p}setting WHERE code='{$state->type}_{$state->code}' AND store_id=$store AND `key`='$key'");
					}
					$values = [];
					foreach ($row as $name => $value) {
						$values[] = "`$name`=" . ($value === null ? 'NULL' : "'" . $this->db->escape((string)$value) . "'");
					}
					$this->db->query("INSERT INTO {$p}{$table} SET " . implode(',', $values));
				}
			}
			$this->db->query("DELETE FROM {$p}ocn_retention WHERE target='$state->key'");
			$this->db->query('COMMIT');
		} catch (\Throwable $e) {
			$this->db->query('ROLLBACK');
			throw $e;
		}
	}
}
