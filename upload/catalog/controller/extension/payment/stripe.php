<?php
require_once DIR_SYSTEM . 'library/voicehost_stripe.php';

class ControllerExtensionPaymentStripe extends Controller {
    public function index() {
        $this->load->language('extension/payment/stripe');
        $data['test_mode'] = !$this->liveMode();
        $data['payment_stripe_public_key'] = (string)$this->config->get('payment_stripe_' . ($this->liveMode() ? 'live' : 'test') . '_public_key');
        if (empty($this->session->data['voicehost_stripe_csrf'])) {
            $this->session->data['voicehost_stripe_csrf'] = bin2hex(random_bytes(32));
        }
        $data['csrf'] = $this->session->data['voicehost_stripe_csrf'];
        $data['order_id'] = (int)($this->session->data['order_id'] ?? 0);
        $data['prepare_url'] = $this->url->link('extension/payment/stripe/prepare', '', true);
        $data['status_url'] = $this->url->link('extension/payment/stripe/status', '', true);
        $data['return_url'] = $this->url->link('extension/payment/stripe/complete', 'order_id=' . $data['order_id'], true);
        $data['css_url'] = rtrim(HTTPS_SERVER, '/') . '/catalog/view/theme/default/stylesheet/stripe.css';
        return $this->load->view('extension/payment/stripe', $data);
    }

    private function liveMode() {
        return $this->config->get('payment_stripe_environment') === 'live';
    }

    private function sdk() {
        $autoload = DIR_SYSTEM . 'library/voicehost_stripe_sdk/vendor/autoload.php';
        if (!is_file($autoload)) {
            throw new RuntimeException('Stripe SDK missing. Install the built OCMOD package.');
        }
        require_once $autoload;
        if (!class_exists('\Stripe\StripeClient') || \Stripe\Stripe::VERSION !== '22.1.0') {
            throw new RuntimeException('Stripe SDK version conflict.');
        }
    }

    private function client($live) {
        $this->sdk();
        $key = (string)$this->config->get('payment_stripe_' . ($live ? 'live' : 'test') . '_secret_key');
        if (!preg_match('/^(sk|rk)_' . ($live ? 'live' : 'test') . '_/', $key)) {
            throw new RuntimeException('Stripe credentials not configured.');
        }
        \Stripe\Stripe::setAppInfo('VoiceHost OpenCart Stripe', '2.0.0');
        \Stripe\Stripe::setMaxNetworkRetries(2);
        return new \Stripe\StripeClient($key);
    }

    private function models() {
        $this->load->model('extension/payment/stripe');
        $this->load->model('checkout/order');
    }

    private function sessionOrder() {
        if (empty($this->session->data['order_id']) || empty($this->session->data['payment_method']['code']) ||
            $this->session->data['payment_method']['code'] !== 'stripe') {
            throw new RuntimeException('No active Stripe checkout.');
        }
        $order = $this->model_checkout_order->getOrder((int)$this->session->data['order_id']);
        if (!$order || $order['payment_code'] !== 'stripe' ||
            (int)$order['store_id'] !== (int)$this->config->get('config_store_id') ||
            (int)$order['customer_id'] !== (int)$this->customer->getId()) {
            throw new RuntimeException('Order does not belong to this checkout.');
        }
        return $order;
    }

    private function authorizePost() {
        if (($this->request->server['REQUEST_METHOD'] ?? '') !== 'POST' ||
            empty($this->session->data['voicehost_stripe_csrf']) ||
            empty($this->session->data['order_id']) ||
            (string)$this->session->data['order_id'] !== (string)($this->request->server['HTTP_X_STRIPE_ORDER'] ?? '') ||
            !hash_equals($this->session->data['voicehost_stripe_csrf'], (string)($this->request->server['HTTP_X_STRIPE_CHECKOUT'] ?? ''))) {
            throw new RuntimeException('Invalid checkout request.');
        }
    }

