<?php
namespace Opencart\Catalog\Controller\Extension\OcnFooter\Event;

/**
 * Class Footer
 *
 * Event catalog/view/common/footer/after. On a theme that does not draw the footer itself, replaces the <footer> element
 * of the standard template with the columns of the footer module placed on the layout. Everything around it (cookie notice,
 * scripts, closing tags) stays as the theme prints it. Nothing changes on pages without the module or on a theme that
 * replaced the template of common/footer: such a theme reads the "ocn_footer" config key on its own.
 *
 * @package Opencart\Catalog\Controller\Extension\OcnFooter\Event
 */
class Footer extends \Opencart\System\Engine\Controller {
	public function index(string &$route, array &$data, string &$output): void {
		$footer = $this->config->get('ocn_footer');

		// A theme that has its own template for the footer does the drawing.
		if (!is_array($footer) || $route !== 'common/footer') {
			return;
		}

		$start = strpos($output, '<footer');
		$end = strrpos($output, '</footer>');

		if ($start === false || $end === false || $end < $start) {
			return;
		}

		$sections = [];

		foreach ((array)($footer['sections'] ?? []) as $section) {
			if (in_array($section, ['about', 'information', 'service', 'extra', 'account', 'contacts'], true)) {
				$sections[] = $section;
			}
		}

		$data['ocn_footer'] = $footer;
		$data['ocn_sections'] = $sections;
		$data['ocn_style'] = 'extension/ocn_footer/catalog/view/stylesheet/footer.css?v=' . (int)filemtime(DIR_EXTENSION . 'ocn_footer/catalog/view/stylesheet/footer.css');
		$block = $this->load->view('extension/ocn_footer/module/footer', $data);

		$output = substr($output, 0, $start) . $block . substr($output, $end + strlen('</footer>'));
	}
}
