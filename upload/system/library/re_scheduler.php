<?php
namespace Opencart\System\Library;

use Opencart\System\Engine\Registry;

/** RE dispatches the same catalog controllers from CLI and manual admin runs. */
final class ReScheduler {
	private const LIMIT = 50;
	private const STUCK = 900;
	private const TABLE = DB_PREFIX . 're_cron_history';

	private DB $db;
	private bool $ready = false;

	public function __construct(private Registry $registry) {
		$this->db = $registry->get('db');
	}

	/** One bounded JSON list per job. Row zero records the external heartbeat only. */
	private function prepare(): void {
		if (!$this->ready) {
			$this->db->query("CREATE TABLE IF NOT EXISTS " . self::TABLE . " (
				cron_id INT UNSIGNED NOT NULL PRIMARY KEY,
				updated BIGINT UNSIGNED NOT NULL,
				history MEDIUMTEXT NOT NULL
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
			$this->ready = true;
		}
	}

	private function save(int $id, array $runs): void {
		$json = $this->db->escape(json_encode(array_slice($runs, 0, self::LIMIT), JSON_THROW_ON_ERROR));
		$this->db->query("INSERT INTO " . self::TABLE . " SET cron_id=$id, updated=UNIX_TIMESTAMP(), history='$json'
			ON DUPLICATE KEY UPDATE updated=UNIX_TIMESTAMP(), history='$json'");
	}

	private function next(array $job): int {
		if (!$job['status'] || !in_array($job['cycle'], ['minute', 'hour', 'day', 'week', 'month', 'year'], true)) {
			return 0;
		}
		$last = strtotime($job['date_modified']);
		return $last > 0 ? (int)strtotime('+1 ' . $job['cycle'], $last) : 1;
	}

	private function revision(array $job, string $history): string {
		// date_modified has only second precision. Bind manual actions to the
		// run generation too, including transitions from running to completed.
		return hash('sha256', serialize($job) . $history);
	}

	public function overview(): array {
		$heartbeat = 0;
		$runs = $history = $payloads = [];
		$table = self::TABLE;
		if ($this->ready || $this->db->query("SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='$table'")->num_rows) {
			$this->ready = true;
			foreach ($this->db->query("SELECT * FROM $table")->rows as $row) {
				if (!(int)$row['cron_id']) {
					$heartbeat = (int)$row['updated'];
					continue;
				}
				$payloads[$row['cron_id']] = $row['history'];
				$entries = json_decode($row['history'], true, 8, JSON_THROW_ON_ERROR);
				foreach ($entries as $entry) {
					unset($entry['nonce']);
					if ($entry['state'] === 'running' && $entry['started'] < time() - self::STUCK) {
						$entry['state'] = 'stuck';
					}
					$history[$row['cron_id']] ??= $entry;
					$runs[] = $entry;
				}
			}
		}
		usort($runs, static fn(array $a, array $b): int => $b['started'] <=> $a['started']);
		$runs = array_slice($runs, 0, self::LIMIT);
		$jobs = [];
		foreach ($this->db->query("SELECT * FROM " . DB_PREFIX . "cron ORDER BY cron_id")->rows as $job) {
			$row = $history[$job['cron_id']] ?? [];
			$jobs[] = $job + [
				'revision' => $this->revision($job, $payloads[$job['cron_id']] ?? '[]'), 'next' => $this->next($job),
				'last' => $row['started'] ?? 0, 'duration' => $row['duration'] ?? null,
				'state' => $row['state'] ?? 'idle'
			];
		}
		return compact('jobs', 'runs', 'heartbeat');
	}

	public function scheduled(): void {
		$this->prepare();
		$this->save(0, []);
		$this->db->query("DELETE h FROM " . self::TABLE . " h LEFT JOIN " . DB_PREFIX . "cron c ON c.cron_id=h.cron_id
			WHERE h.cron_id>0 AND c.cron_id IS NULL AND h.updated<UNIX_TIMESTAMP()-2592000");
		foreach ($this->db->query("SELECT * FROM " . DB_PREFIX . "cron WHERE status=1 ORDER BY date_modified")->rows as $job) {
			$next = $this->next($job);
			if ($next && $next <= time()) {
				try {
					$this->dispatch((int)$job['cron_id'], $this->revision($job, ''), false);
				} catch (\RuntimeException $e) {
					// A concurrent manual run or a configuration change supersedes this tick.
					if (!in_array($e->getMessage(), ['busy', 'disabled', 'stale'], true)) {
						throw $e;
					}
				}
			}
		}
	}

	public function run(int $id, string $revision): bool {
		return $this->dispatch($id, $revision, true);
	}

	public function toggle(int $id, string $revision, bool $enabled): void {
		$this->prepare();
		$this->locked($id, $revision, function(array $job) use ($enabled, $id): bool {
			$this->db->query("UPDATE " . DB_PREFIX . "cron SET status=" . (int)$enabled . " WHERE cron_id=$id");
			return true;
		});
	}

	private function locked(int $id, string $revision, callable $callback, bool $manual = true): bool {
		$key = 're.cron.' . substr(hash('sha256', DB_DATABASE . '/' . DB_PREFIX . '/' . $id), 0, 48);
		if ((int)$this->db->query("SELECT GET_LOCK('$key', 0) AS acquired")->row['acquired'] !== 1) {
			throw new \RuntimeException('busy');
		}
		try {
			$job = $this->db->query("SELECT * FROM " . DB_PREFIX . "cron WHERE cron_id=$id")->row;
			$previous = $this->db->query("SELECT history FROM " . self::TABLE . " WHERE cron_id=$id")->row;
			$history = $previous['history'] ?? '[]';
			if ($id < 1 || !$job || !hash_equals($this->revision($job, $manual ? $history : ''), $revision)) {
				throw new \RuntimeException('stale');
			}
			return $callback($job, $history);
		} finally {
			$this->db->query("SELECT RELEASE_LOCK('$key')");
		}
	}

	private function dispatch(int $id, string $revision, bool $manual): bool {
		if ($this->registry->get('config')->get('application') !== 'Catalog') {
			throw new \RuntimeException('unsupported');
		}
		$this->prepare();
		return $this->locked($id, $revision, function(array $job, string $history) use ($manual, $id): bool {
			if (!$job['status']) {
				throw new \RuntimeException('disabled');
			}
			$route = $job['action'];
			$runs = json_decode($history, true, 8, JSON_THROW_ON_ERROR);
			// We own the per-job lock, so any earlier unfinished run lost its process.
			if (($runs[0]['state'] ?? '') === 'running') {
				$runs[0]['state'] = 'error';
				$runs[0]['error'] = 'Interrupted';
			}
			array_unshift($runs, [
				'code' => $job['code'], 'started' => time(), 'duration' => null,
				'manual' => $manual, 'state' => 'running', 'error' => '', 'nonce' => bin2hex(random_bytes(8))
			]);
			$this->save($id, $runs);
			// Match OpenCart's retry interval, including for failed jobs.
			$this->db->query("UPDATE " . DB_PREFIX . "cron SET date_modified=NOW() WHERE cron_id=$id");
			$start = hrtime(true);
			try {
				if ($route === 'cron/cron' || !preg_match('~^(?:extension/[a-z0-9_]+/)?cron/[a-z0-9_]+$~D', $route)) {
					$runs[0]['error'] = 'Unsupported cron action';
				} else {
					$result = $this->registry->get('load')->controller($route, $id, $job['code'], $job['cycle'], $job['date_added'], $job['date_modified']);
					if ($result instanceof \Throwable || $result === false) {
						$runs[0]['error'] = 'Controller failed';
					}
				}
			} catch (\Throwable $e) {
				// Exception messages and traces can contain credentials and payloads.
				$runs[0]['error'] = $e instanceof \Error ? 'PHP error' : 'Controller exception';
			}
			$ok = $runs[0]['error'] === '';
			$runs[0]['state'] = $ok ? 'success' : 'error';
			$runs[0]['duration'] = (int)round((hrtime(true) - $start) / 1000000);
			$this->save($id, $runs);
			if (!$ok) {
				$this->registry->get('log')->write("RE cron #$id: " . $runs[0]['error']);
			}
			return $ok;
		}, $manual);
	}
}