    private function json($data, $code = 200) {
        $this->response->addHeader('Content-Type: application/json; charset=utf-8');
        $this->response->addHeader('Cache-Control: no-store');
        if ($code !== 200) {
            $this->response->addHeader('HTTP/1.1 ' . $code . ' ' . ($code === 400 ? 'Bad Request' : 'Service Unavailable'));
        }
        $this->response->setOutput(json_encode($data));
    }

    private function logFailure($operation, $e, $order_id = 0) {
        // Never log payloads, credentials, client secrets, or exception messages.
        $stripeCode = '';
        if ($e instanceof \Stripe\Exception\ApiErrorException) {
            $code = (string)$e->getStripeCode();
            if (preg_match('/^[a-z0-9_]{1,80}$/D', $code)) {
                $stripeCode = '; stripe_code=' . $code;
            }
        }
        $this->log->write('VoiceHost Stripe ' . $operation . ' failed; order=' . (int)$order_id .
            '; type=' . get_class($e) . '; source=' . basename($e->getFile()) . ':' . $e->getLine() . $stripeCode);
    }

    private function verifyBinding($intent, $row, $order) {
        if (!$order || $order['payment_code'] !== 'stripe' ||
            (int)$order['order_id'] !== (int)$row['order_id'] ||
            (int)$order['store_id'] !== (int)$row['store_id'] ||
            (int)$row['store_id'] !== (int)$this->config->get('config_store_id') ||
            (int)$row['amount'] !== VoiceHostStripe::amount($order) ||
            strtolower($order['currency_code']) !== $row['currency'] ||
            $intent->id !== $row['intent_id'] ||
            (string)($intent->metadata->vh_order_id ?? '') !== (string)$row['order_id'] ||
            (string)($intent->metadata->vh_request_key ?? '') !== $row['request_key'] ||
            (bool)$intent->livemode !== (bool)$row['livemode'] ||
            (int)$intent->amount !== (int)$row['amount'] ||
            strtolower($intent->currency) !== $row['currency']) {
            throw new RuntimeException('Payment/order mismatch.');
        }
    }

    // Caller holds the per-order database lock. All success paths use this method.
    private function reconcile($intent, $row, $order) {
        $this->verifyBinding($intent, $row, $order);
        if ($intent->status !== 'succeeded') {
            return false;
        }
        if ((int)$intent->amount_received !== (int)$row['amount']) {
            throw new RuntimeException('Incorrect amount received.');
        }
        if ($row['state'] === 'paid') {
            return true;
        }
        $comment = 'Stripe verified PaymentIntent: ' . $intent->id;
        if ($this->model_extension_payment_stripe->hasHistory($row['order_id'], $comment)) {
            $this->model_extension_payment_stripe->setState($row['order_id'], 'paid');
            return true;
        }
        // Do not replay OpenCart stock/email/order-history side effects after a
        // crash or overwrite an order already modified by another payment/admin.
        if ($row['state'] !== 'pending' || (int)$order['order_status_id'] !== 0 ||
            (int)$row['success_status_id'] <= 0) {
            $this->model_extension_payment_stripe->setState($row['order_id'], 'review');
            throw new RuntimeException('Captured payment requires manual reconciliation.');
        }
        $this->model_extension_payment_stripe->setState($row['order_id'], 'applying');
        $this->model_checkout_order->addOrderHistory((int)$row['order_id'], (int)$row['success_status_id'], $comment, true);
        if (!$this->model_extension_payment_stripe->hasHistory($row['order_id'], $comment)) {
            throw new RuntimeException('Order history not recorded; manual reconciliation required.');
        }
        $this->model_extension_payment_stripe->setState($row['order_id'], 'paid');
        return true;
    }

    private function successUrl() {
        return str_replace('&amp;', '&', $this->url->link('checkout/success', '', true));
    }

