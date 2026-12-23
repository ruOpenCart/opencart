<?php
namespace Opencart\System\Library\Session;

/**
 * Storefront DB adapter. The session ID and cookie are always managed by OpenCart.
 * Never drop a write which may clear old state (logout, spent tokens, flash data).
 */
class ReDb extends DB {
	private object $settings;
	private bool $stored = true;

	public function __construct(\Opencart\System\Engine\Registry $registry) {
		parent::__construct($registry);
		$this->settings = $registry->get('config');
	}

	public function read(string $session_id): array {
		$data = parent::read($session_id);
		$this->stored = $this->hasState($data);

		return $data;
	}

	public function write(string $session_id, array $data): bool {
		if (!$this->stored && !$this->hasState($data)) {
			return true;
		}

		$this->stored = true;

		return parent::write($session_id, $data);
	}

	private function hasState(array $data): bool {
		// Type-sensitive allowlist. Even false or zero can carry state for extensions.
		$defaults = [
			'currency' => $this->settings->get('config_currency'),
			'language' => $this->settings->get('config_language_catalog'),
			'compare'  => [],
			'wishlist' => []
		];

		foreach ($data as $key => $value) {
			if (!isset($defaults[$key]) || $defaults[$key] !== $value) {
				return true;
			}
		}

		return false;
	}
}
