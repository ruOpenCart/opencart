<?php
namespace Opencart\Catalog\Model\Tool;
/**
 * Class Image
 *
 * Can be called using $this->load->model('tool/image');
 *
 * @package Opencart\Catalog\Model\Tool
 */
class Image extends \Opencart\System\Engine\Model {
	private bool $varies = false;
	private static array $pending = [];
	private static bool $rendering = false;

	/**
	 * Resize
	 *
	 * @param string $filename
	 * @param int    $width
	 * @param int    $height
	 * @param string $default
	 *
	 * @throws \Exception
	 *
	 * @return string
	 */
	public function resize(string $filename, int $width, int $height, string $default = ''): string {
		$filename = html_entity_decode($filename, ENT_QUOTES, 'UTF-8');

		if (!is_file(DIR_IMAGE . $filename) || substr(str_replace('\\', '/', realpath(DIR_IMAGE . $filename)), 0, strlen(DIR_IMAGE)) != DIR_IMAGE) {
			return '';
		}

		$extension = pathinfo($filename, PATHINFO_EXTENSION);

		$image_old = $filename;
		$image_new = 'cache/' . oc_substr($filename, 0, oc_strrpos($filename, '.')) . '-' . (int)$width . 'x' . (int)$height . '.' . $extension;

		if (!is_file(DIR_IMAGE . $image_new) || (filemtime(DIR_IMAGE . $image_old) > filemtime(DIR_IMAGE . $image_new))) {
			if (!self::$rendering && $this->config->get('re_tools_defer') && str_starts_with($image_old, 'catalog/') && !str_contains($image_old, '..') && in_array(strtolower($extension), ['jpg', 'jpeg', 'png', 'webp', 'gif'], true) && count(self::$pending) < 12) {
				if (!self::$pending) {
					register_shutdown_function(function (): void {
						self::$rendering = true;
						foreach (self::$pending as $args) {
							try {
								$this->resize(...$args);
							} catch (\Throwable $e) {
								$this->log->write('RE deferred thumbnail failed');
							}
						}
					});
				}

				self::$pending[$image_new] = [$filename, $width, $height, $default];
				return $this->config->get('config_url') . 'image/' . implode('/', array_map('rawurlencode', explode('/', $image_old)));
			}

			$info = getimagesize(DIR_IMAGE . $image_old);

			if ($info === false) {
				return '';
			}

			[$width_orig, $height_orig, $image_type] = $info;

			if (!in_array($image_type, [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_GIF, IMAGETYPE_WEBP])) {
				return $this->config->get('config_url') . 'image/' . $image_old;
			}

			$path = '';

			$directories = explode('/', dirname($image_new));

			foreach ($directories as $directory) {
				if (!$path) {
					$path = $directory;
				} else {
					$path = $path . '/' . $directory;
				}

				if (!is_dir(DIR_IMAGE . $path)) {
					@mkdir(DIR_IMAGE . $path, 0777);
				}
			}

			if ($width_orig != $width || $height_orig != $height) {
				$image = new \Opencart\System\Library\Image(DIR_IMAGE . $image_old);
				$image->resize($width, $height, $default);
				$image->save(DIR_IMAGE . $image_new);
			} else {
				copy(DIR_IMAGE . $image_old, DIR_IMAGE . $image_new);
			}
		}

		// Keep CLI, feeds and clients without explicit codec support on the original URL.
		if (defined('OCN_RE_VERSION') && $this->config->get('other_admin_status')) {
			$format = (string)$this->config->get('other_admin_thumbnail_format');
			if (in_array($format, ['webp', 'avif'], true)) {
				if (!$this->varies) {
					$this->response->addHeader('Vary: Accept');
					$this->varies = true;
				}
				$accept = (string)($this->request->server['HTTP_ACCEPT'] ?? '');
				if (preg_match('~(?:^|,)\s*image/' . $format . '\s*(?:;\s*q=(?:1(?:\.0{0,3})?|0\.(?=[0-9]{0,2}[1-9])[0-9]{1,3})\s*)?(?:,|$)~i', $accept)) {
					$path = \Opencart\System\Library\ReThumbnail::convert(
						DIR_IMAGE . $image_old, DIR_IMAGE . $image_new, $format,
						(int)$this->config->get('other_admin_thumbnail_quality')
					);
					$image_new = substr($path, strlen(DIR_IMAGE));
				}
			}
		}

		$image_new = str_replace(' ', '%20', $image_new);  // fix bug when attach image on email (gmail.com). it is automatically changing space from " " to +

		return $this->config->get('config_url') . 'image/' . $image_new;
	}
}
