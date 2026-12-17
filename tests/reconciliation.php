<?php
// Isolated payment validation and replay tests: no API keys or real database.
define('DIR_SYSTEM', __DIR__ . '/../upload/system/');
class Controller {
    public $config;
    public $model_extension_payment_stripe;
    public $model_checkout_order;
}
require_once __DIR__ . '/../upload/catalog/controller/extension/payment/stripe.php';
class FakeConfig {
    public function get($name) { return 0; }
}
class FakeLedger {
    public $state = 'pending';
    public $history = false;
    public function hasHistory($id, $comment) { return $this->history; }
    public function setState($id, $state) { $this->state = $state; }
}
class FakeOrder {
    public $calls = 0;
    private $ledger;
    public function __construct($ledger) { $this->ledger = $ledger; }
    public function addOrderHistory($id, $status, $comment, $notify) {
        $this->calls++;
        $this->ledger->history = true;
    }
}
function check($condition, $message) {
    if (!$condition) throw new LogicException($message);
}
function rejects($callback, $message) {
    try { $callback(); } catch (RuntimeException $e) { return; }
    throw new LogicException($message);
}
$c = new ControllerExtensionPaymentStripe();
$c->config = new FakeConfig();
$c->model_extension_payment_stripe = new FakeLedger();
$c->model_checkout_order = new FakeOrder($c->model_extension_payment_stripe);
$order = ['order_id'=>42, 'store_id'=>0, 'payment_code'=>'stripe', 'total'=>54, 'currency_code'=>'GBP', 'currency_value'=>1, 'order_status_id'=>0];
$row = ['order_id'=>42,'store_id'=>0,'livemode'=>0,'amount'=>5400,'currency'=>'gbp','success_status_id'=>2,'request_key'=>'random','intent_id'=>'pi_test','state'=>'pending'];
$intent = (object)['id'=>'pi_test','metadata'=>(object)['vh_order_id'=>'42','vh_request_key'=>'random'],'amount'=>5400,'amount_received'=>5400,'currency'=>'gbp','livemode'=>false,'status'=>'succeeded'];
$r = new ReflectionMethod($c, 'reconcile');
$call = fn($i,$p,$o) => $r->invoke($c,$i,$p,$o);
foreach (['id'=>'pi_other','amount'=>100,'amount_received'=>100,'currency'=>'usd','livemode'=>true] as $field=>$value) {
    $bad = clone $intent;
    $bad->$field = $value;
    rejects(fn()=> $call($bad,$row,$order), "Accepted mismatched $field");
}
$badOrder = $order;
$badOrder['total'] = 55;
rejects(fn()=> $call($intent,$row,$badOrder), 'Accepted changed order');
$badOrder = $order;
$badOrder['order_id'] = 43;
rejects(fn()=> $call($intent,$row,$badOrder), 'Accepted different order');
$bad = clone $intent;
$bad->metadata = (object)['vh_order_id'=>'42','vh_request_key'=>'other'];
rejects(fn()=> $call($bad,$row,$order), 'Accepted unrelated metadata');
$pending = clone $intent;
$pending->status = 'processing';
check($call($pending,$row,$order) === false, 'Processing payment fulfilled');
check($c->model_checkout_order->calls === 0, 'Invalid payment changed order');
$existing = $order;
$existing['order_status_id'] = 2;
rejects(fn()=> $call($intent,$row,$existing), 'Overwrote existing order');
check($c->model_extension_payment_stripe->state === 'review', 'Existing order not marked for review');
$crashed = $row;
$crashed['state'] = 'applying';
rejects(fn()=> $call($intent,$crashed,$order), 'Replayed ambiguous side effects');
check($c->model_checkout_order->calls === 0, 'Ambiguous payment replayed');
check($call($intent,$row,$order) === true, 'Valid payment not reconciled');
check($c->model_checkout_order->calls === 1, 'Valid payment not recorded once');
check($c->model_extension_payment_stripe->state === 'paid', 'Ledger not paid');
check($call($intent,$row,$order) === true, 'Duplicate event not acknowledged');
check($c->model_checkout_order->calls === 1, 'Duplicate order history');
$paid = $row;
$paid['state'] = 'paid';
check($call($intent,$paid,$order) === true, 'Paid replay not acknowledged');
check($c->model_checkout_order->calls === 1, 'Paid replay mutated order');
echo "Reconciliation tests passed\n";
