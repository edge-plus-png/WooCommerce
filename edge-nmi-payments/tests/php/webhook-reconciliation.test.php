<?php

define('ABSPATH', __DIR__);

$GLOBALS['edge_test_options'] = [];
$GLOBALS['edge_test_orders'] = [];

function get_option($key, $default = false) {
  return $GLOBALS['edge_test_options'][$key] ?? $default;
}

function add_option($key, $value, $deprecated = '', $autoload = 'yes') {
  if (array_key_exists($key, $GLOBALS['edge_test_options'])) {
    return false;
  }
  $GLOBALS['edge_test_options'][$key] = $value;
  return true;
}

function delete_option($key) {
  unset($GLOBALS['edge_test_options'][$key]);
  return true;
}

// Small SQL adapter for the isolated responsibility tests. Actual lock races
// are separately exercised against MariaDB by the native integration fixtures.
function maybe_serialize($value) { return is_array($value) ? serialize($value) : $value; }
function maybe_unserialize($value) { return is_string($value) && str_starts_with($value, 'a:') ? unserialize($value) : $value; }
function wp_cache_delete($key, $group = '') { return true; }
class EdgeTestLockDB {
  public $options = 'wp_options';
  public function prepare($sql, ...$args) { return [$sql, $args]; }
  public function get_var($prepared) {
    return array_key_exists($prepared[1][0], $GLOBALS['edge_test_options'])
      ? maybe_serialize($GLOBALS['edge_test_options'][$prepared[1][0]]) : null;
  }
  public function query($prepared) {
    [$sql, $args] = $prepared;
    if (str_starts_with($sql, 'INSERT IGNORE')) {
      [$key, $value] = $args;
      if (array_key_exists($key, $GLOBALS['edge_test_options'])) return 0;
      $GLOBALS['edge_test_options'][$key] = maybe_unserialize($value);
      return 1;
    }
    if (str_starts_with($sql, 'UPDATE')) {
      [$value, $key, $expected] = $args;
      if (maybe_serialize($GLOBALS['edge_test_options'][$key] ?? null) !== $expected) return 0;
      $GLOBALS['edge_test_options'][$key] = maybe_unserialize($value);
      return 1;
    }
    if (str_starts_with($sql, 'DELETE')) {
      [$key, $expected] = $args;
      if (maybe_serialize($GLOBALS['edge_test_options'][$key] ?? null) !== $expected) return 0;
      unset($GLOBALS['edge_test_options'][$key]);
      return 1;
    }
    throw new RuntimeException('Unexpected test SQL');
  }
}
$GLOBALS['wpdb'] = new EdgeTestLockDB();

function sanitize_key($key) {
  return strtolower(preg_replace('/[^a-z0-9_\-]/', '', (string) $key));
}

class WC_Payment_Gateway {
  public $id = 'edge_nmi';

  public function get_option($key, $default = '') {
    return $default;
  }
}

class WC_Order {
  private $paid;
  private $total;
  private $currency;
  private $status;
  private $transaction_id;
  private $total_refunded;
  public $meta = [];
  public $notes = [];
  public $save_count = 0;
  public $meta_save_count = 0;

  public function __construct($paid = false, $total = '44.99', $currency = 'GBP', $status = 'pending', $transaction_id = 'txn-123', $total_refunded = 0) {
    $this->paid = $paid;
    $this->total = $total;
    $this->currency = $currency;
    $this->status = $status;
    $this->transaction_id = $transaction_id;
    $this->total_refunded = $total_refunded;
  }

  public function is_paid() {
    return $this->paid;
  }

  public function get_total() {
    return $this->total;
  }

  public function get_total_refunded() {
    return $this->total_refunded;
  }

  public function get_refunds() {
    // This in-memory fixture has no refund objects; native Woo tests cover them.
    return [];
  }

  public function get_currency() {
    return $this->currency;
  }

  public function get_status() {
    return $this->status;
  }

  public function get_id() {
    return 1;
  }

  public function get_payment_method() {
    return 'edge_nmi';
  }

  public function get_transaction_id() {
    return $this->transaction_id;
  }

  public function get_meta($key, $single = true) {
    return $this->meta[$key] ?? '';
  }

  public function update_meta_data($key, $value) {
    $this->meta[$key] = $value;
  }

  public function add_order_note($note) {
    $this->notes[] = $note;
  }

  public function save() {
    $this->save_count++;
    $GLOBALS['edge_test_orders'][$this->get_id()] = $this;
  }

  public function save_meta_data() {
    $this->meta_save_count++;
    $GLOBALS['edge_test_orders'][$this->get_id()] = $this;
  }

  public function read_meta_data($force = false) {}

  public function has_status($status) {
    return $this->status === $status;
  }

  public function update_status($status, $note = '') {
    $this->status = $status;
    if ($note !== '') {
      $this->notes[] = $note;
    }
  }

  public function payment_complete($transaction_id = '') {
    $this->paid = true;
    $this->status = 'processing';
    if ($transaction_id !== '') {
      $this->transaction_id = $transaction_id;
    }
  }

  public function set_transaction_id($transaction_id) {
    $this->transaction_id = $transaction_id;
  }
}

function wc_get_order($order_id) {
  return $GLOBALS['edge_test_orders'][(int) $order_id] ?? null;
}

function clean_post_cache($order_id) {}
class EdgeTestDataStore {
  public function get_current_class_name() { return self::class; }
}
class WC_Data_Store {
  public static function load($type) { return new EdgeTestDataStore(); }
}
class EdgeTestOrderCache { public function remove($id) {} }
class EdgeTestContainer { public function get($name) { return new EdgeTestOrderCache(); } }
function wc_get_container() { return new EdgeTestContainer(); }

