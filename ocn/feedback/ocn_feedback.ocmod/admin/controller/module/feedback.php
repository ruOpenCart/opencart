<?php
namespace Opencart\Admin\Controller\Extension\OcnFeedback\Module;

use Opencart\System\Library\Extension\OcnFeedback\ReviewChanges;
use Opencart\System\Library\Extension\OcnFeedback\ReviewMedia;

require_once DIR_EXTENSION . 'ocn_feedback/system/library/review_changes.php';

/**
 * Class Feedback
 *
 * Questions and answers, review attachments, edits and votes (Extensions > Modules).
 *
 * @package Opencart\Admin\Controller\Extension\OcnFeedback\Module
 */
class Feedback extends \Opencart\System\Engine\Controller {
	private const ROUTE = 'extension/ocn_feedback/module/feedback';
	private const LIMIT = 15;
	// "Delete the data of customers on uninstall".
	private const PURGE = 'ocn_feedback_purge';
	// AI Simple 4.1.6.0 kept the history of this module under "feedback:0"; the package adopts those rows.
	private const HISTORY_KIND = 'feedback';
	private const HISTORY_SOURCE = ['type' => 'setting', 'group' => 'module_feedback', 'stores' => false];
	private const SETUP = ['legacy_kinds' => [self::HISTORY_KIND]];
	private const EVENTS = [
		'ocn_feedback_review_form'   => ['catalog/view/product/review/before', 'extension/ocn_feedback/event/review.form', 0],
		'ocn_feedback_review_list'   => ['catalog/view/product/review_list/before', 'extension/ocn_feedback/event/review.list', 0],
		'ocn_feedback_review_model'  => ['catalog/model/catalog/review.getReviewsByProductId/before', 'extension/ocn_feedback/event/review.reviews', 0],
		// After the consent check of ocn_privacy (order 0) and before its log, so both still see the form's own route.
		'ocn_feedback_review_before' => ['catalog/controller/product/review.write/before', 'extension/ocn_feedback/event/review.before', 100],
		'ocn_feedback_review_after'  => ['catalog/controller/product/review.write/after', 'extension/ocn_feedback/event/review.after', -100]
	];

	/** Called by Extensions > Modules after OpenCart registered the module and granted the route to the user's group. */
	public function install(): void {
		if ($this->user->hasPermission('modify', 'extension/module')) {
			$this->setup(true);
		}
	}

	/**
	 * Called by Extensions > Modules. The data of customers stays: questions, review proposals, votes and the files of reviews.
	 * It is deleted only when "Delete the data of customers on uninstall" was saved in the editor.
	 */
	public function uninstall(): void {
		if ($this->user->hasPermission('modify', 'extension/module')) {
			$this->load->model('setting/event');

			foreach (array_keys(self::EVENTS) as $code) {
				$this->model_setting_event->deleteEventByCode($code);
			}

			$this->load->model('extension/ocn_feedback/kit/setup');
			$this->model_extension_ocn_feedback_kit_setup->uninstall();

			// The flag lives under its own setting code: OpenCart deletes "module_feedback" settings before it calls uninstall().
			if ($this->config->get(self::PURGE)) {
				$this->load->model('extension/ocn_feedback/feedback');
				$this->model_extension_ocn_feedback_feedback->purge();

				$this->load->model('setting/setting');
				$this->model_setting_setting->deleteSetting('ocn_feedback');
			}
		}
	}

