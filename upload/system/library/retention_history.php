<?php
namespace Opencart\System\Library;

final class RetentionHistory {
	public function __construct(private DB $db) {
	}

	/** Cron may run before the first restore or while upgrading an older store. */
	public function scheduled(): void {
		$p = DB_PREFIX;
		if (!$this->db->query("SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='{$p}ocn_retention_policy'")->num_rows) {
			return;
		}
		if ($this->db->query("SELECT code FROM {$p}event WHERE status=1 AND code IN ('re_retention_ui','re_retention_before','re_retention_after')")->num_rows !== 3) {
			return;
		}
		$this->cleanup();
	}

	public function cleanup(): array {
		$this->db->query('START TRANSACTION');
		try {
			$policy = $this->policy(true);
			$this->prune($policy);
			$this->db->query('COMMIT');
			return $policy;
		} catch (\Throwable $e) {
			$this->db->query('ROLLBACK');
			throw $e;
		}
	}

	public function policy(bool $lock = false): array {
		$row = $this->db->query("SELECT max_points, max_days, version FROM " . DB_PREFIX . "ocn_retention_policy WHERE id=1" . ($lock ? ' FOR UPDATE' : ''))->row;
		if (!$row || $row['max_points'] < 1 || $row['max_points'] > 50 || $row['max_days'] < 1 || $row['max_days'] > 365) {
			throw new \RuntimeException('Invalid retention policy');
		}
		return ['limit' => (int)$row['max_points'], 'days' => (int)$row['max_days'], 'revision' => (string)$row['version']];
	}

	/** Delete a prefix only. A gap could make an old point unsafe to apply. */
	public function prune(array $policy, string $target = ''): void {
		$table = DB_PREFIX . 'ocn_retention_undo';
		$where = $target === '' ? '' : " WHERE target='$target'";
		$days = $policy['days'];
		$limit = $policy['limit'];
		$sql = "SELECT target, MAX(IF(created <= DATE_SUB(NOW(), INTERVAL $days DAY), id, 0)) AS expired, COUNT(*) AS total FROM $table$where GROUP BY target HAVING expired > 0 OR total > $limit";
		foreach ($this->db->query($sql)->rows as $row) {
			$key = $this->db->escape($row['target']);
			$cutoff = (int)$row['expired'];
			if ($row['total'] > $limit) {
				$id = $this->db->query("SELECT id FROM $table WHERE target='$key' ORDER BY id DESC LIMIT $limit,1")->row;
				$cutoff = max($cutoff, (int)($id['id'] ?? 0));
			}
			$this->db->query("DELETE FROM $table WHERE target='$key' AND id <= $cutoff");
		}
	}
}