function wc_get_orders($args = []) {
  foreach ($GLOBALS['edge_test_orders'] as $order) {
    if (!isset($args['meta_key'], $args['meta_value'])) {
      return [$order];
    }
    if ((string) $order->get_meta($args['meta_key'], true) === (string) $args['meta_value']) {
      return [$order];
    }
  }
  return [];
}

function wc_format_decimal($value, $decimals = 2) {
  $value = trim((string) $value);
  if ($value === '' || !is_numeric($value)) {
    return '';
  }

  return number_format((float) $value, $decimals, '.', '');
}

function sanitize_text_field($value) {
  return trim(strip_tags((string) $value));
}

function wc_clean($value) {
  return $value;
}

function wp_unslash($value) {
  return $value;
}

function absint($value) {
  return abs((int) $value);
}

require_once __DIR__ . '/../../includes/class-wc-gateway-edge-nmi.php';

function edge_nmi_assert($condition, $message) {
  if (!$condition) {
    fwrite(STDERR, "FAIL: {$message}\n");
    exit(1);
  }
}

$reflection = new ReflectionClass('WC_Gateway_Edge_NMI');
$gateway = $reflection->newInstanceWithoutConstructor();
$match = $reflection->getMethod('webhook_payload_amount_currency_match_order');
$reconcile = $reflection->getMethod('apply_webhook_reconciliation');
$matches_order = $reflection->getMethod('webhook_payload_matches_order');
$correlates_followup = $reflection->getMethod('webhook_correlates_pending_followup');
$explicit_decline = $reflection->getMethod('is_explicit_gateway_decline');
$should_void_refund = $reflection->getMethod('should_void_full_refund');
$prior_refund_total = $reflection->getMethod('get_prior_refund_total');
$order = new WC_Order(false, '44.99', 'GBP');

edge_nmi_assert($explicit_decline->invoke($gateway, '2') === true, 'NMI response=2 is the explicit decline result.');
edge_nmi_assert($explicit_decline->invoke($gateway, '3') === false, 'NMI response=3 is an error, not a safe retryable decline.');
edge_nmi_assert($explicit_decline->invoke($gateway, '') === false, 'An omitted response is not a safe retryable decline.');
edge_nmi_assert($should_void_refund->invoke($gateway, 95.00, 95.00, false) === true, 'An exact full refund with no prior refund may use the void-first flow.');
edge_nmi_assert($should_void_refund->invoke($gateway, 94.99, 95.00, false) === false, 'A refund one penny short must remain a refund, not a void.');
edge_nmi_assert($should_void_refund->invoke($gateway, 45.00, 45.00, true) === false, 'A final refund after an earlier partial refund must not void the original sale.');
$pending_full_refund_order = new WC_Order(true, '1.00', 'GBP', 'processing', 'txn-full-refund', '1.00');
$pending_full_prior = $prior_refund_total->invoke($gateway, $pending_full_refund_order, 1.00);
edge_nmi_assert((float) $pending_full_prior === 0.0, 'The in-flight full refund object must not be counted as an earlier refund.');
edge_nmi_assert($should_void_refund->invoke($gateway, 1.00, 1.00 - $pending_full_prior, $pending_full_prior > 0) === true, 'A first full refund must remain eligible for void-first routing.');
$pending_partial_order = new WC_Order(true, '10.00', 'GBP', 'processing', 'txn-partial-refund', '5.00');
$pending_partial_prior = $prior_refund_total->invoke($gateway, $pending_partial_order, 3.00);
edge_nmi_assert((float) $pending_partial_prior === 2.0, 'Prior partial refunds must remain after excluding the current in-flight refund.');
edge_nmi_assert($should_void_refund->invoke($gateway, 3.00, 10.00 - $pending_partial_prior, $pending_partial_prior > 0) === false, 'A refund after a prior partial refund must never void the original sale.');
$pending_final_order = new WC_Order(true, '10.00', 'GBP', 'processing', 'txn-final-refund', '10.00');
$pending_final_prior = $prior_refund_total->invoke($gateway, $pending_final_order, 8.00);
edge_nmi_assert((float) $pending_final_prior === 2.0, 'The final in-flight refund must be excluded while retaining earlier partial refunds.');
edge_nmi_assert($should_void_refund->invoke($gateway, 8.00, 10.00 - $pending_final_prior, $pending_final_prior > 0) === false, 'The final balance after a prior partial refund must use linked refund routing, not void.');

edge_nmi_assert($match->invoke($gateway, $order, []) === true, 'Omitted amount and currency should be accepted after identifier matching.');
edge_nmi_assert($match->invoke($gateway, $order, ['amount' => '44.99']) === true, 'Matching amount should be accepted without currency.');
edge_nmi_assert($match->invoke($gateway, $order, ['currency' => 'gbp']) === true, 'Matching currency should be accepted without amount.');
edge_nmi_assert($match->invoke($gateway, $order, ['amount' => '44.99', 'currency' => 'GBP']) === true, 'Matching amount and currency should be accepted.');
edge_nmi_assert($match->invoke($gateway, $order, ['amount' => '45.00']) === false, 'Mismatched amount must be rejected.');
edge_nmi_assert($match->invoke($gateway, $order, ['amount' => 'invalid']) === false, 'Malformed amount must be rejected.');
edge_nmi_assert($match->invoke($gateway, $order, ['currency' => 'USD']) === false, 'Mismatched currency must be rejected.');
edge_nmi_assert($match->invoke($gateway, $order, ['currency' => '']) === false, 'Empty supplied currency must be rejected.');

