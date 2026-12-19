<?php
namespace Opencart\System\Library\Extension\OcnMenuBuilder;

class Link {
	/** An address a menu item may point to: a path from the site root, an index.php?route=... link or an http(s) URL. */
	public static function valid(string $link): bool {
		if ($link === '') {
			return true;
		}

		if (mb_strlen($link, 'UTF-8') > 1024 || preg_match('/[\x00-\x20\x7f\\\\]/', $link)) {
			return false;
		}

		if (str_starts_with($link, '/')) {
			return !str_starts_with($link, '//');
		}

		if (str_starts_with($link, 'index.php?')) {
			return strlen($link) > 10;
		}

		$url = parse_url($link);

		return !empty($url['host']) && !isset($url['user']) && !isset($url['pass'])
			&& in_array(strtolower($url['scheme'] ?? ''), ['http', 'https'], true);
	}
}
