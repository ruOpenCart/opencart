<?php
namespace Opencart\Catalog\Controller\Extension\OcnBenefits\Module;

use Opencart\System\Library\Extension\OcnBenefits\Benefits as BenefitRules;

require_once dirname(__DIR__, 3) . '/system/library/benefits.php';

/**
 * Class Benefits
 *
 * @package Opencart\Catalog\Controller\Extension\OcnBenefits\Module
 */
class Benefits extends \Opencart\System\Engine\Controller {
	public function index(array $setting): string {
		static $module = 0;

		$language_id = (int)$this->config->get('config_language_id');
		$items = [];

		foreach ($setting['items'] ?? [] as $item) {
			$description = $item['description'][$language_id] ?? [];
			$title = $this->plain($description['title'] ?? '');

			if ($title === '') {
				continue;
			}

			$link = $description['link'] ?? '';
			$thumb = '';

			if (BenefitRules::validImage($item['image'] ?? '')) {
				$this->load->model('tool/image');

				$thumb = $this->model_tool_image->resize($item['image'], 96, 96);
			}

			$items[] = [
				'title'      => $title,
				'text'       => $this->plain($description['text'] ?? ''),
				'link'       => BenefitRules::validLink($link) ? $this->plain($link) : '',
				'icon'       => in_array($item['icon'] ?? '', BenefitRules::ICONS, true) ? $item['icon'] : 'circle-check',
				'thumb'      => $thumb,
				'sort_order' => (int)($item['sort_order'] ?? 0)
			];
		}

		if (!$items) {
			return '';
		}

		usort($items, static fn(array $a, array $b): int => $a['sort_order'] <=> $b['sort_order']);

		$this->load->language('extension/ocn_benefits/module/benefits');

		$product = ($setting['layout'] ?? '') === 'product';

		$this->document->addStyle('extension/ocn_benefits/catalog/view/stylesheet/benefits.css?v=' . filemtime(dirname(__DIR__, 2) . '/view/stylesheet/benefits.css'));

		if ($product) {
			// Moves the block under the buy button after the page is parsed; without the script it stays in its layout position.
			$this->document->addScript('extension/ocn_benefits/catalog/view/javascript/benefits.js?v=' . filemtime(dirname(__DIR__, 2) . '/view/javascript/benefits.js'));
		}

		return $this->load->view('extension/ocn_benefits/module/benefits', [
			'module'  => $module++,
			'items'   => $items,
			'columns' => BenefitRules::columns($setting),
			'title'   => $this->plain($setting['title'][$language_id] ?? ''),
			'label'   => $this->language->get('text_ocn_benefits'),
			'product' => $product
		]);
	}

	private function plain(string $value): string {
		return trim(html_entity_decode($value, ENT_QUOTES, 'UTF-8'));
	}
}
