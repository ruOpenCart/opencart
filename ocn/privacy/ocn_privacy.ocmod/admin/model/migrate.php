<?php
namespace Opencart\Admin\Model\Extension\OcnPrivacy;
/**
 * Class Migrate
 *
 * Moves a store from the Privacy built into AI Simple 4.1.6.0 to this package without losing data.
 *
 * The built-in version kept the same data under the same names, nothing of it is renamed or copied:
 *   oc_setting      group other_privacy (status, opencart.com, consent pages and forms), one set for all stores
 *   oc_ocn_consent, oc_ocn_consent_text    the consent log
 * What changes, in one idempotent transaction:
 *   oc_event                 every ocn_privacy_* event once, with the action of this package; an event switched off
 *                            in Extensions > Events stays off. Events of the theme with other codes are removed, so
 *                            no form gets a second checkbox, check or log entry.
 *   oc_user_group.permission groups that could open the built-in settings (extension/ocn_theme_ai_simple/privacy/privacy)
 *                            get the route of this package, access and modify separately.
 *   oc_ocn_settings_history  rows "privacy:0" of the theme editor history belong to this package (column package).
 * The built-in version had no row in oc_extension: Extensions > Extensions > Other adds the row of this package.
 *
 * @package Opencart\Admin\Model\Extension\OcnPrivacy
 */
class Migrate extends \Opencart\System\Engine\Model {
	private const THEME = 'ocn_theme_ai_simple';
	private const ROUTE_OLD = 'extension/ocn_theme_ai_simple/privacy/privacy';
	private const ROUTE_NEW = 'extension/ocn_privacy/other/privacy';
	private const HISTORY = 'ocn_settings_history';

	/**
	 * Run
	 *
	 * @param array<string, mixed> $config events of system/config/privacy.php
	 *
	 * @return bool something was changed
	 */
	public function run(array $config): bool {
		$events = $this->events($config['ocn_privacy_events']);
		$groups = $this->permissions();
		$history = $this->history();

		if (!$events && !$groups && !$history) {
			return false;
		}

		$this->db->query("START TRANSACTION");

		try {
			foreach ($events as $query) {
				$this->db->query($query);
			}

			foreach ($groups as $group_id => $permission) {
				$this->db->query("UPDATE `" . DB_PREFIX . "user_group` SET `permission` = '" . $this->db->escape(json_encode($permission)) . "' WHERE `user_group_id` = '" . (int)$group_id . "'");
			}

			if ($history) {
				$this->db->query("UPDATE `" . DB_PREFIX . self::HISTORY . "` SET `package` = 'ocn_privacy' WHERE `package` = '' AND `scope` LIKE 'privacy:%'");
			}

			$this->db->query("COMMIT");
		} catch (\Throwable $error) {
			$this->db->query("ROLLBACK");
			$this->log->write('ocn_privacy migration: ' . $error->getMessage());

			return false;
		}

		return true;
	}

	/**
	 * Queries that leave each event of the package once with its own action.
	 *
	 * @param array<int, array<string, mixed>> $definitions
	 *
	 * @return array<int, string>
	 */
	private function events(array $definitions): array {
		$registered = [];

		foreach ($this->db->query("SELECT `event_id`, `code`, `trigger`, `action`, `status`, `sort_order` FROM `" . DB_PREFIX . "event` WHERE LEFT(`code`, 12) = 'ocn_privacy_'")->rows as $row) {
			$registered[$row['code']][] = $row;
		}

		$queries = [];

		foreach ($definitions as $event) {
			$rows = $registered[$event['code']] ?? [];
			unset($registered[$event['code']]);

			if (count($rows) === 1 && $rows[0]['action'] === $event['action'] && $rows[0]['trigger'] === $event['trigger']) {
				continue;
			}

			// The status chosen by the owner survives the move, the theme registered every event switched on.
			$status = $rows ? (int)max(array_column($rows, 'status')) : (int)$event['status'];
			$queries[] = "DELETE FROM `" . DB_PREFIX . "event` WHERE `code` = '" . $this->db->escape($event['code']) . "'";
			$queries[] = "INSERT INTO `" . DB_PREFIX . "event` SET `code` = '" . $this->db->escape($event['code']) . "', `description` = '" . $this->db->escape($event['description']) . "', `trigger` = '" . $this->db->escape($event['trigger']) . "', `action` = '" . $this->db->escape($event['action']) . "', `status` = '" . $status . "', `sort_order` = '" . (int)$event['sort_order'] . "'";
		}

		// Codes this package does not know: only those of the theme are removed.
		foreach ($registered as $rows) {
			foreach ($rows as $row) {
				if (str_starts_with($row['action'], 'extension/' . self::THEME . '/')) {
					$queries[] = "DELETE FROM `" . DB_PREFIX . "event` WHERE `event_id` = '" . (int)$row['event_id'] . "'";
				}
			}
		}

		return $queries;
	}

	/**
	 * @return array<int, array<string, mixed>> permissions of the groups to update, by group id
	 */
	private function permissions(): array {
		$groups = [];

		foreach ($this->db->query("SELECT `user_group_id`, `permission` FROM `" . DB_PREFIX . "user_group`")->rows as $row) {
			$permission = json_decode((string)$row['permission'], true);

			if (!is_array($permission)) {
				continue;
			}

			$changed = false;

			foreach (['access', 'modify'] as $type) {
				if (in_array(self::ROUTE_OLD, (array)($permission[$type] ?? []), true) && !in_array(self::ROUTE_NEW, (array)$permission[$type], true)) {
					$permission[$type][] = self::ROUTE_NEW;
					$changed = true;
				}
			}

			if ($changed) {
				$groups[(int)$row['user_group_id']] = $permission;
			}
		}

		return $groups;
	}

	/**
	 * @return bool the history of the theme editor has privacy rows without an owner
	 */
	private function history(): bool {
		$table = DB_PREFIX . self::HISTORY;

		if (!$this->db->query("SHOW TABLES LIKE '" . $this->db->escape($table) . "'")->num_rows) {
			return false;
		}

		// The same column as the OCN kit adds: tables of AI Simple 4.1.6.0 have none.
		if (!$this->db->query("SHOW COLUMNS FROM `" . $table . "` LIKE 'package'")->num_rows) {
			$this->db->query("ALTER TABLE `" . $table . "` ADD COLUMN `package` VARCHAR(64) NOT NULL DEFAULT '' AFTER `record_id`, ADD INDEX `lookup_package` (`package`, `scope`, `category`, `record_id`)");
		}

		return (bool)$this->db->query("SELECT 1 FROM `" . $table . "` WHERE `package` = '' AND `scope` LIKE 'privacy:%' LIMIT 1")->num_rows;
	}
}
