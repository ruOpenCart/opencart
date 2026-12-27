<?php
namespace Opencart\System\Library;

/** Optional derivatives of an existing OpenCart thumbnail. Never replaces the original or fallback. */
final class ReThumbnail {
	public static function convert(string $source, string $fallback, string $format, int $quality): string {
		if (!in_array($format, ['webp', 'avif'], true) || $quality < 1 || $quality > 100
			|| !function_exists('image' . $format) || !function_exists('imagecreatefrom' . $format)
			|| !in_array(strtolower(pathinfo($source, PATHINFO_EXTENSION)), ['jpg', 'jpeg', 'png', 'webp'], true)
			|| !is_file($source) || !is_file($fallback)) {
			return $fallback;
		}

		$tmp = '';
		try {
			$size = @filesize($fallback);
			if (!$size || $size > 16777216) {
				return $fallback;
			}

			$stamp = [$source, @filemtime($source), @filesize($source), $fallback, @filemtime($fallback), $size];
			$key = substr(hash('sha256', serialize($stamp)), 0, 32);
			$target = dirname($fallback) . '/re-v1-' . $key . '-q' . $quality . '.' . $format;
			if (is_file($target) && ($cached = @filesize($target)) > 0 && $cached < $size) {
				return $target;
			}
			// Avoid re-encoding a larger derivative on every request.
			if (is_file($target . '.skip')) {
				return $fallback;
			}

			$original = @getimagesize($source, $markers);
			$info = @getimagesize($fallback);
			if (!$original || !$info || $original[2] !== $info[2] || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)
				|| ($info[2] === IMAGETYPE_WEBP && $format === 'webp') || $info[0] * $info[1] > 4194304) {
				return $fallback;
			}

			$orientation = $info[2] === IMAGETYPE_JPEG ? self::orientation($markers['APP1'] ?? '') : 1;
			$image = self::pixels($source, $fallback, $info, $original, $orientation);
			if (!$image) {
				return $fallback;
			}

			// Write alongside the target so rename remains atomic, even on a separate cache mount.
			$tmp = $target . '.' . bin2hex(random_bytes(8)) . '.tmp';
			$ok = $format === 'webp' ? @imagewebp($image, $tmp, $quality) : @imageavif($image, $tmp, $quality, 8);
			unset($image);
			$bytes = $ok ? @filesize($tmp) : 0;
			if (!$bytes) {
				return $fallback;
			}
			if ($bytes >= $size) {
				if ($marker = @fopen($target . '.skip', 'x')) {
					fclose($marker);
				}
				return $fallback;
			}

			// GD can report success for a failed encode. PHP 8.1 getimagesize cannot verify AVIF dimensions.
			$check = $format === 'webp' ? @imagecreatefromwebp($tmp) : @imagecreatefromavif($tmp);
			if ($check && imagesx($check) === $info[0] && imagesy($check) === $info[1] && @rename($tmp, $target)) {
				return $target;
			}
		} catch (\Throwable $e) {
			// An unavailable codec or a failed cache write must not interrupt the storefront.
		} finally {
			if ($tmp !== '' && is_file($tmp)) {
				@unlink($tmp);
			}
		}

		return $fallback;
	}

	// GD strips EXIF on resize. Read just IFD0 Orientation, including on hosts without ext-exif.
	private static function orientation(string $app): int {
		if (!str_starts_with($app, "Exif\0\0")) {
			return 1;
		}
		$tiff = substr($app, 6);
		$little = str_starts_with($tiff, "II\x2A\0");
		if (strlen($tiff) < 10 || (!$little && !str_starts_with($tiff, "MM\0\x2A"))) {
			return 1;
		}
		$short = $little ? 'v' : 'n';
		$long = $little ? 'V' : 'N';
		$offset = unpack($long, $tiff, 4)[1];
		if ($offset < 8 || $offset + 2 > strlen($tiff)) {
			return 1;
		}
		$count = unpack($short, $tiff, $offset)[1];
		for ($pos = $offset + 2; $count-- && $pos + 12 <= strlen($tiff); $pos += 12) {
			if (unpack($short, $tiff, $pos)[1] === 274 && unpack($short, $tiff, $pos + 2)[1] === 3
				&& unpack($long, $tiff, $pos + 4)[1] === 1) {
				$value = unpack($short, $tiff, $pos + 8)[1];
				return $value >= 1 && $value <= 8 ? $value : 1;
			}
		}
		return 1;
	}

	private static function pixels(string $source, string $fallback, array $info, array $original, int $orientation): \GdImage|false {
		if ($orientation === 1) {
			$image = match ($info[2]) {
				IMAGETYPE_PNG => @imagecreatefrompng($fallback),
				IMAGETYPE_WEBP => @imagecreatefromwebp($fallback),
				default => @imagecreatefromjpeg($fallback)
			};
			if ($image) {
				if (!imageistruecolor($image) && !imagepalettetotruecolor($image)) {
					return false;
				}
				imagealphablending($image, false);
				imagesavealpha($image, true);
			}
			return $image;
		}

		// Resize before rotating to avoid allocating a second full-size photograph.
		if ($original[0] * $original[1] > 12582912 || !($photo = @imagecreatefromjpeg($source))) {
			return false;
		}
		[$w, $h] = $orientation >= 5 ? [$info[1], $info[0]] : [$info[0], $info[1]];
		$scale = min($w / $original[0], $h / $original[1]);
		$width = max(1, (int)($original[0] * $scale));
		$height = max(1, (int)($original[1] * $scale));
		$image = imagecreatetruecolor($w, $h);
		imagefill($image, 0, 0, 0xffffff);
		imagecopyresampled($image, $photo, intdiv($w - $width, 2), intdiv($h - $height, 2), 0, 0, $width, $height, $original[0], $original[1]);
		unset($photo);
		if (in_array($orientation, [2, 4, 5, 7], true)) {
			imageflip($image, IMG_FLIP_HORIZONTAL);
		}
		return match ($orientation) {
			3, 4 => imagerotate($image, 180, 0xffffff),
			5, 8 => imagerotate($image, 90, 0xffffff),
			6, 7 => imagerotate($image, -90, 0xffffff),
			default => $image
		};
	}
}
