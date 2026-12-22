<?php
namespace Opencart\Admin\Controller\Ocn;

use Opencart\System\Library\RetentionHistory;
use Opencart\System\Library\RetentionComparison;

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
		$script = '<script src="view/javascript/ocn/retention.js?v=8" data-manager="' . $url . '" data-text="' . $attr($this->messages()) . '" data-packages="' . $attr($packages) . '"></script>';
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
					$plan = $this->registry->get('ocn_retention_plan');
					$state = $this->registry->get('ocn_retention');
					if ($plan && $plan->key === $key) {
						$state->rows = $plan->rows;
						$state->remaining = $plan->remaining;
						$state->revision = $plan->revision;
					} else {
						$this->preflight($rows);
						$state->rows = $rows;
					}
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

	private function ensureTable(): void {
		$p = DB_PREFIX;
		$this->db->query("CREATE TABLE IF NOT EXISTS {$p}ocn_retention (
			target VARCHAR(196) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
			payload LONGTEXT NOT NULL, created DATETIME NOT NULL
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
	}

	/** Commit before the extension callback, which may run DDL and implicitly commit. */
	private function capture(string $key, string $package, string $type, string $code, bool $known): void {
		$p = DB_PREFIX;
		$this->ensureTable();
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
			if ($action === 'policy') {
				$this->configureHistory($post);
				return;
			}
			if ($action === 'list') {
				$this->ensureHistory();
				$policy = (new RetentionHistory($this->db))->cleanup();
				$policy['can_modify'] = $this->canConfigureHistory();
				$this->reply(['policy' => $policy, 'items' => $this->snapshots(), 'undo' => $this->snapshots(true), 'can_import' => $this->user->hasPermission('modify', 'marketplace/extension')]);
				return;
			}
			if ($action === 'preview' || $action === 'import') {
				$this->importSnapshot($action === 'import');
				return;
			}
			if (!in_array($action, ['view', 'compare', 'previewRevert', 'revert', 'export', 'restore', 'purge', 'rollback', 'discardUndo'], true)
				|| !is_string($target) || !$this->validTarget($target)) {
				$this->error('error_snapshot_invalid');
				return;
			}
			[$package, $type, $code] = explode('/', $target);
			if (!$this->user->hasPermission('access', 'extension/' . $type)
				|| (!in_array($action, ['view', 'compare'], true) && !$this->canChange($type))) {
				$this->error('error_manager_access');
				return;
			}
			if (!in_array($action, ['view', 'compare', 'previewRevert'], true) && ($post['ocn_risk_ack'] ?? null) !== '1') {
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
			if (in_array($action, ['compare', 'previewRevert', 'revert'], true)) {
				$this->comparePoints($target, $post);
				return;
			}
			if ($action === 'rollback' || $action === 'discardUndo') {
				$this->ensureHistory();
				$this->undo($target, $post, $action === 'discardUndo');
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
				$this->reply(['format' => 1, 'opencart' => VERSION, 'version' => $this->packageVersion($package), 'target' => $target, 'created' => $snapshot['created'], 'rows' => $rows]);
			} else {
				if (!$status['available']) {
					$this->error('error_snapshot_invalid');
					return;
				}
				$remaining = [];
				if (array_key_exists('selection', $post)) {
					$parts = $this->splitSelection($rows, $post['selection']);
					if (!$parts) {
						$this->error('error_selection');
						return;
					}
					[$rows, $remaining] = $parts;
				}
				if (!$this->layoutsReady($rows, "$package.$code")) {
					$this->error('error_dependency');
					return;
				}
				$diff = $this->compareImport($rows, $type, $code);
				if (!$diff || $diff['conflict']) {
					$this->error('error_conflict');
					return;
				}
				$key = $target;
				$plan = (object)compact('key', 'package', 'type', 'code', 'rows', 'remaining');
				$plan->revision = $snapshot['revision'];
				if ($status['installed']) {
					$this->restore($plan);
				} else {
					$this->installForRestore($package, $type, $code, $plan);
				}
				$pending = $this->db->query("SELECT payload FROM $table WHERE target='$target'")->row;
				if (($pending['payload'] ?? null) !== ($remaining ? json_encode($remaining, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) : null)) {
					throw new \RuntimeException('Restore did not complete');
				}
				$this->reply(['success' => $this->messages()[$remaining ? 'text_partial' : 'text_restored']]);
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

	private function snapshots(bool $undo = false): array {
		$table = $undo ? 'ocn_retention_undo' : 'ocn_retention';
		if (!$this->exists($table)) {
			return [];
		}
		$items = [];
		$revision = self::REVISION;
		$extra = $undo ? ', counts, id' : '';
		$order = $undo ? 'id DESC' : 'created DESC, target';
		$list = $this->db->query("SELECT target, created, OCTET_LENGTH(payload) AS bytes, $revision AS revision $extra FROM " . DB_PREFIX . "$table ORDER BY $order")->rows;
		$chains = [];
		if ($undo) {
			foreach ($list as $item) {
				$chains[$item['target']][$item['id']] = $item['revision'];
			}
		}
		$statuses = [];
		foreach ($list as $item) {
			if (!$this->validTarget($item['target'])) {
				continue;
			}
			[$package, $type, $code] = explode('/', $item['target']);
			if ($this->user->hasPermission('access', 'extension/' . $type)) {
				$item['bytes'] = (int)$item['bytes'];
				if ($undo) {
					$item['counts'] = json_decode($item['counts'], true, 4, JSON_THROW_ON_ERROR);
				}
				$status = $statuses[$item['target']] ??= $this->status($package, $type, $code);
				if ($undo) {
					$item['id'] = (string)$item['id'];
					$item['revision'] = $this->historyRevision($chains[$item['target']], $item['id'], $status);
				} else {
					$item['revision'] = $this->revision($item['revision'], $status);
				}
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

	/** Use only positions from the revision-checked snapshot, never values from the client. */
	private function splitSelection(array $rows, mixed $json): ?array {
		$tables = self::GROUP_TABLES;
		$groups = is_string($json) ? json_decode(htmlspecialchars_decode($json, ENT_COMPAT), false, 4) : null;
		if (!is_object($groups) || array_diff_key((array)$groups, $tables)) {
			return null;
		}
		$chosen = [];
		$remaining = $rows;
		foreach ($tables as $group => $table) {
			$indices = property_exists($groups, $group) ? $groups->$group : [];
			if (!is_array($indices)) {
				return null;
			}
			foreach ($indices as $index) {
				if (!is_int($index) || !isset($remaining[$table][$index])) {
					return null;
				}
				unset($remaining[$table][$index]);
			}
			if ($indices) {
				$chosen[$table] = array_values(array_diff_key($rows[$table], $remaining[$table]));
				$remaining[$table] = array_values($remaining[$table]);
			}
		}
		return $chosen ? [$chosen + ['setting' => []], array_filter($remaining) ? $remaining : []] : null;
	}

	/** After restoring instances first, the remaining layouts can point to live modules. */
	private function layoutsReady(array $rows, string $base): bool {
		$included = array_flip(array_column($rows['module'] ?? [], 'module_id'));
		$required = [];
		foreach ($rows['layout_module'] ?? [] as $layout) {
			if ($layout['code'] === $base) {
				continue;
			}
			$id = substr($layout['code'], strlen($base) + 1);
			if (!preg_match('/^[1-9][0-9]{0,9}$/D', $id)) {
				return false;
			}
			if (!isset($included[$id])) {
				$required[$id] = true;
			}
		}
		if (!$required) {
			return true;
		}
		$ids = implode(',', array_keys($required));
		return $this->db->query("SELECT module_id FROM " . DB_PREFIX . "module WHERE code='$base' AND module_id IN ($ids)")->num_rows === count($required);
	}

	private function installForRestore(string $package, string $type, string $code, object $plan): void {
		$get = $this->request->get;
		$post = $this->request->post;
		$response = $this->response;
		try {
			$route = 'extension/' . $type . '.install';
			$this->request->get = ['route' => $route, 'extension' => $package, 'code' => $code, 'user_token' => $get['user_token']];
			$this->request->post = [];
			$this->response = new \Opencart\System\Library\Response();
			// Only the nested stock installer may consume this revision-checked plan.
			$this->registry->set('ocn_retention_plan', $plan);
			$this->load->controller($route);
			$result = json_decode($this->response->getOutput(), true);
			if (empty($result['success']) || !empty($result['error'])) {
				throw new \RuntimeException('Extension installation failed');
			}
		} finally {
			$this->registry->unset('ocn_retention_plan');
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


	/** The file is submitted twice. Neither private values nor uploaded files are kept in the session. */
	private function importSnapshot(bool $apply): void {
		if (!$this->user->hasPermission('modify', 'marketplace/extension')) {
			$this->error('error_manager_access');
			return;
		}
		$post = $this->request->post;
		if ($apply && ($post['ocn_risk_ack'] ?? null) !== '1') {
			$this->error('error_manager_confirm');
			return;
		}
		$file = $this->request->files['file'] ?? [];
		if (!in_array($file['error'] ?? null, [UPLOAD_ERR_OK, '0'], true)
			|| !is_string($file['tmp_name'] ?? null) || !is_uploaded_file($file['tmp_name'])
			|| !is_string($file['name'] ?? null) || strtolower(pathinfo($file['name'], PATHINFO_EXTENSION)) !== 'json'
			|| filesize($file['tmp_name']) > 8388608) {
			$this->error('error_import_file');
			return;
		}

		$raw = file_get_contents($file['tmp_name']);
		$doc = json_decode((string)$raw, true, 32);
		if (!is_array($doc) || ($doc['format'] ?? null) !== 1 || !is_array($doc['rows'] ?? null)
			|| !is_string($doc['target'] ?? null) || !$this->validTarget($doc['target'])
			|| !$this->timestamp($doc['created'] ?? null)
			|| array_diff(array_keys($doc), ['format','target','rows','created','opencart','version'])) {
			$this->error('error_import_format');
			return;
		}
		$target = $doc['target'];
		[$package, $type, $code] = explode('/', $target);
		if (!$this->user->hasPermission('access', 'extension/' . $type) || !$this->canChange($type)) {
			$this->error('error_manager_access');
			return;
		}
		$lock = $this->lockName($type, $code);
		if ((int)$this->db->query("SELECT GET_LOCK('$lock', 0) AS locked")->row['locked'] !== 1) {
			$this->failed();
			return;
		}
		try {
			$status = $this->status($package, $type, $code);
			if (!$status['available'] || (isset(self::PACKAGES[$package]) && self::PACKAGES[$package] !== "$type/$code")) {
				$this->error('error_import_target');
				return;
			}
			$version = $this->packageVersion($package);
			$source = $doc['version'] ?? '';
			if (!is_string($source) || ($source !== '' && $source !== $version)
				|| (array_key_exists('opencart', $doc) && $doc['opencart'] !== VERSION)) {
				$this->error('error_import_version');
				return;
			}

			try {
				$rows = $this->normalizeImport($doc['rows'], $package, $type, $code);
			} catch (\UnexpectedValueException | \JsonException $e) {
				$this->error('error_import_rows');
				return;
			}
			$diff = $this->compareImport($rows, $type, $code);
			if (!$diff) {
				$this->error('error_import_reference');
				return;
			}

			$table = DB_PREFIX . 'ocn_retention';
			$existing = $this->exists('ocn_retention') ? $this->db->query("SELECT " . self::REVISION . " AS revision FROM $table WHERE target='$target'")->row : [];
			$fingerprint = hash('sha256', json_encode([hash('sha256', $raw), $this->user->getId(), $status, $version, $existing, $diff['digest']], JSON_THROW_ON_ERROR));
			if (!$apply) {
				$ticket = $diff['conflict'] ? '' : bin2hex(random_bytes(24));
				$this->session->data['ocn_import_preview'] = ['ticket' => $ticket, 'digest' => $fingerprint, 'expires' => time() + 600];
				$this->reply(['preview' => [
					'target' => $target, 'created' => $doc['created'], 'installed' => $status['installed'],
					'replace' => (bool)$existing, 'version' => $version, 'source_version' => $source,
					'changes' => $diff['changes'], 'ticket' => $ticket
				]]);
				return;
			}

			$preview = $this->session->data['ocn_import_preview'] ?? [];
			if ($diff['conflict'] || empty($preview['ticket']) || $preview['expires'] < time()
				|| ($post['ticket'] ?? null) !== $preview['ticket'] || $preview['digest'] !== $fingerprint) {
				$this->error('error_import_preview');
				return;
			}
			unset($this->session->data['ocn_import_preview']);
			$this->saveImport($target, $rows, $existing['revision'] ?? null);
			$this->reply(['success' => $this->messages()['text_imported']]);
		} finally {
			$this->db->query("SELECT RELEASE_LOCK('$lock')");
		}
	}

	private function packageVersion(string $package): string {
		$file = DIR_EXTENSION . $package . '/install.json';
		$meta = is_file($file) ? json_decode(file_get_contents($file), true) : [];
		return is_string($meta['version'] ?? null) ? $meta['version'] : '';
	}

	private function timestamp(mixed $date): bool {
		return is_string($date) && preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/D', $date)
			&& ($parsed = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $date)) && $parsed->format('Y-m-d H:i:s') === $date;
	}

	private function normalizeImport(array $input, string $package, string $type, string $code): array {
		if (!isset($input['setting']) || array_diff_key($input, self::FIELDS)) {
			throw new \UnexpectedValueException();
		}
		$rows = [];
		$seen = [];
		$count = 0;
		$group = $type . '_' . $code;
		foreach ($input as $table => $records) {
			if (!is_array($records) || !array_is_list($records) || ($count += count($records)) > 10000) {
				throw new \UnexpectedValueException();
			}
			$columns = array_flip(explode(',', self::FIELDS[$table]));
			$rows[$table] = [];
			foreach ($records as $row) {
				if (!is_array($row) || array_diff_key($columns, $row) || array_diff_key($row, $columns)) {
					throw new \UnexpectedValueException();
				}
				foreach ($row as $field => $value) {
					if (in_array($field, ['module_id','layout_id','store_id','record_id','serialized','sort_order'], true)) {
						$min = $field === 'sort_order' ? -2147483648 : (in_array($field, ['store_id','serialized'], true) ? 0 : 1);
						$max = $field === 'serialized' ? 1 : ($field === 'record_id' ? PHP_INT_MAX : 2147483647);
						if ((!is_string($value) && !is_int($value)) || (string)(int)$value !== (string)$value || (int)$value < $min || (int)$value > $max) {
							throw new \UnexpectedValueException();
						}
					} elseif (!is_string($value) || str_contains($value, "\0")) {
						throw new \UnexpectedValueException();
					}
				}

				$id = match ($table) {
					'setting' => $row['store_id'] . '/' . strtolower($row['key']),
					'module' => $row['module_id'],
					'ocn_settings_history' => $row['record_id'],
					'layout_module' => null
				};
				if ($id !== null && isset($seen[$table][$id])) {
					throw new \UnexpectedValueException();
				}
				$seen[$table][$id] = true;
				$valid = match ($table) {
					'setting' => strlen($row['key']) <= 128 && str_starts_with($row['key'], $group . '_')
						&& preg_match('/^[a-zA-Z0-9_-]+$/D', $row['key'])
						&& (!$row['serialized'] || is_array(json_decode($row['value'], true, 64, JSON_THROW_ON_ERROR))),
					'module' => mb_strlen($row['name']) <= 64 && strlen($row['code']) <= 64
						&& is_array(json_decode($row['setting'], true, 64, JSON_THROW_ON_ERROR)),
					'layout_module' => strlen($row['code']) <= 64 && preg_match('/^[a-z0-9_-]{1,14}$/iD', $row['position']),
					'ocn_settings_history' => in_array($row['category'], ['history','backup'], true)
						&& preg_match('/^[a-z0-9_]{1,40}:[0-9]{1,20}$/D', $row['scope']) && mb_strlen($row['author']) <= 128
						&& $this->timestamp($row['created']) && is_array(json_decode($row['payload'], true, 64, JSON_THROW_ON_ERROR))
				};
				if (!$valid) {
					throw new \UnexpectedValueException();
				}
				$rows[$table][] = array_replace($columns, $row);
			}
		}
		$rows = $this->decode(json_encode($rows, JSON_THROW_ON_ERROR), $package, $type, $code);
		if (!$this->layoutsReady($rows, "$package.$code")) {
			throw new \UnexpectedValueException();
		}
		return $rows;
	}

	private function compareImport(array $rows, string $type, string $code): ?array {
		$p = DB_PREFIX;
		$changes = $this->details($rows);
		$conflict = false;
		$live = [];
		if (!$this->referencesExist($rows)) {
			return null;
		}
		if ($changes['settings']) {
			$result = $this->db->query("SELECT store_id, `key`, value, serialized FROM {$p}setting WHERE code='{$type}_{$code}' ORDER BY setting_id")->rows;
			foreach ($result as $setting) {
				$live['settings'][$setting['store_id'] . '/' . $setting['key']] = [$setting['value'], (int)$setting['serialized']];
			}
			foreach ($rows['setting'] as $i => $row) {
				$old = $live['settings'][$row['store_id'] . '/' . $row['key']] ?? null;
				$changes['settings'][$i]['change'] = !$old ? 'add' : ($old === [$row['value'], (int)$row['serialized']] ? 'same' : 'update');
			}
		}
		foreach (['modules' => ['module', 'module_id'], 'history' => ['ocn_settings_history', 'record_id']] as $group => [$table, $field]) {
			$ids = array_map('intval', array_column($changes[$group], $field));
			if (!$ids) {
				continue;
			}
			if (!$this->exists($table)) {
				return null;
			}
			$used = $this->db->query("SELECT $field FROM {$p}{$table} WHERE $field IN (" . implode(',', $ids) . ") ORDER BY $field")->rows;
			$live[$group] = array_flip(array_column($used, $field));
			foreach ($ids as $i => $id) {
				$busy = isset($live[$group][$id]);
				$changes[$group][$i]['change'] = $busy ? 'conflict' : 'add';
				$conflict = $conflict || $busy;
			}
		}
		if ($changes['layouts']) {
			$ids = implode(',', array_unique(array_map('intval', array_column($changes['layouts'], 'layout_id'))));
			$key = static fn(array $row): string => strtolower($row['layout_id'] . '/' . $row['code'] . '/' . $row['position']);
			$occupied = [];
			foreach ($this->db->query("SELECT layout_id, code, position FROM {$p}layout_module WHERE layout_id IN ($ids)")->rows as $row) {
				$occupied[$key($row)] = true;
			}
			foreach ($changes['layouts'] as $i => $row) {
				$busy = isset($occupied[$key($row)]);
				$changes['layouts'][$i]['change'] = $busy ? 'conflict' : 'add';
				$conflict = $conflict || $busy;
			}
		}
		return ['changes' => $changes, 'conflict' => $conflict, 'digest' => hash('sha256', json_encode($live, JSON_THROW_ON_ERROR))];
	}

	private function saveImport(string $target, array $rows, ?string $expected): void {
		$this->ensureTable();
		$table = DB_PREFIX . 'ocn_retention';
		$payload = json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
		$this->db->query('START TRANSACTION');
		try {
			$old = $this->db->query("SELECT " . self::REVISION . " AS revision FROM $table WHERE target='$target' FOR UPDATE")->row;
			if (($old['revision'] ?? null) !== $expected) {
				throw new \RuntimeException('Snapshot changed');
			}
			$values = "payload='" . $this->db->escape($payload) . "', created=NOW()";
			$this->db->query($old ? "UPDATE $table SET $values WHERE target='$target'" : "INSERT INTO $table SET target='$target', $values");
			if ($this->db->query("SELECT payload FROM $table WHERE target='$target'")->row['payload'] !== $payload) {
				throw new \RuntimeException('Incomplete snapshot');
			}
			$this->db->query('COMMIT');
		} catch (\Throwable $e) {
			$this->db->query('ROLLBACK');
			throw $e;
		}
	}

	private function preflight(array $rows): void {
		foreach (['module' => 'module_id', 'ocn_settings_history' => 'record_id'] as $table => $id) {
			$ids = array_map('intval', array_column($rows[$table] ?? [], $id));
			if ($ids && $this->db->query("SELECT 1 FROM " . DB_PREFIX . "$table WHERE $id IN (" . implode(',', $ids) . ") LIMIT 1")->num_rows) {
				throw new \RuntimeException('Occupied identifier');
			}
		}
		if (!$this->referencesExist($rows)) {
			throw new \RuntimeException('Missing store or layout');
		}
	}

	private function referencesExist(array $rows): bool {
		foreach (['setting' => ['store', 'store_id'], 'layout_module' => ['layout', 'layout_id']] as $source => [$table, $id]) {
			$ids = array_unique(array_filter(array_map('intval', array_column($rows[$source] ?? [], $id))));
			if ($ids && $this->db->query("SELECT $id FROM " . DB_PREFIX . "$table WHERE $id IN (" . implode(',', $ids) . ")")->num_rows !== count($ids)) {
				return false;
			}
		}
		return true;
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

	private function ensureHistory(): void {
		$p = DB_PREFIX;
		$table = $p . 'ocn_retention_undo';
		if (!$this->exists('ocn_retention_undo')) {
			$this->db->query("CREATE TABLE IF NOT EXISTS $table (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
				target VARCHAR(196) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
				payload LONGTEXT NOT NULL, counts VARCHAR(255) NOT NULL, created DATETIME NOT NULL,
				KEY target_id (target,id), KEY expiry (created)
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
		}
		// The previous one-point schema used target as its primary key.
		if (!$this->db->query("SHOW COLUMNS FROM $table LIKE 'id'")->num_rows) {
			$lock = $this->lockName('history', 'schema');
			if ((int)$this->db->query("SELECT GET_LOCK('$lock', 5) AS locked")->row['locked'] !== 1) {
				throw new \RuntimeException('History migration busy');
			}
			try {
				if (!$this->db->query("SHOW COLUMNS FROM $table LIKE 'id'")->num_rows) {
					$this->db->query("ALTER TABLE $table DROP PRIMARY KEY, ADD id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY FIRST, ADD KEY target_id(target,id), ADD KEY expiry(created)");
				}
			} finally {
				$this->db->query("SELECT RELEASE_LOCK('$lock')");
			}
		}
		if (!$this->exists('ocn_retention_policy')) {
			$this->db->query("CREATE TABLE IF NOT EXISTS {$p}ocn_retention_policy (
				id TINYINT PRIMARY KEY, max_points TINYINT UNSIGNED NOT NULL, max_days SMALLINT UNSIGNED NOT NULL,
				version BIGINT UNSIGNED NOT NULL DEFAULT 1
			) ENGINE=InnoDB");
		}
		$this->db->query("INSERT IGNORE INTO {$p}ocn_retention_policy SET id=1, max_points=5, max_days=30");
	}

	private function canConfigureHistory(): bool {
		return $this->user->hasPermission('modify', 'marketplace/extension') && $this->user->hasPermission('modify', 'setting/setting');
	}

	private function configureHistory(array $post): void {
		if (!$this->canConfigureHistory()) {
			$this->error('error_manager_access');
			return;
		}
		if (($post['ocn_risk_ack'] ?? null) !== '1') {
			$this->error('error_manager_confirm');
			return;
		}
		foreach (['limit' => 50, 'days' => 365] as $field => $max) {
			$value = $post[$field] ?? null;
			if (!is_string($value) || (string)(int)$value !== $value || $value < 1 || $value > $max) {
				$this->error('error_policy');
				return;
			}
		}
		$this->ensureHistory();
		$this->db->query('START TRANSACTION');
		try {
			$history = new RetentionHistory($this->db);
			$old = $history->policy(true);
			if (($post['revision'] ?? null) !== $old['revision']) {
				throw new \UnexpectedValueException();
			}
			$this->db->query("UPDATE " . DB_PREFIX . "ocn_retention_policy SET max_points=" . (int)$post['limit'] . ", max_days=" . (int)$post['days'] . ", version=version+1 WHERE id=1");
			$history->prune($history->policy());
			$this->db->query('COMMIT');
		} catch (\Throwable $e) {
			$this->db->query('ROLLBACK');
			$this->error('error_policy');
			return;
		}
		$this->reply(['success' => $this->messages()['text_policy_saved']]);
	}

	private function historyRevision(array $entries, string $id, array $status): string {
		return $this->revision(hash('sha256', $id . ':' . json_encode($entries, JSON_THROW_ON_ERROR)), $status);
	}

	/** Keep undo separate from pending data: normal installation must never apply it. */
	private function prepareUndo(array $rows): void {
		$this->ensureHistory();
		$this->requireTransactions($rows);
	}

	private function requireTransactions(array $rows): void {
		$p = DB_PREFIX;
		$tables = array_merge(['ocn_retention', 'ocn_retention_undo'], array_keys(array_filter(array_intersect_key($rows, self::FIELDS))));
		$names = "'" . $p . implode("','" . $p, $tables) . "'";
		if ($this->db->query("SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE() AND engine='InnoDB' AND table_name IN ($names)")->num_rows !== count($tables)) {
			throw new \RuntimeException('Restore requires transactional tables');
		}
	}

	private const IDS = ['setting' => 'setting_id', 'layout_module' => 'layout_module_id', 'ocn_settings_history' => 'record_id', 'module' => 'module_id'];

	private function lockedSettings(string $group, array $keys): array {
		if (!$keys) {
			return [];
		}
		$pairs = [];
		foreach ($keys as [$store, $key]) {
			$pairs[] = '(' . (int)$store . ",'" . $this->db->escape($key) . "')";
		}
		return $this->db->query("SELECT setting_id, store_id, code, `key`, value, serialized FROM " . DB_PREFIX . "setting WHERE code='$group' AND (store_id, `key`) IN (" . implode(',', $pairs) . ") ORDER BY setting_id FOR UPDATE")->rows;
	}

	/** Compare only affected rows, plus links that would be orphaned by removing an instance. */
	private function liveDigest(string $target, array $point, ?array $pending = null): string {
		[$package, $type, $code] = explode('/', $target);
		$p = DB_PREFIX;
		$live = ['setting' => $this->lockedSettings($type . '_' . $code, $point['keys'])];
		foreach (self::IDS as $table => $field) {
			if ($table === 'setting' || empty($point['ids'][$table])) {
				continue;
			}
			$ids = implode(',', array_map('intval', $point['ids'][$table]));
			$live[$table] = $this->db->query("SELECT * FROM {$p}{$table} WHERE $field IN ($ids) ORDER BY $field FOR UPDATE")->rows;
		}
		if (!empty($point['ids']['module'])) {
			$ids = array_map('intval', $point['ids']['module']);
			$links = "'" . "$package.$code." . implode("','$package.$code.", $ids) . "'";
			$live['links'] = $this->db->query("SELECT layout_module_id FROM {$p}layout_module WHERE code IN ($links) ORDER BY layout_module_id FOR UPDATE")->rows;
			if ($this->exists('ocn_settings_history')) {
				$live['scopes'] = $this->db->query("SELECT record_id FROM {$p}ocn_settings_history WHERE package='$package' AND SUBSTRING_INDEX(scope, ':', -1) IN ('" . implode("','", $ids) . "') ORDER BY record_id FOR UPDATE")->rows;
			}
		}
		$live['pending'] = $pending ?? $this->db->query("SELECT " . self::REVISION . " AS revision FROM {$p}ocn_retention WHERE target='$target' FOR UPDATE")->row;
		return hash('sha256', json_encode($live, JSON_THROW_ON_ERROR));
	}

	private function saveUndo(object $state, array $point): void {
		$key = $state->key;
		$history = new RetentionHistory($this->db);
		$policy = $history->policy(true);
		$table = DB_PREFIX . 'ocn_retention_undo';
		$point['pending'] = $this->db->query("SELECT " . self::REVISION . " AS revision FROM " . DB_PREFIX . "ocn_retention WHERE target='$key' FOR UPDATE")->row;
		$point['after'] = $this->liveDigest($key, $point, $point['pending']);
		$point['nonce'] = bin2hex(random_bytes(12));
		$counts = json_encode(array_map('count', $this->details($state->rows)), JSON_THROW_ON_ERROR);
		$payload = json_encode($point, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
		$this->db->query("INSERT INTO $table SET target='$key', created=NOW(), counts='$counts', payload='" . $this->db->escape($payload) . "'");
		$id = (int)$this->db->getLastId();
		$stored = $this->db->query("SELECT payload FROM $table WHERE id=$id")->row;
		if (($stored['payload'] ?? null) !== $payload) {
			throw new \RuntimeException('Incomplete undo snapshot');
		}
		$history->prune($policy, $key);
	}

	private function comparisonState(string $target, bool $lock = false): array {
		[$package, $type, $code] = explode('/', $target);
		$kit = (self::PACKAGES[$package] ?? '') === "$type/$code" && $package !== 'ocn_theme_ai_simple' && $this->exists('ocn_settings_history');
		return (new RetentionComparison($this->db))->records($target, $kit, $lock);
	}

	private const GROUP_TABLES = ['settings' => 'setting', 'modules' => 'module', 'layouts' => 'layout_module', 'history' => 'ocn_settings_history'];

	/** A short-lived session ticket binds the comparison, live data and (on confirmation) selection. */
	private function revertTicket(array $context): string {
		$ticket = bin2hex(random_bytes(16));
		$entries = $this->session->data['ocn_reverts'] ?? [];
		$entries[$ticket] = [time() + 600, hash('sha256', serialize($context))];
		$this->session->data['ocn_reverts'] = array_slice($entries, -8, null, true);
		return $ticket;
	}

	private function checkRevertTicket(mixed $ticket, array $context): void {
		$entry = is_string($ticket) ? ($this->session->data['ocn_reverts'][$ticket] ?? null) : null;
		if (!$entry || $entry[0] < time() || !hash_equals($entry[1], hash('sha256', serialize($context)))) {
			throw new \UnexpectedValueException();
		}
	}

	private function comparePoints(string $target, array $post): void {
		$id = $post['id'] ?? null;
		$against = $post['against'] ?? null;
		$action = $post['action'];
		$write = $action === 'revert';
		$error = $action === 'compare' ? 'error_compare' : 'error_revert_changed';
		if (!is_string($id) || !is_string($against) || $id === $against) {
			$this->error($error);
			return;
		}
		$lock = $write ? ' FOR UPDATE' : '';
		$this->db->query($write ? 'START TRANSACTION' : 'START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');
		try {
			$policy = (new RetentionHistory($this->db))->policy($write);
			$table = DB_PREFIX . 'ocn_retention_undo';
			$entries = $this->db->query("SELECT id, " . self::REVISION . " AS revision FROM $table WHERE target='$target' AND created > DATE_SUB(NOW(), INTERVAL " . $policy['days'] . " DAY) ORDER BY id DESC$lock")->rows;
			$chain = array_column($entries, 'revision', 'id');
			$status = $this->status(...explode('/', $target));
			if (!isset($chain[$id]) || ($post['revision'] ?? null) !== $this->historyRevision($chain, $id, $status)
				|| ($against === 'current' ? !$status['installed'] : !isset($chain[$against]))) {
				throw new \UnexpectedValueException();
			}
			$comparison = new RetentionComparison($this->db);
			$point = $this->readPoint((int)$id);
			$left = $comparison->fromPoint($point);
			$live = $this->comparisonState($target, $write);
			$current = $comparison->view($live);
			$other = $against === 'current' ? null : $this->readPoint((int)$against);
			$right = $other ? $comparison->fromPoint($other) : $current;
			$partial = static fn(array $p): bool => !isset($p['records']) && !isset($p['comparison']);
			$indices = [];
			$result = $comparison->compare($left, $partial($point), $right, $other && $partial($other), $indices);
			$allowed = $status['installed'] && $status['available'] && $status['can_modify'];
			$source = $point['records'] ?? [];
			foreach ($point['before'] ?? [] as $row) {
				$source['setting'][$row['store_id'] . '/' . $row['key']] ??= $row;
			}
			$options = [];
			foreach ($indices as $group => $keys) {
				$name = self::GROUP_TABLES[$group];
				foreach ($keys as $i => $key) {
					$can = $allowed && (!isset($left[$group][$key]) || isset($source[$name][$key]))
						&& ($left[$group][$key] ?? null) !== ($current[$group][$key] ?? null);
					if ($group === 'settings') {
						$can = $can && !str_contains($key, '#') && !isset($left[$group][$key . '#2']) && !isset($current[$group][$key . '#2']);
					}
					$result['changes'][$group][$i]['selectable'] = $can;
					if ($can) {
						$options[$name][$i] = $key;
					}
				}
			}
			$pending = $this->db->query("SELECT " . self::REVISION . " AS revision FROM " . DB_PREFIX . "ocn_retention WHERE target='$target'$lock")->row;
			$context = [$this->user->getId(), $target, $id, $against, $post['revision'], $policy, $pending, hash('sha256', serialize($live))];
			if ($action === 'compare') {
				$result['ticket'] = $options ? $this->revertTicket($context) : '';
				$response = ['comparison' => $result];
			} else {
				$selection = $this->splitSelection($options, $post['selection'] ?? null);
				if (!$selection) {
					$error = 'error_revert_selection';
					throw new \UnexpectedValueException();
				}
				$pick = array_filter($selection[0]);
				$confirmation = [...$context, $pick];
				$this->checkRevertTicket($post['ticket'] ?? null, $write ? $confirmation : $context);
				$error = 'error_revert_dependency';
				$planned = $this->applySelection($target, $live, $source, $pick, $write, true);
				if ($write) {
					unset($this->session->data['ocn_reverts'][$post['ticket']]);
					$response = ['success' => $this->messages()['text_reverted']];
				} else {
					$preview = $comparison->compare($current, false, $comparison->view($planned), false);
					$preview['ticket'] = $this->revertTicket($confirmation);
					$response = ['preview' => $preview];
				}
			}
			$this->db->query('COMMIT');
		} catch (\Throwable $e) {
			$this->db->query('ROLLBACK');
			if (!$e instanceof \UnexpectedValueException) {
				$this->failure($e);
			}
			$this->error($error);
			return;
		}
		$this->reply($response);
	}

	/** Preview, apply and undo use the same final-state dependency checks. */
	private function applySelection(string $target, array $live, array $source, array $pick, bool $write, bool $save): array {
		[$package, $type, $code] = explode('/', $target);
		$planned = $live;
		$changes = $keys = $ids = [];
		$lock = $write ? ' FOR UPDATE' : '';
		foreach ($pick as $table => $indices) {
			$field = self::IDS[$table];
			foreach ($indices as $key) {
				$old = $live[$table][$key] ?? null;
				$new = $source[$table][$key] ?? null;
				$row = $new ?? $old;
				if (!$row) {
					throw new \UnexpectedValueException();
				}
				if ($table === 'setting') {
					$keys[] = [(int)$row['store_id'], $row['key']];
				}
				$ids[$table][] = (int)$row[$field];
				$changes[$table][] = $row;
				if ($new) {
					if ((!$old || $old[$field] != $new[$field]) && $this->db->query("SELECT $field FROM " . DB_PREFIX . "$table WHERE $field=" . (int)$new[$field] . $lock)->num_rows) {
						throw new \UnexpectedValueException();
					}
					$planned[$table][$key] = $new;
				} else {
					unset($planned[$table][$key]);
				}
			}
		}
		$this->requireTransactions($changes);
		if (!$this->referencesExist($changes)) {
			throw new \UnexpectedValueException();
		}
		$removed = array_diff_key($live['module'], $planned['module']);
		$links = [];
		$selectedLinks = array_flip($pick['layout_module'] ?? []);
		$selectedHistory = array_flip($pick['ocn_settings_history'] ?? []);
		foreach ($planned['layout_module'] as $id => $row) {
			$selected = isset($selectedLinks[$id]);
			$base = "$package.$code";
			if ($row['code'] !== $base) {
				$module = substr($row['code'], strlen($base) + 1);
				if (isset($removed[$module]) || ($selected && !isset($planned['module'][$module]))) {
					throw new \UnexpectedValueException();
				}
			}
			$link = serialize([$row['layout_id'], $row['code'], $row['position'], $row['sort_order']]);
			if (isset($links[$link]) && ($selected || $links[$link])) {
				throw new \UnexpectedValueException();
			}
			$links[$link] = $selected;
		}
		foreach ($planned['ocn_settings_history'] as $id => $row) {
			if (preg_match('/:([1-9][0-9]*)$/D', $row['scope'], $m)
				&& (isset($removed[$m[1]]) || (isset($selectedHistory[$id])
					&& isset($source['module'][$m[1]]) && !isset($planned['module'][$m[1]])))) {
				throw new \UnexpectedValueException();
			}
		}
		if (!$write) {
			return $planned;
		}

		foreach (self::IDS as $table => $field) {
			foreach ($pick[$table] ?? [] as $key) {
				if (isset($live[$table][$key])) {
					$this->db->query("DELETE FROM " . DB_PREFIX . "$table WHERE $field=" . (int)$live[$table][$key][$field]);
					if ($this->db->countAffected() !== 1) {
						throw new \UnexpectedValueException();
					}
				}
			}
		}
		foreach (array_reverse(self::IDS) as $table => $field) {
			foreach ($pick[$table] ?? [] as $key) {
				if (isset($planned[$table][$key])) {
					$this->insertRecord($table, $planned[$table][$key]);
				}
			}
		}
		$actual = $this->comparisonState($target, true);
		foreach ($planned as $table => $records) {
			ksort($records);
			ksort($actual[$table]);
			if ($actual[$table] !== $records) {
				throw new \UnexpectedValueException();
			}
		}
		if ($save) {
			$this->saveUndo((object)['key' => $target, 'rows' => $changes], ['records' => $live, 'revert' => $pick, 'keys' => $keys, 'ids' => $ids]);
		}
		return $planned;
	}

	private function readPoint(int $id): array {
		$stored = $this->db->query("SELECT payload FROM " . DB_PREFIX . "ocn_retention_undo WHERE id=$id")->row;
		return json_decode($stored['payload'], true, 32, JSON_THROW_ON_ERROR);
	}

	private function reverseStep(string $target, string $type, string $code, array $point): array {
		if (isset($point['revert'])) {
			$this->applySelection($target, $this->comparisonState($target, true), $point['records'], $point['revert'], true, false);
			return $point['pending'];
		}
		$p = DB_PREFIX;
		foreach (self::IDS as $name => $field) {
			if (!empty($point['ids'][$name])) {
				$ids = implode(',', array_map('intval', $point['ids'][$name]));
				$this->db->query("DELETE FROM {$p}{$name} WHERE $field IN ($ids)");
				if ($this->db->countAffected() !== count($point['ids'][$name])) {
					throw new \UnexpectedValueException();
				}
			}
		}
		foreach ($point['before'] as $row) {
			$this->insertRecord('setting', $row);
		}
		if ($this->lockedSettings($type . '_' . $code, $point['keys']) !== $point['before']) {
			throw new \RuntimeException('Incomplete setting rollback');
		}
		$payload = $this->db->escape($point['source']['payload']);
		$created = $this->db->escape($point['source']['created']);
		$this->db->query("DELETE FROM {$p}ocn_retention WHERE target='$target'");
		$this->db->query("INSERT INTO {$p}ocn_retention SET target='$target', created='$created', payload='$payload'");
		$source = $this->db->query("SELECT " . self::REVISION . " AS revision FROM {$p}ocn_retention WHERE target='$target'")->row;
		if ($source['revision'] !== $point['source']['revision']) {
			throw new \RuntimeException('Incomplete snapshot rollback');
		}
		return $source;
	}

	private function undo(string $target, array $post, bool $discard): void {
		$p = DB_PREFIX;
		[$package, $type, $code] = explode('/', $target);
		$table = $p . 'ocn_retention_undo';
		if (!$this->exists('ocn_retention_undo')) {
			$this->error('error_undo_changed');
			return;
		}
		$this->db->query('START TRANSACTION');
		try {
			$policy = (new RetentionHistory($this->db))->policy(true);
			$status = $this->status($package, $type, $code);
			$entries = $this->db->query("SELECT id, " . self::REVISION . " AS revision, created <= DATE_SUB(NOW(), INTERVAL " . $policy['days'] . " DAY) AS expired FROM $table WHERE target='$target' ORDER BY id DESC FOR UPDATE")->rows;
			$chain = array_column($entries, 'revision', 'id');
			$id = $post['id'] ?? '';
			if (!is_string($id) || !isset($chain[$id]) || array_filter(array_column($entries, 'expired'))
				|| ($post['revision'] ?? null) !== $this->historyRevision($chain, $id, $status)) {
				throw new \UnexpectedValueException();
			}
			$id = (int)$id;
			if ($discard) {
				$this->db->query("DELETE FROM $table WHERE target='$target' AND id <= $id");
			} else {
				if (!$status['installed'] || !$status['available']) {
					throw new \UnexpectedValueException();
				}
				foreach ($entries as $index => $entry) {
					$step = (int)$entry['id'];
					if ($step < $id) {
						// A selective step leaves the pending snapshot and prior revision intact.
						if (isset($point['revert']) && $index === 1) {
							break;
						}
						// The new head now guards the snapshot returned by the selected step.
						$previous = $this->readPoint($step);
						$previous['expected'] = $source;
						$payload = $this->db->escape(json_encode($previous, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
						$this->db->query("UPDATE $table SET payload='$payload' WHERE id=$step");
						break;
					}
					$point = $this->readPoint($step);
					$this->requireTransactions($point['ids']);
					if ($index === 0 && isset($point['pending'])) {
						$pending = $this->db->query("SELECT " . self::REVISION . " AS revision FROM {$p}ocn_retention WHERE target='$target' FOR UPDATE")->row;
						if ($pending !== ($point['expected'] ?? $point['pending'])) {
							throw new \UnexpectedValueException();
						}
					}
					if ($this->liveDigest($target, $point, $point['pending'] ?? null) !== $point['after']) {
						throw new \UnexpectedValueException();
					}
					$source = $this->reverseStep($target, $type, $code, $point);
				}
				$this->db->query("DELETE FROM $table WHERE target='$target' AND id >= $id");
			}
			$this->db->query('COMMIT');
		} catch (\Throwable $e) {
			$this->db->query('ROLLBACK');
			if (!$e instanceof \UnexpectedValueException) {
				$this->failure($e);
			}
			$this->error($e instanceof \UnexpectedValueException ? 'error_undo_changed' : 'error_undo_failed');
			return;
		}
		$this->reply(['success' => $this->messages()[$discard ? 'text_undo_deleted' : 'text_rolled_back']]);
	}

	private function insertRecord(string $table, array $row): void {
		$values = [];
		$fields = self::FIELDS[$table];
		if ($table === 'setting' && isset($row['setting_id'])) {
			$fields = 'setting_id,' . $fields;
		}
		if ($table === 'layout_module' && isset($row['layout_module_id'])) {
			$fields = 'layout_module_id,' . $fields;
		}
		foreach (explode(',', $fields) as $name) {
			$value = $row[$name];
			$values[] = "`$name`=" . ($value === null ? 'NULL' : "'" . $this->db->escape((string)$value) . "'");
		}
		$this->db->query("INSERT INTO " . DB_PREFIX . "$table SET " . implode(',', $values));
	}

	private function restore(object $state): void {
		$p = DB_PREFIX;
		$this->prepareUndo($state->rows);
		$this->db->query('START TRANSACTION');
		try {
			// Installation may have written defaults. Recheck dependencies inside the transaction.
			$snapshotTable = $p . 'ocn_retention';
			$current = $this->db->query("SELECT created, payload, " . self::REVISION . " AS revision FROM $snapshotTable WHERE target='$state->key' FOR UPDATE")->row;
			if (!$current || (isset($state->revision) && $state->revision !== $current['revision'])
				|| !$this->layoutsReady($state->rows, "$state->package.$state->code")) {
				throw new \RuntimeException('Snapshot or module dependency changed');
			}
			$keys = array_map(static fn(array $row): array => [(int)$row['store_id'], $row['key']], $state->rows['setting']);
			$before = $this->lockedSettings($state->type . '_' . $state->code, $keys);
			$point = ['records' => $this->comparisonState($state->key, true), 'source' => $current, 'keys' => $keys, 'before' => $before, 'ids' => []];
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
					$this->insertRecord($table, $row);
					$id = (int)($row[self::IDS[$table]] ?? $this->db->getLastId());
					if ($id <= 0) {
						throw new \RuntimeException('Missing restored identifier');
					}
					$point['ids'][$table][] = $id;
				}
			}
			if (!empty($state->remaining)) {
				$payload = json_encode($state->remaining, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
				$this->db->query("UPDATE $snapshotTable SET payload='" . $this->db->escape($payload) . "' WHERE target='$state->key'");
				$stored = $this->db->query("SELECT payload FROM $snapshotTable WHERE target='$state->key'")->row;
				if (($stored['payload'] ?? null) !== $payload) {
					throw new \RuntimeException('Incomplete remainder');
				}
			} else {
				$this->db->query("DELETE FROM $snapshotTable WHERE target='$state->key'");
			}
			$this->saveUndo($state, $point);
			$this->db->query('COMMIT');
		} catch (\Throwable $e) {
			$this->db->query('ROLLBACK');
			throw $e;
		}
	}
}
