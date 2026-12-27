<?php
namespace Opencart\System\Library;

use Opencart\System\Engine\Registry;

/** RE dispatches the same catalog controllers from CLI and manual admin runs. */
final class ReScheduler {
	private const LIMIT = 50;
	private const STUCK = 900;
	private const TABLE = DB_PREFIX . 're_cron_history';
	private const BACKOFF = [300, 900];
	private static array $active = [];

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

	// Only the reviewed ECB and CBR providers replace absolute rates. Never
	// replay arbitrary extension actions, paid API calls, mail or subscriptions.
	private function policy(array $job): array {
		$job['cycles'] = match ([$job['code'], $job['action']]) {
			['currency', 'cron/currency'] => ['hour', 'day', 'week', 'month'],
			['ocn_updater_daily', 'extension/ocn_updater/cron/updater'] => ['hour', 'day', 'week'],
			default => []
		};
		$job['previous_cycle'] = '';
		if (!in_array($job['cycle'], $job['cycles'], true)) {
			$job['cycles'] = [];
		} else {
			$id = (int)$job['cron_id'];
			$setting = $this->db->query("SELECT `value` FROM " . DB_PREFIX . "setting
				WHERE store_id=0 AND code='re_cron' AND `key`='re_cron_cycle_$id'")->row;
			$job['cycle_revision'] = $setting['value'] ?? '';
			$prior = json_decode($job['cycle_revision'], true);
			if (($prior['target'] ?? '') === $job['cycle'] && ($prior['action'] ?? '') === $job['action']
				&& ($prior['created'] ?? '') === $job['date_added'] && in_array($prior['from'] ?? '', $job['cycles'], true)) {
				$job['previous_cycle'] = $prior['from'];
			}
		}
		$job['retry_allowed'] = $job['retry_enabled'] = false;
		if ($job['action'] !== 'cron/currency' || $job['code'] !== 'currency' || $job['cycle'] === 'minute') {
			return $job;
		}
		$provider = (string)$this->registry->get('config')->get('config_currency_engine');
		$expected = ['ecb' => 'opencart', 'cbr' => 'ocn_currency_cbr'][$provider] ?? '';
		if (!$expected) {
			return $job;
		}
		$installed = $this->db->query("SELECT extension FROM " . DB_PREFIX . "extension WHERE `type`='currency' AND `code`='$provider'");
		if ($installed->num_rows === 1 && $installed->row['extension'] === $expected) {
			$id = (int)$job['cron_id'];
			$job['retry_provider'] = $provider;
			$job['retry_allowed'] = true;
			$job['retry_enabled'] = !$this->db->query("SELECT 1 FROM " . DB_PREFIX . "setting WHERE store_id=0 AND code='re_cron' AND `key`='re_cron_no_retry_$id'")->num_rows;
		}
		return $job;
	}

	private function retryAt(array $job, array $run): int {
		$next = $this->next($job);
		$at = (int)($run['retry_at'] ?? 0);
		return $job['retry_enabled'] && $at > 0 && $at < $next && ($run['state'] ?? '') === 'error'
			&& empty($run['manual']) && isset(self::BACKOFF[$run['attempt'] ?? -1])
			&& ($run['provider'] ?? '') === $job['retry_provider'] ? $at : 0;
	}

	private function preview(array $job): array {
		$upcoming = [];
		foreach ($job['cycles'] as $cycle) {
			$at = max(time(), $this->next(['cycle' => $cycle, 'status' => 1] + $job));
			for ($i = 0; $i < 3; $i++) {
				$upcoming[$cycle][] = date('d.m.Y H:i:s', $at);
				$at = strtotime('+1 ' . $cycle, $at);
			}
		}
		return $upcoming;
	}

	/** The previous cycle is a single-use undo. Only registered pairs can be edited. */
	public function interval(int $id, string $revision, ?string $cycle): void {
		$this->prepare();
		$this->locked($id, $revision, function(array $job, string $history) use ($id, $cycle): bool {
			$target = $cycle ?? $job['previous_cycle'];
			if (!in_array($target, $job['cycles'], true) || $target === $job['cycle']) {
				throw new \RuntimeException('unsupported');
			}
			$value = $this->db->escape(json_encode([
				'action' => $job['action'], 'created' => $job['date_added'], 'target' => $target,
				'from' => $cycle === null ? '' : $job['cycle'], 'nonce' => bin2hex(random_bytes(8))
			], JSON_THROW_ON_ERROR));
			$settings = DB_PREFIX . 'setting';
			$this->db->query('START TRANSACTION');
			try {
				$this->db->query("UPDATE " . DB_PREFIX . "cron SET cycle='$target' WHERE cron_id=$id AND cycle='" . $job['cycle'] . "'");
				if (!$this->db->countAffected()) throw new \RuntimeException('stale');
				$this->db->query("DELETE FROM $settings WHERE store_id=0 AND code='re_cron' AND `key`='re_cron_cycle_$id'");
				$this->db->query("INSERT INTO $settings SET store_id=0,code='re_cron',`key`='re_cron_cycle_$id',`value`='$value',serialized=0");
				$this->cancel($id, $history);
				$this->db->query('COMMIT');
			} catch (\Throwable $e) {
				$this->db->query('ROLLBACK');
				throw $e;
			}
			return true;
		});
	}

	private function notify(int $id, string $reason = 'error'): void {
		try {
			$ru = str_starts_with((string)$this->registry->get('config')->get('config_language_admin'), 'ru');
			$title = "RE Cron · #$id";
			$table = DB_PREFIX . 'notification';
			if ($reason === 'success') {
				$text = $ru ? 'Работа восстановлена. Последний запуск завершён успешно.' : 'Recovered. The last run succeeded.';
				$this->db->query("UPDATE $table SET text='$text',date_added=NOW() WHERE title='$title' AND status=0");
				return;
			}
			$text = match ($reason) {
				'stuck' => $ru ? 'Более 15 минут без результата. Процесс ещё активен.' : 'Still active after 15 minutes.',
				'interrupted' => $ru ? 'Выполнение прервано.' : 'The job was interrupted.',
				default => $ru ? 'Ошибка выполнения задания.' : 'The job failed.'
			};
			$text .= $ru ? ' Проверьте результат операции перед повтором.' : 'Check the result before retrying.';
			$this->db->query("UPDATE $table SET text='$text',date_added=NOW() WHERE status=0 AND title='$title' AND text<>'$text'");
			$this->db->query("INSERT INTO $table (title,text,status,date_added) SELECT '$title','" . $this->db->escape($text) . "',0,NOW() FROM DUAL
				WHERE NOT EXISTS (SELECT 1 FROM $table WHERE status=0 AND title='$title')");
		} catch (\Throwable) {
			$this->registry->get('log')->write("RE cron #$id: notification unavailable");
		}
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
				$entries = json_decode($row['history'], true, 8);
				if (!is_array($entries) || !array_is_list($entries)) {
					continue;
				}
				foreach ($entries as $entry) {
					if (!isset($entry['state'], $entry['started'], $entry['code'])) {
						continue;
					}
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
			$job = $this->policy($job);
			$row = $history[$job['cron_id']] ?? [];
			$retry = $this->retryAt($job, $row);
			$jobs[] = $job + [
				'revision' => $this->revision($job, $payloads[$job['cron_id']] ?? '[]'), 'next' => $retry ?: $this->next($job),
				'retry_at' => $retry, 'retry_attempt' => $retry ? (int)$row['attempt'] + 1 : 0,
				'last' => $row['started'] ?? 0, 'duration' => $row['duration'] ?? null,
				'state' => $row['state'] ?? 'idle', 'error' => $row['error'] ?? '',
				'upcoming' => $this->preview($job)
			];
		}
		return compact('jobs', 'runs', 'heartbeat');
	}

	public function scheduled(): void {
		$this->prepare();
		$this->save(0, []);
		$this->db->query("DELETE h FROM " . self::TABLE . " h LEFT JOIN " . DB_PREFIX . "cron c ON c.cron_id=h.cron_id
			WHERE h.cron_id>0 AND c.cron_id IS NULL AND h.updated<UNIX_TIMESTAMP()-2592000");
		foreach ($this->overview()['jobs'] as $job) {
			if (($job['next'] && $job['next'] <= time()) || in_array($job['state'], ['running', 'stuck'], true)) {
				try {
					$this->dispatch((int)$job['cron_id'], $job['revision'], false);
				} catch (\Throwable $e) {
					// A concurrent manual run or a configuration change supersedes this tick.
					if ($e->getMessage() === 'busy' && $job['state'] === 'stuck') {
						$this->notify((int)$job['cron_id'], 'stuck');
					} elseif (!in_array($e->getMessage(), ['busy', 'disabled', 'stale'], true)) {
						$id = (int)$job['cron_id'];
						$this->registry->get('log')->write("RE cron #$id: dispatch error");
						$this->notify($id);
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
		$this->locked($id, $revision, function(array $job, string $history) use ($enabled, $id): bool {
			if (!$enabled) {
				$this->cancel($id, $history);
			}
			$this->db->query("UPDATE " . DB_PREFIX . "cron SET status=" . (int)$enabled . " WHERE cron_id=$id");
			return true;
		});
	}

	private function cancel(int $id, string $history): void {
		$runs = json_decode($history, true, 8);
		if (isset($runs[0]['retry_at'])) {
			unset($runs[0]['retry_at']);
			$this->save($id, $runs);
		}
	}

	public function retry(int $id, string $revision, bool $enabled): void {
		$this->prepare();
		$this->locked($id, $revision, function(array $job, string $history) use ($enabled, $id): bool {
			if (!$job['retry_allowed']) {
				throw new \RuntimeException('unsupported');
			}
			if ($enabled !== $job['retry_enabled']) {
				$this->cancel($id, $history);
				$table = DB_PREFIX . 'setting';
				$this->db->query($enabled
					? "DELETE FROM $table WHERE store_id=0 AND code='re_cron' AND `key`='re_cron_no_retry_$id'"
					: "INSERT INTO $table SET store_id=0, code='re_cron', `key`='re_cron_no_retry_$id', `value`='1', serialized=0");
			}
			return true;
		});
	}

	private function locked(int $id, string $revision, callable $callback): bool {
		$key = 're.cron.' . substr(hash('sha256', DB_DATABASE . '/' . DB_PREFIX . '/' . $id), 0, 48);
		// MySQL advisory locks are reentrant on the same connection.
		if (isset(self::$active[$key]) || (int)$this->db->query("SELECT GET_LOCK('$key', 0) AS acquired")->row['acquired'] !== 1) {
			throw new \RuntimeException('busy');
		}
		self::$active[$key] = true;
		try {
			$job = $this->db->query("SELECT * FROM " . DB_PREFIX . "cron WHERE cron_id=$id")->row;
			if ($job) {
				$job = $this->policy($job);
			}
			$previous = $this->db->query("SELECT history FROM " . self::TABLE . " WHERE cron_id=$id")->row;
			$history = $previous['history'] ?? '[]';
			if ($id < 1 || !$job || !hash_equals($this->revision($job, $history), $revision)) {
				throw new \RuntimeException('stale');
			}
			return $callback($job, $history);
		} finally {
			unset(self::$active[$key]);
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
			if ($manual && $route === 'extension/ocn_backup/cron/backup') {
				throw new \RuntimeException('unsupported');
			}
			$runs = json_decode($history, true, 8, JSON_THROW_ON_ERROR);
			if (!is_array($runs) || !array_is_list($runs)) {
				throw new \RuntimeException('history');
			}
			// We own the per-job lock, so any earlier unfinished run lost its process.
			if (($runs[0]['state'] ?? '') === 'running') {
				$runs[0]['state'] = 'error';
				$runs[0]['error'] = 'Interrupted';
				$this->save($id, $runs);
				$this->notify($id, 'interrupted');
				if (!$manual) {
					$this->db->query("UPDATE " . DB_PREFIX . "cron SET date_modified=NOW() WHERE cron_id=$id");
					return false;
				}
			}
			$attempt = 0;
			if (!$manual && (!$this->next($job) || $this->next($job) > time())) {
				$retry = $this->retryAt($job, $runs[0] ?? []);
				if (!$retry || $retry > time()) {
					return false;
				}
				$attempt = (int)$runs[0]['attempt'] + 1;
			}
			array_unshift($runs, [
				'code' => $job['code'], 'started' => time(), 'duration' => null,
				'manual' => $manual, 'attempt' => $attempt, 'state' => 'running', 'error' => '', 'nonce' => bin2hex(random_bytes(8))
			]);
			$this->save($id, $runs);
			// A retry must not move the normal due date.
			if (!$attempt) {
				$this->db->query("UPDATE " . DB_PREFIX . "cron SET date_modified=NOW() WHERE cron_id=$id");
			}
			$start = hrtime(true);
			try {
				if ($route === 'cron/cron' || !preg_match('~^(?:extension/[a-z0-9_]+/)?cron/[a-z0-9_]+$~D', $route)) {
					$runs[0]['error'] = 'Unsupported cron action';
				} else {
					$result = $this->registry->get('load')->controller($route, $id, $job['code'], $job['cycle'], $job['date_added'], $job['date_modified']);
					if ($result instanceof \Throwable || $result === false) {
						$runs[0]['error'] = 'Controller failed';
					} elseif (($job['retry_provider'] ?? '') === 'cbr' && $this->registry->get('config')->get('currency_cbr_status')
						&& $this->registry->get('config')->get('config_currency_auto')) {
						// CBR catches its own request errors. Do not fetch the provider's raw response.
						$status = $this->db->query("SELECT SUBSTRING_INDEX(SUBSTRING_INDEX(`value`, '|', 2), '|', -1) AS failed_at FROM "
							. DB_PREFIX . "setting WHERE store_id=0 AND code='currency_cbr' AND `key`='currency_cbr_error' AND `value`<>''")->row;
						if ($status && strtotime($status['failed_at']) >= $runs[0]['started']) {
							$runs[0]['error'] = 'Controller failed';
						}
					}
				}
			} catch (\Throwable $e) {
				// Exception messages and traces can contain credentials and payloads.
				$runs[0]['error'] = $e instanceof \Error ? 'PHP error' : 'Controller exception';
			}
			$ok = $runs[0]['error'] === '';
			$runs[0]['state'] = $ok ? 'success' : 'error';
			$runs[0]['duration'] = (int)round((hrtime(true) - $start) / 1000000);
			if (!$ok && !$manual && $job['retry_enabled'] && isset(self::BACKOFF[$attempt])) {
				$runs[0]['provider'] = $job['retry_provider'];
				$runs[0]['retry_at'] = time() + self::BACKOFF[$attempt];
			}
			$this->save($id, $runs);
			if ($ok && (($runs[1]['state'] ?? '') === 'error' || $runs[0]['duration'] >= self::STUCK * 1000)) {
				$this->notify($id, 'success');
			}
			if (!$ok) {
				$this->registry->get('log')->write("RE cron #$id: " . $runs[0]['error']);
				$this->notify($id);
			}
			return $ok;
		});
	}
}
