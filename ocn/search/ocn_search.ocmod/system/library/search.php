<?php
namespace Opencart\System\Library\Extension\OcnSearch;

/**
 * Settings of the quick search. One place for the defaults and ranges, shared by the editor, the storefront and the migration.
 * The defaults are the values AI Simple 4.1.6.0 used: suggestions on, six products, no history of searches.
 */
final class Search {
	public const GROUP = 'other_search';
	public const PRODUCTS_EVENT = 'ocn_search_products';
	public const TOTAL_EVENT = 'ocn_search_total';
	public const VIEW_BEFORE_EVENT = 'ocn_search_view_before';
	public const VIEW_AFTER_EVENT = 'ocn_search_view_after';
	public const HEADER_EVENT = 'ocn_search_header';

	/** Event code => [trigger, action method of catalog/controller/event/search]. */
	public const EVENTS = [
		self::PRODUCTS_EVENT    => ['catalog/model/catalog/product.getProducts/before', 'products'],
		self::TOTAL_EVENT       => ['catalog/model/catalog/product.getTotalProducts/before', 'products'],
		self::VIEW_BEFORE_EVENT => ['catalog/view/product/search/before', 'viewBefore'],
		self::VIEW_AFTER_EVENT  => ['catalog/view/product/search/after', 'viewAfter'],
		self::HEADER_EVENT      => ['catalog/view/common/header/after', 'header']
	];

	/** Name without the group prefix => default. status: the whole package (smart results and suggestions), suggest: dropdown under the field. */
	public const DEFAULTS = ['status' => 1, 'suggest' => 1, 'history' => 0, 'limit' => 6];

	public const SWITCHES = ['status', 'suggest', 'history'];

	/** Name => [min, max] of the numeric settings. */
	public const RANGES = ['limit' => [1, 10]];

	/** @return array<string, int> */
	public static function defaultSettings(): array {
		$result = [];

		foreach (self::DEFAULTS as $key => $value) {
			$result[self::GROUP . '_' . $key] = $value;
		}

		return $result;
	}

	/**
	 * Settings from stored values keyed with the group prefix. Anything missing or out of range falls back to the default.
	 *
	 * @param array<string, mixed> $stored
	 *
	 * @return array<string, int>
	 */
	public static function fromStored(array $stored): array {
		$result = [];

		foreach (self::DEFAULTS as $key => $default) {
			$value = $stored[self::GROUP . '_' . $key] ?? null;

			if (in_array($key, self::SWITCHES, true)) {
				$result[$key] = $value === null || $value === '' ? $default : (int)!empty($value);
			} else {
				[$min, $max] = self::RANGES[$key];
				$result[$key] = is_numeric($value) && (string)(int)$value === (string)$value && $value >= $min && $value <= $max ? (int)$value : $default;
			}
		}

		return $result;
	}

	/**
	 * Names of the settings that are not 0/1 switches or whole numbers inside their range.
	 *
	 * @param array<string, mixed> $stored keyed with the group prefix
	 *
	 * @return list<string>
	 */
	public static function invalid(array $stored): array {
		$result = [];

		foreach (self::SWITCHES as $key) {
			if (!in_array((string)($stored[self::GROUP . '_' . $key] ?? ''), ['0', '1'], true)) {
				$result[] = $key;
			}
		}

		foreach (self::RANGES as $key => [$min, $max]) {
			$value = $stored[self::GROUP . '_' . $key] ?? null;

			if (!is_scalar($value) || !preg_match('/^\d{1,3}$/D', (string)$value) || (int)$value < $min || (int)$value > $max) {
				$result[] = $key;
			}
		}

		return $result;
	}
}
