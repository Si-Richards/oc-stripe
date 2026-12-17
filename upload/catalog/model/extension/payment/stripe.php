<?php
class ModelExtensionPaymentStripe extends Model {
    public function getMethod($address, $total) {
        $this->load->language('extension/payment/stripe');
        if (!$this->config->get('payment_stripe_status') || (float)$total <= 0) {
            return array();
        }
        return array(
            'code' => 'stripe',
            'title' => $this->language->get('text_title'),
            'terms' => '',
            'sort_order' => (int)$this->config->get('payment_stripe_sort_order')
        );
    }

    public function lock($order_id) {
        $name = 'vhstripe:' . substr(hash('sha256', DB_DATABASE . ':' . DB_PREFIX . ':' . (int)$order_id), 0, 48);
        $result = $this->db->query("SELECT GET_LOCK('" . $name . "', 5) AS acquired");
        if ((int)$result->row['acquired'] !== 1) {
            throw new RuntimeException('Payment is busy. Try again shortly.');
        }
        return $name;
    }

    public function unlock($name) {
        $this->db->query("SELECT RELEASE_LOCK('" . $this->db->escape($name) . "')");
    }

    public function getPayment($order_id) {
        return $this->db->query("SELECT * FROM " . DB_PREFIX . "stripe_payment WHERE order_id=" . (int)$order_id)->row;
    }

    public function getByIntent($intent_id) {
        return $this->db->query("SELECT * FROM " . DB_PREFIX . "stripe_payment WHERE intent_id='" . $this->db->escape($intent_id) . "'")->row;
    }

    public function reserve($order, $mode, $amount, $status) {
        $this->db->query("INSERT INTO " . DB_PREFIX . "stripe_payment SET order_id=" . (int)$order['order_id'] .
            ", store_id=" . (int)$order['store_id'] . ", livemode=" . (int)$mode .
            ", amount=" . (int)$amount . ", currency='" . $this->db->escape(strtolower($order['currency_code'])) .
            "', success_status_id=" . (int)$status . ", request_key='" . bin2hex(random_bytes(32)) .
            "', created_at=UTC_TIMESTAMP(), updated_at=UTC_TIMESTAMP()");
        return $this->getPayment($order['order_id']);
    }

    public function bindIntent($order_id, $id) {
        $this->db->query("UPDATE " . DB_PREFIX . "stripe_payment SET intent_id='" . $this->db->escape($id) .
            "', state='pending', updated_at=UTC_TIMESTAMP() WHERE order_id=" . (int)$order_id . " AND intent_id IS NULL");
        $row = $this->getPayment($order_id);
        if (!$row || $row['intent_id'] !== $id) {
            throw new RuntimeException('Payment binding failed.');
        }
        return $row;
    }

    public function setState($order_id, $state) {
        if (!in_array($state, array('pending','applying','paid','review'), true)) {
            throw new InvalidArgumentException('Invalid payment state.');
        }
        $this->db->query("UPDATE " . DB_PREFIX . "stripe_payment SET state='" . $state .
            "', updated_at=UTC_TIMESTAMP() WHERE order_id=" . (int)$order_id);
    }

    public function hasHistory($order_id, $comment) {
        return (bool)$this->db->query("SELECT order_history_id FROM " . DB_PREFIX . "order_history WHERE order_id=" .
            (int)$order_id . " AND comment='" . $this->db->escape($comment) . "' LIMIT 1")->num_rows;
    }
}
