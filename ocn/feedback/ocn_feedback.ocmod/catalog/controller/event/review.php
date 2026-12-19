<?php
namespace Opencart\Catalog\Controller\Extension\OcnFeedback\Event;

/**
 * Class Review
 *
 * Review attachments, edits, "helpful" votes and the question block on the product page of any theme.
 * The standard review controller keeps validating the form (token, product, purchase, CAPTCHA, text, rating, consent);
 * these events only add what it does not know about and put the package templates in place of the core ones.
 *
 * @package Opencart\Catalog\Controller\Extension\OcnFeedback\Event
 */
class Review extends \Opencart\System\Engine\Controller {
	private const MODULE = 'extension/ocn_feedback/review';
	private const TEMPLATE = 'extension/ocn_feedback/product/';

	private ?string $lock = null;
	private string $failure = 'error_ocn_review_edit';

	private function enabled(): bool {
		return (bool)$this->config->get('module_feedback_status') && (bool)$this->config->get('config_review_status');
	}

	/** Event: catalog/view/product/review/before. The form, the state of the customer's own review and the questions. */
	public function form(string &$route, array &$args): void {
		if (!$this->enabled()) {
			return;
		}

		$route = self::TEMPLATE . 'review';
		$this->load->language('extension/ocn_feedback/module/feedback');
		$this->text($args);

		$view = dirname(__DIR__, 2) . '/view/';
		$this->document->addStyle('extension/ocn_feedback/catalog/view/stylesheet/feedback.css?v=' . filemtime($view . 'stylesheet/feedback.css'));
		$this->document->addScript('extension/ocn_feedback/catalog/view/javascript/feedback.js?v=' . filemtime($view . 'javascript/feedback.js'));

		$product_id = (int)($args['product_id'] ?? 0);
		$args['ocn_questions'] = $this->load->controller('extension/ocn_feedback/module/feedback', ['product_id' => $product_id]);
		$args['ocn_review_customer'] = $this->customer->isLogged();

		if ($this->customer->isLogged()) {
			$this->load->model(self::MODULE);
			$reviews = $this->model_extension_ocn_feedback_review;
			$args['ocn_review_state'] = $reviews->state($product_id);

			if ($reviews->extras()) {
				$args['ocn_review_extras'] = true;

				foreach (\Opencart\System\Library\Extension\OcnFeedback\ReviewMedia::limits() as $type => $bytes) {
					$args['ocn_media_max_' . $type] = $bytes;
				}

				if ($args['ocn_review_state'] === 'published') {
					$edit = $reviews->editor($product_id);

					if (!empty($edit['pending'])) {
						$args['ocn_edit_pending'] = true;
					} elseif ($edit) {
						$args['ocn_edit'] = $edit;
					}
				}
			}
		}
	}

	/** Event: catalog/view/product/review_list/before. Verified purchase, own review, attachments and votes. */
	public function list(string &$route, array &$args): void {
		if (!$this->enabled()) {
			return;
		}

		$route = self::TEMPLATE . 'review_list';
		$this->load->language('extension/ocn_feedback/module/feedback');
		$this->text($args);

		$language = ['language' => $this->config->get('config_language')];

		if ($this->customer->isLogged()) {
			$args['ocn_vote_url'] = $this->url->link('extension/ocn_feedback/module/feedback.vote', $language);
		} else {
			$args['ocn_vote_login'] = $this->url->link('account/login', $language);
		}
	}

	/** Event: catalog/model/catalog/review.getReviewsByProductId/before. */
	public function reviews(string &$route): void {
		if ($route === 'catalog/review.getReviewsByProductId' && $this->enabled()) {
			$route = self::MODULE . '.getReviewsByProductId';
		}
	}