$paid_order = new WC_Order(true, '44.99', 'GBP', 'processing');
$paid_result = $reconcile->invoke($gateway, $paid_order, ['event_type' => 'merchant.custom.notice'], 'EDGE-RC26-PAID');
edge_nmi_assert($paid_result === 'ignored_event_type', 'Unclassified paid webhook should retain the paid state.');
edge_nmi_assert(!isset($paid_order->meta['_edge_nmi_needs_review']), 'Unclassified paid webhook must not create a review flag.');

$previously_flagged_order = new WC_Order(true, '44.99', 'GBP', 'processing');
$previously_flagged_order->meta['_edge_nmi_needs_review'] = 'yes';
$reconcile->invoke($gateway, $previously_flagged_order, ['event_type' => 'merchant.custom.notice'], 'EDGE-RC26-FLAGGED');
edge_nmi_assert($previously_flagged_order->meta['_edge_nmi_needs_review'] === 'yes', 'Unclassified paid webhook must preserve an existing review flag.');

$unpaid_order = new WC_Order(false, '44.99', 'GBP', 'pending');
$unpaid_result = $reconcile->invoke($gateway, $unpaid_order, ['event_type' => 'merchant.custom.notice'], 'EDGE-RC26-UNPAID');
edge_nmi_assert($unpaid_result === 'ignored_event_type', 'Unclassified unpaid webhook should remain unclassified.');
edge_nmi_assert(!isset($unpaid_order->meta['_edge_nmi_needs_review']), 'Unsupported events must not change an unpaid order.');

$paid_failure_order = new WC_Order(true, '44.99', 'GBP', 'processing');
$failure_result = $reconcile->invoke($gateway, $paid_failure_order, ['event_type' => 'transaction.sale.failure'], 'EDGE-RC26-MISMATCH');
edge_nmi_assert($failure_result === 'mismatch_needs_review', 'A known failure after paid state must remain a genuine mismatch.');
edge_nmi_assert($paid_failure_order->meta['_edge_nmi_needs_review'] === 'yes', 'A known failure after paid state must set the review flag.');

$auth_unknown_failure_order = new WC_Order(false, '44.99', 'GBP', 'on-hold');
$auth_unknown_failure_order->meta['_edge_nmi_last_result'] = 'outcome_unknown';
$auth_unknown_failure_order->meta['_edge_nmi_needs_review'] = 'yes';
$auth_unknown_failure_result = $reconcile->invoke($gateway, $auth_unknown_failure_order, [
  'event_type' => 'transaction.auth.failure',
], 'EDGE-RC32-UNKNOWN-AUTH-FAILURE');
edge_nmi_assert($auth_unknown_failure_result === 'auth_failure_during_unresolved_attempt_needs_review', 'A failure webhook must not clear an unresolved auth result.');
edge_nmi_assert($auth_unknown_failure_order->meta['_edge_nmi_last_result'] === 'outcome_unknown', 'An unresolved auth result must remain sticky.');
edge_nmi_assert($auth_unknown_failure_order->get_status() === 'on-hold', 'An unresolved auth result must not demote the order to failed.');

$generic_unknown_failure_order = new WC_Order(false, '44.99', 'GBP', 'on-hold');
$generic_unknown_failure_order->meta['_edge_nmi_last_result'] = 'outcome_unknown';
$generic_unknown_failure_result = $reconcile->invoke($gateway, $generic_unknown_failure_order, [
  'event_type' => 'transaction.sale.failure',
], 'EDGE-RC32-UNKNOWN-SALE-FAILURE');
edge_nmi_assert($generic_unknown_failure_result === 'failure_during_unresolved_attempt_needs_review', 'A generic failure webhook must not clear an unresolved sale result.');
edge_nmi_assert($generic_unknown_failure_order->meta['_edge_nmi_last_result'] === 'outcome_unknown', 'A generic failure must preserve unresolved sale state.');

$approved_auth_pending_order = new WC_Order(false, '44.99', 'GBP', 'on-hold');
$approved_auth_pending_order->meta['_edge_nmi_last_result'] = 'approved_auth';
$approved_auth_pending_order->meta['_edge_nmi_authorized_amount'] = '44.99';
$auth_pending_result = $reconcile->invoke($gateway, $approved_auth_pending_order, ['event_type' => 'transaction.sale.unknown'], 'EDGE-RC32-PENDING-AUTH');
edge_nmi_assert($auth_pending_result === 'authorized_pending_state_retained', 'A generic pending event must not erase an approved authorization.');
edge_nmi_assert($approved_auth_pending_order->meta['_edge_nmi_last_result'] === 'approved_auth', 'Approved auth state must remain available to capture/void after pending webhook.');

