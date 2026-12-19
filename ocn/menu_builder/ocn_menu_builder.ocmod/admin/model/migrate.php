<?php
namespace Opencart\Admin\Model\Extension\OcnMenuBuilder;

/**
 * Moves a store from the Menu Builder built into AI Simple 4.1.6.0 to this package without losing data.
 *
 * AI Simple stored the module under the code "ocn_theme_ai_simple.menu_builder"; the package uses "ocn_menu_builder.menu_builder".
 * Numbers of instances stay the same. Everything is idempotent and runs in one transaction:
 *   oc_module.code                         ocn_theme_ai_simple.menu_builder    -> ocn_menu_builder.menu_builder
 *   oc_layout_module.code                  ocn_theme_ai_simple.menu_builder.<id> -> ocn_menu_builder.menu_builder.<id>
 *   oc_extension (module, menu_builder)            extension ocn_theme_ai_simple -> ocn_menu_builder
 *   oc_user_group.permission               groups that could open the old route get the new route (access and modify separately)
 * Settings of instances live inside oc_module and need no change. History rows are adopted by the kit (legacy_kinds).
 * The data of the theme is not removed.
 *
 * Nothing happens while the theme still ships its own controller for this module code: two controllers with one module
 * code cannot coexist in Extensions > Modules. A module code owned by a third-party extension is never taken over.
 */
class Migrate extends \Opencart\System\Engine\Model {
	private const OLD = 'ocn_theme_ai_simple';
	private const NEW = 'ocn_menu_builder';
	private const CODE = 'menu_builder';

	/** @return string 'done', 'none' (nothing to move), 'theme' (theme still owns the module) or 'foreign' (other extension owns it) */
	public function run(): string {
		if (is_file(DIR_EXTENSION . self::OLD . '/admin/controller/module/' . self::CODE . '.php')) {
			return 'theme';
		}

		$old = self::OLD . '.' . self::CODE;
		$new = self::NEW . '.' . self::CODE;
		$owners = array_column($this->db->query("SELECT `extension` FROM `" . DB_PREFIX . "extension` WHERE `type` = 'module' AND `code` = '" . $this->db->escape(self::CODE) . "'")->rows, 'extension');

		if (array_diff($owners, [self::OLD, self::NEW])) {
			$this->log->write(self::NEW . ': module code "' . self::CODE . '" is registered by another extension, data of ' . self::OLD . ' was not moved.');

			return 'foreign';
		}

		$route_old = 'extension/' . self::OLD . '/module/' . self::CODE;
		$route_new = 'extension/' . self::NEW . '/module/' . self::CODE;
		$groups = [];

		foreach ($this->db->query("SELECT `user_group_id`, `permission` FROM `" . DB_PREFIX . "user_group`")->rows as $row) {
			$permission = json_decode((string)$row['permission'], true);

			if (!is_array($permission)) {
				continue;
			}

			$changed = false;

			foreach (['access', 'modify'] as $type) {
				if (in_array($route_old, (array)($permission[$type] ?? []), true) && !in_array($route_new, (array)$permission[$type], true)) {
					$permission[$type][] = $route_new;
					$changed = true;
				}
			}

			if ($changed) {
				$groups[(int)$row['user_group_id']] = $permission;
			}
		}

		$prefix = $old . '.';
		$instances = $this->db->query("SELECT COUNT(*) AS total FROM `" . DB_PREFIX . "module` WHERE `code` = '" . $this->db->escape($old) . "'")->row['total'];
		$layouts = $this->db->query("SELECT COUNT(*) AS total FROM `" . DB_PREFIX . "layout_module` WHERE LEFT(`code`, " . strlen($prefix) . ") = '" . $this->db->escape($prefix) . "'")->row['total'];

		if (!$instances && !$layouts && !$groups && !in_array(self::OLD, $owners, true)) {
			return 'none';
		}

		$this->db->query("START TRANSACTION");

		try {
			$this->db->query("UPDATE `" . DB_PREFIX . "module` SET `code` = '" . $this->db->escape($new) . "' WHERE `code` = '" . $this->db->escape($old) . "'");
			$this->db->query("UPDATE `" . DB_PREFIX . "layout_module` SET `code` = CONCAT('" . $this->db->escape($new . '.') . "', SUBSTRING(`code`, " . (strlen($prefix) + 1) . ")) WHERE LEFT(`code`, " . strlen($prefix) . ") = '" . $this->db->escape($prefix) . "'");

			if (in_array(self::OLD, $owners, true)) {
				if (in_array(self::NEW, $owners, true)) {
					$this->db->query("DELETE FROM `" . DB_PREFIX . "extension` WHERE `type` = 'module' AND `code` = '" . $this->db->escape(self::CODE) . "' AND `extension` = '" . $this->db->escape(self::OLD) . "'");
				} else {
					$this->db->query("UPDATE `" . DB_PREFIX . "extension` SET `extension` = '" . $this->db->escape(self::NEW) . "' WHERE `type` = 'module' AND `code` = '" . $this->db->escape(self::CODE) . "' AND `extension` = '" . $this->db->escape(self::OLD) . "'");
				}
			}

			foreach ($groups as $group_id => $permission) {
				$this->db->query("UPDATE `" . DB_PREFIX . "user_group` SET `permission` = '" . $this->db->escape(json_encode($permission)) . "' WHERE `user_group_id` = " . $group_id);
			}

			$this->db->query("COMMIT");
		} catch (\Throwable $error) {
			$this->db->query("ROLLBACK");
			$this->log->write(self::NEW . ' migration: ' . $error->getMessage());

			return 'none';
		}

		return 'done';
	}
}