	/** Event: catalog/controller/product/review.write/before, after the consent check. Serializes writes of one customer and product. */
	public function before(string &$route): void {
		if (strcasecmp($route, 'product/review.write') || !$this->enabled()) {
			return;
		}

		$post = $this->request->post;
		$editing = isset($post['ocn_edit_id']);
		$files = $this->request->files['ocn_media']['error'] ?? [];
		$media = !is_array($files) || array_filter($files, static fn($error) => !in_array($error, [4, '4'], true));

		if (!$this->customer->isLogged()) {
			if ($editing || $media || isset($post['ocn_keep'])) {
				$route = 'extension/ocn_feedback/event/review.error';
			}

			return;
		}

		$product_id = (int)($this->request->get['product_id'] ?? 0);
		$token = $this->session->data['review_token'] ?? '';

		if (!$product_id || !$token || ($this->request->get['review_token'] ?? null) !== $token) {
			return;
		}

		$key = hash('sha256', DB_DATABASE . '.' . DB_PREFIX . 'review:' . (int)$this->customer->getId() . ':' . $product_id);

		if (!(int)$this->db->query("SELECT GET_LOCK('" . $key . "', 3) AS acquired")->row['acquired']) {
			$this->failure = 'error_ocn_review_busy';
			$route = 'extension/ocn_feedback/event/review.error';

			return;
		}

		$this->lock = $key;
		$this->load->model(self::MODULE);
		$reviews = $this->model_extension_ocn_feedback_review;

		if (!$editing && $reviews->state($product_id)) {
			$this->failure = 'error_ocn_review_exists';
			$route = 'extension/ocn_feedback/event/review.error';
		} elseif ($editing || $media || isset($post['ocn_keep'])) {
			// Missing or invalid text, author and rating are left to the core controller: it answers with the field errors.
			if (!$reviews->extras() || !is_string($post['text'] ?? '') || !is_string($post['author'] ?? '') || !is_scalar($post['rating'] ?? '')
				|| ($editing && !filter_var($post['ocn_edit_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]))) {
				$route = 'extension/ocn_feedback/event/review.error';

				return;
			}

			if ($editing) {
				$review_id = (int)$post['ocn_edit_id'];
				$current = $this->db->query("SELECT `author` FROM `" . DB_PREFIX . "review` WHERE `review_id` = " . $review_id . " AND `product_id` = " . $product_id . " AND `customer_id` = " . (int)$this->customer->getId() . " AND `status` = 1")->row;

				if (!$current) {
					$route = 'extension/ocn_feedback/event/review.error';

					return;
				}

				$this->request->post['author'] = $current['author'];
			}

			$this->event->register('model/catalog/review.addReview/before', new \Opencart\System\Engine\Action('extension/ocn_feedback/event/review.save'));
			$route = 'extension/ocn_feedback/event/review.submit';
		}
	}

	/** Registered by before(): the core controller creates the review through the package model, which records the files. */
	public function save(string &$route): void {
		if ($this->lock && $route === 'catalog/review.addReview') {
			$route = self::MODULE . '.submit';
		}
	}

	/** Action: runs the core controller, which validates everything, and turns a failed upload into a form error. */
	public function submit(): void {
		if (!$this->lock) {
			$this->error();

			return;
		}

		try {
			$this->factory->controller('product/review')->write();

			if (isset($this->request->post['ocn_edit_id'])) {
				$json = json_decode($this->response->getOutput(), true);

				if (isset($json['success'])) {
					$this->load->language('extension/ocn_feedback/module/feedback');
					$json['success'] = $this->language->get('text_ocn_review_edited');
					$this->response->setOutput(json_encode($json));
				}
			}
		} catch (\InvalidArgumentException $e) {
			$this->failure = 'error_ocn_review_media';
			$this->error();
		} catch (\DomainException $e) {
			$this->error();
		}
	}

	public function error(): void {
		$this->load->language('extension/ocn_feedback/module/feedback');

		$field = $this->failure === 'error_ocn_review_media' ? 'media' : 'warning';

		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode(['error' => [$field => $this->language->get($this->failure)]]));
	}

	/** Event: catalog/controller/product/review.write/after, before the consent log. Restores the route and releases the lock. */
	public function after(string &$route): void {
		// Other events (the consent log) look at the original submission route.
		if ($route === 'extension/ocn_feedback/event/review.submit') {
			$route = 'product/review.write';
		}

		if ($this->lock !== null) {
			$this->db->query("SELECT RELEASE_LOCK('" . $this->lock . "')");
			$this->lock = null;
		}
	}

	/** Puts every text of the package into the template data. */
	private function text(array &$args): void {
		foreach ($this->language->all() as $key => $value) {
			if (str_starts_with($key, 'text_ocn_') || str_starts_with($key, 'error_ocn_') || str_starts_with($key, 'button_ocn_') || str_starts_with($key, 'entry_ocn_')) {
				$args[$key] = $value;
			}
		}
	}
}