$unresolved_refund_order = new WC_Order(true, '44.99', 'GBP', 'processing');
$unresolved_refund_order->meta['_edge_nmi_followup_state'] = 'outcome_unknown';
$unresolved_refund_order->meta['_edge_nmi_followup_action'] = 'refund';
$unresolved_refund_order->meta['_edge_nmi_followup_trace_id'] = 'EDGE-RC32-FOLLOWUP-1';
edge_nmi_assert($correlates_followup->invoke($gateway, $unresolved_refund_order, ['merchant_defined_field_1' => 'EDGE-RC32-FOLLOWUP-1'], 'transaction.refund.success') === true, 'Only the matching refund action and trace can reconcile an unresolved follow-up.');
edge_nmi_assert($correlates_followup->invoke($gateway, $unresolved_refund_order, ['merchant_defined_field_1' => 'EDGE-OTHER'], 'transaction.refund.success') === false, 'A stale refund webhook must not reconcile another follow-up.');
$unmatched_followup_result = $reconcile->invoke($gateway, $unresolved_refund_order, [
  'event_type' => 'transaction.void.success',
  'transactionid' => 'unrelated-void',
  'merchant_defined_field_1' => 'EDGE-OTHER',
], 'EDGE-RC32-UNMATCHED-FOLLOWUP');
edge_nmi_assert($unmatched_followup_result === 'unmatched_followup_event_needs_review', 'An unrelated action must not clear an unresolved refund.');
edge_nmi_assert($unresolved_refund_order->meta['_edge_nmi_followup_state'] === 'outcome_unknown', 'An unrelated webhook must preserve unresolved follow-up state.');

$approved_auth_failure_order = new WC_Order(false, '44.99', 'GBP', 'on-hold', 'auth-321');
$approved_auth_failure_order->meta['_edge_nmi_last_result'] = 'approved_auth';
$approved_auth_failure_order->meta['_edge_nmi_authorized_amount'] = '44.99';
$auth_failure_result = $reconcile->invoke($gateway, $approved_auth_failure_order, [
  'event_type' => 'transaction.auth.failure',
  'transactionid' => 'auth-321',
], 'EDGE-RC32-LATE-AUTH-FAILURE');
edge_nmi_assert($auth_failure_result === 'auth_failure_after_approval_needs_review', 'A late authorization failure must not overwrite a previously approved authorization.');
edge_nmi_assert($approved_auth_failure_order->get_status() === 'on-hold', 'A contradictory auth failure must retain the authorization hold.');
edge_nmi_assert($approved_auth_failure_order->meta['_edge_nmi_last_result'] === 'approved_auth', 'A contradictory auth failure must retain approved_auth to block another sale.');
edge_nmi_assert($approved_auth_failure_order->meta['_edge_nmi_needs_review'] === 'yes', 'A contradictory auth failure must request manual reconciliation.');

$refunded_void_order = new WC_Order(true, '44.99', 'GBP', 'refunded');
$void_result = $reconcile->invoke($gateway, $refunded_void_order, [
  'event_type' => 'transaction.void.success',
  'transactionid' => 'void-456',
  'responsetext' => 'Transaction Void Successful',
], 'EDGE-RC27-VOID');
edge_nmi_assert($void_result === 'voided', 'A successful void webhook should reconcile as voided.');
edge_nmi_assert($refunded_void_order->get_status() === 'refunded', 'A void webhook must retain an already-refunded WooCommerce status.');
edge_nmi_assert($refunded_void_order->meta['_edge_nmi_last_void_transaction_id'] === 'void-456', 'A void webhook must store its NMI reference.');

$paid_void_order = new WC_Order(true, '44.99', 'GBP', 'processing', 'sale-123');
$paid_void_order->meta['_edge_nmi_last_result'] = 'approved_sale';
$paid_void_result = $reconcile->invoke($gateway, $paid_void_order, [
  'event_type' => 'transaction.void.success',
  'transactionid' => 'void-789',
], 'EDGE-RC31-PAID-VOID');
edge_nmi_assert($paid_void_result === 'paid_state_retained_void_needs_review', 'A void received after payment must be flagged for review.');
edge_nmi_assert($paid_void_order->is_paid() && $paid_void_order->get_status() === 'processing', 'A late void webhook must not cancel a paid order.');
edge_nmi_assert($paid_void_order->meta['_edge_nmi_needs_review'] === 'yes', 'A late void webhook must request reconciliation.');

$pending_void_order = new WC_Order(true, '44.99', 'GBP', 'processing', 'sale-123');
$pending_void_order->meta['_edge_nmi_last_result'] = 'approved_sale';
$pending_void_order->meta['_edge_nmi_followup_state'] = 'in_flight';
$pending_void_order->meta['_edge_nmi_followup_action'] = 'void';
$pending_void_order->meta['_edge_nmi_followup_trace_id'] = 'EDGE-RC37-REFUND-VOID';
$pending_void_result = $reconcile->invoke($gateway, $pending_void_order, [
  'event_type' => 'transaction.void.success',
  'transactionid' => 'void-rc37',
  'merchant_defined_field_1' => 'EDGE-RC37-REFUND-VOID',
], 'EDGE-RC37-REFUND-VOID');
edge_nmi_assert($pending_void_result === 'voided', 'A correlated void webhook during a WooCommerce refund must reconcile as voided.');
edge_nmi_assert($pending_void_order->get_status() === 'processing', 'A correlated refund void webhook must leave WooCommerce to commit its refund status.');
edge_nmi_assert($pending_void_order->meta['_edge_nmi_followup_state'] === 'resolved', 'A correlated void webhook must resolve its in-flight follow-up.');
edge_nmi_assert($pending_void_order->meta['_edge_nmi_needs_review'] === 'no', 'A correlated void webhook must not leave a false manual-review flag.');
edge_nmi_assert($pending_void_order->meta['_edge_nmi_last_void_transaction_id'] === 'void-rc37', 'A correlated void webhook must retain the gateway transaction reference.');

