<?php
namespace Opencart\Catalog\Controller\Extension\OcnFeedback\Product;

use Opencart\System\Library\Extension\OcnFeedback\ReviewChanges;
use Opencart\System\Library\Extension\OcnFeedback\ReviewMedia as Storage;

require_once DIR_EXTENSION . 'ocn_feedback/system/library/review_changes.php';

/**
 * Class ReviewMedia
 *
 * Serves the files of published reviews. The files are stored outside the document root and have no public address.
 *
 * @package Opencart\Catalog\Controller\Extension\OcnFeedback\Product
 */
class ReviewMedia extends \Opencart\System\Engine\Controller {
	public function index(): void {
		$get = $this->request->get;
		$product = (int)($get['product_id'] ?? 0);
		$review = (int)($get['review_id'] ?? 0);

		if (in_array($this->request->server['REQUEST_METHOD'], ['GET', 'HEAD'], true)
			&& $this->config->get('module_feedback_status') && $this->config->get('config_review_status')
			&& $product && $review && is_string($get['file_id'] ?? null)) {
			$this->load->model('catalog/product');

			if ($this->model_catalog_product->getProduct($product)) {
				$file = (new ReviewChanges($this->db))->publishedFile($review, $product, (int)$this->config->get('config_store_id'), $get['file_id']);

				if ($file) {
					Storage::serve($file);

					return;
				}
			}
		}

		http_response_code(404);
	}
}
