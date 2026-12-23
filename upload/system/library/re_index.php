<?php
declare(strict_types=1);

namespace Opencart\System\Library;

/** The installer, update bridge and maintenance UI share the same ownership rules. */
final class ReIndex {
	private const NAME = 'ocn_re_path_id';
	private const MARKER = 'OCN RE2 category_path ';
	private string $table;

	public function __construct(private object $db, private string $prefix) {
		if (!preg_match('/^[a-zA-Z0-9_]*$/D', $prefix)) {
			throw new \InvalidArgumentException('Invalid table prefix');
		}

		$this->table = $prefix . 'category_path';
	}

	/** A full visible leftmost path_id is sufficient, even on a composite or unique key. */
	private function inspect(): array {
		$keys = [];

		foreach ($this->db->query("SHOW INDEX FROM `{$this->table}`")->rows as $row) {
			$keys[strtolower($row['Key_name'])][(int)$row['Seq_in_index']] = $row;
		}

		$external = false;

		foreach ($keys as $name => $parts) {
			$first = $parts[1] ?? [];
			if (($first['Column_name'] ?? '') !== 'path_id' || $first['Sub_part'] !== null ||
				$first['Index_type'] !== 'BTREE' || ($first['Visible'] ?? 'YES') !== 'YES' ||
				($first['Ignored'] ?? 'NO') !== 'NO') {
				continue;
			}

			if ($name === self::NAME && count($parts) === 1 && $first['Key_name'] === self::NAME &&
				(int)$first['Non_unique'] === 1 && ($first['Collation'] ?? 'A') === 'A' &&
				preg_match('/^' . self::MARKER . '([a-f0-9]{32})$/D', $first['Index_comment'] ?? '', $matches)) {
				return ['managed', $matches[1]];
			}

			$external = true;
		}

		return [$external ? 'external' : (isset($keys[self::NAME]) ? 'conflict' : 'missing'), null];
	}

	public function state(): string {
		return $this->inspect()[0];
	}

	/**
	 * Call outside transactions. ALTER commits implicitly. The updater supplies its
	 * persisted operation ID to distinguish a replacement from the original key.
	 */
	public function set(bool $enabled, ?string $operation = null): string {
		if ($operation !== null && !preg_match('/^[a-f0-9]{32}$/D', $operation)) {
			throw new \InvalidArgumentException('Invalid index operation');
		}

		// Reentrant on the same MySQL/MariaDB connection as the RE bridge.
		$database = $this->db->query('SELECT DATABASE() AS db')->row['db'];
		$lock = hash('sha256', $database . ':' . $this->prefix . 'ocn_updater');
		if ((int)$this->db->query("SELECT GET_LOCK('$lock',0) AS acquired")->row['acquired'] !== 1) {
			throw new \RuntimeException('Update in progress');
		}

		try {
			[$state, $owner] = $this->inspect();
			if (!$enabled && ($state !== 'managed' || ($operation !== null && $owner !== $operation))) {
				return $state;
			}
			if ($enabled && $state !== 'missing') {
				if ($state === 'conflict') {
					throw new \RuntimeException('Reserved index name is occupied');
				}
				return $state;
			}

			$name = self::NAME;
			$tag = $operation ?? bin2hex(random_bytes(16));
			$comment = self::MARKER . $tag;
			$action = $enabled ? "ADD INDEX `$name` (`path_id`) COMMENT '$comment'" : "DROP INDEX `$name`";
			$timeout = (int)$this->db->query('SELECT @@SESSION.lock_wait_timeout AS seconds_wait')->row['seconds_wait'];
			$this->db->query('SET SESSION lock_wait_timeout = 5');
			try {
				$this->db->query("ALTER TABLE `{$this->table}` $action");
			} finally {
				$this->db->query("SET SESSION lock_wait_timeout = $timeout");
			}
			[$result, $marker] = $this->inspect();
			if ($enabled ? $marker !== $tag : $marker !== null) {
				throw new \RuntimeException('Index verification failed');
			}

			return $result;
		} finally {
			$this->db->query("SELECT RELEASE_LOCK('$lock')");
		}
	}
}