$completed_void_order = new WC_Order(true, '44.99', 'GBP', 'processing', 'sale-123');
$completed_void_order->meta['_edge_nmi_last_result'] = 'voided';
$completed_void_order->meta['_edge_nmi_followup_state'] = 'resolved';
$completed_void_order->meta['_edge_nmi_followup_action'] = 'void';
$completed_void_order->meta['_edge_nmi_followup_trace_id'] = 'EDGE-RC38-REFUND-VOID';
$completed_void_result = $reconcile->invoke($gateway, $completed_void_order, [
  'event_type' => 'transaction.void.success',
  'transactionid' => 'void-rc38',
  'merchant_defined_field_1' => 'EDGE-RC38-REFUND-VOID',
], 'EDGE-RC38-REFUND-VOID');
edge_nmi_assert($completed_void_result === 'voided', 'A delayed void webhook matching a successfully completed WooCommerce void must reconcile as voided.');
edge_nmi_assert($completed_void_order->get_status() === 'processing', 'A delayed correlated void must leave WooCommerce to commit its refund status.');
edge_nmi_assert($completed_void_order->meta['_edge_nmi_followup_state'] === 'resolved', 'A delayed correlated void must remain resolved.');
edge_nmi_assert($completed_void_order->meta['_edge_nmi_needs_review'] === 'no', 'A delayed correlated void must not create a false manual-review flag.');
edge_nmi_assert($completed_void_order->meta['_edge_nmi_last_void_transaction_id'] === 'void-rc38', 'A delayed correlated void must store its gateway transaction reference.');

$previously_flagged_void_order = new WC_Order(true, '44.99', 'GBP', 'processing', 'sale-123');
$previously_flagged_void_order->meta['_edge_nmi_last_result'] = 'voided';
$previously_flagged_void_order->meta['_edge_nmi_followup_state'] = 'manual_review';
$previously_flagged_void_order->meta['_edge_nmi_needs_review'] = 'yes';
$previously_flagged_void_order->meta['_edge_nmi_followup_action'] = 'void';
$previously_flagged_void_order->meta['_edge_nmi_followup_trace_id'] = 'EDGE-RC38-REFUND-VOID';
$previously_flagged_void_result = $reconcile->invoke($gateway, $previously_flagged_void_order, [
  'event_type' => 'transaction.void.success',
  'transactionid' => 'void-rc38-replay',
  'merchant_defined_field_1' => 'EDGE-RC38-REFUND-VOID',
], 'EDGE-RC38-REFUND-VOID');
edge_nmi_assert($previously_flagged_void_result === 'voided', 'A replayed matching success must clear a false manual-review flag for an already-approved void.');
edge_nmi_assert($previously_flagged_void_order->meta['_edge_nmi_followup_state'] === 'resolved', 'A matching replay must resolve the previously misclassified attempt.');
edge_nmi_assert($previously_flagged_void_order->meta['_edge_nmi_needs_review'] === 'no', 'A matching replay must clear the false review requirement.');

$stale_completed_void_order = new WC_Order(true, '44.99', 'GBP', 'processing', 'sale-123');
$stale_completed_void_order->meta['_edge_nmi_last_result'] = 'voided';
$stale_completed_void_order->meta['_edge_nmi_followup_state'] = 'resolved';
$stale_completed_void_order->meta['_edge_nmi_followup_action'] = 'void';
$stale_completed_void_order->meta['_edge_nmi_followup_trace_id'] = 'EDGE-RC38-REFUND-VOID';
$stale_completed_void_result = $reconcile->invoke($gateway, $stale_completed_void_order, [
  'event_type' => 'transaction.void.success',
  'transactionid' => 'unrelated-void',
  'merchant_defined_field_1' => 'EDGE-STALE-VOID',
], 'EDGE-STALE-VOID');
edge_nmi_assert($stale_completed_void_result === 'paid_state_retained_void_needs_review', 'A completed void with a different trace must still be treated as an unrelated late void.');
edge_nmi_assert($stale_completed_void_order->meta['_edge_nmi_needs_review'] === 'yes', 'An unrelated late void must retain the manual-review safeguard.');

$paid_pending_order = new WC_Order(true, '44.99', 'GBP', 'processing');
$pending_result = $reconcile->invoke($gateway, $paid_pending_order, ['event_type' => 'transaction.sale.unknown'], 'EDGE-RC31-PAID-PENDING');
edge_nmi_assert($pending_result === 'paid_state_retained_pending_needs_review', 'Unknown events after payment must be flagged for review.');
edge_nmi_assert($paid_pending_order->is_paid() && $paid_pending_order->get_status() === 'processing', 'An unknown webhook must not demote a paid order.');

$paid_refund_event_order = new WC_Order(true, '44.99', 'GBP', 'processing');
$refund_event_result = $reconcile->invoke($gateway, $paid_refund_event_order, [
  'event_type' => 'transaction.refund.success',
  'transactionid' => 'refund-789',
], 'EDGE-RC31-REFUND-EVENT');
edge_nmi_assert($refund_event_result === 'refund_event_needs_review', 'A gateway refund event must surface for WooCommerce reconciliation.');
edge_nmi_assert($paid_refund_event_order->is_paid() && $paid_refund_event_order->get_status() === 'processing', 'A gateway refund event must not invent a WooCommerce refund.');
edge_nmi_assert($paid_refund_event_order->meta['_edge_nmi_needs_review'] === 'yes', 'An external refund event must be reviewed.');

