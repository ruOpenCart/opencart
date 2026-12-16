<?php
namespace Opencart\Catalog\Controller\Extension\OcnSlider\Module;

use Opencart\System\Library\Extension\OcnSlider\Slider as SliderData;

require_once DIR_EXTENSION . 'ocn_slider/system/library/slider.php';

class Slider extends \Opencart\System\Engine\Controller {
	private static bool $assets = false;

	public function index(array $setting): string {
		static $module = 0;
		$this->load->language('extension/ocn_slider/module/slider');
		$this->load->model('tool/image');

		$data = SliderData::prepare($setting, (int)$this->config->get('config_language_id'),
			fn(string $path, int $width, int $height): string => $this->model_tool_image->resize($path, $width, $height)
		);

		if (!$data['slides']) {
			return '';
		}

		if (!self::$assets) {
			$base = 'ocn_slider/catalog/view/';
			$style = $base . 'stylesheet/slider.css';
			$script = $base . 'javascript/slider.js';
			$this->document->addStyle('extension/' . $style . '?v=' . filemtime(DIR_EXTENSION . $style));
			$this->document->addScript('extension/' . $script . '?v=' . filemtime(DIR_EXTENSION . $script));
			self::$assets = true;
		}

		$data['module'] = $module++;
		foreach (['slider', 'prev', 'next', 'dot', 'play', 'pause', 'slide'] as $label) {
			$data['text_' . $label] = $this->language->get('text_' . $label);
		}

		return $this->load->view('extension/ocn_slider/module/slider', $data);
	}
}
