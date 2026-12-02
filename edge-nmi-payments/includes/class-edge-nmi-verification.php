<?php
if (!defined('ABSPATH')) {
  exit;
}

/** Observational payment checks. Never changes gateway requests or decisions. */
final class Edge_NMI_Verification {
  const META_KEY = '_edge_nmi_verification_checks';
  const COLUMN = 'edge_nmi_verification';

  public static function register() {
    add_filter('manage_edit-shop_order_columns', [__CLASS__, 'add_column']);
    add_filter('manage_woocommerce_page_wc-orders_columns', [__CLASS__, 'add_column']);
    add_action('manage_shop_order_posts_custom_column', [__CLASS__, 'render_column'], 10, 2);
    add_action('manage_woocommerce_page_wc-orders_custom_column', [__CLASS__, 'render_column'], 10, 2);
    add_action('admin_enqueue_scripts', [__CLASS__, 'enqueue_styles']);
  }

  public static function enqueue_styles() {
    $screen = get_current_screen();
    if (!$screen || !in_array($screen->id, ['shop_order', 'edit-shop_order', 'woocommerce_page_wc-orders'], true)) return;
    wp_enqueue_style('edge-nmi-verification', plugins_url('assets/js/order-verification.css', dirname(__DIR__) . '/edge-nmi-payments.php'), [], EDGE_NMI_PLUGIN_VERSION);
  }

  private static function value($data, $key, $limit = 32) {
    return isset($data[$key]) && is_scalar($data[$key])
      ? substr(sanitize_text_field((string) $data[$key]), 0, $limit) : '';
  }

  /** Reset stale checks when a fresh financial attempt is actually submitted. */
  public static function begin_attempt($order, $trace_id, $type, $body, $three_ds_enabled) {
    $order->update_meta_data(self::META_KEY, [
      'schema' => 1,
      'trace_id' => (string) $trace_id,
      'recorded_at' => gmdate('c'),
      'transaction_type' => (string) $type,
      'response_received' => false,
      'transaction_id' => '',
      'avs' => '',
      'cvv' => '',
      'gateway_cardholder_auth' => '',
      'reported_cardholder_auth' => self::value($body, 'cardholder_auth'),
      'reported_eci' => self::value($body, 'eci', 8),
      'reported_three_ds_version' => self::value($body, 'three_ds_version', 16),
      'three_ds_enabled' => (bool) $three_ds_enabled,
    ]);
    // The caller persists metadata with its existing save, without extra I/O.
  }

  /** Only the original auth/sale response supplies AVS/CVV; not reversals. */
  public static function record_response($order, $trace_id, $result) {
    $checks = $order->get_meta(self::META_KEY, true);
    if (!is_array($checks) || ($checks['trace_id'] ?? '') !== (string) $trace_id) return;
    $checks['response_received'] = true;
    $checks['recorded_at'] = gmdate('c');
    $checks['transaction_id'] = self::value($result, 'transactionid', 64);
    $checks['avs'] = strtoupper(self::value($result, 'avsresponse', 16));
    $checks['cvv'] = strtoupper(self::value($result, 'cvvresponse', 16));
    $checks['gateway_cardholder_auth'] = self::value($result, 'cardholder_auth');
    $order->update_meta_data(self::META_KEY, $checks);
  }

  private static function check($name, $short, $state, $result, $detail, $code = '') {
    return compact('name', 'short', 'state', 'result', 'detail', 'code');
  }