	public function index(): void {
		$this->load->language(self::ROUTE);
		$this->load->language('extension/ocn_feedback/kit/preview_panel');
		$this->load->language('extension/ocn_feedback/kit/settings_history');
		$this->document->setTitle($this->language->get('heading_title'));

		if ($this->user->hasPermission('modify', self::ROUTE)) {
			$this->setup(false);
		}

		$view = dirname(__DIR__, 2) . '/view/';
		$this->document->addStyle('../extension/ocn_feedback/admin/view/stylesheet/feedback.css?v=' . filemtime($view . 'stylesheet/feedback.css'));
		$data['editor_version'] = filemtime($view . 'javascript/feedback.js');
		$this->document->addStyle('../extension/ocn_feedback/admin/view/stylesheet/kit/preview-panel.css?v=' . filemtime($view . 'stylesheet/kit/preview-panel.css'));
		$data['preview_version'] = filemtime($view . 'javascript/kit/preview-panel.js');
		$this->document->addStyle('../extension/ocn_feedback/admin/view/stylesheet/kit/settings-history.css?v=' . filemtime($view . 'stylesheet/kit/settings-history.css'));
		$data['settings_history_version'] = filemtime($view . 'javascript/kit/settings-history.js');

		$token = 'user_token=' . $this->session->data['user_token'];
		$data['back'] = $this->url->link('marketplace/extension', $token . '&type=module');
		$data['breadcrumbs'] = [
			['text' => $this->language->get('text_home'), 'href' => $this->url->link('common/dashboard', $token)],
			['text' => $this->language->get('text_extension'), 'href' => $data['back']],
			['text' => $this->language->get('heading_title'), 'href' => $this->url->link(self::ROUTE, $token)]
		];
		$data['save'] = $this->url->link(self::ROUTE . '.save', $token);
		$data['moderate'] = $this->url->link(self::ROUTE . '.moderate', $token);
		$data['settings_history_url'] = $this->url->link(self::ROUTE . '.settingsHistory', $token);
		$data['module_feedback_status'] = $this->config->get('module_feedback_status');
		$data['module_feedback_purge'] = $this->config->get(self::PURGE);

		$this->load->model('extension/ocn_feedback/kit/version');
		$data['version_panel'] = $this->model_extension_ocn_feedback_kit_version->panel(self::ROUTE);

		$this->load->model('extension/ocn_feedback/feedback');
		$model = $this->model_extension_ocn_feedback_feedback;
		$total = $model->total();
		$pages = max(1, (int)ceil($total / self::LIMIT));
		$page = max(1, min($pages, (int)($this->request->get['page'] ?? 1)));
		$data['questions'] = $model->questions(($page - 1) * self::LIMIT, self::LIMIT);
		$data['page'] = $page;
		$data['pages'] = $pages;
		$data['previous'] = $this->url->link(self::ROUTE, $token . '&page=' . ($page - 1));
		$data['next'] = $this->url->link(self::ROUTE, $token . '&page=' . ($page + 1));
		$data['can_review'] = $this->canReview();

		if ($data['can_review']) {
			$changes = new ReviewChanges($this->db);
			$changes->install();
			$data['review_total'] = $changes->total();
			$pages = max(1, (int)ceil($data['review_total'] / self::LIMIT));
			$page = max(1, min($pages, (int)($this->request->get['review_page'] ?? 1)));
			$data['review_page'] = $page;
			$data['review_pages'] = $pages;
			$data['review_previous'] = $this->url->link(self::ROUTE, $token . '&review_page=' . ($page - 1));
			$data['review_next'] = $this->url->link(self::ROUTE, $token . '&review_page=' . ($page + 1));
			$data['review_moderate'] = $this->url->link(self::ROUTE . '.moderateReview', $token);
			$data['reviews'] = $changes->pending(($page - 1) * self::LIMIT, self::LIMIT, (int)$this->config->get('config_language_id'));

			foreach ($data['reviews'] as &$review) {
				$review['author'] = html_entity_decode((string)$review['author'], ENT_QUOTES, 'UTF-8');
				$review['product'] = html_entity_decode($review['product'] ?? '', ENT_QUOTES, 'UTF-8');

				foreach ($review['media'] as &$file) {
					$file['url'] = $this->url->link(self::ROUTE . '.reviewFile', $token . '&change_id=' . (int)$review['id'] . '&file_id=' . rawurlencode($file['id']));
				}

				unset($file);
			}

			unset($review);
		}

		$data['header'] = $this->load->controller('common/header');
		$data['column_left'] = $this->load->controller('common/column_left');
		$data['footer'] = $this->load->controller('common/footer');
		$this->response->setOutput($this->load->view(self::ROUTE, $data));
	}

	public function settingsHistory(): void {
		$this->load->model('extension/ocn_feedback/kit/settings_history');
		$this->model_extension_ocn_feedback_kit_settings_history->handle(self::HISTORY_KIND, self::HISTORY_SOURCE);
	}

	public function release(): void {
		$this->load->model('extension/ocn_feedback/kit/version');
		$this->model_extension_ocn_feedback_kit_version->endpoint(self::ROUTE);
	}

	private function canReview(): bool {
		$token = $this->request->get['user_token'] ?? null;
		$expected = $this->session->data['user_token'] ?? '';

		if (!is_string($token) || !$expected || !hash_equals($expected, $token)) {
			return false;
		}

		foreach ([self::ROUTE, 'catalog/review'] as $route) {
			if (!$this->user->hasPermission('access', $route) || !$this->user->hasPermission('modify', $route)) {
				return false;
			}
		}

		return true;
	}

