<?php
namespace Opencart\System\Library\Extension\OcnPochta;
/**
 * Class Tariff
 *
 * Client of the public tariff calculator of Russian Post (tariff.pochta.ru, API v2): price with
 * VAT and days of delivery of a parcel between two postal codes. No key is needed. Answers are
 * kept in the cache of OpenCart for 30 minutes, wrapped in ['data' => …]: the cache gives [] for a
 * key it does not have.
 *
 * @package Opencart\System\Library\Extension\OcnPochta
 */
class Tariff {
	/**
	 * Price and days of delivery.
	 */
	public const URL = 'https://tariff.pochta.ru/v2/calculate/tariff/delivery';

	/**
	 * Seconds a request waits.
	 */
	private const TIMEOUT = 6;

	private \Opencart\System\Library\Cache $cache;

	/**
	 * Last error: message of Russian Post or of the connection, '' if none.
	 */
	private string $error = '';

	/**
	 * Code of the last error: connection (no answer) or tariff (the calculator refused).
	 */
	private string $code = '';

	/**
	 * Constructor
	 *
	 * @param \Opencart\System\Library\Cache $cache
	 */
	public function __construct(\Opencart\System\Library\Cache $cache) {
		$this->cache = $cache;
	}

	/**
	 * @return string
	 */
	public function getError(): string {
		return $this->error;
	}

	/**
	 * @return string connection, tariff or ''
	 */
	public function getErrorCode(): string {
		return $this->code;
	}

	/**
	 * Price of a parcel.
	 *
	 * @param int                $object   object of the calculator: 4030, 47020…
	 * @param string             $from     postal code
	 * @param string             $to       postal code
	 * @param int                $weight   grams
	 * @param array<int, int>    $size     length, width, height in cm; [] for none
	 * @param int                $declared declared value in kopecks, for the objects with one
	 *
	 * @return ?array{price: float, min: int, max: int} price in rubles with VAT; null on error
	 */
	public function calculate(int $object, string $from, string $to, int $weight, array $size = [], int $declared = 0): ?array {
		$query = [
			'json'   => '',
			'object' => $object,
			'from'   => $from,
			'to'     => $to,
			'weight' => max(1, $weight),
			'date'   => date('Ymd')
		];

		if (count($size) == 3 && min($size) > 0) {
			$query['size'] = implode('x', array_map('intval', $size));
		}

		if ($declared > 0) {
			$query['sumoc'] = $declared;
		}

		$key = 'ocn_pochta.tariff.' . md5(json_encode($query));

		$cached = $this->cache->get($key);

		if (isset($cached['data']) && is_array($cached['data'])) {
			return $cached['data'];
		}

		$curl = curl_init(self::URL . '?' . str_replace('json=&', 'json&', http_build_query($query)));

		curl_setopt_array($curl, [
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_HTTPHEADER     => ['Accept: application/json'],
			CURLOPT_CONNECTTIMEOUT => self::TIMEOUT,
			CURLOPT_TIMEOUT        => self::TIMEOUT,
			CURLOPT_SSL_VERIFYPEER => true,
			CURLOPT_SSL_VERIFYHOST => 2,
			CURLOPT_USERAGENT      => 'OpenCart/' . (defined('VERSION') ? VERSION : '4') . ' ocn_pochta'
		]);

		$response = curl_exec($curl);
		$status = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
		$error = curl_error($curl);

		curl_close($curl);

		if ($response === false || $status == 0) {
			$this->setError('connection', $error !== '' ? $error : 'No answer');

			return null;
		}

		$answer = json_decode((string)$response, true);

		if (!is_array($answer)) {
			$this->setError('connection', 'HTTP ' . $status);

			return null;
		}

		if (!isset($answer['paynds'])) {
			$messages = [];

			foreach ((array)($answer['errors'] ?? []) as $item) {
				$messages[] = (string)($item['msg'] ?? '');
			}

			$this->setError('tariff', $messages ? implode('; ', array_unique($messages)) : 'HTTP ' . $status);

			return null;
		}

		$result = [
			'price' => round((float)$answer['paynds'] / 100, 2),
			'min'   => (int)($answer['delivery']['min'] ?? 0),
			'max'   => (int)($answer['delivery']['max'] ?? 0)
		];

		$this->error = '';
		$this->code = '';

		$this->cache->set($key, ['data' => $result], 1800);

		return $result;
	}

	/**
	 * @param string $code
	 * @param string $message
	 *
	 * @return void
	 */
	private function setError(string $code, string $message): void {
		$this->code = $code;
		$this->error = $message;
	}
}
