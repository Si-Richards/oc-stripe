<?php
require_once __DIR__ . '/../upload/system/library/voicehost_stripe.php';
$cases = [
    ['GBP', 54, 1, 5400],
    ['GBP', 19.99, 1, 1999],
    ['EUR', 10, 1.2, 1200],
    ['JPY', 500, 1, 500],
    ['ISK', 5, 1, 500],
    ['UGX', 5, 1, 500],
    ['KWD', 5.12, 1, 5120],
    ['GBP', 0.105, 1, 11]
];
foreach ($cases as [$currency, $total, $rate, $expected]) {
    $actual = VoiceHostStripe::amount(['currency_code' => $currency, 'total' => $total, 'currency_value' => $rate]);
    if ($actual !== $expected) {
        throw new RuntimeException("$currency expected $expected, got $actual");
    }
}
try {
    VoiceHostStripe::amount(['currency_code' => 'GBP', 'total' => 0, 'currency_value' => 1]);
    throw new LogicException('Zero amount was accepted');
} catch (RuntimeException $e) {
    // Expected rejection.
}
echo "Amount tests passed\n";
