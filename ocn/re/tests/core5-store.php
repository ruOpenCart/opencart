<?php
namespace Opencart\Catalog\Controller\Qa;
// Copied by core5.php into a disposable stand. Never copy to a real shop.
class Test extends \Opencart\System\Engine\Controller {
	private function log(array $row): void {
		file_put_contents('/tmp/qa.jsonl', json_encode($row, JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND);
	}
	public function before(string &$route, array &$data, string &$code): void {
		$rows = [];
		foreach ($data['products'] ?? [] as $p) {
			$rows[] = ['name' => $p['name'] ?? '', 'quantity' => $p['quantity'] ?? '', 'price' => $p['price'] ?? '', 'total' => $p['total'] ?? '', 'subscription' => $p['subscription'] ?? ''];
		}
		$this->log(['at' => 'data', 'view' => $route, 'products' => $rows, 'totals' => $data['totals'] ?? []]);
		if (str_contains($route, 'mail/order_') && empty($this->request->get['original'])) {
			$code = 'QA{% for p in products %}[{{ p.subscription }}]{% endfor %}';
		}
	}
	public function after(string &$route, array &$data, string &$output): void {
		$this->log(['at' => 'html', 'view' => $route, 'html' => $output]);
	}
	public function payment(): void {
		$this->session->data['payment_method'] = ['name' => 'QA', 'code' => 'cod.cod'];
	}
	public function cron(): void {
		$out = [];
		try {
			$this->load->controller('cron/subscription', 0, 'subscription', '', '', '');
		} catch (\Throwable $e) {
			$out['error'] = get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine();
		}
		$this->response->setOutput(json_encode($out));
	}
	public function ip(): void {
		$this->response->setOutput(oc_get_ip());
	}
	public function order(): void {
		$in = json_decode(file_get_contents('php://input'), true);
		$out = ['session_language' => $this->config->get('config_language')];
		try {
			$this->load->model('checkout/order');
			$order_id = $in['order_id'] ?? 0;
			if (!empty($in['products'])) {
				$this->load->model('localisation/language');
				$language = $this->model_localisation_language->getLanguageByCode($in['language']);
				$products = [];
				foreach ($in['products'] as $p) {
					$info = $this->db->query("SELECT p.*, pd.name FROM " . DB_PREFIX . "product p JOIN " . DB_PREFIX . "product_description pd USING(product_id) WHERE p.product_id=" . (int)$p['product_id'])->row;
					$plan = $p['plan'] ? $this->db->query("SELECT sp.*, ps.trial_price, ps.price FROM " . DB_PREFIX . "subscription_plan sp JOIN " . DB_PREFIX . "product_subscription ps USING(subscription_plan_id) WHERE sp.subscription_plan_id=" . (int)$p['plan'] . " AND ps.product_id=" . (int)$p['product_id'] . " LIMIT 1")->row : [];
					$products[] = ['quantity' => 1, 'option' => [], 'download' => [], 'reward' => 0, 'price' => $plan ? $plan['price'] : 100, 'total' => $plan ? $plan['price'] : 100, 'tax' => 0,
						'subscription' => $plan ? ['quantity' => 1, 'trial_tax' => 0, 'tax' => 0, 'product_id' => $p['product_id']] + $plan : []] + $info;
				}
				$data = ['products' => $products, 'totals' => [['extension' => 'opencart', 'code' => 'total', 'title' => 'Total', 'value' => 100, 'sort_order' => 9]],
					'invoice_prefix' => 'QA', 'subscription_id' => 0, 'store_id' => 0, 'store_name' => 'QA', 'store_url' => 'http://localhost/', 'customer_id' => $in['customer_id'], 'customer_group_id' => 1,
					'firstname' => 'QA', 'lastname' => 'Buyer', 'email' => 'qa@example.test', 'telephone' => '1234567', 'custom_field' => [], 'comment' => '', 'total' => 100, 'affiliate_id' => 0, 'commission' => 0, 'marketing_id' => 0, 'tracking' => '',
					'language_id' => $language['language_id'], 'language_code' => $in['language'], 'currency_id' => $this->currency->getId($in['currency']), 'currency_code' => $in['currency'], 'currency_value' => $this->currency->getValue($in['currency']),
					'ip' => '', 'forwarded_ip' => '', 'user_agent' => '', 'accept_language' => ''];
				foreach (['payment', 'shipping'] as $t) {
					foreach (['address_id', 'country_id', 'zone_id'] as $k) $data[$t . '_' . $k] = 0;
					foreach (['firstname', 'lastname', 'company', 'address_1', 'address_2', 'city', 'postcode', 'country', 'zone', 'address_format'] as $k) $data[$t . '_' . $k] = '';
					$data[$t . '_custom_field'] = [];
					$data[$t . '_method'] = ['name' => 'QA', 'code' => 'cod.cod'];
				}
				$order_id = $this->model_checkout_order->addOrder($data);
			}
			$out['order_id'] = $order_id;
			if (!empty($in['preload'])) $this->load->language('checkout/cart');
			foreach ($in['statuses'] ?? [] as $status) {
				$this->model_checkout_order->addHistory($order_id, $status, '', !empty($in['notify']));
			}
		} catch (\Throwable $e) {
			$out['error'] = get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine();
		}
		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($out, JSON_UNESCAPED_UNICODE));
	}
}
