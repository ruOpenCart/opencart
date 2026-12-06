<?php
namespace Opencart\Admin\Model\Extension\OcnPrivacy\Other;
/**
 * Class Privacy
 *
 * Consent log of the processing of personal data. The tables are kept when the extension is
 * uninstalled: the log is the proof of the consents given.
 *
 * @package Opencart\Admin\Model\Extension\OcnPrivacy\Other
 */
class Privacy extends \Opencart\System\Engine\Model {
	/**
	 * Install
	 *
	 * The catalog model creates the same tables on first use.
	 *
	 * @return void
	 */
	public function install(): void {
		$this->db->query("CREATE TABLE IF NOT EXISTS `" . DB_PREFIX . "ocn_consent_text` (`consent_text_id` int(11) NOT NULL AUTO_INCREMENT, `information_id` int(11) NOT NULL, `language_id` int(11) NOT NULL, `label` text NOT NULL, `title` varchar(255) NOT NULL, `description` mediumtext NOT NULL, `hash` char(64) NOT NULL, `date_added` datetime NOT NULL, PRIMARY KEY (`consent_text_id`), UNIQUE KEY `hash` (`hash`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
		$this->db->query("CREATE TABLE IF NOT EXISTS `" . DB_PREFIX . "ocn_consent` (`consent_id` int(11) NOT NULL AUTO_INCREMENT, `consent_text_id` int(11) NOT NULL, `form` varchar(32) NOT NULL, `store_id` int(11) NOT NULL DEFAULT '0', `language_id` int(11) NOT NULL, `customer_id` int(11) NOT NULL DEFAULT '0', `name` varchar(128) NOT NULL, `email` varchar(96) NOT NULL, `telephone` varchar(32) NOT NULL, `ip` varchar(40) NOT NULL, `user_agent` varchar(255) NOT NULL, `date_added` datetime NOT NULL, PRIMARY KEY (`consent_id`), KEY `email` (`email`), KEY `date_added` (`date_added`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
	}

	/**
	 * Get Consents
	 *
	 * @param array<string, mixed> $data
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function getConsents(array $data = []): array {
		$sql = "SELECT `c`.*, `ct`.`title` FROM `" . DB_PREFIX . "ocn_consent` `c` LEFT JOIN `" . DB_PREFIX . "ocn_consent_text` `ct` ON (`c`.`consent_text_id` = `ct`.`consent_text_id`)" . $this->getWhere($data) . " ORDER BY `c`.`consent_id` DESC";

		if (isset($data['start']) || isset($data['limit'])) {
			$start = max(0, (int)($data['start'] ?? 0));
			$limit = max(1, (int)($data['limit'] ?? 20));

			$sql .= " LIMIT " . $start . "," . $limit;
		}

		return $this->db->query($sql)->rows;
	}

	/**
	 * Get Total Consents
	 *
	 * @param array<string, mixed> $data
	 *
	 * @return int
	 */
	public function getTotalConsents(array $data = []): int {
		$query = $this->db->query("SELECT COUNT(*) AS `total` FROM `" . DB_PREFIX . "ocn_consent` `c`" . $this->getWhere($data));

		return (int)$query->row['total'];
	}

	/**
	 * Get Consent Text
	 *
	 * @param int $consent_text_id
	 *
	 * @return array<string, mixed>
	 */
	public function getConsentText(int $consent_text_id): array {
		$query = $this->db->query("SELECT * FROM `" . DB_PREFIX . "ocn_consent_text` WHERE `consent_text_id` = '" . (int)$consent_text_id . "'");

		return $query->row;
	}

	/**
	 * @param array<string, mixed> $data
	 *
	 * @return string
	 */
	private function getWhere(array $data): string {
		$implode = [];

		if (!empty($data['filter_customer'])) {
			$value = $this->db->escape('%' . (string)$data['filter_customer'] . '%');

			$implode[] = "(`c`.`name` LIKE '" . $value . "' OR `c`.`email` LIKE '" . $value . "' OR `c`.`telephone` LIKE '" . $value . "')";
		}

		if (!empty($data['filter_form'])) {
			$implode[] = "`c`.`form` = '" . $this->db->escape((string)$data['filter_form']) . "'";
		}

		if (!empty($data['filter_date_from'])) {
			$implode[] = "DATE(`c`.`date_added`) >= DATE('" . $this->db->escape((string)$data['filter_date_from']) . "')";
		}

		if (!empty($data['filter_date_to'])) {
			$implode[] = "DATE(`c`.`date_added`) <= DATE('" . $this->db->escape((string)$data['filter_date_to']) . "')";
		}

		return $implode ? " WHERE " . implode(" AND ", $implode) : '';
	}
}