$transaction_mismatch_order = new WC_Order(true, '44.99', 'GBP', 'processing', 'sale-123');
$matches = $reflection->getMethod('webhook_payload_matches_order');
$find_order = $reflection->getMethod('find_order_for_webhook');
$does_not_match = $matches->invoke($gateway, $transaction_mismatch_order, [
  'orderid' => '1',
  'transactionid' => 'other-sale',
  'amount' => '44.99',
  'currency' => 'GBP',
], true);
edge_nmi_assert($does_not_match === false, 'A direct order ID must not override a mismatched known transaction ID.');

$idempotency_bound_order = new WC_Order(false, '44.99', 'GBP');
$idempotency_bound_order->meta['_edge_nmi_last_idempotency_key'] = 'EDGEI-BOUND-KEY';
$idempotency_bound_order->meta['_edge_nmi_last_submitted_amount'] = '44.99';
$idempotency_bound_order->meta['_edge_nmi_last_submitted_currency'] = 'GBP';
edge_nmi_assert($matches->invoke($gateway, $idempotency_bound_order, [
  'merchant_defined_field_2' => 'EDGEI-BOUND-KEY',
  'event_type' => 'transaction.sale.success',
  'amount' => '45.00',
], false) === false, 'A matching merchant idempotency field must not bypass a supplied amount mismatch.');
edge_nmi_assert($matches->invoke($gateway, $idempotency_bound_order, [
  'merchant_defined_field_2' => 'EDGEI-BOUND-KEY',
  'event_type' => 'transaction.sale.success',
  'transactionid' => 'unrelated-sale',
  'amount' => '44.99',
  'currency' => 'GBP',
], false) === false, 'A matching merchant idempotency field must not bypass a conflicting supplied transaction ID.');
$idempotency_bound_order->meta['_edge_nmi_followup_amount'] = '12.00';
edge_nmi_assert($matches->invoke($gateway, $idempotency_bound_order, [
  'merchant_defined_field_2' => 'EDGEI-BOUND-KEY',
  'event_type' => 'transaction.refund.success',
  'action_amount' => '12.00',
  'currency' => 'GBP',
], false) === true, 'A follow-up webhook should compare its action amount to the recorded refund request.');
edge_nmi_assert($matches->invoke($gateway, $idempotency_bound_order, [
  'merchant_defined_field_2' => 'EDGEI-BOUND-KEY',
  'event_type' => 'transaction.refund.success',
  'action_amount' => '11.00',
  'currency' => 'GBP',
], false) === false, 'A follow-up action amount mismatch must not bypass correlation.');

// Real NMI refund webhooks use a negative action/requested amount even though
// WooCommerce and the outbound linked refund request record a positive amount.
$negative_refund_order = new WC_Order(true, '2.00', 'GBP', 'processing', 'sale-472', '1.00');
$negative_refund_order->meta = [
  '_edge_nmi_last_idempotency_key' => 'EDGEI-NEGATIVE-REFUND',
  '_edge_nmi_followup_action' => 'refund',
  '_edge_nmi_followup_amount' => '1.00',
  '_edge_nmi_followup_trace_id' => 'EDGE-NEGATIVE-REFUND',
  '_edge_nmi_followup_state' => 'resolved',
  '_edge_nmi_last_refund_transaction_id' => 'refund-473',
  '_edge_nmi_needs_review' => 'no',
];
$negative_refund_payload = [
  'event_type' => 'transaction.refund.success',
  'orderid' => '1',
  'transaction_id' => 'refund-473',
  'merchant_defined_field_1' => 'EDGE-NEGATIVE-REFUND',
  'merchant_defined_field_2' => 'EDGEI-NEGATIVE-REFUND',
  'action_amount' => '-1.00',
  'requested_amount' => '-1.00',
  'currency' => 'GBP',
];
edge_nmi_assert($matches->invoke($gateway, $negative_refund_order, $negative_refund_payload, true) === true, 'NMI negative refund amount must match the positive recorded refund request.');
$wrong_negative_refund = array_replace($negative_refund_payload, ['action_amount' => '-1.01']);
edge_nmi_assert($matches->invoke($gateway, $negative_refund_order, $wrong_negative_refund, true) === false, 'A negative refund with a different absolute amount must be rejected.');
$wrong_currency_refund = array_replace($negative_refund_payload, ['currency' => 'USD']);
edge_nmi_assert($matches->invoke($gateway, $negative_refund_order, $wrong_currency_refund, true) === false, 'A negative refund must still match the order currency.');
$wrong_trace_refund = array_replace($negative_refund_payload, ['merchant_defined_field_1' => 'EDGE-OTHER', 'merchant_defined_field_2' => '']);
edge_nmi_assert($matches->invoke($gateway, $negative_refund_order, $wrong_trace_refund, true) === false, 'Negative amounts must not allow an unrelated new refund transaction to match.');
$without_idempotency = array_replace($negative_refund_payload, ['merchant_defined_field_2' => '']);
edge_nmi_assert($matches->invoke($gateway, $negative_refund_order, $without_idempotency, true) === true, 'A matching refund trace and action must also accept NMI negative amounts.');
$requested_amount_only = $negative_refund_payload;
unset($requested_amount_only['action_amount']);
edge_nmi_assert($matches->invoke($gateway, $negative_refund_order, $requested_amount_only, true) === true, 'Negative requested_amount must work when action_amount is omitted.');
$negative_refund_result = $reconcile->invoke($gateway, $negative_refund_order, $negative_refund_payload, 'EDGE-NEGATIVE-REFUND');
edge_nmi_assert($negative_refund_result === 'refund_already_recorded' && $negative_refund_order->meta['_edge_nmi_needs_review'] === 'no', 'A signed negative refund already recorded by WooCommerce must reconcile without another refund or review flag.');