  /** NMI Classic Payment API response codes; no inference from order status. */
  public static function describe($checks) {
    $checks = is_array($checks) ? $checks : [];
    $avs = self::value($checks, 'avs', 16);
    $cvv = self::value($checks, 'cvv', 16);
    $missing = empty($checks) ? 'Not recorded for this order.' : (empty($checks['response_received'])
      ? 'No original payment response recorded for this attempt.' : 'Not returned in the original NMI payment response.');
    $address = ['unknown', 'Not recorded', $missing];
    $postcode = $address;
    // https://docs.nmi.com/reference/response-codes
    // "Address/ZIP match only" confirms that component, not a mismatch of the other.
    if (in_array($avs, ['X', 'Y', 'D', 'M', '2', '6'], true)) {
      $address = $postcode = ['match', 'Match', 'NMI returned an address and postcode match.'];
    } elseif (in_array($avs, ['A', '3', '7'], true)) {
      $address = ['match', 'Match', 'NMI returned an address-only match.'];
      $postcode = ['unknown', 'Not confirmed', 'NMI returned an address-only match; postcode match is not confirmed.'];
    } elseif (in_array($avs, ['W', 'Z', 'P', 'L', '1', '5'], true)) {
      $postcode = ['match', 'Match', 'NMI returned a postcode-only match.'];
      $address = ['unknown', 'Not confirmed', 'NMI returned a postcode-only match; address match is not confirmed.'];
    } elseif (in_array($avs, ['N', 'C', '4', '8'], true)) {
      $address = $postcode = ['mismatch', 'No match', 'NMI returned no address or postcode match.'];
    } elseif ($avs !== '') {
      $messages = [
        'U' => 'Address unavailable.', 'G' => 'Issuer does not participate in AVS.',
        'I' => 'Issuer does not participate in AVS.', 'R' => 'Issuer system unavailable.',
        'E' => 'AVS not applicable to this transaction.', 'S' => 'AVS service not supported.',
        '0' => 'AVS not available.', 'O' => 'AVS not available.',
        // NMI lists B twice (address-only AND unavailable); keep it neutral.
        'B' => 'Ambiguous AVS response; check the NMI transaction details.',
      ];
      $address = $postcode = ['unknown', isset($messages[$avs]) ? 'Unavailable' : 'Unknown result', $messages[$avs] ?? 'Unrecognised NMI AVS response.'];
    }
    $cvv_states = [
      'M' => ['match', 'Match', 'NMI returned a security-code match.'],
      'N' => ['mismatch', 'No match', 'NMI returned a security-code mismatch.'],
      'P' => ['unknown', 'Not processed', 'Security-code verification was not processed.'],
      'S' => ['unknown', 'Not provided', 'NMI reports that a security code was not provided.'],
      'U' => ['unknown', 'Unavailable', 'The issuer could not verify the security code.'],
    ];
    $security = $cvv_states[$cvv] ?? ['unknown', $cvv === '' ? 'Not recorded' : 'Unknown result', $cvv === '' ? $missing : 'Unrecognised NMI security-code response.'];
    $gateway_auth = strtolower(self::value($checks, 'gateway_cardholder_auth'));
    $reported_auth = strtolower(self::value($checks, 'reported_cardholder_auth'));
    $auth = ['unknown', 'Not recorded', 'No 3DS verification result recorded.', ''];
    if ($gateway_auth === 'verified') {
      $auth = ['match', 'Verified', 'Verified status returned in the NMI payment response.', $gateway_auth];
    } elseif ($gateway_auth === 'attempted') {
      $auth = ['attention', 'Attempted', 'NMI returned attempted authentication, not verified authentication.', $gateway_auth];
    } elseif ($gateway_auth !== '') {
      $auth = ['unknown', 'Unknown result', 'Unrecognised authentication status in the NMI payment response.', $gateway_auth];
    } elseif (in_array($reported_auth, ['verified', 'attempted'], true)) {
      $auth = ['reported', $reported_auth === 'verified' ? 'Reported verified' : 'Reported attempted',
        'Reported by the browser Gateway.js callback and forwarded with the payment request; not independently confirmed by the payment response.', $reported_auth];
    } elseif (!empty($checks) && empty($checks['three_ds_enabled'])) {
      $auth = ['unknown', 'Not enabled', '3DS was not enabled for this submitted request.', ''];
    }
    return [
      'cvv' => self::check('Security code', 'C', $security[0], $security[1], $security[2], $cvv),
      'postcode' => self::check('Postcode', 'P', $postcode[0], $postcode[1], $postcode[2], $avs),
      'address' => self::check('Address', 'A', $address[0], $address[1], $address[2], $avs),
      'three_ds' => self::check('3D Secure', '3DS', $auth[0], $auth[1], $auth[2], $auth[3]),
    ];
  }

  public static function add_column($columns) {
    if (isset($columns[self::COLUMN])) return $columns;
    $output = [];
    foreach ($columns as $key => $name) {
      $output[$key] = $name;
      if ($key === 'order_total') $output[self::COLUMN] = 'Payment checks';
    }
    if (!isset($output[self::COLUMN])) $output[self::COLUMN] = 'Payment checks';
    return $output;
  }

  public static function render_column($column, $order_or_id) {
    if ($column !== self::COLUMN) return;
    $order = $order_or_id instanceof WC_Order ? $order_or_id : wc_get_order($order_or_id);
    if (!$order instanceof WC_Order || $order->get_payment_method() !== 'edge_nmi') {
      echo '&mdash;';
      return;
    }
    self::render_badges($order);
  }

  public static function render_badges($order, $compact = true) {
    $symbols = ['match' => '✓', 'mismatch' => '×', 'attention' => '!', 'reported' => 'i', 'unknown' => '–'];
    echo '<div class="edge-nmi-checks" role="group" aria-label="Payment verification checks">';
    foreach (self::describe($order->get_meta(self::META_KEY, true)) as $check) {
      $description = $check['name'] . ': ' . $check['result'] . '. ' . $check['detail'];
      if ($check['code'] !== '') $description .= ' Response: ' . $check['code'] . '.';
      $label = $compact ? $check['short'] . ' ' . $symbols[$check['state']] : $check['name'] . ': ' . $check['result'];
      echo '<span class="edge-nmi-check edge-nmi-check--' . esc_attr($check['state']) . '" role="img" title="' . esc_attr($description) . '" aria-label="' . esc_attr($description) . '">' . esc_html($label) . '</span>';
    }
    echo '</div>';
  }

  public static function render_details($order) {
    $checks = $order->get_meta(self::META_KEY, true);
    echo '<div class="edge-nmi-check-details"><h4>Verification checks</h4>';
    self::render_badges($order, false);
    echo '<p>C = security code; P = postcode; A = address; 3DS = cardholder authentication. Checks describe the latest submitted auth/sale attempt, not payment or capture approval.</p>';
    if (is_array($checks) && !empty($checks['recorded_at'])) {
      echo '<p>Recorded (UTC): ' . esc_html($checks['recorded_at']);
      if (!empty($checks['transaction_id'])) echo ' · NMI transaction: ' . esc_html($checks['transaction_id']);
      echo '</p>';
    }
    echo '<details><summary>Verification result details</summary><ul>';
    foreach (self::describe($checks) as $check) {
      echo '<li><strong>' . esc_html($check['name'] . ': ' . $check['result']) . '</strong> — ' . esc_html($check['detail']);
      if ($check['code'] !== '') echo ' Response: <code>' . esc_html($check['code']) . '</code>.';
      echo '</li>';
    }
    echo '</ul></details></div>';
  }
}
