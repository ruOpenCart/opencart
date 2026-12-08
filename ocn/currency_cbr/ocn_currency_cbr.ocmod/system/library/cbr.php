<?php
namespace Opencart\System\Library\Extension\OcnCurrencyCbr;
/**
 * Class Cbr
 *
 * Exchange rates of the Bank of Russia: the daily XML of cbr.ru gives the rubles for a unit of
 * each currency it quotes; the values of the currencies of the store are made from them for any
 * default currency, RUB, USD or another.
 *
 * @package Opencart\System\Library\Extension\OcnCurrencyCbr
 */
class Cbr {
	/**
	 * Rates set for the nearest day, in windows-1251.
	 */
	public const URL = 'https://www.cbr.ru/scripts/XML_daily.asp';

	public const ERROR_CONNECT = 1;
	public const ERROR_HTTP = 2;
	public const ERROR_FORMAT = 3;
	public const ERROR_DEFAULT = 4;

	/**
	 * Keys of the settings that keep the last update.
	 */
	public const STATE = ['currency_cbr_date', 'currency_cbr_time', 'currency_cbr_default', 'currency_cbr_updated', 'currency_cbr_error'];

	/**
	 * Takes the rates and writes the values of the currencies of the store that the Bank of
	 * Russia quotes; the others stay as they are. The result or the error is kept in the
	 * settings for the page of the extension.
	 *
	 * @param \Opencart\System\Engine\Registry $registry
	 * @param string                           $default code of the default currency of the store
	 *
	 * @throws \RuntimeException code ERROR_*, message the detail
	 *
	 * @return array{date: string, updated: array<int, string>, missing: array<int, string>}
	 */
	public static function update(\Opencart\System\Engine\Registry $registry, string $default): array {
		$db = $registry->get('db');
		$config = $registry->get('config');

		try {
			$rates = self::fetch();

			$values = self::values($rates['rates'], $default, (float)$config->get('currency_cbr_markup'));

			if (!$values) {
				throw new \RuntimeException($default, self::ERROR_DEFAULT);
			}

			$updated = [];
			$missing = [];

			foreach ($db->query("SELECT `code` FROM `" . DB_PREFIX . "currency`")->rows as $currency) {
				$code = (string)$currency['code'];

				if (isset($values[$code])) {
					$db->query("UPDATE `" . DB_PREFIX . "currency` SET `value` = '" . (float)$values[$code] . "', `date_modified` = NOW() WHERE `code` = '" . $db->escape($code) . "'");

					$updated[] = $code;
				} else {
					$missing[] = $code;
				}
			}

			$registry->get('cache')->delete('currency');

			self::saveState($db, ['currency_cbr_date' => $rates['date'], 'currency_cbr_time' => date('Y-m-d H:i:s'), 'currency_cbr_default' => $default, 'currency_cbr_updated' => implode(', ', $updated), 'currency_cbr_error' => '']);

			return ['date' => $rates['date'], 'updated' => $updated, 'missing' => $missing];
		} catch (\RuntimeException $e) {
			self::saveState($db, ['currency_cbr_error' => $e->getCode() . '|' . date('Y-m-d H:i:s') . '|' . mb_substr($e->getMessage(), 0, 200)]);

			throw $e;
		}
	}

	/**
	 * Rates of the day from cbr.ru.
	 *
	 * @throws \RuntimeException
	 *
	 * @return array{date: string, rates: array<string, float>} date Y-m-d, rubles for one unit by code
	 */
	public static function fetch(): array {
		$curl = curl_init(self::URL);

		curl_setopt_array($curl, [
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_FOLLOWLOCATION => true,
			CURLOPT_MAXREDIRS      => 3,
			CURLOPT_SSL_VERIFYPEER => true,
			CURLOPT_SSL_VERIFYHOST => 2,
			CURLOPT_CONNECTTIMEOUT => 15,
			CURLOPT_TIMEOUT        => 30,
			CURLOPT_USERAGENT      => 'OpenCart/' . VERSION
		]);

		$response = curl_exec($curl);
		$error = curl_error($curl);
		$status = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);

		unset($curl);

		if ($response === false) {
			throw new \RuntimeException($error, self::ERROR_CONNECT);
		}

		if ($status != 200) {
			throw new \RuntimeException((string)$status, self::ERROR_HTTP);
		}

		return self::parse((string)$response);
	}

	/**
	 * Rates of the XML of the Bank of Russia: Value rubles for Nominal units, with a decimal
	 * comma. RUB is 1.
	 *
	 * @param string $xml
	 *
	 * @throws \RuntimeException
	 *
	 * @return array{date: string, rates: array<string, float>}
	 */
	public static function parse(string $xml): array {
		$previous = libxml_use_internal_errors(true);

		$document = simplexml_load_string($xml, \SimpleXMLElement::class, LIBXML_NONET);

		libxml_clear_errors();
		libxml_use_internal_errors($previous);

		if ($document === false || $document->getName() != 'ValCurs') {
			throw new \RuntimeException('', self::ERROR_FORMAT);
		}

		$date = \DateTime::createFromFormat('!d.m.Y', (string)$document['Date']);

		$rates = ['RUB' => 1.0];

		foreach ($document->Valute as $valute) {
			$code = strtoupper(trim((string)$valute->CharCode));
			$nominal = (float)str_replace(',', '.', trim((string)$valute->Nominal));
			$value = (float)str_replace([',', ' '], ['.', ''], trim((string)$valute->Value));

			if (preg_match('/^[A-Z]{3}$/', $code) && $nominal > 0 && $value > 0) {
				$rates[$code] = $value / $nominal;
			}
		}

		if (!$date || count($rates) < 2) {
			throw new \RuntimeException('', self::ERROR_FORMAT);
		}

		return ['date' => $date->format('Y-m-d'), 'rates' => $rates];
	}

	/**
	 * Values of the currencies as OpenCart keeps them: units of a currency for one unit of the
	 * default currency. The markup adds percent to the rubles for a unit of every other
	 * currency, as a store that sells at its own rate does.
	 *
	 * @param array<string, float> $rates   rubles for one unit by code
	 * @param string               $default
	 * @param float                $markup  percent, -50 to 50
	 *
	 * @return array<string, float> empty if the default currency has no rate
	 */
	public static function values(array $rates, string $default, float $markup = 0.0): array {
		$factor = 1 + max(-50.0, min(50.0, $markup)) / 100;

		$rubles = [];

		foreach ($rates as $code => $rate) {
			$rubles[$code] = $code == 'RUB' ? 1.0 : $rate * $factor;
		}

		if (empty($rubles[$default])) {
			return [];
		}

		$values = [];

		foreach ($rubles as $code => $rate) {
			$values[$code] = $code == $default ? 1.0 : $rubles[$default] / $rate;
		}

		return $values;
	}

	/**
	 * Writes settings of the last update; the other settings of the extension stay.
	 *
	 * @param object                $db
	 * @param array<string, string> $state
	 *
	 * @return void
	 */
	private static function saveState(object $db, array $state): void {
		foreach ($state as $key => $value) {
			$db->query("DELETE FROM `" . DB_PREFIX . "setting` WHERE `store_id` = '0' AND `code` = 'currency_cbr' AND `key` = '" . $db->escape($key) . "'");
			$db->query("INSERT INTO `" . DB_PREFIX . "setting` SET `store_id` = '0', `code` = 'currency_cbr', `key` = '" . $db->escape($key) . "', `value` = '" . $db->escape($value) . "', `serialized` = '0'");
		}
	}
}