    public function prepare() {
        $lock = null;
        $order_id = 0;
        try {
            $this->authorizePost();
            if (!$this->config->get('payment_stripe_status')) {
                throw new RuntimeException('Stripe disabled.');
            }
            $this->models();
            $order = $this->sessionOrder();
            $order_id = (int)$order['order_id'];
            $lock = $this->model_extension_payment_stripe->lock($order_id);
            $order = $this->sessionOrder();
            $live = $this->liveMode();
            if (strpos((string)$this->config->get('payment_stripe_' . ($live ? 'live' : 'test') . '_webhook_secret'), 'whsec_') !== 0) {
                throw new RuntimeException('Webhook signing secret not configured.');
            }
            $amount = VoiceHostStripe::amount($order);
            $row = $this->model_extension_payment_stripe->getPayment($order_id);
            if (!$row) {
                if ((int)$order['order_status_id'] !== 0 || !(int)$this->config->get('payment_stripe_order_success_status_id')) {
                    throw new RuntimeException('Order not payable.');
                }
                $row = $this->model_extension_payment_stripe->reserve($order, $live, $amount, $this->config->get('payment_stripe_order_success_status_id'));
            }
            if ((bool)$row['livemode'] !== $live || (int)$row['amount'] !== $amount ||
                $row['currency'] !== strtolower($order['currency_code']) ||
                (int)$row['store_id'] !== (int)$order['store_id']) {
                throw new RuntimeException('Checkout changed; payment needs review.');
            }
            $client = $this->client($live);
            if (empty($row['intent_id'])) {
                // Stripe may prune idempotency keys after 24h. Never automatically
                // create a second intent after an unresolved creation attempt.
                if (time() - strtotime($row['created_at'] . ' UTC') >= 23 * 3600 ||
                    $row['state'] !== 'creating' || (int)$order['order_status_id'] !== 0) {
                    throw new RuntimeException('Unresolved payment creation.');
                }
                $intent = $client->paymentIntents->create(array(
                    'amount' => (int)$row['amount'],
                    'currency' => $row['currency'],
                    // Endive (2026-09-30+) rejects writable payment_method_types.
                    'allowed_payment_method_types' => array('card'),
                    'capture_method' => 'automatic',
                    'description' => 'OpenCart order #' . $order_id,
                    'metadata' => array('vh_order_id' => (string)$order_id, 'vh_request_key' => $row['request_key'])
                ), array('idempotency_key' => 'vh-oc-' . $row['request_key']));
                $row = $this->model_extension_payment_stripe->bindIntent($order_id, $intent->id);
            } else {
                $intent = $client->paymentIntents->retrieve($row['intent_id']);
            }
            if ($this->reconcile($intent, $row, $order)) {
                $this->json(array('success' => $this->successUrl()));
            } elseif ($intent->status === 'processing') {
                $this->json(array('pending' => true));
            } elseif ($row['state'] === 'pending' && (int)$order['order_status_id'] === 0 &&
                in_array($intent->status, array('requires_payment_method','requires_confirmation','requires_action'), true)) {
                $this->json(array('client_secret' => $intent->client_secret));
            } else {
                throw new RuntimeException('Payment cannot be resumed.');
            }
        } catch (\Throwable $e) {
            $this->logFailure('prepare', $e, $order_id);
            $this->json(array('error' => 'Unable to initialise payment. If you have already paid, do not place another order; contact us.'), 503);
        } finally {
            if ($lock !== null) {
                $this->model_extension_payment_stripe->unlock($lock);
            }
        }
    }

    private function checkSessionPayment() {
        $this->models();
        $order = $this->sessionOrder();
        $lock = $this->model_extension_payment_stripe->lock($order['order_id']);
        try {
            $order = $this->sessionOrder();
            $row = $this->model_extension_payment_stripe->getPayment($order['order_id']);
            if (!$row || !$row['intent_id']) {
                throw new RuntimeException('Payment not found.');
            }
            $intent = $this->client((bool)$row['livemode'])->paymentIntents->retrieve($row['intent_id']);
            return $this->reconcile($intent, $row, $order) ? 'paid' : $intent->status;
        } finally {
            $this->model_extension_payment_stripe->unlock($lock);
        }
    }

