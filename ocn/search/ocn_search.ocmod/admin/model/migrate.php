<?php
namespace Opencart\Admin\Model\Extension\OcnSearch;

use Opencart\System\Library\Extension\OcnSearch\Search as Settings;

require_once DIR_EXTENSION . 'ocn_search/system/library/search.php';

/**
 * Takes over the settings of the quick search built into AI Simple 4.1.6.0.
 *
 * The theme kept three values in its own settings group (code "theme_ai_simple", default store) and had no tables, instances,
 * extension record or permissions for this module, so nothing else moves:
 *   theme_ai_simple_search_status   -> other_search_suggest   (suggestions under the field)
 *   theme_ai_simple_search_history  -> other_search_history   (recent searches in the browser)
 *   theme_ai_simple_search_limit    -> other_search_limit     (products in suggestions, 1-10)
 * The smart search on the results page was always on in the theme and stays on (other_search_status = 1).
 *
 * Runs only while the package has no settings of its own, so a second run, a reinstall or a value changed in the package's editor
 * is never overwritten. The settings of the theme are copied, not removed: the theme keeps working if the package is deleted.
 */
class Migrate extends \Opencart\System\Engine\Model {
	private const OLD = 'theme_ai_simple';

	/** @return string 'done' (settings copied), 'none' (nothing to copy or already set up) */
	public function run(): string {
		$this->load->model('setting/setting');

		if ($this->model_setting_setting->getSetting(Settings::GROUP, 0)) {
			return 'none';
		}

		$old = $this->model_setting_setting->getSetting(self::OLD, 0);
		$map = ['status' => 'suggest', 'history' => 'history', 'limit' => 'limit'];

		if (!array_intersect_key(array_flip(array_map(fn(string $key): string => self::OLD . '_search_' . $key, array_keys($map))), $old)) {
			return 'none';
		}

		$settings = Settings::defaultSettings();

		foreach ($map as $from => $to) {
			$value = $old[self::OLD . '_search_' . $from] ?? null;

			if ($value === null) {
				continue;
			}

			if ($to === 'limit') {
				$value = is_scalar($value) && preg_match('/^(?:[1-9]|10)$/D', (string)$value) ? (int)$value : $settings[Settings::GROUP . '_limit'];
			} else {
				$value = (int)!empty($value);
			}

			$settings[Settings::GROUP . '_' . $to] = $value;
		}

		$this->model_setting_setting->editSetting(Settings::GROUP, array_map('strval', $settings), 0);

		return 'done';
	}
}
