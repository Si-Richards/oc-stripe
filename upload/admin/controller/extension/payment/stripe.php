<?php
require_once DIR_SYSTEM . 'library/voicehost_stripe.php';
class ControllerExtensionPaymentStripe extends Controller {
	public function install() {
		VoiceHostStripe::install($this->db);
	}
	// Preserve the payment ledger on uninstall for financial reconciliation.
	public function uninstall() { }

	private $error = array();

	public function index() {

		$this->load->language('extension/payment/stripe');

		$this->document->setTitle($this->language->get('heading_title'));

		$this->load->model('setting/setting');

		if (($this->request->server['REQUEST_METHOD'] == 'POST') && $this->validate()) {
			VoiceHostStripe::install($this->db);
			$this->model_setting_setting->editSetting('payment_stripe', $this->request->post);

			$this->session->data['success'] = $this->language->get('text_success');

			$this->response->redirect($this->url->link('extension/payment/stripe', 'user_token=' . $this->session->data['user_token'] . '&type=payment', true));
		}

		$this->load->model('localisation/order_status');

		$data['order_statuses'] = $this->model_localisation_order_status->getOrderStatuses();

		$data['breadcrumbs'] = array();

		$data['breadcrumbs'][] = array(
			'text' => $this->language->get('text_home'),
			'href' => $this->url->link('common/dashboard', 'user_token=' . $this->session->data['user_token'], true)
		);

		$data['breadcrumbs'][] = array(
			'text' => $this->language->get('text_extension'),
			'href' => $this->url->link('marketplace/extension', 'user_token=' . $this->session->data['user_token'] . '&type=payment', true)
		);

		$data['breadcrumbs'][] = array(
			'text' => $this->language->get('heading_title'),
			'href' => $this->url->link('extension/payment/stripe', 'user_token=' . $this->session->data['user_token'], true)
		);

		$data['action'] = $this->url->link('extension/payment/stripe', 'user_token=' . $this->session->data['user_token'], true);

		$data['cancel'] = $this->url->link('extension/extension', 'user_token=' . $this->session->data['user_token'] . '&type=payment', true);

		if (isset($this->request->post['payment_stripe_environment'])) {
			$data['payment_stripe_environment'] = $this->request->post['payment_stripe_environment'];
		} elseif ($this->config->has('payment_stripe_environment')) {
			$data['payment_stripe_environment'] = $this->config->get('payment_stripe_environment');
		} else {
			$data['payment_stripe_environment'] = 'test';
		}
		if (isset($this->request->post['payment_stripe_test_public_key'])) {
			$data['payment_stripe_test_public_key'] = $this->request->post['payment_stripe_test_public_key'];
		} else if($this->config->has('payment_stripe_test_public_key')){
			$data['payment_stripe_test_public_key'] = $this->config->get('payment_stripe_test_public_key');
		} else {
			$data['payment_stripe_test_public_key'] = '';
		}

		if (isset($this->request->post['payment_stripe_test_secret_key'])) {
			$data['payment_stripe_test_secret_key'] = $this->request->post['payment_stripe_test_secret_key'];
		} else if($this->config->has('payment_stripe_test_secret_key')){
			$data['payment_stripe_test_secret_key'] = $this->config->get('payment_stripe_test_secret_key');
		} else {
			$data['payment_stripe_test_secret_key'] = '';
		}

		if (isset($this->request->post['payment_stripe_live_public_key'])) {
			$data['payment_stripe_live_public_key'] = $this->request->post['payment_stripe_live_public_key'];
		} else if($this->config->has('payment_stripe_live_public_key')){
			$data['payment_stripe_live_public_key'] = $this->config->get('payment_stripe_live_public_key');
		} else {
			$data['payment_stripe_live_public_key'] = '';
		}

		if (isset($this->request->post['payment_stripe_live_secret_key'])) {
			$data['payment_stripe_live_secret_key'] = $this->request->post['payment_stripe_live_secret_key'];
		} else if($this->config->has('payment_stripe_live_secret_key')){
			$data['payment_stripe_live_secret_key'] = $this->config->get('payment_stripe_live_secret_key');
		} else {
			$data['payment_stripe_live_secret_key'] = '';
		}

		if (isset($this->request->post['payment_stripe_order_success_status_id'])) {
			$data['payment_stripe_order_success_status_id'] = $this->request->post['payment_stripe_order_success_status_id'];
		} else if($this->config->has('payment_stripe_order_success_status_id')){
			$data['payment_stripe_order_success_status_id'] = $this->config->get('payment_stripe_order_success_status_id');
		} else {
			$data['payment_stripe_order_success_status_id'] = '';
		}

		if (isset($this->request->post['payment_stripe_order_failed_status_id'])) {
			$data['payment_stripe_order_failed_status_id'] = $this->request->post['payment_stripe_order_failed_status_id'];
		} else if($this->config->has('payment_stripe_order_failed_status_id')){
			$data['payment_stripe_order_failed_status_id'] = $this->config->get('payment_stripe_order_failed_status_id');
		} else {
			$data['payment_stripe_order_failed_status_id'] = '';
		}

		if (isset($this->request->post['payment_stripe_status'])) {
			$data['payment_stripe_status'] = $this->request->post['payment_stripe_status'];
		} else if($this->config->has('payment_stripe_status')){
			$data['payment_stripe_status'] = (int)$this->config->get('payment_stripe_status');
		} else {
			$data['payment_stripe_status'] = 0;
		}

		if (isset($this->request->post['payment_stripe_sort_order'])) {
			$data['payment_stripe_sort_order'] = $this->request->post['payment_stripe_sort_order'];
		} else if($this->config->has('payment_stripe_sort_order')){
			$data['payment_stripe_sort_order'] = (int)$this->config->get('payment_stripe_sort_order');
		} else {
			$data['payment_stripe_sort_order'] = 0;
		}

		if (isset($this->request->post['payment_stripe_debug'])) {
			$data['payment_stripe_debug'] = $this->request->post['payment_stripe_debug'];
		} else if($this->config->has('payment_stripe_debug')){
			$data['payment_stripe_debug'] = (int)$this->config->get('payment_stripe_debug');
		} else {
			$data['payment_stripe_debug'] = 0;
		}

		foreach (array('test', 'live') as $mode) {
			$key = 'payment_stripe_' . $mode . '_webhook_secret';
			$data[$key] = $this->request->post[$key] ?? $this->config->get($key) ?? '';
		}

		// populate errors
		if (isset($this->error['warning'])) {
			$data['error_warning'] = $this->error['warning'];
		} else {
			$data['error_warning'] = '';
		}

		if (isset($this->session->data['success'])) {
			$data['success'] = $this->session->data['success'];
			unset($this->session->data['success']);
		} else {
			$data['success'] = '';
		}

		if (isset($this->error['test_public_key'])) {
			$data['error_test_public_key'] = $this->error['test_public_key'];
		} else {
			$data['error_test_public_key'] = '';
		}

		if (isset($this->error['test_secret_key'])) {
			$data['error_test_secret_key'] = $this->error['test_secret_key'];
		} else {
			$data['error_test_secret_key'] = '';
		}

		if (isset($this->error['live_public_key'])) {
			$data['error_live_public_key'] = $this->error['live_public_key'];
		} else {
			$data['error_live_public_key'] = '';
		}

		if (isset($this->error['live_secret_key'])) {
			$data['error_live_secret_key'] = $this->error['live_secret_key'];
		} else {
			$data['error_live_secret_key'] = '';
		}

		$data['user_token'] = $this->session->data['user_token'];

		$data['header'] = $this->load->controller('common/header');
		$data['column_left'] = $this->load->controller('common/column_left');
		$data['footer'] = $this->load->controller('common/footer');

		$this->response->setOutput($this->load->view('extension/payment/stripe', $data));
	}

