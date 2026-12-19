<?php
namespace Opencart\System\Library\Extension\OcnSecurity;

/**
 * Settings of the password reset protection. One place for the defaults and ranges, shared by the editor and the storefront handler.
 * The defaults are the values AI Simple 4.1.6.0 had hard-coded, so a store that already used its copy sees no change.
 */
final class Security {
	public const GROUP = 'other_security';
	public const EVENT = 'ocn_security_forgotten';
	public const TRIGGER = 'catalog/controller/account/forgotten.confirm/before';
	public const ACTION = 'extension/ocn_security/event/security.before';

	/** Name without the group prefix => default. */
	public const DEFAULTS = ['status' => 1, 'window' => 15, 'email_limit' => 3, 'ip_limit' => 20, 'min_time' => 400];

	/** Name => [min, max] of the numeric settings. window is in minutes, min_time in milliseconds. */
	public const RANGES = ['window' => [1, 1440], 'email_limit' => [1, 1000], 'ip_limit' => [1, 10000], 'min_time' => [0, 5000]];

	/** @return array<string, int> */
	public static function defaultSettings(): array {
		$result = [];

		foreach (self::DEFAULTS as $key => $value) {
			$result[self::GROUP . '_' . $key] = $value;
		}

		return $result;
	}

	/**
	 * Settings from stored values keyed with the group prefix. Anything missing or out of range falls back to the default,
	 * so a damaged value never switches the protection off. Only an explicit status of 0 does.
	 *
	 * @param array<string, mixed> $stored
	 *
	 * @return array<string, int>
	 */
	public static function fromStored(array $stored): array {
		$result = [];

		foreach (self::DEFAULTS as $key => $default) {
			$value = $stored[self::GROUP . '_' . $key] ?? null;

			if ($key === 'status') {
				$result[$key] = $value === null || $value === '' ? $default : (int)!empty($value);
			} else {
				[$min, $max] = self::RANGES[$key];
				$result[$key] = is_numeric($value) && (string)(int)$value === (string)$value && $value >= $min && $value <= $max ? (int)$value : $default;
			}
		}

		return $result;
	}

	/**
	 * Names of the numeric settings that are not whole numbers inside their range.
	 *
	 * @param array<string, mixed> $stored keyed with the group prefix
	 *
	 * @return list<string>
	 */
	public static function invalid(array $stored): array {
		$result = [];

		foreach (self::RANGES as $key => [$min, $max]) {
			$value = $stored[self::GROUP . '_' . $key] ?? null;

			if (!is_scalar($value) || !preg_match('/^\d{1,5}$/D', (string)$value) || (int)$value < $min || (int)$value > $max) {
				$result[] = $key;
			}
		}

		return $result;
	}
}
