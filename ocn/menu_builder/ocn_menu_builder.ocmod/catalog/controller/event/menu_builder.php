<?php
namespace Opencart\Catalog\Controller\Extension\OcnMenuBuilder\Event;

/**
 * Class MenuBuilder
 *
 * Storefront events of the package. Both run after the theme (sort order 50), so they see the template the theme chose.
 *
 *   catalog/view/common/menu/before    the menu bar. On a theme that draws it with its own template (AI Simple) only the
 *                                      data is supplied: "ocn_header_tree" (a chosen tree) or "categories" with "menu_groups"
 *                                      (the older category groups). On the standard theme the bar is drawn by the template
 *                                      of the package; without any menu of the package the standard menu stays untouched.
 *   catalog/view/common/header/before  "ocn_catalog_tree" for a theme with a catalogue button, and the stylesheet of the
 *                                      package when the standard theme draws the menu.
 *
 * @package Opencart\Catalog\Controller\Extension\OcnMenuBuilder\Event
 */
class MenuBuilder extends \Opencart\System\Engine\Controller {
	private const STYLE = 'stylesheet/menu_builder.css';
	private const SCRIPT = 'javascript/menu_builder.js';

	public function menu(string &$route, array &$args): void {
		if (!$this->config->get('module_menu_builder_status')) {
			return;
		}

		$this->load->model('extension/ocn_menu_builder/catalog/menu_builder');
		$model = $this->model_extension_ocn_menu_builder_catalog_menu_builder;
		$selected = (int)$this->config->get('module_menu_builder_header_id');
		$tree = $selected ? $model->navigation($selected) : [];
		$groups = false;

		if ($tree) {
			$args['ocn_header_tree'] = $tree;
		} elseif (!$selected && !empty($args['categories'])) {
			$args['categories'] = $model->apply($args['categories']);

			foreach ($args['categories'] as $category) {
				if (!empty($category['menu_groups'])) {
					$groups = true;

					break;
				}
			}
		}

		// A theme with its own template for the menu draws the bar itself.
		if ($route !== 'common/menu') {
			return;
		}

		$catalog = (int)$this->config->get('module_menu_builder_catalog_id');
		$args['ocn_catalog_tree'] = $catalog ? $model->navigation($catalog, true) : [];

		if (!$tree && !$groups && !$args['ocn_catalog_tree']) {
			return;
		}

		$route = 'extension/ocn_menu_builder/common/menu';
		$this->config->set('ocn_menu_builder_assets', 1);

		if ($tree || $args['ocn_catalog_tree']) {
			$this->document->addScript('extension/ocn_menu_builder/catalog/view/' . self::SCRIPT . '?v=' . $model->version(self::SCRIPT), 'footer');
		}
	}

	public function header(string &$route, array &$args): void {
		$this->load->model('extension/ocn_menu_builder/catalog/menu_builder');
		$model = $this->model_extension_ocn_menu_builder_catalog_menu_builder;

		if ($this->config->get('ocn_menu_builder_assets')) {
			$args['styles'][] = [
				'href'  => 'extension/ocn_menu_builder/catalog/view/' . self::STYLE . '?v=' . $model->version(self::STYLE),
				'rel'   => 'stylesheet',
				'media' => 'screen'
			];
		}

		// The catalogue button belongs to the header of a theme that has one. On the standard theme it sits in the menu bar.
		$catalog = (int)$this->config->get('module_menu_builder_catalog_id');

		if ($route !== 'common/header' && $catalog && $this->config->get('module_menu_builder_status')) {
			$args['ocn_catalog_tree'] = $model->navigation($catalog, true);
		}
	}
}
