<?php
namespace Opencart\System\Library\Extension\OcnSlider;

final class Slider {
	public const CHOICES = [
		'style'          => ['classic', 'split', 'minimal', 'cards', 'showcase'],
		'effect'         => ['slide', 'vertical', 'fade', 'zoom_in', 'zoom_out', 'stack', 'parallax', 'ken_burns'],
		'animation'      => ['none', 'fade', 'up'],
		'arrow_style'    => ['circle', 'square', 'plain'],
		'arrow_position' => ['sides', 'bottom'],
		'navigation'     => ['dots', 'bars', 'numbers', 'thumbs']
	];

	public const SIZES = [
		'width'          => [1140, 1, 4000],
		'height'         => [380, 1, 4000],
		'height_tablet'  => [0, 0, 4000],
		'height_mobile'  => [0, 0, 4000],
		'columns'        => [3, 1, 6],
		'columns_tablet' => [2, 1, 6],
		'columns_mobile' => [1, 1, 6],
		'gap'            => [16, 0, 80],
		'radius'         => [12, 0, 100],
		'duration'       => [450, 100, 3000],
		'interval'       => [5000, 1000, 60000]
	];

	/** Shared by the storefront and the administration preview. */
	public static function prepare(array $setting, int $language_id, callable $resize): array {
		$data = ['slides' => []];

		foreach (self::CHOICES as $key => $values) {
			$data[$key] = in_array($setting[$key] ?? '', $values, true) ? $setting[$key] : $values[0];
		}

		foreach (self::SIZES as $key => [$default, $min, $max]) {
			$data[$key] = max($min, min($max, (int)($setting[$key] ?? $default)));
		}

		foreach (['full_width', 'shadow', 'arrows', 'dots', 'pause', 'autoplay', 'progress', 'keyboard', 'loop'] as $key) {
			$data[$key] = (int)(bool)($setting[$key] ?? in_array($key, ['keyboard', 'loop'], true));
		}

		$rows = is_array($setting['slide'] ?? null) ? array_filter($setting['slide'], 'is_array') : [];
		usort($rows, static fn(array $a, array $b): int => (int)($a['sort_order'] ?? 0) <=> (int)($b['sort_order'] ?? 0));

		foreach ($rows as $row) {
			if (!($row['enabled'] ?? true) || (!empty($row['hide_mobile']) && !empty($row['hide_tablet']) && !empty($row['hide_desktop']))) {
				continue;
			}

			$path = self::decode($row['image'] ?? '');
			$mobile = self::decode($row['mobile_image'] ?? '');
			$image = $path !== '' ? $resize($path, $data['width'], $data['height']) : '';

			if (!$image) {
				continue;
			}

			$slide = [
				'image'        => $image,
				'mobile_image' => $mobile !== '' ? $resize($mobile, min(768, $data['width']), $data['height_mobile'] ?: $data['height']) : '',
				'thumb'        => $data['dots'] && $data['navigation'] === 'thumbs' ? $resize($path, 120, 72) : '',
				'align'        => in_array($row['align'] ?? '', ['center', 'right'], true) ? $row['align'] : 'left',
				'valign'       => in_array($row['valign'] ?? '', ['top', 'center'], true) ? $row['valign'] : 'bottom',
				'overlay'      => max(0, min(100, (int)($row['overlay'] ?? 0)))
			];

			foreach (['hide_mobile', 'hide_tablet', 'hide_desktop'] as $key) {
				$slide[$key] = !empty($row[$key]);
			}

			foreach (['color', 'background', 'button_color'] as $key) {
				$value = trim((string)($row[$key] ?? ''));
				$slide[$key] = preg_match('/^#(?:[a-f0-9]{3}|[a-f0-9]{6})$/iD', $value) ? $value : '';
			}

			$slide['button_text'] = $slide['button_color'] ? self::contrast($slide['button_color']) : '';
			$slide['background_text'] = $slide['background'] ? self::contrast($slide['background']) : '';

			foreach (['', '2'] as $suffix) {
				$link = self::decode($row['link' . $suffix] ?? '');
				$slide['link' . $suffix] = preg_match('~^(?!https?://)[a-z][a-z0-9+.-]*:|[\x00-\x1f]~i', $link) ? '' : $link;
				$icon = trim((string)($row['icon' . $suffix] ?? ''));
				$slide['icon' . $suffix] = preg_match('/^fa-(?:solid|regular|brands) fa-[a-z0-9-]+$/D', $icon) ? $icon : '';
			}

			$description = $row['description'][$language_id] ?? [];
			foreach (['title', 'subtitle', 'text', 'button', 'button2'] as $key) {
				$slide[$key] = self::decode($description[$key] ?? '');
			}

			$data['slides'][] = $slide;
		}

		return $data;
	}

	private static function decode(string $value): string {
		return trim(html_entity_decode($value, ENT_QUOTES, 'UTF-8'));
	}

	private static function contrast(string $hex): string {
		$rgb = substr($hex, 1);
		if (strlen($rgb) === 3) {
			$rgb = $rgb[0] . $rgb[0] . $rgb[1] . $rgb[1] . $rgb[2] . $rgb[2];
		}
		$luminance = 0;
		foreach ([0.2126, 0.7152, 0.0722] as $index => $weight) {
			$x = hexdec(substr($rgb, 2 * $index, 2)) / 255;
			$luminance += $weight * ($x <= 0.04045 ? $x / 12.92 : (($x + 0.055) / 1.055) ** 2.4);
		}
		return $luminance > 0.179 ? '#000' : '#fff';
	}
}
