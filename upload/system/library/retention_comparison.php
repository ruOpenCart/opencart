<?php
namespace Opencart\System\Library;

/** Values not on the display allowlist are compared on the server only. */
final class RetentionComparison {
	private const GROUPS = ['settings' => [], 'modules' => [], 'layouts' => [], 'history' => []];

	public function __construct(private DB $db) {
	}

	public function capture(string $target, bool $kit): array {
		[$package, $type, $code] = explode('/', $target);
		$p = DB_PREFIX;
		$data = self::GROUPS;
		$settings = $this->db->query("SELECT store_id, `key`, value, serialized FROM {$p}setting WHERE code='{$type}_{$code}' ORDER BY setting_id")->rows;
		$this->settings($data, $settings);
		if ($type === 'module') {
			$base = "$package.$code";
			foreach ($this->db->query("SELECT module_id, name, setting FROM {$p}module WHERE code='$base' ORDER BY module_id")->rows as $row) {
				$id = $row['module_id'];
				$data['modules'][$id] = ['label' => "#$id · " . $row['name'], 'fields' => [
					'name' => $row['name']
				] + $this->configuration($row['setting'], 'setting')];
			}
			$sql = "SELECT layout_module_id, layout_id, code, position, sort_order FROM {$p}layout_module WHERE code='$base' OR LEFT(code, CHAR_LENGTH('$base.'))='$base.' ORDER BY layout_module_id";
			foreach ($this->db->query($sql)->rows as $row) {
				$id = $row['layout_module_id'];
				unset($row['layout_module_id']);
				$data['layouts'][$id] = ['label' => "#$id · " . $row['code'], 'fields' => array_map('strval', $row)];
			}
		}
		if ($kit) {
			$sql = "SELECT record_id, scope, category, created, SHA2(author,256) AS author_hash, SHA2(payload,256) AS payload_hash FROM {$p}ocn_settings_history WHERE package='$package' ORDER BY record_id";
			foreach ($this->db->query($sql)->rows as $row) {
				$id = $row['record_id'];
				$data['history'][$id] = ['label' => "#$id · " . $row['scope'], 'fields' => [
					'scope' => $row['scope'], 'category' => $row['category'], 'created' => $row['created'],
					'author' => [$row['author_hash']], 'payload' => [$row['payload_hash']]
				]];
			}
		}
		return $data;
	}

	private function settings(array &$data, array $rows): void {
		foreach ($rows as $row) {
			$id = $row['store_id'] . '/' . $row['key'];
			$value = (string)$row['value'];
			$fields = ['serialized' => (string)$row['serialized']];
			if ($row['serialized']) {
				$fields += $this->configuration($value, 'value');
			} else {
				$fields['value'] = $this->display($row['key'], $value);
			}
			// Preserve duplicate setting keys in their original order.
			$label = $row['store_id'] . ' · ' . $row['key'];
			$index = $id;
			for ($n = 2; isset($data['settings'][$index]); $n++) {
				$index = $id . '#' . $n;
			}
			$data['settings'][$index] = ['label' => $label, 'fields' => $fields];
		}
	}

	private function display(string $key, string $value): string|array {
		if (preg_match('/(?:^|_)(status|enabled)$/D', $key) && in_array($value, ['0','1'], true)) {
			return $value;
		}
		if (preg_match('/(?:^|_)(sort_order|width|height|limit)$/D', $key) && preg_match('/^-?[0-9]{1,6}$/D', $value)) {
			return $value;
		}
		return [hash('sha256', $value)];
	}

	/** Split known configuration fields, never expose arbitrary JSON keys or nested contents. */
	private function configuration(?string $json, string $fallback): array {
		$settings = json_decode((string)$json, true, 64);
		if (!is_array($settings) || !$settings || array_is_list($settings)) {
			return [$fallback => [hash('sha256', (string)$json)]];
		}
		$fields = [];
		foreach (['status','enabled','sort_order','width','height','limit','slide','image','link','title','description','layout','language','product','category'] as $key) {
			if (!array_key_exists($key, $settings)) {
				continue;
			}
			$value = $settings[$key];
			$fields[$key] = is_int($value) || is_string($value) ? $this->display($key, (string)$value) : [hash('sha256', serialize($value))];
			unset($settings[$key]);
		}
		if ($settings) {
			ksort($settings);
			$fields[$fallback] = [hash('sha256', serialize($settings))];
		}
		return $fields;
	}

	/** Legacy points describe only replaced settings and newly inserted IDs. Null means known absent. */
	public function fromPoint(array $point): array {
		if (isset($point['comparison'])) {
			return $point['comparison'];
		}
		$data = self::GROUPS;
		$this->settings($data, $point['before']);
		foreach ($point['keys'] as [$store, $key]) {
			$data['settings'][$store . '/' . $key] ??= null;
		}
		foreach (['module' => 'modules', 'layout_module' => 'layouts', 'ocn_settings_history' => 'history'] as $table => $group) {
			foreach ($point['ids'][$table] ?? [] as $id) {
				$data[$group][$id] = null;
			}
		}
		return $data;
	}

	public function compare(array $left, bool $partialLeft, array $right, bool $partialRight): array {
		$changes = self::GROUPS;
		$same = 0;
		foreach (self::GROUPS as $group => $_) {
			$a = $left[$group];
			$b = $right[$group];
			foreach (array_keys($a + $b) as $id) {
				if (($partialLeft && !array_key_exists($id, $a)) || ($partialRight && !array_key_exists($id, $b))) {
					continue;
				}
				$before = $a[$id] ?? null;
				$after = $b[$id] ?? null;
				$old = $before['fields'] ?? [];
				$new = $after['fields'] ?? [];
				$fields = [];
				foreach (array_keys($old + $new) as $name) {
					$x = $old[$name] ?? null;
					$y = $new[$name] ?? null;
					if ($x !== $y) {
						$fields[] = ['name' => $name, 'before' => is_array($x) ? '•••' : $x, 'after' => is_array($y) ? '•••' : $y];
					}
				}
				if (!$fields) {
					$same += (int)($before !== null);
					continue;
				}
				$changes[$group][] = [
					'label' => $after['label'] ?? $before['label'],
					'change' => !$before ? 'add' : (!$after ? 'remove' : 'update'),
					'fields' => $fields
				];
			}
		}
		return ['partial' => $partialLeft || $partialRight, 'changes' => $changes, 'same' => $same];
	}
}