    public function status() {
        try {
            $this->authorizePost();
            $status = $this->checkSessionPayment();
            if ($status === 'paid') {
                $this->json(array('success' => $this->successUrl()));
            } elseif ($status === 'requires_payment_method') {
                $this->json(array('error' => 'Payment was not completed. You may retry on this checkout.', 'retry' => true));
            } else {
                $this->json(array('pending' => true));
            }
        } catch (\Throwable $e) {
            $this->logFailure('status', $e);
            $this->json(array('error' => 'Payment status could not be verified. Do not pay again until confirmed.'), 503);
        }
    }

    // Stripe.js return URL: never trust query-string intent IDs or redirect_status.
    public function complete() {
        try {
            if (!empty($this->session->data['order_id']) &&
                (string)$this->session->data['order_id'] === (string)($this->request->get['order_id'] ?? '') &&
                $this->checkSessionPayment() === 'paid') {
                $this->response->redirect($this->successUrl());
                return;
            }
        } catch (\Throwable $e) {
            $this->logFailure('complete', $e);
        }
        $this->response->addHeader('Cache-Control: no-store');
        $this->response->addHeader('Referrer-Policy: no-referrer');
        $this->response->addHeader('Content-Type: text/plain; charset=utf-8');
        $this->response->setOutput('Payment has not yet been verified. Please contact us before placing another order. If payment succeeded, our Stripe webhook will reconcile it.');
    }

    public function webhook() {
        if (($this->request->server['REQUEST_METHOD'] ?? '') !== 'POST') {
            $this->json(array('error' => 'POST required'), 400);
            return;
        }
        $lock = null;
        try {
            $this->sdk();
            $payload = file_get_contents('php://input');
            $signature = (string)($this->request->server['HTTP_STRIPE_SIGNATURE'] ?? '');
            $event = null;
            foreach (array(false, true) as $live) {
                $secret = (string)$this->config->get('payment_stripe_' . ($live ? 'live' : 'test') . '_webhook_secret');
                if (strpos($secret, 'whsec_') !== 0) {
                    continue;
                }
                try {
                    $candidate = \Stripe\Webhook::constructEvent($payload, $signature, $secret, 300);
                    if ((bool)$candidate->livemode === $live) {
                        $event = $candidate;
                        break;
                    }
                } catch (\UnexpectedValueException | \Stripe\Exception\SignatureVerificationException $e) {
                    // Try the other configured environment.
                }
            }
            if (!$event) {
                $this->json(array('error' => 'Invalid signature'), 400);
                return;
            }
            if ($event->type !== 'payment_intent.succeeded') {
                $this->json(array('received' => true));
                return;
            }
            $object = $event->data->object;
            $this->models();
            $row = $this->model_extension_payment_stripe->getByIntent($object->id);
            if (!$row) {
                // Other applications may share this Stripe account. Retry only
                // if the event identifies a reserved payment from this module.
                $candidate_id = (int)($object->metadata->vh_order_id ?? 0);
                $candidate = $candidate_id ? $this->model_extension_payment_stripe->getPayment($candidate_id) : array();
                if ($candidate && $candidate['request_key'] === (string)($object->metadata->vh_request_key ?? '')) {
                    throw new RuntimeException('Payment binding not yet available.');
                }
                $this->json(array('received' => true));
                return;
            }
            if ((bool)$row['livemode'] !== (bool)$event->livemode ||
                (int)$row['store_id'] !== (int)$this->config->get('config_store_id')) {
                throw new RuntimeException('Webhook environment mismatch.');
            }
            $lock = $this->model_extension_payment_stripe->lock($row['order_id']);
            $row = $this->model_extension_payment_stripe->getPayment($row['order_id']);
            $order = $this->model_checkout_order->getOrder($row['order_id']);
            $intent = $this->client((bool)$row['livemode'])->paymentIntents->retrieve($row['intent_id']);
            if (!$this->reconcile($intent, $row, $order)) {
                throw new RuntimeException('Payment not yet succeeded.');
            }
            $this->json(array('received' => true));
        } catch (\Throwable $e) {
            $this->logFailure('webhook', $e);
            $this->json(array('error' => 'Reconciliation unavailable'), 503);
        } finally {
            if ($lock !== null) {
                $this->model_extension_payment_stripe->unlock($lock);
            }
        }
    }
}
