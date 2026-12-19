<?php
namespace Opencart\Catalog\Controller\Extension\OcnMenuBuilder\Module;

/**
 * Class MenuBuilder
 *
 * A menu tree placed on a layout position.
 *
 * @package Opencart\Catalog\Controller\Extension\OcnMenuBuilder\Module
 */
class MenuBuilder extends \Opencart\System\Engine\Controller {
	public function index(array $setting = []): string {
		// OpenCart also invokes the global module without an instance.
		if (empty($setting['nodes'])) return '';
		$this->load->model('extension/ocn_menu_builder/catalog/menu_builder');
		$data = $this->model_extension_ocn_menu_builder_catalog_menu_builder->tree($setting);
		if (!$data) return '';
		$this->load->language('extension/ocn_menu_builder/module/menu_builder');

		if (!$this->model_extension_ocn_menu_builder_catalog_menu_builder->hosted()) {
			$this->document->addStyle('extension/ocn_menu_builder/catalog/view/stylesheet/menu_builder.css?v=' . $this->model_extension_ocn_menu_builder_catalog_menu_builder->version('stylesheet/menu_builder.css'));
			$this->document->addScript('extension/ocn_menu_builder/catalog/view/javascript/menu_builder.js?v=' . $this->model_extension_ocn_menu_builder_catalog_menu_builder->version('javascript/menu_builder.js'), 'footer');
		}

		return $this->load->view('extension/ocn_menu_builder/module/menu_builder', $data);
	}
}
