<?php
/**
 * @package        OpenCart
 *
 * @author         Daniel Kerr
 * @copyright      Copyright (c) 2005 - 2022, OpenCart, Ltd. (https://www.opencart.com/)
 * @license        https://opensource.org/licenses/GPL-3.0
 *
 * @see           https://www.opencart.com
 */
namespace Opencart\System\Library;
/**
 * Class DB Adaptor
 *
 * @package Opencart\System\Library
 */
class DB {
	private bool $profiling = false;
	private array $timings = [];

	public function profile(string $name, int $start): void {
		if (!$this->profiling || count($this->timings) > 300) {
			return;
		}

		$this->timings[$name] ??= [0, 0];
		$this->timings[$name][0]++;
		$this->timings[$name][1] += hrtime(true) - $start;
	}

	public function profiling(): bool {
		return $this->profiling;
	}

	private function startProfile(): void {
		if (!defined('DIR_CACHE') || !is_file(DIR_CACHE . 're5.timer') || filemtime(DIR_CACHE . 're5.timer') < time() - 300) {
			return;
		}

		$this->profiling = true;
		register_shutdown_function(function (): void {
			uasort($this->timings, static fn($a, $b) => $b[1] <=> $a[1]);
			$file = DIR_CACHE . 're5.profile.' . (defined('DIR_CATALOG') ? 'admin' : 'catalog');
			file_put_contents($file, json_encode(array_slice($this->timings, 0, 40)), LOCK_EX);
		});
	}

	/**
	 * @var object
	 */
	private object $adaptor;

	/**
	 * Constructor
	 *
	 * @param string $adaptor
	 * @param string $hostname
	 * @param string $username
	 * @param string $password
	 * @param string $database
	 * @param string $port
	 * @param string $ssl_key
	 * @param string $ssl_cert
	 * @param string $ssl_ca
	 */
	public function __construct(string $adaptor, string $hostname, string $username, string $password, string $database, string $port = '', string $ssl_key = '', string $ssl_cert = '', string $ssl_ca = '') {
		$class = 'Opencart\System\Library\DB\\' . $adaptor;

		if (class_exists($class)) {
			$this->startProfile();
			$this->adaptor = new $class($hostname, $username, $password, $database, $port, $ssl_key, $ssl_cert, $ssl_ca);
		} else {
			throw new \Exception('Error: Could not load database adaptor ' . $adaptor . '!');
		}
	}

	/**
	 * Query
	 *
	 * @param string $sql SQL statement to be executed
	 *
	 * @return mixed
	 */
	public function query(string $sql) {
		if (!$this->profiling) {
			return $this->adaptor->query($sql);
		}

		$start = hrtime(true);
		try {
			return $this->adaptor->query($sql);
		} finally {
			// Store only the verb and table. Never store query parameters.
			preg_match('/^\s*(SELECT|INSERT|UPDATE|DELETE|REPLACE)\b/i', $sql, $op);
			preg_match('/\b(?:FROM|INTO|UPDATE)\s+`?([a-z0-9_]{1,64})`?/i', $sql, $table);
			$this->profile('SQL ' . strtoupper($op[1] ?? 'other') . ' ' . ($table[1] ?? ''), $start);
		}
	}

	/**
	 * Escape
	 *
	 * @param string $value Value to be protected against SQL injections
	 *
	 * @return string Returns escaped value
	 */
	public function escape(string $value): string {
		return $this->adaptor->escape($value);
	}

	/**
	 * Count Affected
	 *
	 * Gets the total number of affected rows from the last query
	 *
	 * @return int returns the total number of affected rows
	 */
	public function countAffected(): int {
		return $this->adaptor->countAffected();
	}

	/**
	 * Get Last Id
	 *
	 * Get the last ID gets the primary key that was returned after creating a row in a table.
	 *
	 * @return int Returns last ID
	 */
	public function getLastId(): int {
		return $this->adaptor->getLastId();
	}

	/**
	 * Is Connected
	 *
	 * Checks if a DB connection is active.
	 *
	 * @return bool
	 */
	public function isConnected(): bool {
		return $this->adaptor->isConnected();
	}
}
