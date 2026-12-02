<?php
// Provider-code interpretation and admin rendering; no WordPress/network service.
define('ABSPATH', __DIR__);
function sanitize_text_field($value) { return trim(strip_tags($value)); }
function esc_html($value) { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function esc_attr($value) { return esc_html($value); }
function add_filter($hook, $callback) { $GLOBALS['verification_hooks'][$hook] = $callback; }
function add_action($hook, $callback, $priority = 10, $args = 1) { $GLOBALS['verification_hooks'][$hook] = $callback; }
function wc_get_order($id) { return $GLOBALS['verification_orders'][$id] ?? false; }
class WC_Order {
  public $meta = [];
  public $writes = 0;
  public $payment_method = 'edge_nmi';
  public function get_meta($key, $single = true) { return $this->meta[$key] ?? ''; }
  public function update_meta_data($key, $value) { $this->writes++; $this->meta[$key] = $value; }
  public function get_payment_method() { return $this->payment_method; }
}
require dirname(__DIR__, 2) . '/includes/class-edge-nmi-verification.php';
$count = 0;
function check_verification($ok, $message) {
  if (!$ok) throw new RuntimeException($message);
  $GLOBALS['count']++;
}
function checks_for($avs = '', $cvv = '') {
  return Edge_NMI_Verification::describe(['response_received' => true, 'avs' => $avs, 'cvv' => $cvv]);
}
foreach (['X', 'Y', 'D', 'M', '2', '6'] as $avs) {
  $checks = checks_for($avs);
  check_verification($checks['address']['state'] === 'match' && $checks['postcode']['state'] === 'match', "AVS $avs confirms both components");
}
foreach (['A', '3', '7'] as $avs) {
  $checks = checks_for($avs);
  check_verification($checks['address']['state'] === 'match' && $checks['postcode']['state'] === 'unknown', "AVS $avs does not invent a postcode mismatch");
}
foreach (['W', 'Z', 'P', 'L', '1', '5'] as $avs) {
  $checks = checks_for($avs);
  check_verification($checks['postcode']['state'] === 'match' && $checks['address']['state'] === 'unknown', "AVS $avs does not invent an address mismatch");
}
foreach (['N', 'C', '4', '8'] as $avs) {
  $checks = checks_for($avs);
  check_verification($checks['address']['state'] === 'mismatch' && $checks['postcode']['state'] === 'mismatch', "AVS $avs reports both mismatches");
}
foreach (['', 'U', 'G', 'I', 'R', 'E', 'S', '0', 'O', 'B', 'NEW'] as $avs) {
  $checks = checks_for($avs);
  check_verification($checks['address']['state'] === 'unknown' && $checks['postcode']['state'] === 'unknown', "AVS $avs cannot produce a false positive");
}
foreach (['M' => 'match', 'N' => 'mismatch', 'P' => 'unknown', 'S' => 'unknown', 'U' => 'unknown', '' => 'unknown', 'NEW' => 'unknown'] as $cvv => $state) {
  check_verification(checks_for('', $cvv)['cvv']['state'] === $state, "CVV $cvv interpretation");
}
$three = Edge_NMI_Verification::describe(['reported_cardholder_auth' => 'verified', 'reported_eci' => '05', 'three_ds_enabled' => true]);
check_verification($three['three_ds']['state'] === 'reported' && $three['three_ds']['result'] === 'Reported verified', 'Browser evidence is labelled and never upgraded to gateway confirmation');
$three = Edge_NMI_Verification::describe(['gateway_cardholder_auth' => 'verified', 'reported_cardholder_auth' => 'attempted']);
check_verification($three['three_ds']['state'] === 'match', 'NMI response is authoritative when callback differs');
$three = Edge_NMI_Verification::describe(['gateway_cardholder_auth' => 'attempted', 'reported_cardholder_auth' => 'verified']);
check_verification($three['three_ds']['state'] === 'attention', 'Attempted is not authenticated');
$three = Edge_NMI_Verification::describe(['gateway_cardholder_auth' => 'NEW', 'reported_cardholder_auth' => 'verified']);
check_verification($three['three_ds']['state'] === 'unknown', 'Unknown gateway status does not fall back to a green browser status');
foreach ([[], ['reported_eci' => '05'], ['response_received' => true, 'response' => '1'], ['avs' => [], 'cvv' => [], 'gateway_cardholder_auth' => []]] as $data) {
  foreach (Edge_NMI_Verification::describe($data) as $check) check_verification($check['state'] === 'unknown', 'Approval, ECI, malformed or absent data cannot invent a match');
}
$order = new WC_Order();
$body = ['payment_token' => 'MUST-NOT-PERSIST', 'security_key' => 'MUST-NOT-PERSIST', 'cavv' => 'MUST-NOT-PERSIST', 'cardholder_auth' => 'verified', 'eci' => '05', 'three_ds_version' => '2.2.0'];
Edge_NMI_Verification::begin_attempt($order, 'trace-a', 'auth', $body, true);
Edge_NMI_Verification::record_response($order, 'trace-a', ['avsresponse' => 'Y', 'cvvresponse' => 'M', 'transactionid' => 'original-auth', 'cardholder_auth' => 'verified', 'cavv' => 'MUST-NOT-PERSIST']);
$saved = $order->get_meta(Edge_NMI_Verification::META_KEY);
check_verification($saved['avs'] === 'Y' && $saved['cvv'] === 'M' && $saved['transaction_id'] === 'original-auth', 'Original payment response codes retained without debug logging');
check_verification(strpos(json_encode($saved), 'MUST-NOT-PERSIST') === false, 'No token, security key or authentication cryptogram is retained');
Edge_NMI_Verification::record_response($order, 'trace-other', ['avsresponse' => 'N', 'cvvresponse' => 'N']);
check_verification($saved === $order->get_meta(Edge_NMI_Verification::META_KEY), 'Unrelated attempt cannot overwrite saved checks');
Edge_NMI_Verification::begin_attempt($order, 'trace-b', 'sale', [], false);
$next = $order->get_meta(Edge_NMI_Verification::META_KEY);
check_verification($next['avs'] === '' && $next['cvv'] === '' && $next['transaction_id'] === '' && !$next['response_received'], 'New submitted attempt clears all stale response checks');
check_verification(Edge_NMI_Verification::describe($next)['three_ds']['result'] === 'Not enabled', 'Disabled 3DS is neutral, not passed');
$writes = $order->writes;
ob_start(); Edge_NMI_Verification::render_badges($order); $badges = ob_get_clean();
check_verification(substr_count($badges, 'role="img"') === 4 && strpos($badges, 'aria-label="Security code:') !== false, 'Four compact checks have explicit accessible names and text symbols');
check_verification($order->writes === $writes, 'Rendering does not change order metadata');
$old = new WC_Order();
ob_start(); Edge_NMI_Verification::render_details($old); $html = ob_get_clean();
check_verification(strpos($html, 'Not recorded') !== false && strpos($html, 'edge-nmi-check--match') === false, 'Historical order has neutral missing evidence');
$old->meta[Edge_NMI_Verification::META_KEY] = ['avs' => '" onmouseover="bad', 'cvv' => 'NEW', 'gateway_cardholder_auth' => '<script>bad</script>', 'transaction_id' => '<svg onload="bad">', 'recorded_at' => '<img src=x onerror="bad">'];
ob_start(); Edge_NMI_Verification::render_details($old); $html = ob_get_clean();
check_verification(strpos($html, '<svg') === false && strpos($html, '<img') === false && strpos($html, '<script') === false && strpos($html, ' title="Security code:') !== false, 'Codes, titles and stored identifiers are escaped on output');
$columns = Edge_NMI_Verification::add_column(['cb' => 'Select', 'order_total' => 'Total', 'date' => 'Date']);
check_verification(array_keys($columns) === ['cb', 'order_total', Edge_NMI_Verification::COLUMN, 'date'], 'Column appears after order total');
check_verification($columns === Edge_NMI_Verification::add_column($columns), 'Column filter is idempotent');
Edge_NMI_Verification::register();
foreach (['manage_edit-shop_order_columns', 'manage_shop_order_posts_custom_column', 'manage_woocommerce_page_wc-orders_columns', 'manage_woocommerce_page_wc-orders_custom_column'] as $hook) {
  check_verification(isset($GLOBALS['verification_hooks'][$hook]), 'Registered legacy/HPOS hook: ' . $hook);
}
$GLOBALS['verification_orders'][17] = $order;
foreach ([$order, 17] as $argument) {
  ob_start(); Edge_NMI_Verification::render_column(Edge_NMI_Verification::COLUMN, $argument); $html = ob_get_clean();
  check_verification(substr_count($html, 'role="img"') === 4, 'Both HPOS order and legacy ID callback arguments render');
}
$other = new WC_Order(); $other->payment_method = 'bacs';
ob_start(); Edge_NMI_Verification::render_column(Edge_NMI_Verification::COLUMN, $other); $html = ob_get_clean();
check_verification($html === '&mdash;', 'Other gateways do not inherit edge+ indicators');
echo "Verification checks PASS: $count assertions.\n";