$partial_capture_order = new WC_Order(false, '100.00', 'GBP', 'on-hold', 'auth-100');
$partial_capture_order->meta['_edge_nmi_authorized_amount'] = '100.00';
$partial_capture_order->meta['_edge_nmi_followup_action'] = 'capture';
$partial_capture_order->meta['_edge_nmi_followup_amount'] = '60.00';
$partial_capture_order->meta['_edge_nmi_followup_trace_id'] = 'EDGE-PARTIAL-CAPTURE';
edge_nmi_assert($matches->invoke($gateway, $partial_capture_order, [
  'event_type' => 'transaction.capture.success',
  'transactionid' => 'auth-100',
  'amount' => '60.00',
  'currency' => 'GBP',
], false) === true, 'A partial capture webhook should match its recorded action amount, not the original authorization amount.');
edge_nmi_assert($matches->invoke($gateway, $partial_capture_order, [
  'event_type' => 'transaction.capture.success',
  'transactionid' => 'auth-100',
  'amount' => '-60.00',
  'currency' => 'GBP',
], false) === false, 'Refund sign normalization must never permit a negative capture.');
edge_nmi_assert($matches->invoke($gateway, $partial_capture_order, [
  'event_type' => 'transaction.capture.success',
  'transactionid' => 'auth-100',
  'amount' => '100.00',
  'currency' => 'GBP',
], false) === false, 'A capture webhook amount that differs from the recorded partial capture must be rejected.');

$partial_capture_order->meta['_edge_nmi_last_result'] = 'approved_auth';
$partial_capture_result = $reconcile->invoke($gateway, $partial_capture_order, [
  'event_type' => 'transaction.capture.success',
  'transactionid' => 'auth-100',
  'amount' => '60.00',
  'currency' => 'GBP',
], 'EDGE-PARTIAL-CAPTURE');
edge_nmi_assert($partial_capture_result === 'paid', 'A matched partial capture success webhook should complete the WooCommerce order.');
edge_nmi_assert($partial_capture_order->meta['_edge_nmi_captured_amount'] === '60.00', 'A partial capture webhook must not replace the captured amount with the full authorization amount.');

$new_capture_id_order = new WC_Order(false, '100.00', 'GBP', 'on-hold', 'auth-new-id');
$new_capture_id_order->meta['_edge_nmi_authorized_amount'] = '100.00';
$new_capture_id_order->meta['_edge_nmi_followup_state'] = 'outcome_unknown';
$new_capture_id_order->meta['_edge_nmi_followup_action'] = 'capture';
$new_capture_id_order->meta['_edge_nmi_followup_amount'] = '60.00';
$new_capture_id_order->meta['_edge_nmi_followup_trace_id'] = 'EDGE-CAPTURE-TRACE';
$GLOBALS['edge_test_orders'] = [1 => $new_capture_id_order];
$new_capture_event = [
  'event_type' => 'transaction.capture.success',
  'transactionid' => 'capture-new-id',
  'merchant_defined_field_1' => 'EDGE-CAPTURE-TRACE',
  'action_amount' => '60.00',
  'amount' => '60.00',
  'currency' => 'GBP',
];
edge_nmi_assert($find_order->invoke($gateway, $new_capture_event) === $new_capture_id_order, 'A follow-up trace must locate an unresolved capture event even when NMI returns a new transaction ID.');
edge_nmi_assert($matches->invoke($gateway, $new_capture_id_order, $new_capture_event, true) === true, 'A matching follow-up action/trace may correlate a new transaction ID without weakening unrelated transaction checks.');

$capture_without_recorded_amount = new WC_Order(false, '100.00', 'GBP', 'on-hold', 'auth-100');
$capture_without_recorded_amount->meta['_edge_nmi_authorized_amount'] = '100.00';
$capture_without_recorded_amount->meta['_edge_nmi_last_result'] = 'approved_auth';
edge_nmi_assert($matches->invoke($gateway, $capture_without_recorded_amount, [
  'event_type' => 'transaction.capture.success',
  'transactionid' => 'auth-100',
  'action_amount' => '60.00',
  'currency' => 'GBP',
], false) === true, 'A signed capture action amount should be matchable when no local follow-up amount was persisted.');
$capture_without_recorded_amount_result = $reconcile->invoke($gateway, $capture_without_recorded_amount, [
  'event_type' => 'transaction.capture.success',
  'transactionid' => 'auth-100',
  'action_amount' => '60.00',
  'currency' => 'GBP',
], 'EDGE-CAPTURE-NO-LOCAL-AMOUNT');
edge_nmi_assert($capture_without_recorded_amount_result === 'paid', 'A valid partial capture webhook without local request metadata should reconcile.');
edge_nmi_assert($capture_without_recorded_amount->meta['_edge_nmi_captured_amount'] === '60.00', 'The webhook action amount should seed the captured ledger when no local amount exists.');

