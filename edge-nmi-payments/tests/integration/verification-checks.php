<?php
// Reuses the isolated native-WooCommerce lifecycle fixture and its HTTP/mail blocks.
require __DIR__ . '/payment-lifecycle.php';
$gateway->settings['debug'] = 'no';
$checks_class = Edge_NMI_Verification::class;
$meta_key = Edge_NMI_Verification::META_KEY;
$before = count($GLOBALS['edge_qa_requests']);
$auth = edge_qa_order();
$auth->update_meta_data('_verification_fixture_label', 'All issuer checks matched');
$auth->save();
$result = edge_qa_submit($auth, 'response=1&response_code=100&transactionid=verification-auth&avsresponse=Y&cvvresponse=M&cardholder_auth=verified', 'auth');
$auth = wc_get_order($auth->get_id());
$saved = $auth->get_meta($meta_key, true);
edge_qa_assert($result['result'] === 'success' && $auth->has_status('on-hold') && $auth->get_total() === '10.00', 'Verification recording preserves approved auth state and order amount');
edge_qa_assert($saved['avs'] === 'Y' && $saved['cvv'] === 'M' && $saved['gateway_cardholder_auth'] === 'verified' && $saved['transaction_id'] === 'verification-auth', 'AVS/CVV/3DS response survives native order reload with debug disabled');
edge_qa_assert(count($GLOBALS['edge_qa_requests']) === $before + 1, 'Recording checks makes no additional provider request');
edge_qa_assert(strpos(json_encode($saved), 'fixture-token') === false && strpos(json_encode($saved), 'cavv') === false, 'Saved checks contain no payment token or cryptogram');

$GLOBALS['edge_qa_responses'][] = 'response=1&response_code=100&transactionid=verification-capture&avsresponse=N&cvvresponse=N';
(new ReflectionMethod($gateway, 'capture_authorized_order'))->invoke($gateway, $auth, 'fixture');
$captured = wc_get_order($auth->get_id());
edge_qa_assert($saved === $captured->get_meta($meta_key, true), 'Capture cannot replace original checks even if its response contains different AVS/CVV');

$GLOBALS['edge_qa_responses'][] = 'response=1&response_code=100&transactionid=verification-refund&avsresponse=N&cvvresponse=N';
$refund = wc_create_refund(['order_id' => $auth->get_id(), 'amount' => 2, 'refund_payment' => true]);
edge_qa_assert(!is_wp_error($refund) && $saved === wc_get_order($auth->get_id())->get_meta($meta_key, true), 'Partial refund preserves original checks');

$decline = edge_qa_order();
edge_qa_submit($decline, 'response=2&response_code=200&responsetext=DECLINED&transactionid=verification-decline&avsresponse=N&cvvresponse=N');
$decline = wc_get_order($decline->get_id());
edge_qa_assert($decline->has_status('failed') && Edge_NMI_Verification::describe($decline->get_meta($meta_key, true))['cvv']['state'] === 'mismatch', 'Decline records issuer check failure independently of payment outcome');

$mixed = edge_qa_order();
edge_qa_submit($mixed, 'response=1&response_code=100&transactionid=verification-mixed&avsresponse=Z&cvvresponse=P', 'sale');
$mixed = wc_get_order($mixed->get_id());
$mixed_checks = Edge_NMI_Verification::describe($mixed->get_meta($meta_key, true));
edge_qa_assert($mixed->is_paid() && $mixed_checks['address']['state'] === 'unknown' && $mixed_checks['postcode']['state'] === 'match' && $mixed_checks['cvv']['state'] === 'unknown', 'Approved payment does not turn unavailable or partial checks green');
edge_qa_assert($mixed_checks['three_ds']['state'] === 'reported' && $mixed_checks['three_ds']['result'] === 'Reported verified', 'Forwarded browser 3DS remains distinct from NMI-response verification');

$empty = edge_qa_order();
edge_qa_submit($empty, 'response=1&response_code=100&transactionid=verification-empty', 'sale', ['edge_nmi_cardholder_auth' => '', 'edge_nmi_cavv' => '', 'edge_nmi_eci' => '']);
foreach (Edge_NMI_Verification::describe(wc_get_order($empty->get_id())->get_meta($meta_key, true)) as $check) {
  edge_qa_assert($check['state'] === 'unknown', 'Missing provider verification remains neutral after approval');
}

$retry = edge_qa_order();
edge_qa_submit($retry, 'response=2&response_code=200&responsetext=DECLINED&transactionid=old-attempt&avsresponse=Y&cvvresponse=M');
edge_qa_submit(wc_get_order($retry->get_id()), new WP_Error('fixture_network_error', 'Simulated transport loss'));
$retry = wc_get_order($retry->get_id());
$pending_checks = $retry->get_meta($meta_key, true);
edge_qa_assert(!$pending_checks['response_received'] && $pending_checks['avs'] === '' && $pending_checks['cvv'] === '' && $pending_checks['transaction_id'] === '', 'Fresh submitted attempt with unknown outcome does not retain previous check matches');

$old = edge_qa_order();
$old->payment_complete('historical-order');
$old->save();
ob_start(); Edge_NMI_Verification::render_badges(wc_get_order($old->get_id())); $html = ob_get_clean();
edge_qa_assert(strpos($html, 'Not recorded') !== false && strpos($html, 'edge-nmi-check--match') === false, 'Real historical order renders neutral missing checks');
foreach (['manage_edit-shop_order_columns', 'manage_woocommerce_page_wc-orders_columns'] as $hook) {
  $columns = apply_filters($hook, ['order_total' => 'Total']);
  edge_qa_assert(isset($columns[Edge_NMI_Verification::COLUMN]), 'Real WooCommerce list column hook: ' . $hook);
}
foreach (['manage_shop_order_posts_custom_column' => $auth->get_id(), 'manage_woocommerce_page_wc-orders_custom_column' => wc_get_order($auth->get_id())] as $hook => $argument) {
  ob_start(); do_action($hook, Edge_NMI_Verification::COLUMN, $argument); $html = ob_get_clean();
  edge_qa_assert(substr_count($html, 'role="img"') === 4 && strpos($html, 'Security code: Match') !== false, 'Real list rendering: ' . $hook);
}
$snapshot = (new ReflectionMethod($gateway, 'build_order_support_snapshot'))->invoke($gateway, wc_get_order($auth->get_id()));
edge_qa_assert($snapshot['verification_checks'] === $saved, 'Order support snapshot includes original verification evidence');
edge_qa_assert(count($GLOBALS['edge_qa_responses']) === 0, 'Verification tests consume each synthetic provider response exactly once');
$seeded = ['matched' => $auth->get_id(), 'declined' => $decline->get_id(), 'partial' => $mixed->get_id(), 'unavailable' => $empty->get_id(), 'unknown_outcome' => $retry->get_id(), 'historical' => $old->get_id()];
update_option('edge_verification_qa_orders', $seeded, false);
echo 'Verification checks native fixture complete: ' . wp_json_encode($seeded) . "\n";
