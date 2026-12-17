<?php
/**
 * Shared schema and amount conversion. No Stripe credentials or SDK dependency here.
 */
final class VoiceHostStripe {
    public static function install($db) {
        $db->query("CREATE TABLE IF NOT EXISTS " . DB_PREFIX . "stripe_payment (
            order_id INT UNSIGNED NOT NULL,
            store_id INT UNSIGNED NOT NULL,
            livemode TINYINT(1) NOT NULL,
            amount BIGINT UNSIGNED NOT NULL,
            currency CHAR(3) NOT NULL,
            success_status_id INT UNSIGNED NOT NULL,
            request_key CHAR(64) NOT NULL,
            intent_id VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
            state VARCHAR(16) NOT NULL DEFAULT 'creating',
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY (order_id),
            UNIQUE KEY intent_id (intent_id),
            UNIQUE KEY request_key (request_key)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }

    public static function amount($order) {
        $currency = strtoupper((string)$order['currency_code']);
        if (!preg_match('/^[A-Z]{3}$/D', $currency)) {
            throw new RuntimeException('Invalid currency.');
        }
        $value = (float)$order['total'] * (float)$order['currency_value'];
        if (!is_finite($value) || $value <= 0) {
            throw new RuntimeException('Invalid order total.');
        }
        $zero = array('BIF','CLP','DJF','GNF','JPY','KMF','KRW','MGA','PYG','RWF','VND','VUV','XAF','XOF','XPF');
        $three = array('BHD','JOD','KWD','OMR','TND');
        if (in_array($currency, array('ISK','UGX'), true)) {
            // Stripe represents whole ISK and UGX as two-decimal amounts ending in 00.
            $amount = round($value, 0, PHP_ROUND_HALF_UP) * 100;
        } elseif (in_array($currency, $three, true)) {
            // Stripe requires the last digit of these three-decimal currencies to be zero.
            $amount = round($value * 100, 0, PHP_ROUND_HALF_UP) * 10;
        } else {
            $amount = round($value * (in_array($currency, $zero, true) ? 1 : 100), 0, PHP_ROUND_HALF_UP);
        }
        if ($amount < 1 || $amount > 999999999) {
            throw new RuntimeException('Order total outside supported range.');
        }
        return (int)$amount;
    }
}