$refund_after_capture_order = new WC_Order(true, '100.00', 'GBP', 'processing', 'cap-1');
$refund_after_capture_order->meta['_edge_nmi_followup_state'] = 'resolved';
$refund_after_capture_order->meta['_edge_nmi_followup_action'] = 'capture';
$refund_after_capture_order->meta['_edge_nmi_followup_amount'] = '60.00';
$refund_after_capture_order->meta['_edge_nmi_captured_amount'] = '60.00';
edge_nmi_assert($matches->invoke($gateway, $refund_after_capture_order, [
  'event_type' => 'transaction.refund.success',
  'transactionid' => 'cap-1',
  'action_amount' => '15.00',
  'currency' => 'GBP',
], false) === true, 'A later refund webhook must not be compared to the amount of a previously resolved capture.');
$refund_after_capture_result = $reconcile->invoke($gateway, $refund_after_capture_order, [
  'event_type' => 'transaction.refund.success',
  'transactionid' => 'cap-1',
  'action_amount' => '15.00',
  'currency' => 'GBP',
], 'EDGE-REFUND-AFTER-CAPTURE');
edge_nmi_assert($refund_after_capture_result === 'refund_event_needs_review', 'An external refund success should be surfaced for WooCommerce reconciliation.');
edge_nmi_assert($refund_after_capture_order->meta['_edge_nmi_followup_state'] === 'manual_review', 'An unrecorded refund must leave the order in manual review.');

$delayed_sale_after_partial_capture = new WC_Order(true, '100.00', 'GBP', 'processing', 'sale-100');
$delayed_sale_after_partial_capture->meta['_edge_nmi_last_submitted_amount'] = '100.00';
$delayed_sale_after_partial_capture->meta['_edge_nmi_captured_amount'] = '60.00';
$delayed_sale_after_partial_capture->meta['_edge_nmi_followup_state'] = 'resolved';
$delayed_sale_after_partial_capture_result = $reconcile->invoke($gateway, $delayed_sale_after_partial_capture, [
  'event_type' => 'transaction.sale.success',
  'transactionid' => 'sale-100',
  'amount' => '100.00',
  'currency' => 'GBP',
], 'EDGE-DELAYED-SALE-AFTER-CAPTURE');
edge_nmi_assert($delayed_sale_after_partial_capture_result === 'paid', 'A delayed generic sale success should retain the already-paid WooCommerce state.');
edge_nmi_assert($delayed_sale_after_partial_capture->meta['_edge_nmi_captured_amount'] === '60.00', 'A delayed generic sale event must not inflate the partial-capture amount ledger.');

$sale_before_partial_capture = new WC_Order(false, '100.00', 'GBP', 'on-hold', 'auth-before-capture');
$sale_before_partial_capture->meta['_edge_nmi_authorized_amount'] = '100.00';
$sale_before_partial_capture->meta['_edge_nmi_last_submitted_amount'] = '100.00';
$sale_before_partial_capture->meta['_edge_nmi_last_result'] = 'approved_auth';
$reconcile->invoke($gateway, $sale_before_partial_capture, [
  'event_type' => 'transaction.sale.success',
  'transactionid' => 'auth-before-capture',
  'amount' => '100.00',
  'currency' => 'GBP',
], 'EDGE-SALE-BEFORE-PARTIAL-CAPTURE');
edge_nmi_assert($sale_before_partial_capture->meta['_edge_nmi_captured_amount'] === '100.00', 'A generic sale event may seed the ledger when no capture event has been seen.');
$sale_before_partial_capture->meta['_edge_nmi_followup_action'] = 'capture';
$sale_before_partial_capture->meta['_edge_nmi_followup_state'] = 'outcome_unknown';
$sale_before_partial_capture->meta['_edge_nmi_followup_amount'] = '60.00';
$sale_before_partial_capture->meta['_edge_nmi_followup_trace_id'] = 'EDGE-CAPTURE-AFTER-SALE';
$capture_after_sale = [
  'event_type' => 'transaction.capture.success',
  'transactionid' => 'capture-after-sale',
  'merchant_defined_field_1' => 'EDGE-CAPTURE-AFTER-SALE',
  'action_amount' => '60.00',
  'amount' => '60.00',
  'currency' => 'GBP',
];
edge_nmi_assert($matches->invoke($gateway, $sale_before_partial_capture, $capture_after_sale, true) === true, 'The partial capture event should correlate after an earlier generic sale event.');
$capture_after_sale_result = $reconcile->invoke($gateway, $sale_before_partial_capture, $capture_after_sale, 'EDGE-CAPTURE-AFTER-SALE');
edge_nmi_assert($capture_after_sale_result === 'paid', 'The later partial capture success should reconcile after the generic event.');
edge_nmi_assert($sale_before_partial_capture->meta['_edge_nmi_captured_amount'] === '60.00', 'A specific partial-capture event must correct a weaker generic webhook amount.');

$_SERVER['CONTENT_TYPE'] = 'application/json';
$_POST = [];
$read_payload = $reflection->getMethod('read_webhook_payload');
$parsed = $read_payload->invoke($gateway, json_encode([
  'event_body' => [
    'event_type' => 'transaction.sale.success',
    'data' => [
      'merchant_defined_fields' => ['1' => 'EDGE-TRACE', '2' => 'EDGE-IDEM'],
      'action' => ['amount' => '44.99', 'action_type' => 'sale'],
    ],
  ],
]));
edge_nmi_assert(($parsed['merchant_defined_field_1'] ?? '') === 'EDGE-TRACE', 'Numeric NMI merchant field 1 must normalize to the stored trace field.');
edge_nmi_assert(($parsed['merchant_defined_field_2'] ?? '') === 'EDGE-IDEM', 'Numeric NMI merchant field 2 must normalize to the stored idempotency field.');
edge_nmi_assert(($parsed['action_amount'] ?? '') === '44.99', 'Nested action amount must be available to the amount guard.');

// Lock acquisition/release uses real SQL and is exercised in the native
// capture-and-locks.php and lock-worker.php integration fixtures.

echo "Webhook reconciliation regression checks passed.\n";
