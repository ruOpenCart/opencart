<?php
namespace Opencart\Catalog\Controller\Extension\OcnCurrencyCbr\Currency;
/**
 * Class Cbr
 *
 * Rates of the Bank of Russia by the currency task of the OpenCart cron, once a day, while the
 * store setting of automatic currency updates is on.
 *
 * @package Opencart\Catalog\Controller\Extension\OcnCurrencyCbr\Currency
 */
class Cbr extends \Opencart\System\Engine\Controller {
	/**
	 * Currency
	 *
	 * @param string $default code of the default currency
	 *
	 * @return void
	 */
	public function currency(string $default = ''): void {
		if (!$this->config->get('currency_cbr_status') || !$this->config->get('config_currency_auto')) {
			return;
		}

		try {
			\Opencart\System\Library\Extension\OcnCurrencyCbr\Cbr::update($this->registry, $default ?: (string)$this->config->get('config_currency'));
		} catch (\RuntimeException $e) {
			// Kept in the settings and shown on the page of the extension.
			$this->log->write('Bank of Russia rates: ' . $e->getCode() . ' ' . $e->getMessage());
		}
	}
}