	public function moderateReview(): void {
		if (!$this->canModify()) {
			return;
		}

		$post = $this->request->post;
		$id = filter_var($post['change_id'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
		$action = $post['action'] ?? '';

		if (!$this->canReview()) {
			$json = ['error' => $this->language->get('error_permission')];
		} elseif (!$id || !in_array($action, ['approve', 'reject'], true)) {
			$json = ['error' => $this->language->get('error_review_change')];
		} else {
			$changes = new ReviewChanges($this->db);

			if ($changes->moderate($id, $action === 'approve')) {
				$this->cache->delete('product');
				$json = ['success' => $this->language->get('text_review_' . $action)];
			} else {
				$json = ['error' => $this->language->get('error_review_change')];
			}
		}

		$this->response->setOutput(json_encode($json));
	}

	public function reviewFile(): void {
		$id = filter_var($this->request->get['change_id'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
		$file_id = $this->request->get['file_id'] ?? '';

		if ($this->canReview() && in_array($this->request->server['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true)
				&& $id && is_string($file_id) && preg_match('/^[a-f0-9]{32}$/D', $file_id)) {
			$item = (new ReviewChanges($this->db))->pendingFile($id, $file_id);

			if ($item) {
				ReviewMedia::serve($item);

				return;
			}
		}

		$this->response->addHeader('HTTP/1.1 404 Not Found');
		$this->response->addHeader('Cache-Control: private, no-store');
		$this->response->setOutput('Not found');
	}

	public function save(): void {
		if (!$this->canModify()) {
			return;
		}

		$setting = ['module_feedback_status' => (int)!empty($this->request->post['module_feedback_status'])];

		$this->load->model('setting/setting');
		$this->load->model('extension/ocn_feedback/kit/settings_history');

		$history = $this->model_extension_ocn_feedback_kit_settings_history;
		$before = $history->read(self::HISTORY_KIND, 0, self::HISTORY_SOURCE);
		$this->model_setting_setting->editSetting('module_feedback', $setting);
		$this->model_setting_setting->editSetting('ocn_feedback', [self::PURGE => (int)!empty($this->request->post['module_feedback_purge'])]);
		$history->record(self::HISTORY_KIND, 0, $before, self::HISTORY_SOURCE);

		$json = ['success' => $this->language->get('text_success')];

		if (!empty($this->request->post['close'])) {
			$json['redirect'] = $this->url->link('marketplace/extension', 'user_token=' . $this->session->data['user_token'] . '&type=module', true);
		}

		$this->response->setOutput(json_encode($json));
	}

	public function moderate(): void {
		if (!$this->canModify()) {
			return;
		}

		$post = $this->request->post;
		$id = filter_var($post['question_id'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
		$status = $post['status'] ?? '';
		$answer = is_string($post['answer'] ?? null) ? trim(html_entity_decode($post['answer'], ENT_QUOTES, 'UTF-8')) : '';

		$this->load->model('extension/ocn_feedback/feedback');

		if (!in_array($status, ['1', '2'], true) || !$id || !oc_validate_length($answer, $status === '1' ? 1 : 0, 2000)) {
			$json = ['error' => $this->language->get('error_answer')];
		} elseif (!$this->model_extension_ocn_feedback_feedback->moderate($id, (int)$status, $answer)) {
			$json = ['error' => $this->language->get('error_save')];
		} else {
			$json = ['success' => $this->language->get('text_status_' . $status)];
		}

		$this->response->setOutput(json_encode($json));
	}

	private function canModify(): bool {
		$this->load->language(self::ROUTE);
		$this->response->addHeader('Content-Type: application/json');

		if (($this->request->server['REQUEST_METHOD'] ?? '') !== 'POST' || !$this->user->hasPermission('modify', self::ROUTE)) {
			$this->response->setOutput(json_encode(['error' => $this->language->get('error_permission')]));

			return false;
		}

		return true;
	}

	/**
	 * Tables, events, the move of the data of AI Simple and the shared steps of the kit. Idempotent: install() and every open
	 * of the editor run it, so files replaced in place finish their setup.
	 */
	private function setup(bool $install): void {
		$this->load->model('extension/ocn_feedback/kit/setup');

		if ($install) {
			$this->model_extension_ocn_feedback_kit_setup->install(self::SETUP);
		} else {
			$this->model_extension_ocn_feedback_kit_setup->ensure(self::SETUP);
		}

		$this->load->model('extension/ocn_feedback/feedback');
		$this->model_extension_ocn_feedback_feedback->install();
		(new ReviewChanges($this->db))->install();

		$this->load->model('setting/event');

		foreach (self::EVENTS as $code => [$trigger, $action, $sort_order]) {
			if (!$this->model_setting_event->getEventByCode($code)) {
				$this->model_setting_event->addEvent([
					'code'        => $code,
					'description' => 'OCN Feedback: ' . $action,
					'trigger'     => $trigger,
					'action'      => $action,
					'status'      => 1,
					'sort_order'  => $sort_order
				]);
			}
		}

		$this->load->model('extension/ocn_feedback/migrate');
		$this->model_extension_ocn_feedback_migrate->run();
	}
}
