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
		$url = 'index.php?route=extension/module.snapshots&amp;user_token=' . rawurlencode((string)($data['user_token'] ?? ''));
		$script = '<script src="view/javascript/ocn/retention.js?v=2" data-manager="' . $url . '" data-text="' . $attr($this->messages()) . '" data-packages="' . $attr($packages) . '"></script>';
		$pos = strripos($output, '</body>');
		$output = substr_replace($output, $script, $pos === false ? strlen($output) : $pos, 0);
	}

	public function before(string &$route, array &$args): void {
		if ($route === 'extension/module.snapshots' && $this->enabled()) {
			$route = 'ocn/retention.manager';
			return;
		}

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
			$lock = $this->lockName($type, $code);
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
					$rows = $this->decode($snapshot['payload'], $package, $type, $code);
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


	/** Routed through extension/module so the normal admin session and ACL checks run first. */
	public function manager(): void {
		$this->response->addHeader('Cache-Control: no-store, private');
		$this->response->addHeader('X-Content-Type-Options: nosniff');
		if (($this->request->get['route'] ?? '') !== 'extension/module.snapshots'
			|| ($this->request->server['REQUEST_METHOD'] ?? '') !== 'POST'
			|| !$this->user->hasPermission('access', 'marketplace/extension')
			|| !$this->user->hasPermission('access', 'extension/module') || !$this->enabled()) {
			$this->error('error_manager_access');
			return;
		}

		$post = $this->request->post;
		$action = $post['action'] ?? '';
		$target = $post['target'] ?? '';
		$locked = false;
		try {
			if ($action === 'list') {
				$this->reply(['items' => $this->snapshots()]);
				return;
			}
			if (!in_array($action, ['view', 'export', 'restore', 'purge'], true)
				|| !is_string($target) || !$this->validTarget($target)) {
				$this->error('error_snapshot_invalid');
				return;
			}
			[$package, $type, $code] = explode('/', $target);
			if (!$this->user->hasPermission('access', 'extension/' . $type)
				|| ($action !== 'view' && !$this->canChange($type))) {
				$this->error('error_manager_access');
				return;
			}
			if ($action !== 'view' && ($post['ocn_risk_ack'] ?? null) !== '1') {
				$this->error('error_manager_confirm');
				return;
			}

			// Same lock as the installer. Recheck the exact snapshot *after* acquiring it.
			$lock = $this->lockName($type, $code);
			$locked = (int)$this->db->query("SELECT GET_LOCK('$lock', 0) AS locked")->row['locked'] === 1;
			if (!$locked) {
				$this->failed();
				return;
			}
			$table = DB_PREFIX . 'ocn_retention';
			$revision = self::REVISION;
			$snapshot = $this->exists('ocn_retention') ? $this->db->query("SELECT created, payload, $revision AS revision FROM $table WHERE target='$target'")->row : [];
			$status = $this->status($package, $type, $code);
			if (!$snapshot || ($post['revision'] ?? null) !== $this->revision($snapshot['revision'], $status)) {
				$this->error('error_snapshot_changed');
				return;
			}

			if ($action === 'purge') {
				// Even an unreadable snapshot can be removed. No live table is affected.
				$this->db->query("DELETE FROM $table WHERE target='$target' AND $revision='" . $snapshot['revision'] . "'");
				if ($this->db->countAffected() !== 1) {
					$this->error('error_snapshot_changed');
					return;
				}
				$this->reply(['success' => $this->messages()['text_purged']]);
				return;
			}

			$rows = $this->decode($snapshot['payload'], $package, $type, $code);
			if ($action === 'view') {
				$this->reply(['details' => $this->details($rows)]);
			} elseif ($action === 'export') {
				$this->response->addHeader('Content-Disposition: attachment; filename="' . $package . '-' . $type . '-' . $code . '-snapshot.json"');
				$this->reply(['format' => 1, 'target' => $target, 'created' => $snapshot['created'], 'rows' => $rows]);
			} else {
				if (!$status['available']) {
					$this->error('error_snapshot_invalid');
					return;
				}
				$this->preflight($rows);
				if ($status['installed']) {
					// A previous installer may have finished without restoring its settings.
					$key = $target;
					$this->restore((object)compact('key', 'package', 'type', 'code', 'rows'));
				} else {
					$this->installForRestore($package, $type, $code);
				}
				if ($this->db->query("SELECT 1 FROM $table WHERE target='$target'")->num_rows) {
					throw new \RuntimeException('Pending restore');
				}
				$this->reply(['success' => $this->messages()['text_restored']]);
			}
		} catch (\JsonException | \UnexpectedValueException $e) {
			$this->error('error_snapshot_invalid');
		} catch (\Throwable $e) {
			$this->failure($e);
			$this->failed();
		} finally {
			if ($locked) {
				$this->db->query("SELECT RELEASE_LOCK('$lock')");
			}
		}
	}

	private const REVISION = "SHA2(CONCAT(target, '|', created, '|', payload), 256)";

	/** A change of owner or installation state also invalidates the operator's confirmation. */
	private function revision(string $digest, array $status): string {
		return hash('sha256', $digest . ':' . (int)$status['installed'] . ':' . (int)$status['available']);
	}

	private function lockName(string $type, string $code): string {
		return 're.' . substr(hash('sha256', DB_DATABASE . DB_PREFIX . "$type/$code"), 0, 48);
	}

	private function reply(array $data): void {
		$this->response->addHeader('Content-Type: application/json; charset=utf-8');
		$this->response->setOutput(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
	}

	private function validTarget(string $target): bool {
		return (bool)preg_match('~^[a-z0-9_-]{1,64}/[a-z_]{1,64}/[a-z0-9_-]{1,64}$~iD', $target);
	}

	private function canChange(string $type): bool {
		return $this->user->hasPermission('modify', 'marketplace/extension')
			&& $this->user->hasPermission('modify', 'extension/' . $type);
	}

	private function status(string $package, string $type, string $code): array {
		$owner = $this->db->query("SELECT extension FROM " . DB_PREFIX . "extension WHERE type='$type' AND code='$code'")->row;
		$installed = ($owner['extension'] ?? '') === $package;
		$available = (!$owner || $installed) && is_file(DIR_APPLICATION . 'controller/extension/' . $type . '.php')
			&& is_file(DIR_EXTENSION . "$package/admin/controller/$type/$code.php");
		return ['installed' => $installed, 'available' => $available, 'can_modify' => $this->canChange($type)];
	}

	private function snapshots(): array {
		if (!$this->exists('ocn_retention')) {
			return [];
		}
		$items = [];
		$revision = self::REVISION;
		$list = $this->db->query("SELECT target, created, OCTET_LENGTH(payload) AS bytes, $revision AS revision FROM " . DB_PREFIX . "ocn_retention ORDER BY created DESC, target")->rows;
		foreach ($list as $item) {
			if (!$this->validTarget($item['target'])) {
				continue;
			}
			[$package, $type, $code] = explode('/', $item['target']);
			if ($this->user->hasPermission('access', 'extension/' . $type)) {
				$item['bytes'] = (int)$item['bytes'];
				$status = $this->status($package, $type, $code);
				$item['revision'] = $this->revision($item['revision'], $status);
				$items[] = $item + $status;
			}
		}
		return $items;
	}

	/** Never send values, instance settings, authors or backup payloads in the browser preview. */
	private function details(array $rows): array {
		$select = static fn(string $table, array $fields): array => array_map(
			static fn(array $row): array => array_intersect_key($row, array_flip($fields)), $rows[$table] ?? []
		);
		return [
			'settings' => $select('setting', ['store_id', 'key']),
			'modules' => $select('module', ['module_id', 'name']),
			'layouts' => $select('layout_module', ['layout_id', 'code', 'position', 'sort_order']),
			'history' => $select('ocn_settings_history', ['record_id', 'scope', 'category', 'created'])
		];
	}

	private function installForRestore(string $package, string $type, string $code): void {
		$get = $this->request->get;
		$post = $this->request->post;
		$response = $this->response;
		try {
			$route = 'extension/' . $type . '.install';
			$this->request->get = ['route' => $route, 'extension' => $package, 'code' => $code, 'user_token' => $get['user_token']];
			$this->request->post = [];
			$this->response = new \Opencart\System\Library\Response();
			// The same before/after hooks perform the restore as on a normal reinstallation.
			$this->load->controller($route);
			$result = json_decode($this->response->getOutput(), true);
			if (empty($result['success']) || !empty($result['error'])) {
				throw new \RuntimeException('Extension installation failed');
			}
		} finally {
			$this->response = $response;
			$this->request->get = $get;
			$this->request->post = $post;
		}
	}

	private function decode(string $payload, string $package, string $type, string $code): array {
		$rows = json_decode($payload, true, 32, JSON_THROW_ON_ERROR);
		if (!is_array($rows) || !isset($rows['setting']) || array_diff_key($rows, self::FIELDS)) {
			throw new \UnexpectedValueException();
		}
		foreach ($rows as $table => $records) {
			if (!is_array($records) || !array_is_list($records)) {
				throw new \UnexpectedValueException();
			}
			$fields = explode(',', self::FIELDS[$table]);
			foreach ($records as $row) {
				if (!is_array($row) || array_keys($row) !== $fields || array_filter($row, static fn($v) => is_array($v))) {
					throw new \UnexpectedValueException();
				}
				$owned = match ($table) {
					'setting' => $row['code'] === $type . '_' . $code,
					'module' => $type === 'module' && $row['code'] === "$package.$code",
					'layout_module' => $type === 'module' && ($row['code'] === "$package.$code" || str_starts_with($row['code'], "$package.$code.")),
					'ocn_settings_history' => $row['package'] === $package && (self::PACKAGES[$package] ?? '') === "$type/$code"
				};
				if (!$owned) {
					throw new \UnexpectedValueException();
				}
			}
		}
		return $rows;
	}

	private function preflight(array $rows): void {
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