	protected function validate() {
		if (!$this->user->hasPermission('modify', 'extension/payment/stripe')) {
			$this->error['warning'] = $this->language->get('error_permission');
		}

		if(isset($this->request->post['payment_stripe_environment'])){

			if($this->request->post['payment_stripe_environment'] == 'test'){

				if(!isset($this->request->post['payment_stripe_test_public_key']) || trim($this->request->post['payment_stripe_test_public_key']) == ''){
					$this->error['test_public_key'] = $this->language->get('error_test_public_key');
				}
				if(!isset($this->request->post['payment_stripe_test_secret_key']) || trim($this->request->post['payment_stripe_test_secret_key']) == ''){
					$this->error['test_secret_key'] = $this->language->get('error_test_secret_key');
				}
			
			} else {

				if(!isset($this->request->post['payment_stripe_live_public_key']) || trim($this->request->post['payment_stripe_live_public_key']) == ''){
					$this->error['live_public_key'] = $this->language->get('error_live_public_key');
				}
				if(!isset($this->request->post['payment_stripe_live_secret_key']) || trim($this->request->post['payment_stripe_live_secret_key']) == ''){
					$this->error['live_secret_key'] = $this->language->get('error_live_secret_key');
				}
			}
		} else {
			$this->error['environment'] = $this->language->get('error_environment');
		}

		if (!in_array($this->request->post['payment_stripe_environment'] ?? '', array('test','live'), true)) {
			$this->error['warning'] = 'Choose a valid Stripe environment.';
		}
		$mode = $this->request->post['payment_stripe_environment'] ?? 'test';
		if (!empty($this->request->post['payment_stripe_status']) && in_array($mode, array('test','live'), true)) {
			$prefix = 'payment_stripe_' . $mode . '_';
			if (!preg_match('/^pk_' . $mode . '_/', trim($this->request->post[$prefix . 'public_key'] ?? '')) ||
				!preg_match('/^(sk|rk)_' . $mode . '_/', trim($this->request->post[$prefix . 'secret_key'] ?? '')) ||
				!preg_match('/^whsec_/', trim($this->request->post[$prefix . 'webhook_secret'] ?? '')) ||
				!(int)($this->request->post['payment_stripe_order_success_status_id'] ?? 0)) {
				$this->error['warning'] = 'To enable Stripe, provide matching environment keys, a webhook signing secret and a successful order status.';
			}
		}
		return !$this->error;
	}
}
