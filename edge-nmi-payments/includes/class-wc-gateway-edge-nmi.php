<?php
if (!defined('ABSPATH')) {
  exit;
}

require_once __DIR__ . '/class-edge-nmi-verification.php';

class WC_Gateway_Edge_NMI extends WC_Payment_Gateway {
  const MAX_ENDPOINT_BODY_BYTES = 65536;
  const WEBHOOK_EVENT_PATTERN = '/^transaction\.(sale|auth|capture|void|refund)\.(success|failure|unknown)$/';
  private static $shared_hooks_registered = false;
  private static $pay_order_context = null;
  private $last_webhook_signature_failure = '';

  public function __construct() {
    $this->id                 = 'edge_nmi';
    $this->method_title       = 'edge+ (NMI)';
    $this->method_description = 'Inline card payments via NMI Payment Component.';
    $this->has_fields         = true;
    $this->supports           = ['products', 'refunds'];

    $this->init_form_fields();
    $this->init_settings();

    $this->title       = $this->get_option('title', 'Card (edge+)');
    $this->description = $this->get_option('description', 'Pay securely by card.');
    $this->enabled     = $this->get_option('enabled', 'no');

    if (!self::$shared_hooks_registered) {
      add_action(
        'woocommerce_update_options_payment_gateways_' . $this->id,
        [$this, 'process_admin_options']
      );

      add_filter('woocommerce_order_actions', [$this, 'add_order_actions']);
      add_action('woocommerce_order_action_edge_nmi_capture_authorization', [$this, 'handle_capture_order_action']);
      add_action('woocommerce_order_action_edge_nmi_void_authorization', [$this, 'handle_void_order_action']);
      add_action('woocommerce_admin_order_data_after_order_details', [$this, 'render_order_support_summary']);
      add_action('wp_enqueue_scripts', [$this, 'payment_scripts']);
      add_action('before_woocommerce_pay', [$this, 'set_pay_order_context']);
      add_action('before_woocommerce_pay_form', [$this, 'set_pay_order_context']);
      add_action('admin_menu', [$this, 'register_diagnostics_page']);
      add_action('admin_post_edge_nmi_download_support_bundle', [$this, 'handle_download_support_bundle']);
      add_action('admin_post_edge_nmi_download_order_support_bundle', [$this, 'handle_download_order_support_bundle']);
      add_action('admin_post_edge_nmi_test_webhook', [$this, 'handle_test_webhook']);
      add_action('woocommerce_api_edge_nmi_webhook', [$this, 'handle_webhook']);
      add_action('woocommerce_api_edge_nmi_beacon', [$this, 'handle_beacon']);
      add_filter('woocommerce_cancel_unpaid_order', [$this, 'can_cancel_unpaid_order'], 10, 2);

      if (wp_next_scheduled('edge_nmi_reconcile_pending_orders')) {
        wp_clear_scheduled_hook('edge_nmi_reconcile_pending_orders');
      }

      self::$shared_hooks_registered = true;
    }
  }

  public function init_form_fields() {
    $this->form_fields = [
      'enabled' => [
        'title'   => 'Enable/Disable',
        'type'    => 'checkbox',
        'label'   => 'Enable edge+ (NMI)',
        'default' => 'no',
      ],
      'title' => [
        'title'   => 'Title',
        'type'    => 'text',
        'default' => 'Card (edge+)',
      ],
      'description' => [
        'title'   => 'Description',
        'type'    => 'textarea',
        'default' => 'Pay securely by card.',
      ],
      'test_mode' => [
        'title'   => 'Mode',
        'type'    => 'checkbox',
        'label'   => 'Use test keys (recommended until live launch)',
        'default' => 'yes',
      ],
      'debug' => [
        'title'   => 'Debug logging',
        'type'    => 'checkbox',
        'label'   => 'Enable detailed local diagnostics and WooCommerce logs',
        'default' => 'no',
      ],
      'tokenization_key_test' => [
        'title'   => 'Tokenization key (test)',
        'type'    => 'text',
        'default' => '',
      ],
      'tokenization_key_live' => [
        'title'   => 'Tokenization key (live)',
        'type'    => 'text',
        'default' => '',
      ],
      'api_key_test' => [
        'title'   => 'Private API key (test)',
        'type'    => 'password',
        'default' => '',
      ],
      'api_key_live' => [
        'title'   => 'Private API key (live)',
        'type'    => 'password',
        'default' => '',
      ],
      'processor_id' => [
        'title'   => 'Processor ID (optional)',
        'type'    => 'text',
        'default' => '',
      ],
      'transaction_type' => [
        'title'   => 'Transaction Type',
        'type'    => 'select',
        'default' => 'sale',
        'options' => [
          'sale' => 'Authorize + Capture (Sale)',
          'auth' => 'Authorize only (capture manually)',
        ],
        'description' => 'Authorize-only leaves the order On hold until captured or voided from the WooCommerce order screen.',
      ],
      'stock_check_mode' => [
        'title'       => 'Stock check mode',
        'type'        => 'checkbox',
        'label'       => 'Authorize payments only while staff manually confirm stock',
        'default'     => 'no',
        'description' => 'When enabled, checkout always authorizes only, places the order On hold, and requires staff to capture or void the authorization from the WooCommerce order screen.',
      ],
      'three_ds_enabled' => [
        'title'   => '3DS (Payer Authentication)',
        'type'    => 'checkbox',
        'label'   => 'Enable 3DS',
        'default' => 'yes',
      ],
      'kount_enabled' => [
        'title'   => 'Kount Session',
        'type'    => 'checkbox',
        'label'   => 'Enable the configured NMI Kount session',
        'default' => 'no',
      ],
      'apple_pay_enabled' => [
        'title'       => 'Apple Pay',
        'type'        => 'checkbox',
        'label'       => 'Show Apple Pay button',
        'default'     => 'no',
        'description' => 'Requires Apple Pay to be enabled for the merchant and the live/test domain to be registered in NMI.',
      ],
      'google_pay_enabled' => [
        'title'       => 'Google Pay',
        'type'        => 'checkbox',
        'label'       => 'Show Google Pay button',
        'default'     => 'no',
        'description' => 'Google Pay availability still depends on browser, device, and merchant compatibility.',
      ],
      'wallet_country_code' => [
        'title'       => 'Wallet country code',
        'type'        => 'text',
        'default'     => '',
        'description' => 'Two-letter ISO country code for Apple Pay / Google Pay. Leave blank to use the WooCommerce store base country.',
      ],
      'webhook_secret' => [
        'title'       => 'Webhook signature secret',
        'type'        => 'password',
        'default'     => '',
        'description' => 'Shared secret for HMAC signature verification on webhook payloads.',
      ],
      'auth_timeout_seconds' => [
        'title'       => 'Gateway auth timeout (seconds)',
        'type'        => 'number',
        'default'     => '45',
        'description' => 'Network timeout for authorization/capture request to NMI.',
      ],
      'token_wait_ms' => [
        'title'       => 'Token wait timeout (ms)',
        'type'        => 'number',
        'default'     => '5000',
        'description' => 'How long checkout waits for tokenization after Place order.',
      ],
      'allowed_card_types' => [
        'title'   => 'Allowed card types',
        'type'    => 'multiselect',
        'class'   => 'wc-enhanced-select',
        'default' => ['visa', 'mastercard', 'amex'],
        'options' => [
          'visa'       => 'Visa',
          'mastercard' => 'Mastercard',
          'amex'       => 'American Express',
          'discover'   => 'Discover',
          'diners'     => 'Diners Club',
          'jcb'        => 'JCB',
        ],
      ],
    ];
  }

  public function payment_fields() {
    $this->render_checkout_inline_assets();

    if ($this->description) {
      echo wp_kses_post(wpautop($this->description));
    }

    wp_nonce_field('edge_nmi_checkout', 'edge_nmi_nonce');
    $config = $this->get_checkout_config();
    echo '<span id="edge-nmi-checkout-context" hidden data-amount="' . esc_attr($config['amount']) . '" data-currency="' . esc_attr($config['currency']) . '" data-decimals="' . esc_attr($config['decimals']) . '" data-billing="' . esc_attr(wp_json_encode($config['billing'])) . '"></span>';

    // Mount points. Express wallets lead the payment choices, but remain hidden
    // until NMI confirms that at least one configured wallet is available in
    // the customer's current browser/device.
    $wallets_enabled = (
      $this->get_option('apple_pay_enabled', 'no') === 'yes'
      || $this->get_option('google_pay_enabled', 'no') === 'yes'
    );
    if ($wallets_enabled) {
      echo '<div id="edge-nmi-wallet-section" hidden aria-hidden="true">';
      echo '<div id="edge-nmi-wallet-component"></div>';
      echo '<div class="edge-nmi-wallet-divider"><span>Or pay by card</span></div>';
      echo '</div>';
    }
    echo '<div id="edge-nmi-card-entry">';
    echo '<div id="edge-nmi-payment-component"></div>';
    echo '<div id="edge-nmi-card-processing-mask" role="status" aria-live="polite" aria-hidden="true">';
    echo '<span class="edge-nmi-card-processing-mask__spinner" aria-hidden="true"></span>';
    echo '<span><strong>Processing payment</strong><small>Please keep this page open while we securely confirm your payment.</small></span>';
    echo '</div>';
    echo '</div>';
    echo '<div id="edge-nmi-threeds"></div>';

    echo '<div id="edge-nmi-customer-status" aria-live="polite" style="margin:10px 0 12px;padding:10px 12px;border:1px solid #d0d7de;background:#f6f8fa;color:#1f2937;font-size:14px;line-height:1.45;border-radius:4px;"></div>';

    // Token from NMI Payment Component
    echo '<input type="hidden" name="edge_nmi_payment_token" id="edge_nmi_payment_token" value="" />';
    echo '<input type="hidden" name="edge_nmi_client_trace" id="edge_nmi_client_trace" value="" />';

    // 3DS results (set by checkout.js onComplete)
    echo '<input type="hidden" name="edge_nmi_eci" id="edge_nmi_eci" value="" />';
    echo '<input type="hidden" name="edge_nmi_cavv" id="edge_nmi_cavv" value="" />';
    echo '<input type="hidden" name="edge_nmi_xid" id="edge_nmi_xid" value="" />';
    echo '<input type="hidden" name="edge_nmi_cardholder_auth" id="edge_nmi_cardholder_auth" value="" />';
    echo '<input type="hidden" name="edge_nmi_ds_id" id="edge_nmi_ds_id" value="" />';
    echo '<input type="hidden" name="edge_nmi_3ds_version" id="edge_nmi_3ds_version" value="" />';
    echo '<input type="hidden" name="edge_nmi_3ds_request_amount" id="edge_nmi_3ds_request_amount" value="" />';
    echo '<input type="hidden" name="edge_nmi_3ds_request_currency" id="edge_nmi_3ds_request_currency" value="" />';
    echo '<input type="hidden" name="edge_nmi_transaction_session_id" id="edge_nmi_transaction_session_id" value="" />';
    echo '<input type="hidden" name="edge_nmi_attempt_timeline" id="edge_nmi_attempt_timeline" value="" />';
  }

  public function payment_scripts() {
    if (is_admin()) return;
    if (!function_exists('is_checkout') || !is_checkout()) return;
    if (function_exists('is_order_received_page') && is_order_received_page()) return;
    if ($this->enabled !== 'yes') return;

    $is_test = ($this->get_option('test_mode') === 'yes');

    $token_key = $is_test
      ? (string) $this->get_option('tokenization_key_test')
      : (string) $this->get_option('tokenization_key_live');

    if ($token_key === '') return;

    // Plugin root (one level up from /includes)
    $plugin_root = plugin_dir_path(__DIR__); // /wp-content/plugins/edge-nmi-payments/
    $dist_path   = $plugin_root . 'assets/dist/checkout.js';

    // URL (base off main plugin file)
    $dist_url    = plugins_url('assets/dist/checkout.js', $plugin_root . 'edge-nmi-payments.php');

    if (!file_exists($dist_path)) return;

    $ver = (string) filemtime($dist_path);

    wp_enqueue_script(
      'edge-nmi-checkout',
      $dist_url,
      ['jquery'],
      $ver,
      true
    );

    wp_localize_script('edge-nmi-checkout', 'EdgeNmi', $this->get_checkout_config());
  }

  public function set_pay_order_context($order = null) {
    // WooCommerce calls before_woocommerce_pay_form only after validating the
    // link, ownership and guest verification. Clear any prior render first.
    self::$pay_order_context = $order instanceof WC_Order ? $order : null;
  }

  public function get_checkout_config() {
    $is_test = ($this->get_option('test_mode') === 'yes');
    $token_key = (string) $this->get_option($is_test ? 'tokenization_key_test' : 'tokenization_key_live');
    $amount = '0.00';
    if (function_exists('WC') && WC() && WC()->cart) {
      $amount = wc_format_decimal(WC()->cart->total, wc_get_price_decimals());
    }
    $currency = get_woocommerce_currency();
    $billing = [];
    if (function_exists('is_checkout_pay_page') && is_checkout_pay_page() && self::$pay_order_context instanceof WC_Order) {
      $order = self::$pay_order_context;
      $amount = wc_format_decimal($order->get_total(), wc_get_price_decimals());
      $currency = $order->get_currency();
      $billing = [
        'firstName' => $order->get_billing_first_name(),
        'lastName' => $order->get_billing_last_name(),
        'email' => $order->get_billing_email(),
        'phone' => $order->get_billing_phone(),
        'address1' => $order->get_billing_address_1(),
        'address2' => $order->get_billing_address_2(),
        'city' => $order->get_billing_city(),
        'postalCode' => $order->get_billing_postcode(),
        'country' => $order->get_billing_country(),
      ];
    }

    $wallet_country_code = strtoupper(trim((string) $this->get_option('wallet_country_code', '')));
    if ($wallet_country_code === '' && function_exists('wc_get_base_location')) {
      $base_location = wc_get_base_location();
      $wallet_country_code = strtoupper((string) ($base_location['country'] ?? ''));
    }
    $wallet_country_code = preg_replace('/[^A-Z]/', '', $wallet_country_code);
    if (strlen($wallet_country_code) !== 2) {
      $wallet_country_code = 'US';
    }

    $merchant_name = wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES);

    return [
      'tokenizationKey'  => $token_key,
      'threeDsEnabled'   => ($this->get_option('three_ds_enabled') === 'yes'),
      'kountEnabled'     => ($this->get_option('kount_enabled') === 'yes'),
      'applePayEnabled'  => ($this->get_option('apple_pay_enabled') === 'yes'),
      'googlePayEnabled' => ($this->get_option('google_pay_enabled') === 'yes'),
      'walletCountryCode' => $wallet_country_code,
      'merchantName'     => $merchant_name,
      'tokenWaitMs'       => min(15000, max(5000, (int) $this->get_option('token_wait_ms', '5000'))),
      'debug'            => ($this->get_option('debug') === 'yes'),
      'debugPanel'       => false,
      'stageBeaconEnabled' => ($this->get_option('debug') === 'yes'),
      'allowedCardTypes' => (array) $this->get_option('allowed_card_types', []),
      'amount'           => $amount,
      'decimals'         => wc_get_price_decimals(),
      'currency'         => $currency,
      'billing'          => $billing,
      'beaconNonce'      => wp_create_nonce('edge_nmi_beacon'),
      'webhookUrl'       => WC()->api_request_url('edge_nmi_webhook'),
      'beaconUrl'        => WC()->api_request_url('edge_nmi_beacon'),
      'checkoutNonce' => wp_create_nonce('edge_nmi_checkout'),
    ];
  }

  private function render_checkout_inline_assets() {
    static $printed = false;
    if ($printed) return;
    $printed = true;
    echo '<style id="edge-nmi-shell-styles">' . $this->get_checkout_inline_styles() . '</style>';
  }

  private function get_checkout_inline_styles() {
    return <<<CSS
#edge-nmi-card-entry { position:relative; }
#edge-nmi-threeds { width:100%; padding:0; overflow:auto; }
#edge-nmi-card-processing-mask { display:none; position:absolute; inset:0; align-items:center; justify-content:center; gap:12px; padding:16px; background:rgba(255,255,255,.94); z-index:1; }
#edge-nmi-card-processing-mask small { display:block; margin-top:4px; }
#edge-nmi-card-entry.edge-nmi-card-processing #edge-nmi-card-processing-mask { display:flex; }
#edge-nmi-card-entry.edge-nmi-card-processing #edge-nmi-payment-component { pointer-events:none; }
.edge-nmi-card-processing-mask__spinner { width:20px; height:20px; flex-shrink:0; border:2px solid #ddd; border-top-color:#333; border-radius:50%; animation:edgeNmiSpin .8s linear infinite; }
.edge-nmi-wallet-divider { text-align:center; margin:16px 0; }
@keyframes edgeNmiSpin { to { transform:rotate(360deg); } }
@media (prefers-reduced-motion:reduce) { .edge-nmi-card-processing-mask__spinner { animation:none; } }
CSS;
  }



  public function add_order_actions($actions) {
    global $theorder;

    if (!$theorder instanceof WC_Order || $theorder->get_payment_method() !== $this->id) {
      return $actions;
    }

    if ($this->can_capture_authorization($theorder)) {
      $actions['edge_nmi_capture_authorization'] = 'Capture edge+ authorization';
    }

    if ($this->can_void_authorization($theorder)) {
      $actions['edge_nmi_void_authorization'] = 'Void edge+ authorization';
    }

    return $actions;
  }

  public function register_diagnostics_page() {
    add_submenu_page(
      'woocommerce',
      'edge+ Diagnostics',
      'edge+ Diagnostics',
      'manage_woocommerce',
      'edge-nmi-diagnostics',
      [$this, 'render_diagnostics_page']
    );
  }

  public function render_diagnostics_page() {
    if (!current_user_can('manage_woocommerce')) {
      return;
    }

    $all_logs = get_option('edge_nmi_local_attempt_log', []);
    if (!is_array($all_logs)) {
      $all_logs = [];
    }
    $recent_logs = array_reverse(array_slice($all_logs, -50));

    $review_orders = [];
    if (function_exists('wc_get_orders')) {
      $review_orders = wc_get_orders([
        'limit' => 20,
        'payment_method' => $this->id,
        'return' => 'objects',
        'meta_key' => '_edge_nmi_needs_review',
        'meta_value' => 'yes',
      ]);
    }

    $summary = $this->build_diagnostics_summary($all_logs, $review_orders);
    $recent_failures = $this->filter_failed_payment_events($recent_logs);
    $recent_server_debug = array_reverse($this->get_server_debug_log());
    $download_url = wp_nonce_url(
      admin_url('admin-post.php?action=edge_nmi_download_support_bundle'),
      'edge_nmi_download_support_bundle'
    );
    $test_webhook_url = wp_nonce_url(
      admin_url('admin-post.php?action=edge_nmi_test_webhook'),
      'edge_nmi_test_webhook'
    );
    $webhook_test_status = isset($_GET['edge_nmi_webhook_test'])
      ? sanitize_key(wp_unslash($_GET['edge_nmi_webhook_test']))
      : '';
    ?>
    <div class="wrap">
      <h1>edge+ Diagnostics</h1>
      <p>Operational view for recent payment attempts, support traces, and review-needed orders.</p>
      <?php if ($webhook_test_status === 'success') : ?>
        <div class="notice notice-success is-dismissible"><p><strong>Signed webhook self-test passed.</strong> WordPress accepted the configured secret and recorded <code>test_verified</code>. This validates the receiver, not delivery from NMI's network.</p></div>
      <?php elseif ($webhook_test_status === 'missing_secret') : ?>
        <div class="notice notice-error"><p><strong>Webhook self-test could not run.</strong> Save the NMI-generated signing key in the edge+ gateway settings first.</p></div>
      <?php elseif ($webhook_test_status === 'transport_error') : ?>
        <div class="notice notice-error"><p><strong>Webhook self-test could not reach this site.</strong> The host may be blocking WordPress loopback requests. No order or payment was changed.</p></div>
      <?php elseif ($webhook_test_status === 'rejected') : ?>
        <div class="notice notice-error"><p><strong>Signed webhook self-test was rejected.</strong> Check the saved signing key and inspect Recent webhook history below. No order or payment was changed.</p></div>
      <?php endif; ?>
      <p>
        <a class="button button-primary" href="<?php echo esc_url($download_url); ?>">Download Support Bundle</a>
        <a class="button" href="<?php echo esc_url($test_webhook_url); ?>" style="margin-left:6px;">Send signed test webhook</a>
      </p>
      <p>The signed self-test verifies this site's webhook URL and saved signing key without creating, refunding, voiding, or modifying an order.</p>

      <h2>Summary</h2>
      <table class="widefat striped" style="max-width:780px;">
        <tbody>
          <tr>
            <th scope="row">Review-needed orders</th>
            <td><?php echo esc_html((string) $summary['review_orders']); ?></td>
            <th scope="row">Recent failures</th>
            <td><?php echo esc_html((string) $summary['recent_failures']); ?></td>
          </tr>
        </tbody>
      </table>

      <h2>Review-needed orders</h2>
      <?php if (empty($review_orders)) : ?>
        <p>No review-needed orders found.</p>
      <?php else : ?>
        <table class="widefat striped">
          <thead>
            <tr>
              <th>Order</th>
              <th>Status</th>
              <th>Last Result</th>
              <th>Trace ID</th>
              <th>Last Webhook</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($review_orders as $order) : ?>
              <tr>
                <td>
                  <a href="<?php echo esc_url($order->get_edit_order_url()); ?>">
                    <?php echo esc_html($order->get_order_number()); ?>
                  </a>
                </td>
                <td><?php echo esc_html(wc_get_order_status_name($order->get_status())); ?></td>
                <td><?php echo esc_html((string) $order->get_meta('_edge_nmi_last_result', true)); ?></td>
                <td><?php echo esc_html((string) $order->get_meta('_edge_nmi_last_trace_id', true)); ?></td>
                <td><?php echo esc_html((string) $order->get_meta('_edge_nmi_last_webhook_at', true)); ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      <?php endif; ?>

      <h2 style="margin-top:32px;">Recent payment failures</h2>
      <?php if (empty($recent_failures)) : ?>
        <p>No recent payment failures found.</p>
      <?php else : ?>
        <table class="widefat striped">
          <thead>
            <tr>
              <th>Time</th>
              <th>Type</th>
              <th>Order</th>
              <th>Trace ID</th>
              <th>Details</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($recent_failures as $entry) : ?>
              <tr>
                <td><?php echo esc_html((string) ($entry['at'] ?? '')); ?></td>
                <td><?php echo esc_html((string) ($entry['type'] ?? '')); ?></td>
                <td><?php echo esc_html((string) ($entry['order_id'] ?? '')); ?></td>
                <td><?php echo esc_html((string) ($entry['trace_id'] ?? '')); ?></td>
                <td><code><?php echo esc_html(wp_json_encode($entry)); ?></code></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      <?php endif; ?>

      <h2 style="margin-top:32px;">Recent server-side gateway debug</h2>
      <?php if (empty($recent_server_debug)) : ?>
        <p>No server-side gateway debug events recorded yet.</p>
      <?php else : ?>
        <table class="widefat striped">
          <thead>
            <tr>
              <th>Time</th>
              <th>Type</th>
              <th>Order</th>
              <th>Trace ID</th>
              <th>Details</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach (array_slice($recent_server_debug, 0, 50) as $entry) : ?>
              <tr>
                <td><?php echo esc_html((string) ($entry['at'] ?? '')); ?></td>
                <td><?php echo esc_html((string) ($entry['type'] ?? '')); ?></td>
                <td><?php echo esc_html((string) ($entry['order_id'] ?? '')); ?></td>
                <td><?php echo esc_html((string) ($entry['trace_id'] ?? '')); ?></td>
                <td><code><?php echo esc_html(wp_json_encode($entry['context'] ?? [])); ?></code></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      <?php endif; ?>

      <h2 style="margin-top:32px;">Recent attempt log</h2>
      <?php if (empty($recent_logs)) : ?>
        <p>No local attempt log entries recorded yet.</p>
      <?php else : ?>
        <table class="widefat striped">
          <thead>
            <tr>
              <th>Time</th>
              <th>Type</th>
              <th>Order</th>
              <th>Trace ID</th>
              <th>Details</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($recent_logs as $entry) : ?>
              <tr>
                <td><?php echo esc_html((string) ($entry['at'] ?? '')); ?></td>
                <td><?php echo esc_html((string) ($entry['type'] ?? '')); ?></td>
                <td><?php echo esc_html((string) ($entry['order_id'] ?? '')); ?></td>
                <td><?php echo esc_html((string) ($entry['trace_id'] ?? '')); ?></td>
                <td><code><?php echo esc_html(wp_json_encode($entry)); ?></code></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      <?php endif; ?>

      <h2 style="margin-top:32px;">Recent webhook history</h2>
      <?php $recent_webhooks = array_reverse($this->get_webhook_history()); ?>
      <?php if (empty($recent_webhooks)) : ?>
        <p>No webhook history recorded yet.</p>
      <?php else : ?>
        <table class="widefat striped">
          <thead>
            <tr>
              <th>Time</th>
              <th>Result</th>
              <th>Order</th>
              <th>Trace ID</th>
              <th>Details</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach (array_slice($recent_webhooks, 0, 25) as $entry) : ?>
              <tr>
                <td><?php echo esc_html((string) ($entry['at'] ?? '')); ?></td>
                <td><?php echo esc_html((string) ($entry['result'] ?? '')); ?></td>
                <td><?php echo esc_html((string) ($entry['order_id'] ?? '')); ?></td>
                <td><?php echo esc_html((string) ($entry['trace_id'] ?? '')); ?></td>
                <td><code><?php echo esc_html(wp_json_encode($entry['context'] ?? [])); ?></code></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      <?php endif; ?>
    </div>
    <?php
  }

  public function handle_download_support_bundle() {
    if (!current_user_can('manage_woocommerce')) {
      wp_die('You do not have permission to access this export.');
    }

    check_admin_referer('edge_nmi_download_support_bundle');

    $bundle = $this->build_support_bundle();
    $filename = 'edge-nmi-support-bundle-' . gmdate('Y-m-d-His') . '.json';

    nocache_headers();
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    echo wp_json_encode($bundle, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    exit;
  }

  public function handle_test_webhook() {
    if (!current_user_can('manage_woocommerce')) {
      wp_die('You do not have permission to test this webhook.');
    }

    check_admin_referer('edge_nmi_test_webhook');

    $redirect = function ($status) {
      wp_safe_redirect(add_query_arg([
        'page' => 'edge-nmi-diagnostics',
        'edge_nmi_webhook_test' => sanitize_key((string) $status),
      ], admin_url('admin.php')));
      exit;
    };

    $secret = (string) $this->get_option('webhook_secret', '');
    if ($secret === '') {
      $redirect('missing_secret');
    }

    $trace_id = $this->new_trace_id();
    $raw = wp_json_encode([
      'event_id' => 'edge-self-test-' . strtolower(wp_generate_uuid4()),
      'event_type' => 'edge.webhook.test',
      'merchant_defined_field_1' => $trace_id,
      'event_body' => [
        'edge_nmi_test' => '1',
        'merchant_defined_field_1' => $trace_id,
        'issued_at' => gmdate('c'),
      ],
    ], JSON_UNESCAPED_SLASHES);

    if (!is_string($raw) || $raw === '') {
      $redirect('transport_error');
    }

    $signature_nonce = (string) time();
    $signature = hash_hmac('sha256', $signature_nonce . '.' . $raw, $secret);
    $webhook_url = WC()->api_request_url('edge_nmi_webhook');
    $response = wp_remote_post($webhook_url, [
      'timeout' => 15,
      'redirection' => 0,
      'headers' => [
        'Content-Type' => 'application/json; charset=utf-8',
        'Webhook-Signature' => 't=' . $signature_nonce . ',s=' . $signature,
        'X-Edge-Webhook-Test' => '1',
      ],
      'body' => $raw,
      'sslverify' => true,
    ]);

    if (is_wp_error($response)) {
      $this->append_local_attempt_log([
        'type' => 'webhook_self_test_transport_error',
        'trace_id' => $trace_id,
        'message' => $response->get_error_message(),
        'at' => gmdate('c'),
      ]);
      $redirect('transport_error');
    }

    $http_code = (int) wp_remote_retrieve_response_code($response);
    $body = trim((string) wp_remote_retrieve_body($response));
    if ($http_code === 200 && $body === 'test_verified') {
      $redirect('success');
    }

    $this->append_local_attempt_log([
      'type' => 'webhook_self_test_rejected',
      'trace_id' => $trace_id,
      'http_code' => $http_code,
      'response' => sanitize_text_field(substr($body, 0, 120)),
      'at' => gmdate('c'),
    ]);
    $redirect('rejected');
  }

  public function handle_download_order_support_bundle() {
    if (!current_user_can('manage_woocommerce')) {
      wp_die('You do not have permission to access this export.');
    }

    $order_id = isset($_GET['order_id']) ? absint(wp_unslash($_GET['order_id'])) : 0;
    check_admin_referer('edge_nmi_download_order_support_bundle_' . $order_id);

    $order = wc_get_order($order_id);
    if (!$order instanceof WC_Order || $order->get_payment_method() !== $this->id) {
      wp_die('This order is not eligible for an edge+ support export.');
    }

    $bundle = $this->build_order_support_bundle($order);
    $filename = 'edge-nmi-order-' . $order->get_id() . '-support-' . gmdate('Y-m-d-His') . '.json';

    nocache_headers();
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    echo wp_json_encode($bundle, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    exit;
  }

  public function render_order_support_summary($order) {
    if (!$order instanceof WC_Order || $order->get_payment_method() !== $this->id) {
      return;
    }

    $snapshot = $this->build_order_support_snapshot($order);
    $download_url = wp_nonce_url(
      admin_url('admin-post.php?action=edge_nmi_download_order_support_bundle&order_id=' . $order->get_id()),
      'edge_nmi_download_order_support_bundle_' . $order->get_id()
    );
    $display_result = $snapshot['last_result'] !== '' ? $snapshot['last_result'] : 'not_recorded';
    $payment_source = $snapshot['payment_source'];
    if ($payment_source === '') {
      $payment_source = $snapshot['wallet_type'] !== '' ? 'wallet' : 'card checkout';
    }
    $total_refunded = (float) $snapshot['total_refunded'];
    $gateway_reversal_reference = $snapshot['last_refund_transaction_id'] !== ''
      ? $snapshot['last_refund_transaction_id']
      : $snapshot['last_void_transaction_id'];
    $has_unconfirmed_manual_refund = (
      $total_refunded > 0
      && $gateway_reversal_reference === ''
      && $display_result !== 'voided'
    );
    ?>
    <div class="order_data_column" style="width:100%;margin-top:20px;box-sizing:border-box;">
      <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;">
        <h3 style="margin:0;">edge+ Payment Summary</h3>
        <a class="button" href="<?php echo esc_url($download_url); ?>">Download Support Bundle</a>
      </div>
      <?php Edge_NMI_Verification::render_details($order); ?>
      <table class="widefat striped" style="max-width:920px;margin-top:12px;">
        <tbody>
          <tr>
            <th scope="row">Payment result</th>
            <td><strong><?php echo esc_html($display_result); ?></strong></td>
            <th scope="row">Order status</th>
            <td><?php echo esc_html(wc_get_order_status_name($order->get_status())); ?></td>
          </tr>
          <tr>
            <th scope="row">Original transaction</th>
            <td><?php echo esc_html($snapshot['original_transaction_id'] !== '' ? $snapshot['original_transaction_id'] : 'Not recorded'); ?></td>
            <th scope="row">Trace ID</th>
            <td><?php echo esc_html($snapshot['last_trace_id'] !== '' ? $snapshot['last_trace_id'] : 'Not recorded'); ?></td>
          </tr>
          <tr>
            <th scope="row">Payment source</th>
            <td><?php echo esc_html($payment_source); ?></td>
            <th scope="row">Refunded in WooCommerce</th>
            <td><?php echo wp_kses_post(wc_price($total_refunded, ['currency' => $order->get_currency()])); ?></td>
          </tr>
          <tr>
            <th scope="row">Gateway reversal reference</th>
            <td><?php echo esc_html($gateway_reversal_reference !== '' ? $gateway_reversal_reference : 'Not recorded'); ?></td>
            <th scope="row">Last webhook</th>
            <td><?php echo esc_html($snapshot['last_webhook_at'] !== '' ? $snapshot['last_webhook_at'] : 'Not received'); ?></td>
          </tr>
          <tr>
            <th scope="row">Needs review</th>
            <td><?php echo esc_html($snapshot['needs_review'] !== '' ? $snapshot['needs_review'] : 'no'); ?></td>
            <th scope="row">Wallet type</th>
            <td><?php echo esc_html($snapshot['wallet_type'] !== '' ? $snapshot['wallet_type'] : 'Not recorded'); ?></td>
          </tr>
          <tr>
            <th scope="row">Gateway follow-up</th>
            <td><?php echo esc_html($snapshot['followup_state'] !== '' ? $snapshot['followup_state'] : 'none'); ?></td>
            <th scope="row">Last action</th>
            <td><?php echo esc_html($snapshot['followup_action'] !== '' ? $snapshot['followup_action'] : 'Not recorded'); ?></td>
          </tr>
        </tbody>
      </table>

      <?php if ($total_refunded < (float) $order->get_total()) : ?>
        <p style="max-width:920px;margin:10px 0 0;color:#50575e;">
          <strong>Refund safely:</strong> choose the WooCommerce refund button ending in <em>via <?php echo esc_html($this->get_method_title()); ?></em>. A full unsettled sale is voided automatically; otherwise edge+ sends a linked refund. The manual option records bookkeeping only and does not contact NMI.
        </p>
      <?php endif; ?>

      <?php if ($has_unconfirmed_manual_refund) : ?>
        <div class="notice notice-warning inline" style="max-width:880px;margin:12px 0 0;padding:10px 14px;">
          <p style="margin:0;"><strong>Gateway refund not confirmed.</strong> WooCommerce records a refund, but edge+ has no NMI refund or void reference. Verify the original transaction in NMI before attempting another refund.</p>
        </div>
      <?php endif; ?>

      <?php if (in_array($snapshot['followup_state'], ['in_flight', 'outcome_unknown', 'approved_pending_local_commit', 'manual_review'], true)) : ?>
        <div class="notice notice-warning inline" style="max-width:880px;margin:12px 0 0;padding:10px 14px;">
          <p style="margin:0;"><strong>Gateway action outcome is unresolved.</strong> Do not retry capture, void, or refund until the transaction is checked in NMI. A matching webhook can reconcile this order automatically.</p>
        </div>
      <?php endif; ?>

      <details class="edge-nmi-order-diagnostics" style="margin-top:16px;max-width:100%;">
        <summary style="cursor:pointer;font-weight:600;">View technical diagnostics</summary>
        <div style="margin-top:12px;overflow:auto;max-width:100%;">

      <h4 style="margin-top:16px;">Recent order signals</h4>
      <?php if (empty($snapshot['signals'])) : ?>
        <p>No order-level support signals recorded yet.</p>
      <?php else : ?>
        <table class="widefat striped">
          <thead>
            <tr>
              <th>Time</th>
              <th>Type</th>
              <th>Context</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($snapshot['signals'] as $entry) : ?>
              <tr>
                <td><?php echo esc_html((string) ($entry['at'] ?? '')); ?></td>
                <td><?php echo esc_html((string) ($entry['type'] ?? '')); ?></td>
                <td><code><?php echo esc_html(wp_json_encode($entry['context'] ?? [])); ?></code></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      <?php endif; ?>

      <h4 style="margin-top:16px;">Recent frontend and gateway events</h4>
      <?php if (empty($snapshot['recent_support_events'])) : ?>
        <p>No recent support events are linked to this order yet.</p>
      <?php else : ?>
        <table class="widefat striped">
          <thead>
            <tr>
              <th>Time</th>
              <th>Type</th>
              <th>Trace ID</th>
              <th>Details</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($snapshot['recent_support_events'] as $entry) : ?>
              <tr>
                <td><?php echo esc_html((string) ($entry['at'] ?? '')); ?></td>
                <td><?php echo esc_html((string) ($entry['type'] ?? '')); ?></td>
                <td><?php echo esc_html((string) ($entry['trace_id'] ?? '')); ?></td>
                <td><code><?php echo esc_html(wp_json_encode($entry['context'] ?? [])); ?></code></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      <?php endif; ?>

      <h4 style="margin-top:16px;">Recent server-side gateway debug</h4>
      <?php if (empty($snapshot['server_debug_events'])) : ?>
        <p>No server-side gateway debug events are linked to this order yet.</p>
      <?php else : ?>
        <table class="widefat striped">
          <thead>
            <tr>
              <th>Time</th>
              <th>Type</th>
              <th>Trace ID</th>
              <th>Details</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($snapshot['server_debug_events'] as $entry) : ?>
              <tr>
                <td><?php echo esc_html((string) ($entry['at'] ?? '')); ?></td>
                <td><?php echo esc_html((string) ($entry['type'] ?? '')); ?></td>
                <td><?php echo esc_html((string) ($entry['trace_id'] ?? '')); ?></td>
                <td><code><?php echo esc_html(wp_json_encode($entry['context'] ?? [])); ?></code></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      <?php endif; ?>

      <h4 style="margin-top:16px;">Recent webhook history</h4>
      <?php if (empty($snapshot['webhook_history'])) : ?>
        <p>No webhook history linked to this order yet.</p>
      <?php else : ?>
        <table class="widefat striped">
          <thead>
            <tr>
              <th>Time</th>
              <th>Result</th>
              <th>Trace ID</th>
              <th>Details</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($snapshot['webhook_history'] as $entry) : ?>
              <tr>
                <td><?php echo esc_html((string) ($entry['at'] ?? '')); ?></td>
                <td><?php echo esc_html((string) ($entry['result'] ?? '')); ?></td>
                <td><?php echo esc_html((string) ($entry['trace_id'] ?? '')); ?></td>
                <td><code><?php echo esc_html(wp_json_encode($entry['context'] ?? [])); ?></code></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      <?php endif; ?>
        </div>
      </details>
    </div>
    <?php
  }

  public function handle_capture_order_action($order) {
    if (!$order instanceof WC_Order || $order->get_payment_method() !== $this->id) {
      return;
    }

    $result = $this->capture_authorized_order($order, 'manual');
    if (is_wp_error($result)) {
      $this->add_admin_order_error($result->get_error_message());
      return;
    }

    $this->add_admin_order_message('edge+ authorization captured successfully.');
  }

  public function handle_void_order_action($order) {
    if (!$order instanceof WC_Order || $order->get_payment_method() !== $this->id) {
      return;
    }

    $lock_key = 'edge_nmi_lock_' . $order->get_id();
    if (!($lock = $this->acquire_attempt_lock($lock_key, $this->new_trace_id(), 300))) {
      $this->add_admin_order_error('Another gateway action is already being processed for this order.');
      return;
    }
    try {
      $order = $this->read_current_order($order->get_id());
      if (!$this->can_void_authorization($order)) {
        $this->add_admin_order_error('This order is not eligible for edge+ void.');
        return;
      }

      $result = $this->submit_followup_transaction($order, 'void');
      $order = $this->read_current_order($order->get_id());
      if (is_wp_error($result)) {
        $this->add_admin_order_error($result->get_error_message());
        return;
      }

      $trace_id = $result['trace_id'];
      $transaction_id = $result['transaction_id'] !== '' ? $result['transaction_id'] : $this->get_order_transaction_id($order);

      $order->set_transaction_id($transaction_id);
      $order->update_status('cancelled', 'NMI authorization voided. Trace ID: ' . $trace_id);
      $order->update_meta_data('_edge_nmi_last_result', 'voided');
      $order->update_meta_data('_edge_nmi_followup_state', 'resolved');
      $order->update_meta_data('_edge_nmi_last_void_transaction_id', $transaction_id);
      $order->update_meta_data('_edge_nmi_stock_check_required', 'no');
      $order->update_meta_data('_edge_nmi_capture_in_flight', 'no');
      $order->update_meta_data('_edge_nmi_needs_review', 'no');
      $order->save();

      $this->append_order_signal($order, 'authorization_voided', [
        'trace_id' => $trace_id,
        'transaction_id' => $transaction_id,
      ]);
      $this->record_support_event('authorization_voided', [
        'trace_id' => $trace_id,
        'transaction_id' => $transaction_id,
      ], $order);

      $this->add_admin_order_message('edge+ authorization voided successfully.');
    } finally {
      $this->release_attempt_locks($lock_key, $lock);
    }
  }

  public function process_refund($order_id, $amount = null, $reason = '') {
    $order = wc_get_order($order_id);
    if (!$order instanceof WC_Order) {
      return new WP_Error('edge_nmi_invalid_order', 'Refund failed: order not found.');
    }

    if ($order->get_payment_method() !== $this->id) {
      return new WP_Error('edge_nmi_wrong_gateway', 'Refund failed: this order was not paid with edge+.');
    }

    $lock_key = 'edge_nmi_lock_' . $order->get_id();
    if (!($lock = $this->acquire_attempt_lock($lock_key, $this->new_trace_id(), 300))) {
      return new WP_Error('edge_nmi_operation_in_flight', 'Another gateway action is already being processed for this order.');
    }
    try {
      $order = $this->read_current_order($order->get_id());
      $refund_amount = $amount === null ? null : (float) $amount;
      if ($refund_amount !== null && $refund_amount <= 0) {
        return new WP_Error('edge_nmi_invalid_amount', 'Refund failed: amount must be greater than zero.');
      }

      $captured_amount = (string) $order->get_meta('_edge_nmi_captured_amount', true);
      if ($captured_amount === '') {
        $captured_amount = (string) $order->get_meta('_edge_nmi_authorized_amount', true);
      }
      $refund_basis = $captured_amount !== '' ? (float) $captured_amount : (float) $order->get_total();
      // WooCommerce creates the refund object before calling process_refund(), so
      // get_total_refunded() already includes this in-flight amount. Exclude it
      // when calculating the remaining gateway balance and prior-refund state.
      $prior_refund_total = $this->get_prior_refund_total(
        $order,
        $refund_amount === null ? 0 : $refund_amount
      );
      // Capture already netted these pre-capture WooCommerce adjustments out
      // of the submitted amount. They must not reduce that captured balance again.
      // Older captures without this snapshot retain their existing refund basis.
      $capture_adjustments = $order->get_meta('_edge_nmi_capture_refund_adjustments', true);
      if ((string) $order->get_meta('_edge_nmi_captured_amount', true) !== '' && is_array($capture_adjustments)) {
        foreach ($order->get_refunds() as $refund) {
          if (isset($capture_adjustments[$refund->get_id()])) {
            // Ignore only the still-recorded part already netted out at capture.
            // Deleting or changing an adjustment cannot reopen a refunded balance.
            $prior_refund_total = max(0, $prior_refund_total - max(0, min(
              (float) $capture_adjustments[$refund->get_id()], (float) $refund->get_amount()
            )));
          }
        }
      }
      $remaining_before_refund = max(0, $refund_basis - $prior_refund_total);
      $effective_amount = $refund_amount === null ? $remaining_before_refund : $refund_amount;
      $effective_cents = (int) round($effective_amount * 100);
      $remaining_cents = (int) round($remaining_before_refund * 100);
      if ($effective_cents <= 0) {
        return new WP_Error('edge_nmi_invalid_amount', 'Refund failed: there is no remaining gateway amount to refund.');
      }
      if ($effective_cents > $remaining_cents) {
        return new WP_Error('edge_nmi_refund_exceeds_gateway_amount', 'Refund failed: amount exceeds the remaining amount recorded by the gateway. Verify the order and gateway transaction before continuing.');
      }
      // Use currency precision, not a one-cent tolerance: a refund one cent
      // short is still partial. A void reverses the original transaction, so
      // never use it after a post-capture partial refund has been recorded.
      $has_prior_refund = ($prior_refund_total > 0);
      $is_full_refund = ($effective_cents === $remaining_cents);
      $use_void = $this->should_void_full_refund($effective_amount, $remaining_before_refund, $has_prior_refund);
      $reversal_type = 'refund';

      // A full reversal may still be pending settlement, in which case NMI
      // requires a void. If NMI explicitly declines the void (normally because
      // the sale has settled), safely fall back to a linked refund. Never issue
      // a second request after transport, HTTP, or unreadable-response errors.
      if ($use_void) {
        $void_result = $this->submit_followup_transaction($order, 'void');
        if (!is_wp_error($void_result)) {
          $result = $void_result;
          $reversal_type = 'void';
        } elseif ($void_result->get_error_code() === 'edge_nmi_declined') {
          $this->record_support_event('void_declined_refund_fallback', [
            'message' => $void_result->get_error_message(),
            'amount' => wc_format_decimal($effective_amount, 2),
          ], $order);
          $result = $this->submit_followup_transaction($order, 'refund', $effective_amount);
        } else {
          return $void_result;
        }
      } else {
        $result = $this->submit_followup_transaction($order, 'refund', $effective_amount);
      }

      if (is_wp_error($result)) {
        return $result;
      }

      $note = $reversal_type === 'void'
        ? 'NMI sale void approved through WooCommerce refund. Trace ID: ' . $result['trace_id']
        : 'NMI refund approved. Trace ID: ' . $result['trace_id'];
      $note .= '. Amount: ' . wc_format_decimal($effective_amount, 2);
      if ($result['transaction_id'] !== '') {
        if ($reversal_type === 'void') {
          $note .= '. Void Transaction ID: ' . $result['transaction_id'];
          $order->update_meta_data('_edge_nmi_last_void_transaction_id', $result['transaction_id']);
          $order->update_meta_data('_edge_nmi_last_void_at', gmdate('c'));
        } else {
          $note .= '. Refund Transaction ID: ' . $result['transaction_id'];
          $order->update_meta_data('_edge_nmi_last_refund_transaction_id', $result['transaction_id']);
          // Keep each approved receipt: a delayed callback must be compared
          // with its own refund, not the most recent refund on this order.
          $recorded_refunds = $order->get_meta('_edge_nmi_recorded_refunds', true);
          if (!is_array($recorded_refunds)) $recorded_refunds = [];
          $recorded_refunds[$result['transaction_id']] = [
            'amount' => wc_format_decimal($effective_amount, 2),
            'currency' => strtoupper((string) $order->get_currency()),
            'trace_id' => (string) $result['trace_id'],
          ];
          $order->update_meta_data('_edge_nmi_recorded_refunds', $recorded_refunds);
        }
      }
      if ($reason !== '') {
        $note .= '. Reason: ' . sanitize_text_field($reason);
      }

      $order->add_order_note($note);
      $order->update_meta_data(
        '_edge_nmi_last_result',
        $reversal_type === 'void' ? 'voided' : ($is_full_refund ? 'refunded' : 'partially_refunded')
      );
      $order->update_meta_data('_edge_nmi_followup_state', 'resolved');
      $order->update_meta_data(
        '_edge_nmi_last_refund_amount',
        wc_format_decimal($effective_amount, 2)
      );
      $order->update_meta_data('_edge_nmi_last_refund_at', gmdate('c'));
      $order->update_meta_data('_edge_nmi_needs_review', 'no');
      $order->save();

      $refund_context = [
        'trace_id' => $result['trace_id'],
        'amount' => wc_format_decimal($effective_amount, 2),
        'transaction_id' => $result['transaction_id'],
        'type' => $reversal_type,
        'result' => $reversal_type === 'void' ? 'voided' : ($is_full_refund ? 'refunded' : 'partially_refunded'),
      ];
      $support_event = $reversal_type === 'void' ? 'sale_voided_for_refund' : 'refund_approved';
      $this->append_order_signal($order, $support_event, $refund_context);
      $this->record_support_event($support_event, $refund_context, $order);

      return true;
    } finally {
      $this->release_attempt_locks($lock_key, $lock);
    }
  }

  public function process_payment($order_id) {
    $order = wc_get_order($order_id);
    $client_trace_id = $this->resolve_trace_id();
    // The browser reference can span several customer attempts. Financial
    // requests need distinct references for delayed result correlation.
    $trace_id = $this->new_trace_id();

    if (!$order) {
      wc_add_notice($this->with_trace('Payment error: order not found.', $trace_id), 'error');
      return ['result' => 'failure'];
    }

    if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? '')) !== 'POST') {
      wc_add_notice($this->with_trace('Payment request error: invalid request method.', $trace_id), 'error');
      return ['result' => 'failure'];
    }

    $nonce = isset($_POST['edge_nmi_nonce']) ? wc_clean(wp_unslash($_POST['edge_nmi_nonce'])) : '';
    if ($nonce === '' || !wp_verify_nonce($nonce, 'edge_nmi_checkout')) {
      wc_add_notice($this->with_trace('Payment request error: your session expired. Please refresh and try again.', $trace_id), 'error');
      return ['result' => 'failure'];
    }

    $remote_ip = $this->get_remote_ip_address();
    $checkout_email = (string) $order->get_billing_email();
    $payment_source = (string) $order->get_meta('_edge_nmi_payment_source', true);
    if ($payment_source === '') {
      $payment_source = 'checkout';
      $order->update_meta_data('_edge_nmi_payment_source', $payment_source);
    }
    $wallet_type = (string) $order->get_meta('_edge_nmi_wallet_type', true);
    $is_express_wallet_order = ($payment_source === 'express_wallet');

    $attempt = [
      'trace_id' => $trace_id,
      'order_id' => $order->get_id(),
      'created_at' => gmdate('c'),
      'status' => 'started',
      'stages' => [],
      'meta' => [
        'client_trace_id' => $client_trace_id,
        'amount' => wc_format_decimal($order->get_total(), 2),
        'currency' => $order->get_currency(),
        'remote_ip' => $remote_ip,
        'email' => $this->mask_email($checkout_email),
        'payment_source' => ($payment_source !== '' ? $payment_source : 'checkout'),
        'wallet_type' => $wallet_type,
      ],
    ];
    $this->attempt_stage($attempt, 'checkout_received');
    $this->record_server_debug_event('checkout_received', [
      'trace_id' => $trace_id,
      'order_id' => $order->get_id(),
      'amount' => wc_format_decimal($order->get_total(), 2),
      'currency' => $order->get_currency(),
      'remote_ip' => $remote_ip,
      'email' => $this->mask_email($checkout_email),
    ], $order);
    $this->append_local_attempt_log([
      'type' => 'checkout_received',
      'trace_id' => $trace_id,
      'order_id' => $order->get_id(),
      'at' => gmdate('c'),
    ]);

    $lock_key = 'edge_nmi_lock_' . $order->get_id();
    if (!($lock = $this->acquire_attempt_lock($lock_key, $trace_id))) {
      $this->attempt_stage($attempt, 'blocked_by_lock');
      $attempt['status'] = 'blocked_duplicate';
      $this->persist_attempt($order, $attempt);
      wc_add_notice($this->with_trace('Payment is already being processed. Please wait a moment.', $trace_id), 'error');
      return ['result' => 'failure'];
    }
    $this->attempt_stage($attempt, 'lock_acquired');
    try {
      $order = $this->read_current_order($order_id);
      if (!$order instanceof WC_Order || $order->get_payment_method() !== $this->id) {
        wc_add_notice('Payment error: this order is not assigned to edge+.', 'error');
        return ['result' => 'failure'];
      }
      $existing = $this->existing_checkout_result($order);
      if ($existing !== null) return $existing;
      if ((string) $order->get_meta('_edge_nmi_payment_source', true) === '') {
        $order->update_meta_data('_edge_nmi_payment_source', $payment_source);
      }

      $token = isset($_POST['edge_nmi_payment_token']) && is_string($_POST['edge_nmi_payment_token'])
        ? wc_clean(wp_unslash($_POST['edge_nmi_payment_token']))
        : '';

      if ($token === '') {
        $this->attempt_stage($attempt, 'token_missing');
        $attempt['status'] = 'failed_before_gateway';
        $this->persist_attempt($order, $attempt);
        $this->append_order_signal($order, 'token_missing', ['trace_id' => $trace_id]);
        $this->record_support_event('token_missing', [
          'trace_id' => $trace_id,
        ], $order);
        $order->update_meta_data('_edge_nmi_last_result', 'failed_before_gateway');
        $order->update_meta_data('_edge_nmi_needs_review', 'no');
        $order->save();
        wc_add_notice($this->with_trace('Payment failed: missing card token. Please re-enter your card details.', $trace_id), 'error');
        return ['result' => 'failure'];
      }

      $this->attempt_stage($attempt, 'tokenized');

      $idempotency_key = $this->build_idempotency_key($order, $token);
      $attempt['idempotency_key'] = $idempotency_key;

      $frontend_timeline = $this->read_frontend_timeline();
      if (!empty($frontend_timeline)) {
        $attempt['frontend_timeline'] = $frontend_timeline;
      }

      $three_ds_enabled = ($this->get_option('three_ds_enabled') === 'yes');

      // Forward the values returned by the provider's completed 3DS callback.
      // Opaque provider values are not subject to local format/approval rules.
      $eci = isset($_POST['edge_nmi_eci']) && is_string($_POST['edge_nmi_eci'])
        ? wc_clean(wp_unslash($_POST['edge_nmi_eci'])) : '';
      $cavv = isset($_POST['edge_nmi_cavv']) && is_string($_POST['edge_nmi_cavv'])
        ? wc_clean(wp_unslash($_POST['edge_nmi_cavv'])) : '';
      $xid = isset($_POST['edge_nmi_xid']) && is_string($_POST['edge_nmi_xid'])
        ? wc_clean(wp_unslash($_POST['edge_nmi_xid'])) : '';
      $cardholder_auth = isset($_POST['edge_nmi_cardholder_auth']) && is_string($_POST['edge_nmi_cardholder_auth'])
        ? wc_clean(wp_unslash($_POST['edge_nmi_cardholder_auth'])) : '';
      $transaction_session_id = isset($_POST['edge_nmi_transaction_session_id']) && is_string($_POST['edge_nmi_transaction_session_id'])
        ? wc_clean(wp_unslash($_POST['edge_nmi_transaction_session_id'])) : '';
      $ds_id = isset($_POST['edge_nmi_ds_id']) && is_string($_POST['edge_nmi_ds_id'])
        ? wc_clean(wp_unslash($_POST['edge_nmi_ds_id'])) : '';
      $three_ds_v = isset($_POST['edge_nmi_3ds_version']) && is_string($_POST['edge_nmi_3ds_version'])
        ? wc_clean(wp_unslash($_POST['edge_nmi_3ds_version'])) : '';
      $three_ds_request_amount = $this->sanitize_optional_gateway_field(
        isset($_POST['edge_nmi_3ds_request_amount']) ? wp_unslash($_POST['edge_nmi_3ds_request_amount']) : '',
        '/^[0-9]{1,10}(?:\.[0-9]{1,2})?$/',
        13
      );
      $three_ds_request_currency = $this->sanitize_optional_gateway_field(
        isset($_POST['edge_nmi_3ds_request_currency']) ? strtoupper((string) wp_unslash($_POST['edge_nmi_3ds_request_currency'])) : '',
        '/^[A-Z]{3}$/',
        3
      );

      // These two values are browser-reported diagnostics describing the exact
      // payload handed to Gateway.js. They are deliberately observational: an
      // absent or malformed diagnostic must never turn an approvable sale into a
      // checkout failure.
      $three_ds_request_evidence_valid = ($three_ds_request_amount !== null && $three_ds_request_currency !== null);
      if ($three_ds_request_amount === null) $three_ds_request_amount = '';
      if ($three_ds_request_currency === null) $three_ds_request_currency = '';

      // Browser-reported amount/currency are support diagnostics only. The
      // payment request below always uses WooCommerce's server-calculated total.
      // A completed authentication may contain different optional fields by card
      // scheme; the gateway decides whether the supplied results are acceptable.
      $this->attempt_stage($attempt, 'three_ds_result_received', [
        'eci' => $eci,
        'cavv_present' => ($cavv !== ''),
        'cardholder_auth' => $cardholder_auth,
        'three_ds_version' => $three_ds_v,
      ]);

      $is_test = ($this->get_option('test_mode') === 'yes');
      $api_key = $is_test
        ? (string) $this->get_option('api_key_test')
        : (string) $this->get_option('api_key_live');

      if ($api_key === '') {
        $this->attempt_stage($attempt, 'api_key_missing');
        $attempt['status'] = 'failed_before_gateway';
        $this->persist_attempt($order, $attempt);
        $order->update_meta_data('_edge_nmi_last_result', 'failed_before_gateway');
        $order->update_meta_data('_edge_nmi_needs_review', 'no');
        $order->save();
        wc_add_notice($this->with_trace('Payment configuration error: missing API key.', $trace_id), 'error');
        return ['result' => 'failure'];
      }

      $endpoint = 'https://secure.networkmerchants.com/api/transact.php';
      $stock_check_mode = $this->is_stock_check_mode_enabled();
      $transaction_mode = $this->get_transaction_mode();
      $transaction_type = ($stock_check_mode || $transaction_mode === 'auth') ? 'auth' : 'sale';
      $sale_amount = wc_format_decimal($order->get_total(), 2);
      $sale_currency = strtoupper((string) $order->get_currency());

      $three_ds_amount_match = 'unavailable';
      $three_ds_currency_match = 'unavailable';
      $three_ds_sale_context_match = 'unavailable';

      if (!$three_ds_request_evidence_valid) {
        $three_ds_sale_context_match = 'invalid_browser_evidence';
      } elseif ($three_ds_request_amount !== '' && $three_ds_request_currency !== '') {
        $three_ds_request_amount = wc_format_decimal($three_ds_request_amount, 2);
        $three_ds_amount_match = ($three_ds_request_amount === $sale_amount) ? 'yes' : 'no';
        $three_ds_currency_match = ($three_ds_request_currency === $sale_currency) ? 'yes' : 'no';
        $three_ds_sale_context_match = ($three_ds_amount_match === 'yes' && $three_ds_currency_match === 'yes') ? 'yes' : 'no';
      }

      $three_ds_sale_context = [
        'evidence_source' => 'browser_reported_gateway_js_request',
        'three_ds_request_amount' => $three_ds_request_amount,
        'three_ds_request_currency' => $three_ds_request_currency,
        'sale_amount' => $sale_amount,
        'sale_currency' => $sale_currency,
        'amount_match' => $three_ds_amount_match,
        'currency_match' => $three_ds_currency_match,
        'overall_match' => $three_ds_sale_context_match,
        'directory_server_id_present' => $ds_id !== '' ? 'yes' : 'no',
      ];
      $this->attempt_stage($attempt, 'three_ds_sale_context_compared', $three_ds_sale_context);
      $this->record_support_event('three_ds_sale_context_compared', array_merge([
        'trace_id' => $trace_id,
      ], $three_ds_sale_context), $order);

      if ($three_ds_sale_context_match === 'no') {
        $this->append_order_signal($order, 'three_ds_sale_context_mismatch', array_merge([
          'trace_id' => $trace_id,
        ], $three_ds_sale_context));
        $this->log_event('warning', 'Browser-reported 3DS request does not match NMI sale context', array_merge([
          'trace_id' => $trace_id,
          'order_id' => $order->get_id(),
        ], $three_ds_sale_context));
      }

      $body = [
        'security_key'  => $api_key,
        'type'          => $transaction_type,
        'amount'        => $sale_amount,
        'currency'      => $sale_currency,
        'payment_token' => $token,

        'orderid'       => (string) $order->get_id(),
        'invoice_num'   => $order->get_order_number(),
        'merchant_defined_field_1' => $trace_id,
        'merchant_defined_field_2' => $idempotency_key,

        'first_name'    => $order->get_billing_first_name(),
        'last_name'     => $order->get_billing_last_name(),
        'email'         => $order->get_billing_email(),
        'phone'         => $order->get_billing_phone(),
        'address1'      => $order->get_billing_address_1(),
        'address2'      => $order->get_billing_address_2(),
        'city'          => $order->get_billing_city(),
        'zip'           => $order->get_billing_postcode(),
        'country'       => $order->get_billing_country(),
      ];

      // If 3DS ran, send the auth values along with the sale
      if ($eci !== '')        $body['eci'] = $eci;
      if ($cavv !== '')       $body['cavv'] = $cavv;
      if ($xid !== '')        $body['xid'] = $xid;
      if ($cardholder_auth !== '') $body['cardholder_auth'] = $cardholder_auth;
      if ($transaction_session_id !== '') $body['transaction_session_id'] = $transaction_session_id;
      if ($ds_id !== '')      $body['directory_server_id'] = $ds_id;
      if ($three_ds_v !== '') $body['three_ds_version'] = $three_ds_v;

      if (class_exists('WC_Geolocation')) {
        $body['ipaddress'] = WC_Geolocation::get_ip_address();
      }

      $processor_id = (string) $this->get_option('processor_id');
      if ($processor_id !== '') {
        $body['processor_id'] = $processor_id;
      }

      $order->add_order_note(
        'edge+ request started. Trace ID: ' . $trace_id .
        '. Idempotency: ' . $idempotency_key .
        '. Txn type: ' . $transaction_type .
        '. 3DS enabled: ' . ($three_ds_enabled ? 'yes' : 'no') .
        '. ECI: ' . ($eci !== '' ? $eci : 'n/a') .
        '. 3DS version: ' . ($three_ds_v !== '' ? $three_ds_v : 'n/a')
      );
      $this->record_support_event('gateway_request_started', [
        'trace_id' => $trace_id,
        'idempotency_key' => $idempotency_key,
        'transaction_type' => $transaction_type,
        'payment_source' => ($payment_source !== '' ? $payment_source : 'checkout'),
        'wallet_type' => $wallet_type,
        'three_ds_enabled' => $three_ds_enabled ? 'yes' : 'no',
        'eci' => $eci,
        'cavv_present' => $cavv !== '' ? 'yes' : 'no',
        'cardholder_auth' => $cardholder_auth,
        'three_ds_version' => $three_ds_v,
        'transaction_session_id_present' => $transaction_session_id !== '' ? 'yes' : 'no',
        'xid_present' => $xid !== '' ? 'yes' : 'no',
        'ds_id_present' => $ds_id !== '' ? 'yes' : 'no',
        'three_ds_request_amount' => $three_ds_request_amount,
        'three_ds_request_currency' => $three_ds_request_currency,
        'sale_amount' => $sale_amount,
        'sale_currency' => $sale_currency,
        'three_ds_sale_context_match' => $three_ds_sale_context_match,
      ], $order);

      $this->log_event('debug', 'Starting NMI sale request', [
        'trace_id'         => $trace_id,
        'idempotency_key'  => $idempotency_key,
        'order_id'         => $order->get_id(),
        'is_test'          => $is_test,
        'transaction_type' => $transaction_type,
        'amount'           => $body['amount'],
        'currency'         => $body['currency'],
        'payment_source'   => ($payment_source !== '' ? $payment_source : 'checkout'),
        'wallet_type'      => $wallet_type,
        'three_ds'         => $three_ds_enabled,
        'eci'              => $eci,
        'cavv_present'     => ($cavv !== ''),
        'cardholder_auth'  => $cardholder_auth,
        'three_ds_version' => $three_ds_v,
        'transaction_session_id_present' => ($transaction_session_id !== ''),
        'xid_present'      => ($xid !== ''),
        'ds_id_present'    => ($ds_id !== ''),
        'three_ds_request_amount' => $three_ds_request_amount,
        'three_ds_request_currency' => $three_ds_request_currency,
        'three_ds_sale_context_match' => $three_ds_sale_context_match,
      ]);

      $this->attempt_stage($attempt, 'auth_sent');
      $this->record_server_debug_event('gateway_request_prepared', [
        'trace_id' => $trace_id,
        'idempotency_key' => $idempotency_key,
        'request' => $this->sanitize_gateway_request_debug($body),
        'timeout' => (int) $this->get_option('auth_timeout_seconds', '45'),
      ], $order);
      $order->update_meta_data('_edge_nmi_last_trace_id', $trace_id);
      $order->update_meta_data('_edge_nmi_last_idempotency_key', $idempotency_key);
      $order->update_meta_data('_edge_nmi_last_result', 'in_flight');
      $order->update_meta_data('_edge_nmi_last_transaction_type', $transaction_type);
      $order->update_meta_data('_edge_nmi_last_submitted_amount', $sale_amount);
      $order->update_meta_data('_edge_nmi_last_submitted_currency', $sale_currency);
      Edge_NMI_Verification::begin_attempt($order, $trace_id, $transaction_type, $body, $three_ds_enabled);
      $order->save();

      $auth_timeout = (int) $this->get_option('auth_timeout_seconds', '45');
      if ($auth_timeout < 15) $auth_timeout = 15;
      if ($auth_timeout > 90) $auth_timeout = 90;

      $response = wp_remote_post($endpoint, [
        'timeout'   => $auth_timeout,
        'headers'   => [
          'Content-Type' => 'application/x-www-form-urlencoded; charset=utf-8',
        ],
        'body'      => $body,
        'sslverify' => true,
      ]);

      $confirmed = $this->confirmed_checkout_result($order->get_id(), $trace_id);
      if ($confirmed !== null) return $confirmed;

      if (is_wp_error($response)) {
        $this->attempt_stage($attempt, 'transport_error', [
          'error' => $response->get_error_message(),
        ]);
        $this->record_server_debug_event('gateway_transport_error', [
          'trace_id' => $trace_id,
          'idempotency_key' => $idempotency_key,
          'error' => $response->get_error_message(),
        ], $order);
        $attempt['status'] = 'gateway_transport_error';
        $this->persist_attempt($order, $attempt);
        $order->update_meta_data('_edge_nmi_last_result', 'outcome_unknown');
        $order->update_meta_data('_edge_nmi_needs_review', 'yes');
        $order->add_order_note(
          'edge+ payment outcome could not be confirmed because the gateway request failed before a final response was received. ' .
          'Trace ID: ' . $trace_id
        );
        $order->save();
        $this->record_support_event('gateway_transport_error', [
          'trace_id' => $trace_id,
          'idempotency_key' => $idempotency_key,
          'error' => $response->get_error_message(),
        ], $order);

        $this->log_event('error', 'NMI request transport error', [
          'trace_id' => $trace_id,
          'idempotency_key' => $idempotency_key,
          'order_id' => $order->get_id(),
          'error'    => $response->get_error_message(),
        ]);
        wc_add_notice($this->with_trace('We could not confirm whether the payment completed. Please do not retry; contact us and quote this reference.', $trace_id), 'error');
        return ['result' => 'failure'];
      }

      $http_code = (int) wp_remote_retrieve_response_code($response);
      $raw = (string) wp_remote_retrieve_body($response);
      $this->attempt_stage($attempt, 'response_received', [
        'http_code' => $http_code,
      ]);
      $this->record_server_debug_event('gateway_response_received', [
        'trace_id' => $trace_id,
        'idempotency_key' => $idempotency_key,
        'http_code' => $http_code,
        'body_bytes' => strlen($raw),
      ], $order);

      // NMI documents HTTP 429 as a system-wide rate limit, not an unknown
      // financial result. No automatic retry is made by this integration.
      if ($http_code !== 429 && ($http_code < 200 || $http_code >= 300 || $raw === '')) {
        $attempt['status'] = 'gateway_http_error';
        $this->persist_attempt($order, $attempt);
        $order->update_meta_data('_edge_nmi_last_result', 'outcome_unknown');
        $order->update_meta_data('_edge_nmi_needs_review', 'yes');
        $order->add_order_note(
          'edge+ payment outcome could not be confirmed because the gateway returned an unexpected HTTP response. ' .
          'Trace ID: ' . $trace_id
        );
        $order->save();
        $this->record_support_event('gateway_http_error', [
          'trace_id' => $trace_id,
          'idempotency_key' => $idempotency_key,
          'http_code' => $http_code,
        ], $order);

        $this->log_event('error', 'Unexpected NMI HTTP response', [
          'trace_id'  => $trace_id,
          'idempotency_key' => $idempotency_key,
          'order_id'  => $order->get_id(),
          'http_code' => $http_code,
        ]);
        wc_add_notice($this->with_trace('We could not confirm whether the payment completed. Please do not retry; contact us and quote this reference.', $trace_id), 'error');
        return ['result' => 'failure'];
      }

      $result = [];
      if ($http_code === 429) {
        $result = ['response' => '3', 'responsetext' => $this->gateway_rate_limit_message()];
      } else {
        parse_str($raw, $result);
      foreach ($result as $value) {
        if (!is_scalar($value)) { $result = []; break; }
      }
      }
      if (empty($result) || !is_array($result)) {
        $this->attempt_stage($attempt, 'response_parse_error');
        $attempt['status'] = 'gateway_parse_error';
        $this->persist_attempt($order, $attempt);
        $order->update_meta_data('_edge_nmi_last_result', 'outcome_unknown');
        $order->update_meta_data('_edge_nmi_needs_review', 'yes');
        $order->add_order_note(
          'edge+ payment outcome could not be confirmed because the gateway response could not be parsed. ' .
          'Trace ID: ' . $trace_id
        );
        $order->save();
        $this->record_support_event('gateway_parse_error', [
          'trace_id' => $trace_id,
          'idempotency_key' => $idempotency_key,
        ], $order);

        $this->log_event('error', 'Unable to parse NMI response body', [
          'trace_id' => $trace_id,
          'idempotency_key' => $idempotency_key,
          'order_id' => $order->get_id(),
        ]);
        wc_add_notice($this->with_trace('We could not confirm whether the payment completed. Please do not retry; contact us and quote this reference.', $trace_id), 'error');
        return ['result' => 'failure'];
      }

      $nmi_response = (string) ($result['response'] ?? '');
      $text         = (string) ($result['responsetext'] ?? 'Payment failed.');
      $trans_id     = (string) ($result['transactionid'] ?? '');
      $auth_code    = (string) ($result['authcode'] ?? '');

      Edge_NMI_Verification::record_response($order, $trace_id, $result);

      if ($trans_id !== '') {
        $attempt['transaction_id'] = $trans_id;
        // Keep the most recent gateway attempt even when it was declined. Woo's
        // canonical transaction ID remains reserved for the successful payment.
        $order->update_meta_data('_edge_nmi_last_transaction_id', $trans_id);
      }

      $this->attempt_stage($attempt, 'gateway_result', [
        'nmi_response' => $nmi_response,
        'transaction_id' => $trans_id,
        'auth_code' => $auth_code,
      ]);
      $this->record_server_debug_event('gateway_result', [
        'trace_id' => $trace_id,
        'idempotency_key' => $idempotency_key,
        'http_code' => $http_code,
        'response' => $this->sanitize_gateway_response_debug($result),
      ], $order);

      $reported_amount = isset($result['amount']) ? wc_format_decimal($result['amount'], 2) : '';
      $reported_currency = isset($result['currency']) ? strtoupper(sanitize_text_field((string) $result['currency'])) : '';
      if ($nmi_response === '1' && (($reported_amount !== '' && $reported_amount !== $sale_amount)
        || ($reported_currency !== '' && $reported_currency !== $sale_currency))) {
        if ($trans_id !== '') {
          $order->set_transaction_id($trans_id);
        }
        $order->update_meta_data('_edge_nmi_last_result', 'outcome_unknown');
        $order->update_meta_data('_edge_nmi_needs_review', 'yes');
        $order->update_status('pending', 'NMI approved but the returned amount/currency did not match the WooCommerce order. Verify in NMI before taking any further payment action. Trace ID: ' . $trace_id);
        $order->save();
        wc_add_notice($this->with_trace('We could not safely confirm the payment amount. Please do not retry; contact us and quote this reference.', $trace_id), 'error');
        return ['result' => 'failure'];
      }

      if ($nmi_response === '1') {
        if ($transaction_type === 'auth') {
          $order->set_transaction_id($trans_id);
          $order->update_meta_data('_edge_nmi_authorized_amount', $sale_amount);
          $order->update_meta_data('_edge_nmi_authorized_currency', $sale_currency);
          if ($stock_check_mode) {
            $order->update_meta_data('_edge_nmi_stock_check_required', 'yes');
            $order->update_meta_data('_edge_nmi_capture_in_flight', 'no');
            $order->update_status(
              'on-hold',
              'NMI authorization approved. Stock check required before capture. Use Capture edge+ authorization if fulfilable, or Void edge+ authorization if not. Transaction ID: ' . $trans_id . '. Trace ID: ' . $trace_id
            );
          } else {
            $order->update_status(
              'on-hold',
              'NMI authorization approved. Capture required. Transaction ID: ' . $trans_id . '. Trace ID: ' . $trace_id
            );
          }
          wc_reduce_stock_levels($order_id);
        } else {
          $order->payment_complete($trans_id);
          $order->update_meta_data('_edge_nmi_captured_amount', $sale_amount);
          $order->update_meta_data('_edge_nmi_captured_currency', $sale_currency);
        }

        $attempt['status'] = ($transaction_type === 'auth') ? 'approved_auth' : 'approved_sale';
        $this->persist_attempt($order, $attempt);
        $this->append_order_signal($order, 'payment_approved', [
          'trace_id' => $trace_id,
          'transaction_type' => $transaction_type,
          'transaction_mode' => $transaction_mode,
          'stock_check_mode' => $stock_check_mode ? 'yes' : 'no',
          'transaction_id' => $trans_id,
        ]);
        $order->update_meta_data('_edge_nmi_last_result', $attempt['status']);
        $order->update_meta_data('_edge_nmi_needs_review', 'no');
        $order->save();
        $this->record_support_event('payment_approved', [
          'trace_id' => $trace_id,
          'idempotency_key' => $idempotency_key,
          'transaction_id' => $trans_id,
          'auth_code' => $auth_code,
          'transaction_type' => $transaction_type,
          'transaction_mode' => $transaction_mode,
          'stock_check_mode' => $stock_check_mode ? 'yes' : 'no',
          'final_status' => $order->get_status(),
        ], $order);

        $this->log_event('info', 'NMI approved', [
          'trace_id'       => $trace_id,
          'idempotency_key'=> $idempotency_key,
          'order_id'       => $order->get_id(),
          'transaction_id' => $trans_id,
          'auth_code'      => $auth_code,
          'transaction_type' => $transaction_type,
          'final_status'   => $order->get_status(),
        ]);

        if (!$is_express_wallet_order && function_exists('WC') && WC() && WC()->cart) {
          WC()->cart->empty_cart();
        }

        return [
          'result'   => 'success',
          'redirect' => $this->get_return_url($order),
        ];
      }

      // Explicit gateway rejections are failures. Missing responses and
      // communication/duplicate errors remain unresolved to avoid another charge.
      $rate_limited = $this->is_gateway_rate_limited($result, $http_code);
      if (!$rate_limited && !$this->is_definitive_gateway_failure($result)) {
        $attempt['status'] = 'gateway_outcome_unknown';
        $this->persist_attempt($order, $attempt);
        $order->update_meta_data('_edge_nmi_last_result', 'outcome_unknown');
        $order->update_meta_data('_edge_nmi_needs_review', 'yes');
        if (!$order->has_status('pending')) {
          $order->update_status('pending', 'NMI returned an unconfirmed response. Verify the transaction before taking payment again. Trace ID: ' . $trace_id);
        } else {
          $order->add_order_note('NMI returned an unconfirmed response. Verify the transaction before taking payment again. Trace ID: ' . $trace_id);
        }
        $order->save();
        $this->record_support_event('gateway_outcome_unknown', [
          'trace_id' => $trace_id,
          'idempotency_key' => $idempotency_key,
          'nmi_response' => $nmi_response,
          'response_code' => isset($result['response_code']) ? (string) $result['response_code'] : '',
        ], $order);
        wc_add_notice($this->with_trace('We could not confirm whether the payment completed. Please do not retry; contact us and quote this reference.', $trace_id), 'error');
        return ['result' => 'failure'];
      }

      if ($rate_limited) {
        $text = $this->gateway_rate_limit_message();
      }
      $attempt['status'] = $rate_limited ? 'rate_limited' : 'declined_or_failed';
      $this->persist_attempt($order, $attempt);
      $this->append_order_signal($order, $nmi_response === '2' ? 'payment_declined' : 'payment_failed', [
        'trace_id' => $trace_id,
        'nmi_code' => $nmi_response,
        'message' => $text,
      ]);
      $order->update_meta_data('_edge_nmi_last_result', $rate_limited ? 'rate_limited' : 'declined_or_failed');
      $order->update_meta_data('_edge_nmi_needs_review', 'no');
      $order->save();
      $order->update_status(
        'failed',
        'NMI failed. Code: ' . $nmi_response . '. Message: ' . $text . '. Trace ID: ' . $trace_id
      );
      $this->record_support_event('payment_failed', [
        'trace_id' => $trace_id,
        'idempotency_key' => $idempotency_key,
        'nmi_code' => $nmi_response,
        'message' => $text,
      ], $order);
      $this->log_event('warning', 'NMI declined/failed', [
        'trace_id'    => $trace_id,
        'idempotency_key' => $idempotency_key,
        'order_id'    => $order->get_id(),
        'nmi_code'    => $nmi_response,
        'gateway_msg' => $text,
      ]);
      $this->append_local_attempt_log([
        'type' => 'payment_failed',
        'trace_id' => $trace_id,
        'order_id' => $order->get_id(),
        'idempotency_key' => $idempotency_key,
        'message' => $text,
        'at' => gmdate('c'),
      ]);

      wc_add_notice($this->with_trace($text, $trace_id), 'error');

      return ['result' => 'failure'];
    } finally {
      $this->release_attempt_locks($lock_key, $lock);
    }
  }

  public function handle_beacon() {
    $remote_ip = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '';
    $rate_key = 'edge_nmi_beacon_rate_' . md5($remote_ip);
    $rate_count = (int) get_transient($rate_key);
    if ($rate_count >= 300) {
      status_header(429);
      echo 'rate_limited';
      exit;
    }
    set_transient($rate_key, $rate_count + 1, MINUTE_IN_SECONDS);

    $raw = file_get_contents('php://input');
    if (!is_string($raw)) {
      $raw = '';
    }
    if (strlen($raw) > self::MAX_ENDPOINT_BODY_BYTES) {
      status_header(413);
      echo 'payload_too_large';
      exit;
    }

    $payload = [];
    $decoded = json_decode($raw, true);
    if (is_array($decoded)) {
      $payload = $decoded;
    } elseif (!empty($_POST)) {
      $payload = wc_clean(wp_unslash($_POST));
    }

    $nonce = isset($payload['nonce']) ? sanitize_text_field((string) $payload['nonce']) : '';
    if ($nonce === '' || !wp_verify_nonce($nonce, 'edge_nmi_beacon')) {
      status_header(401);
      echo 'invalid_nonce';
      exit;
    }

    if ($this->get_option('debug') !== 'yes') {
      status_header(202);
      echo 'accepted';
      exit;
    }

    $trace_id = isset($payload['trace_id']) ? sanitize_text_field((string) $payload['trace_id']) : $this->new_trace_id();
    $entry = [
      'type' => 'beacon',
      'trace_id' => $trace_id,
      'stage' => isset($payload['stage']) ? sanitize_text_field((string) $payload['stage']) : '',
      'message' => isset($payload['message']) ? sanitize_text_field((string) $payload['message']) : '',
      'context' => $this->sanitize_beacon_context($payload),
      'at' => gmdate('c'),
    ];
    $order = $this->find_order_for_support_event($trace_id, $entry['context']);
    if ($order instanceof WC_Order) {
      $entry['order_id'] = $order->get_id();
      $this->append_order_signal($order, 'frontend_' . ($entry['stage'] !== '' ? $entry['stage'] : 'beacon'), [
        'trace_id' => $trace_id,
        'message' => $entry['message'],
        'context' => $entry['context'],
      ]);
    }
    $this->append_local_attempt_log($entry);

    status_header(202);
    echo 'accepted';
    exit;
  }

  public function handle_webhook() {
    $remote_ip = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '';

    if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? '')) !== 'POST') {
      status_header(405);
      echo 'method_not_allowed';
      exit;
    }

    $raw = file_get_contents('php://input');
    if (!is_string($raw)) {
      $raw = '';
    }
    if (strlen($raw) > self::MAX_ENDPOINT_BODY_BYTES) {
      status_header(413);
      echo 'payload_too_large';
      exit;
    }

    $payload = $this->read_webhook_payload($raw);
    $trace_id = isset($payload['merchant_defined_field_1']) ? sanitize_text_field((string) $payload['merchant_defined_field_1']) : $this->new_trace_id();

    if (!$this->verify_webhook_signature($raw, $payload)) {
      // Authenticate first so invalid traffic cannot consume the allowance
      // used by legitimate gateway deliveries sharing the same source IP.
      if ($this->invalid_webhook_rate_limited($remote_ip)) {
        status_header(429);
        echo 'rate_limited';
        exit;
      }
      $this->append_webhook_history([
        'trace_id' => $trace_id,
        'result' => 'invalid_signature',
        'order_id' => 0,
        'context' => [
          'remote_ip' => $remote_ip,
          'reason' => $this->last_webhook_signature_failure,
        ],
      ]);
      $this->log_event('warning', 'Webhook signature verification failed', [
        'trace_id' => $trace_id,
        'remote_ip' => $remote_ip,
        'reason' => $this->last_webhook_signature_failure,
      ]);
      status_header(401);
      echo 'invalid_signature';
      exit;
    }

    $is_signed_self_test = (
      isset($payload['event_type'])
      && (string) $payload['event_type'] === 'edge.webhook.test'
      && isset($payload['edge_nmi_test'])
      && (string) $payload['edge_nmi_test'] === '1'
    );
    if ($is_signed_self_test) {
      $this->append_webhook_history([
        'trace_id' => $trace_id,
        'result' => 'test_verified',
        'order_id' => 0,
        'context' => [
          'remote_ip' => $remote_ip,
          'non_financial' => 'yes',
        ],
      ]);
      $this->append_local_attempt_log([
        'type' => 'webhook_self_test_verified',
        'trace_id' => $trace_id,
        'at' => gmdate('c'),
      ]);
      $this->log_event('info', 'Signed webhook self-test verified', [
        'trace_id' => $trace_id,
        'remote_ip' => $remote_ip,
      ]);
      status_header(200);
      echo 'test_verified';
      exit;
    }

    if (!preg_match(self::WEBHOOK_EVENT_PATTERN, (string) ($payload['event_type'] ?? ''))) {
      status_header(200);
      echo 'ignored_event_type';
      exit;
    }

    $order = $this->find_order_for_webhook($payload);
    if (!$order) {
      $this->append_webhook_history([
        'trace_id' => $trace_id,
        'result' => 'order_not_found',
        'order_id' => 0,
        'context' => [
          'payload_orderid' => isset($payload['orderid']) ? (string) $payload['orderid'] : (isset($payload['order_id']) ? (string) $payload['order_id'] : ''),
          'payload_transactionid' => isset($payload['transactionid']) ? (string) $payload['transactionid'] : (isset($payload['transaction_id']) ? (string) $payload['transaction_id'] : ''),
          'payload_invoice_num' => isset($payload['invoice_num']) ? (string) $payload['invoice_num'] : '',
        ],
      ]);
      $this->record_support_event('webhook_order_not_found', [
        'trace_id' => $trace_id,
        'payload_orderid' => isset($payload['orderid']) ? (string) $payload['orderid'] : (isset($payload['order_id']) ? (string) $payload['order_id'] : ''),
        'payload_transactionid' => isset($payload['transactionid']) ? (string) $payload['transactionid'] : (isset($payload['transaction_id']) ? (string) $payload['transaction_id'] : ''),
        'payload_invoice_num' => isset($payload['invoice_num']) ? (string) $payload['invoice_num'] : '',
        'payload_trace' => isset($payload['merchant_defined_field_1']) ? (string) $payload['merchant_defined_field_1'] : '',
        'payload_idempotency' => isset($payload['merchant_defined_field_2']) ? (string) $payload['merchant_defined_field_2'] : '',
      ]);
      $this->log_event('warning', 'Webhook order not found', [
        'trace_id' => $trace_id,
        'payload_orderid' => isset($payload['orderid']) ? (string) $payload['orderid'] : (isset($payload['order_id']) ? (string) $payload['order_id'] : ''),
      ]);
      status_header(202);
      echo 'accepted_no_order';
      exit;
    }

    $result = $this->process_webhook_event($order->get_id(), $payload, $trace_id);
    status_header($result['status']);
    echo $result['body'];
    exit;
  }

  private function process_webhook_event($order_id, $payload, $trace_id) {
    $lock_key = 'edge_nmi_lock_' . $order_id;
    // NMI retries a non-200 response. Use the same order guard as financial
    // requests so a callback cannot interleave with their result commits.
    if (!($lock = $this->acquire_attempt_lock($lock_key, $trace_id))) {
      return ['status' => 503, 'body' => 'event_processing'];
    }
    try {
      $event_id = (string) ($payload['event_id'] ?? $this->get_header_value('event-id'));
      $event_seen = $event_id === '' ? '' : 'edge_nmi_webhook_seen_' . hash('sha256', $event_id);
      if ($event_seen !== '' && get_transient($event_seen)) {
        return ['status' => 200, 'body' => 'duplicate_event'];
      }
      $order = $this->read_current_order($order_id);
      if (!$order instanceof WC_Order || !$this->webhook_payload_matches_order($order, $payload, true)) {
        return ['status' => 202, 'body' => 'accepted_no_order'];
      }
      $order->update_meta_data('_edge_nmi_last_webhook_at', gmdate('c'));
      $order->update_meta_data('_edge_nmi_last_webhook_trace', $trace_id);
      $order->save_meta_data();
      $result = $this->apply_webhook_reconciliation($order, $payload, $trace_id);
      if ($event_seen !== '') set_transient($event_seen, 1, 90 * DAY_IN_SECONDS);
      $this->append_webhook_history(['trace_id' => $trace_id, 'result' => $result, 'order_id' => $order_id]);
      $this->record_support_event('webhook_processed', ['trace_id' => $trace_id, 'result' => $result], $order);
      return ['status' => 200, 'body' => 'ok'];
    } finally {
      $this->release_attempt_locks($lock_key, $lock);
    }
  }

  public function can_cancel_unpaid_order($cancel, $order) {
    // Core's stock timeout must not retire a payment whose outcome is unknown.
    return $order instanceof WC_Order && $order->get_payment_method() === $this->id
      && $this->has_unresolved_payment_result($order) ? false : $cancel;
  }

  private function new_trace_id() {
    if (function_exists('wp_generate_uuid4')) {
      $uuid = wp_generate_uuid4();
      if (is_string($uuid) && $uuid !== '') {
        return 'EDGE-' . strtoupper(substr(str_replace('-', '', $uuid), 0, 12));
      }
    }

    return 'EDGE-' . strtoupper(substr(md5(uniqid((string) wp_rand(), true)), 0, 12));
  }

  private function with_trace($message, $trace_id) {
    return $message . ' Reference: ' . $trace_id;
  }

  private function resolve_trace_id() {
    $candidate = isset($_POST['edge_nmi_client_trace']) ? wc_clean(wp_unslash($_POST['edge_nmi_client_trace'])) : '';
    if (is_string($candidate) && preg_match('/^EDGE-[A-Z0-9-]{6,40}$/', $candidate)) {
      return $candidate;
    }

    return $this->new_trace_id();
  }

  private function build_idempotency_key($order, $token) {
    $base = implode('|', [
      (string) $order->get_id(),
      (string) wc_format_decimal($order->get_total(), 2),
      (string) $order->get_currency(),
      (string) $token,
    ]);

    return 'EDGEI-' . strtoupper(substr(hash('sha256', $base), 0, 20));
  }

  private function can_capture_authorization($order) {
    return $order instanceof WC_Order
      && $order->get_payment_method() === $this->id
      && $order->has_status('on-hold')
      && (string) $order->get_meta('_edge_nmi_last_result', true) === 'approved_auth'
      && !in_array((string) $order->get_meta('_edge_nmi_followup_state', true), ['in_flight', 'outcome_unknown', 'approved_pending_local_commit', 'manual_review'], true)
      && (string) $order->get_meta('_edge_nmi_capture_in_flight', true) !== 'unknown'
      && $this->get_order_transaction_id($order) !== '';
  }

  private function can_void_authorization($order) {
    return $order instanceof WC_Order
      && $order->get_payment_method() === $this->id
      && $order->has_status('on-hold')
      && (string) $order->get_meta('_edge_nmi_last_result', true) === 'approved_auth'
      && !in_array((string) $order->get_meta('_edge_nmi_followup_state', true), ['in_flight', 'outcome_unknown', 'approved_pending_local_commit', 'manual_review'], true)
      && $this->get_order_transaction_id($order) !== '';
  }

  private function get_transaction_mode() {
    $mode = (string) $this->get_option('transaction_type', 'sale');
    return in_array($mode, ['sale', 'auth'], true) ? $mode : 'sale';
  }

  private function is_stock_check_mode_enabled() {
    return $this->get_option('stock_check_mode', 'no') === 'yes';
  }

  private function capture_authorized_order($order, $source = 'manual') {
    $lock_key = 'edge_nmi_lock_' . $order->get_id();
    if (!($lock = $this->acquire_attempt_lock($lock_key, $this->new_trace_id(), 300))) {
      return new WP_Error('edge_nmi_operation_in_flight', 'Another gateway action is already being processed for this order.');
    }
    try {
      $order = $this->read_current_order($order->get_id());
      if (!$this->can_capture_authorization($order)) {
        return new WP_Error('edge_nmi_capture_not_eligible', 'This order is not eligible for edge+ capture.');
      }

      if ((string) $order->get_meta('_edge_nmi_capture_in_flight', true) === 'yes') {
        return new WP_Error('edge_nmi_capture_in_flight', 'Capture is already in progress for this order.');
      }

      $authorized_currency = strtoupper((string) $order->get_meta('_edge_nmi_authorized_currency', true));
      if ($authorized_currency !== '' && $authorized_currency !== strtoupper((string) $order->get_currency())) {
        $order->update_meta_data('_edge_nmi_needs_review', 'yes');
        $order->save();
        return new WP_Error('edge_nmi_capture_currency_mismatch', 'Capture blocked: the order currency differs from the original authorization. Verify the gateway transaction before proceeding.');
      }
      // Capture the current payable balance, including staff edits to On-hold orders.
      // NMI determines whether this amount can be captured against the authorization.
      $pre_capture_refund_total = max(0, (float) $order->get_total_refunded());
      $amount = max(0, (float) $order->get_total() - $pre_capture_refund_total);
      if ($amount <= 0) {
        return new WP_Error('edge_nmi_capture_zero_amount', 'This order has no remaining authorized amount to capture.');
      }

      $order->update_meta_data('_edge_nmi_capture_in_flight', 'yes');
      // Persist before sending so a signed callback can reconcile a lost capture
      // response using the same adjustment snapshot as the submitted amount.
      $capture_adjustments = [];
      foreach ($order->get_refunds() as $refund) {
        $capture_adjustments[$refund->get_id()] = wc_format_decimal($refund->get_amount(), 2);
      }
      $order->update_meta_data('_edge_nmi_capture_refund_adjustments', $capture_adjustments);
      $order->save();

      $result = $this->submit_followup_transaction($order, 'capture', $amount);
      $order = $this->read_current_order($order->get_id());
      if (is_wp_error($result)) {
        $is_unknown = $this->has_unresolved_followup($order);
        $order->update_meta_data('_edge_nmi_capture_in_flight', $is_unknown ? 'unknown' : 'no');
        if ($is_unknown) {
          $order->update_meta_data('_edge_nmi_needs_review', 'yes');
        }
        $order->save();
        return $result;
      }

      $trace_id = $result['trace_id'];
      $transaction_id = $result['transaction_id'] !== '' ? $result['transaction_id'] : $this->get_order_transaction_id($order);
      $note_prefix = 'NMI authorization captured.';

      $order->set_transaction_id($transaction_id);
      if (!$order->is_paid()) $order->payment_complete($transaction_id);

      $order->add_order_note($note_prefix . ' Trace ID: ' . $trace_id);

      $order->update_meta_data('_edge_nmi_last_result', 'approved_sale');
      $order->update_meta_data('_edge_nmi_followup_state', 'resolved');
      $order->update_meta_data('_edge_nmi_capture_in_flight', 'no');
      $order->update_meta_data('_edge_nmi_capture_source', $source);
      // Persist the amount actually submitted to NMI, which can be below the
      // original authorization after a partial capture. Refund limits must use
      // the captured amount, not the larger authorization or mutable order total.
      $order->update_meta_data('_edge_nmi_captured_amount', wc_format_decimal($amount, 2));
      $order->update_meta_data('_edge_nmi_captured_currency', strtoupper((string) $order->get_currency()));
      $order->update_meta_data('_edge_nmi_stock_check_required', 'no');
      $order->update_meta_data('_edge_nmi_needs_review', 'no');
      $order->save();

      $this->append_order_signal($order, 'authorization_captured', [
        'trace_id' => $trace_id,
        'source' => $source,
        'transaction_id' => $transaction_id,
        'amount' => wc_format_decimal($amount, 2),
      ]);
      $this->record_support_event('authorization_captured', [
        'trace_id' => $trace_id,
        'source' => $source,
        'transaction_id' => $transaction_id,
        'amount' => wc_format_decimal($amount, 2),
      ], $order);

      return $result;
    } finally {
      $this->release_attempt_locks($lock_key, $lock);
    }
  }

  private function get_private_api_key() {
    $is_test = ($this->get_option('test_mode') === 'yes');

    return $is_test
      ? (string) $this->get_option('api_key_test')
      : (string) $this->get_option('api_key_live');
  }

  private function get_order_transaction_id($order) {
    if (!$order instanceof WC_Order) {
      return '';
    }

    return trim((string) $order->get_transaction_id());
  }

  private function submit_followup_transaction($order, $type, $amount = null) {
    if (!$order instanceof WC_Order) {
      return new WP_Error('edge_nmi_invalid_order', 'Transaction failed: order not found.');
    }

    $transaction_id = $this->get_order_transaction_id($order);
    if ($transaction_id === '') {
      return new WP_Error('edge_nmi_missing_transaction_id', 'Transaction failed: missing original transaction ID.');
    }

    $api_key = $this->get_private_api_key();
    if ($api_key === '') {
      return new WP_Error('edge_nmi_missing_api_key', 'Transaction failed: missing API key.');
    }

    $trace_id = $this->new_trace_id();
    if (in_array((string) $order->get_meta('_edge_nmi_followup_state', true), ['in_flight', 'outcome_unknown', 'approved_pending_local_commit', 'manual_review'], true)) {
      return new WP_Error('edge_nmi_followup_unresolved', 'A previous gateway action has an unresolved outcome. Verify it in NMI before retrying.');
    }
    $order->update_meta_data('_edge_nmi_followup_state', 'in_flight');
    $order->update_meta_data('_edge_nmi_followup_action', sanitize_key((string) $type));
    $order->update_meta_data('_edge_nmi_followup_trace_id', $trace_id);
    $order->update_meta_data('_edge_nmi_followup_amount', $amount === null ? '' : wc_format_decimal($amount, 2));
    $order->save();
    $endpoint = 'https://secure.networkmerchants.com/api/transact.php';
    $auth_timeout = (int) $this->get_option('auth_timeout_seconds', '45');
    if ($auth_timeout < 15) $auth_timeout = 15;
    if ($auth_timeout > 90) $auth_timeout = 90;

    $body = [
      'security_key' => $api_key,
      'type' => $type,
      'transactionid' => $transaction_id,
      'orderid' => (string) $order->get_id(),
      'merchant_defined_field_1' => $trace_id,
    ];

    if ($amount !== null) {
      $body['amount'] = wc_format_decimal($amount, 2);
    }

    $processor_id = (string) $this->get_option('processor_id');
    if ($processor_id !== '') {
      $body['processor_id'] = $processor_id;
    }

    $this->log_event('debug', 'Starting NMI follow-up transaction', [
      'trace_id' => $trace_id,
      'order_id' => $order->get_id(),
      'type' => $type,
      'amount' => $body['amount'] ?? null,
      'transaction_id' => $transaction_id,
    ]);
    $this->record_server_debug_event('followup_request_prepared', [
      'trace_id' => $trace_id,
      'request' => $this->sanitize_gateway_request_debug($body),
      'timeout' => $auth_timeout,
    ], $order);

    $response = wp_remote_post($endpoint, [
      'timeout'   => $auth_timeout,
      'headers'   => [
        'Content-Type' => 'application/x-www-form-urlencoded; charset=utf-8',
      ],
      'body'      => $body,
      'sslverify' => true,
    ]);

    $current = $this->read_current_order($order->get_id());
    $confirmed = $current->get_meta('_edge_nmi_confirmed_result', true);
    if (is_array($confirmed) && ($confirmed['trace_id'] ?? '') === $trace_id
      && ($confirmed['action'] ?? '') === $type) {
      $approved = ($confirmed['outcome'] ?? '') === 'success';
      $this->finish_followup_attempt($current, $approved ? 'approved_pending_local_commit' : 'resolved');
      return $approved
        ? ['trace_id' => $trace_id, 'transaction_id' => (string) ($confirmed['transaction_id'] ?? ''), 'text' => 'Confirmed by NMI webhook', 'raw' => []]
        : new WP_Error('edge_nmi_gateway_error', $this->with_trace('NMI confirmed that this gateway action failed.', $trace_id));
    }

    if (is_wp_error($response)) {
      $this->finish_followup_attempt($order, 'outcome_unknown');
      $order->update_meta_data('_edge_nmi_needs_review', 'yes');
      $order->save();
      $this->record_server_debug_event('followup_transport_error', [
        'trace_id' => $trace_id,
        'type' => $type,
        'error' => $response->get_error_message(),
      ], $order);
      $this->log_event('error', 'NMI follow-up transport error', [
        'trace_id' => $trace_id,
        'order_id' => $order->get_id(),
        'type' => $type,
        'error' => $response->get_error_message(),
      ]);
      return new WP_Error('edge_nmi_transport_error', 'Transaction failed: ' . $response->get_error_message());
    }

    $http_code = (int) wp_remote_retrieve_response_code($response);
    $raw = (string) wp_remote_retrieve_body($response);
    $this->record_server_debug_event('followup_response_received', [
      'trace_id' => $trace_id,
      'type' => $type,
      'http_code' => $http_code,
      'body_bytes' => strlen($raw),
    ], $order);
    if ($http_code !== 429 && ($http_code < 200 || $http_code >= 300 || $raw === '')) {
      $this->finish_followup_attempt($order, 'outcome_unknown');
      $order->update_meta_data('_edge_nmi_needs_review', 'yes');
      $order->save();
      $this->log_event('error', 'Unexpected NMI follow-up HTTP response', [
        'trace_id' => $trace_id,
        'order_id' => $order->get_id(),
        'type' => $type,
        'http_code' => $http_code,
      ]);
      return new WP_Error('edge_nmi_http_error', 'Transaction failed: invalid gateway response.');
    }

    $result = [];
    if ($http_code === 429) {
      $result = ['response' => '3', 'responsetext' => $this->gateway_rate_limit_message()];
    } else {
      parse_str($raw, $result);
      foreach ($result as $value) {
        if (!is_scalar($value)) { $result = []; break; }
      }
    }
    if (empty($result) || !is_array($result)) {
      $this->finish_followup_attempt($order, 'outcome_unknown');
      $order->update_meta_data('_edge_nmi_needs_review', 'yes');
      $order->save();
      $this->log_event('error', 'Unable to parse NMI follow-up response', [
        'trace_id' => $trace_id,
        'order_id' => $order->get_id(),
        'type' => $type,
      ]);
      return new WP_Error('edge_nmi_parse_error', 'Transaction failed: unreadable gateway response.');
    }

    $nmi_response = (string) ($result['response'] ?? '');
    $text = (string) ($result['responsetext'] ?? 'Transaction failed.');
    $new_transaction_id = (string) ($result['transactionid'] ?? '');
    $this->record_server_debug_event('followup_gateway_result', [
      'trace_id' => $trace_id,
      'type' => $type,
      'http_code' => $http_code,
      'response' => $this->sanitize_gateway_response_debug($result),
    ], $order);

    if ($nmi_response !== '1') {
      $explicit_decline = $this->is_explicit_gateway_decline($nmi_response);
      $rate_limited = $this->is_gateway_rate_limited($result, $http_code);
      $definitive_failure = $rate_limited || $this->is_definitive_gateway_failure($result);
      $this->finish_followup_attempt($order, $definitive_failure ? 'resolved' : 'outcome_unknown');
      if (!$definitive_failure) {
        $order->update_meta_data('_edge_nmi_needs_review', 'yes');
        $order->save();
      }
      $this->log_event('warning', 'NMI follow-up declined/failed', [
        'trace_id' => $trace_id,
        'order_id' => $order->get_id(),
        'type' => $type,
        'gateway_msg' => $text,
        'nmi_code' => $nmi_response,
      ]);
      return new WP_Error(
        $rate_limited ? 'edge_nmi_rate_limited' : ($explicit_decline ? 'edge_nmi_declined' : ($definitive_failure ? 'edge_nmi_gateway_error' : 'edge_nmi_outcome_unknown')),
        $definitive_failure
          ? $this->with_trace($rate_limited ? $this->gateway_rate_limit_message() : $text, $trace_id)
          : $this->with_trace('Gateway response did not confirm the transaction outcome. Verify it in NMI before retrying.', $trace_id)
      );
    }

    $this->finish_followup_attempt($order, 'approved_pending_local_commit');
    return [
      'trace_id' => $trace_id,
      'transaction_id' => $new_transaction_id,
      'text' => $text,
      'raw' => $result,
    ];
  }

  private function finish_followup_attempt($order, $state) {
    $order->update_meta_data('_edge_nmi_followup_state', (string) $state);
    $order->save_meta_data();
  }

  private function is_definitive_gateway_failure($result) {
    $response = (string) ($result['response'] ?? '');
    if ($response === '2') return true;
    // NMI's documented rejection/configuration/input/unsupported-feature codes.
    // 400/420/421/430 do not establish a safe new attempt.
    return $response === '3' && in_array((string) ($result['response_code'] ?? ''), [
      '300', '301', '410', '411', '440', '441', '460', '461',
    ], true);
  }

  private function is_gateway_rate_limited($result, $http_code) {
    return (int) $http_code === 429
      || ((string) ($result['response'] ?? '') === '3' && (string) ($result['response_code'] ?? '') === '301');
  }

  private function gateway_rate_limit_message() {
    return 'The payment service is temporarily rate limited. Please wait before trying again.';
  }

  private function invalid_webhook_rate_limited($remote_ip) {
    // Fixed one-minute bucket. Expiry is not extended into the next bucket.
    // This best-effort limiter applies only to unauthenticated deliveries.
    $bucket = (int) floor(time() / MINUTE_IN_SECONDS);
    $key = 'edge_nmi_wh_invalid_' . md5((string) $remote_ip . ':' . $bucket);
    $count = (int) get_transient($key);
    if ($count >= 120) {
      return true;
    }
    set_transient($key, $count + 1, MINUTE_IN_SECONDS);
    return false;
  }

  private function is_explicit_gateway_decline($response) {
    return (string) $response === '2';
  }

  private function get_prior_refund_total($order, $current_refund_amount) {
    if (!$order instanceof WC_Order) {
      return 0;
    }

    $recorded_refund_total = max(0, (float) $order->get_total_refunded());
    $current_refund_amount = max(0, (float) $current_refund_amount);

    return max(0, $recorded_refund_total - $current_refund_amount);
  }

  private function should_void_full_refund($amount, $remaining, $has_prior_refund) {
    return !$has_prior_refund
      && (int) round((float) $amount * 100) === (int) round((float) $remaining * 100);
  }

  private function has_unresolved_payment_result($order) {
    if (!$order instanceof WC_Order) {
      return false;
    }

    return in_array((string) $order->get_meta('_edge_nmi_last_result', true), [
      'in_flight',
      'outcome_unknown',
      'approved_auth',
      'auth_unknown',
      'capture_unknown',
      'void_unknown',
    ], true);
  }

  private function has_unresolved_followup($order) {
    return $order instanceof WC_Order
      && in_array((string) $order->get_meta('_edge_nmi_followup_state', true), [
        'in_flight',
        'outcome_unknown',
        'approved_pending_local_commit',
        'manual_review',
      ], true);
  }

  private function webhook_correlates_checkout_attempt($order, $payload, $action) {
    // Only a result for the currently unresolved checkout may retire its hold.
    // An auth approval or a pending capture/void/refund is a different state.
    if (!$order instanceof WC_Order || $order->is_paid()
      || !in_array((string) ($payload['event_type'] ?? ''), ['transaction.' . $action . '.success', 'transaction.' . $action . '.failure'], true)
      || ((string) ($payload['event_type'] ?? '') === 'transaction.' . $action . '.failure' && (string) ($payload['response'] ?? '') === '1')
      || !in_array((string) $order->get_meta('_edge_nmi_last_result', true), [
      'in_flight', 'outcome_unknown', 'auth_unknown',
    ], true)) {
      return false;
    }
    $expected_action = (string) $order->get_meta('_edge_nmi_last_transaction_type', true);
    if ($expected_action !== '' && $expected_action !== $action) {
      return false;
    }
    $matched = false;
    foreach ([
      'merchant_defined_field_1' => '_edge_nmi_last_trace_id',
      'merchant_defined_field_2' => '_edge_nmi_last_idempotency_key',
    ] as $field => $meta) {
      $provided = isset($payload[$field]) ? (string) $payload[$field] : '';
      if ($provided === '') {
        continue;
      }
      $expected = (string) $order->get_meta($meta, true);
      if ($expected === '' || !hash_equals($expected, $provided)) {
        return false;
      }
      $matched = true;
    }
    return $matched && $this->webhook_payload_amount_currency_match_order($order, $payload);
  }

  private function read_current_order($order_id) {
    clean_post_cache($order_id);
    $store = WC_Data_Store::load('order');
    if (method_exists($store->get_current_class_name(), 'clear_cached_data')) {
      $store->clear_cached_data([$order_id]);
    }
    wc_get_container()->get(\Automattic\WooCommerce\Caches\OrderCache::class)->remove($order_id);
    $order = wc_get_order($order_id);
    if ($order instanceof WC_Order) $order->read_meta_data(true);
    return $order;
  }

  private function existing_checkout_result($order) {
    if ($order->is_paid() || (string) $order->get_meta('_edge_nmi_last_result', true) === 'approved_auth') {
      return ['result' => 'success', 'redirect' => $this->get_return_url($order)];
    }
    if ($this->has_unresolved_payment_result($order) || $this->has_unresolved_followup($order)) {
      $order->update_meta_data('_edge_nmi_needs_review', 'yes');
      $order->save_meta_data();
      wc_add_notice($this->with_trace('We could not confirm the previous payment attempt. Please contact us before trying again.', (string) $order->get_meta('_edge_nmi_last_trace_id', true)), 'error');
      return ['result' => 'failure'];
    }
    return null;
  }

  private function confirmed_checkout_result($order_id, $trace_id) {
    $current = $this->read_current_order($order_id);
    $confirmed = $current instanceof WC_Order ? $current->get_meta('_edge_nmi_confirmed_result', true) : [];
    if (!$current instanceof WC_Order
      || (string) $current->get_meta('_edge_nmi_last_trace_id', true) !== $trace_id
      || !is_array($confirmed) || ($confirmed['trace_id'] ?? '') !== $trace_id
      || ($confirmed['action'] ?? '') !== (string) $current->get_meta('_edge_nmi_last_transaction_type', true)) return null;
    $result = (string) $current->get_meta('_edge_nmi_last_result', true);
    if (($confirmed['outcome'] ?? '') === 'success' && (($result === 'approved_sale' && $current->is_paid()) || $result === 'approved_auth')) {
      if (function_exists('WC') && WC() && WC()->cart) WC()->cart->empty_cart();
      return ['result' => 'success', 'redirect' => $this->get_return_url($current)];
    }
    if (($confirmed['outcome'] ?? '') === 'failure' && $result === 'declined_or_failed' && !$current->is_paid()) {
      wc_add_notice($this->with_trace('The gateway confirmed that this payment attempt failed. Please check your payment details before trying again.', $trace_id), 'error');
      return ['result' => 'failure'];
    }
    return null;
  }

  private function webhook_correlates_pending_followup($order, $payload, $event_type) {
    if (!$order instanceof WC_Order || !is_array($payload)) {
      return false;
    }

    $event_action = '';
    if (preg_match('/^transaction\\.(capture|void|refund)\\./', (string) $event_type, $matches)) {
      $event_action = $matches[1];
    }
    $expected_action = (string) $order->get_meta('_edge_nmi_followup_action', true);
    $expected_trace = (string) $order->get_meta('_edge_nmi_followup_trace_id', true);
    $event_trace = isset($payload['merchant_defined_field_1'])
      ? sanitize_text_field((string) $payload['merchant_defined_field_1'])
      : (isset($payload['trace_id']) ? sanitize_text_field((string) $payload['trace_id']) : '');

    return $event_action !== ''
      && $event_action === $expected_action
      && $expected_trace !== ''
      && $event_trace !== ''
      && hash_equals($expected_trace, $event_trace);
  }

  private function release_attempt_locks($key, $lock) {
    global $wpdb;
    // Match the exact acquisition, so a delayed worker cannot delete a new lease.
    $key = sanitize_key((string) $key);
    if ($key === '' || !is_string($lock) || $lock === '') return;
    $deleted = $wpdb->query($wpdb->prepare(
      "DELETE FROM {$wpdb->options} WHERE option_name = %s AND BINARY option_value = %s",
      $key, $lock
    ));
    if ($deleted === 1) {
      wp_cache_delete($key, 'options');
      wp_cache_delete('notoptions', 'options');
    }
  }

  private function acquire_attempt_lock($key, $owner, $ttl = 300) {
    global $wpdb;
    $key = sanitize_key((string) $key);
    if ($key === '') return false;
    // A trace can be reused by a browser/webhook retry; each lease is unique.
    $lock = maybe_serialize([
      'owner' => sanitize_text_field((string) $owner),
      'expires_at' => time() + max(60, (int) $ttl),
      'token' => $this->new_trace_id(),
    ]);
    // Read the database directly: a worker's options cache may contain an old lease.
    $existing = $wpdb->get_var($wpdb->prepare(
      "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $key
    ));
    if ($existing === null) {
      $acquired = $wpdb->query($wpdb->prepare(
        "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
        $key, $lock
      ));
    } else {
      $lease = maybe_unserialize($existing);
      if (!is_array($lease) || (int) ($lease['expires_at'] ?? 0) > time()) return false;
      // Replace only the expired lease we read, never a concurrent replacement.
      $acquired = $wpdb->query($wpdb->prepare(
        "UPDATE {$wpdb->options} SET option_value = %s, autoload = 'no' WHERE option_name = %s AND BINARY option_value = %s",
        $lock, $key, $existing
      ));
    }
    if ($acquired !== 1) return false;
    wp_cache_delete($key, 'options');
    wp_cache_delete('notoptions', 'options');
    return $lock;
  }

  private function sanitize_optional_gateway_field($value, $pattern, $max_length) {
    $value = is_string($value) ? trim($value) : '';
    if ($value === '') {
      return '';
    }

    if (strlen($value) > (int) $max_length) {
      return null;
    }

    return preg_match($pattern, $value) ? $value : null;
  }

  private function read_frontend_timeline() {
    if ($this->get_option('debug') !== 'yes') return [];
    $raw = isset($_POST['edge_nmi_attempt_timeline']) ? wp_unslash($_POST['edge_nmi_attempt_timeline']) : '';
    if (!is_string($raw) || $raw === '') {
      return [];
    }

    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
      return [];
    }

    $timeline = [];
    foreach ($decoded as $item) {
      if (!is_array($item) || empty($item['stage']) || !is_string($item['stage'])) {
        continue;
      }

      $timeline[] = $this->sanitize_frontend_timeline_entry($item);
      if (count($timeline) >= 25) {
        break;
      }
    }

    return $timeline;
  }

  private function sanitize_frontend_timeline_entry($item) {
    $entry = [
      'stage' => sanitize_key(substr((string) $item['stage'], 0, 80)),
    ];

    if (!empty($item['at']) && is_string($item['at'])) {
      $entry['at'] = sanitize_text_field(substr((string) $item['at'], 0, 40));
    }

    if (!empty($item['context']) && is_array($item['context'])) {
      $entry['context'] = $this->sanitize_nested_array($item['context'], 8);
    }

    return $entry;
  }

  private function attempt_stage(&$attempt, $stage, $context = []) {
    if (!is_array($attempt) || !isset($attempt['stages']) || !is_array($attempt['stages'])) {
      return;
    }

    $entry = [
      'stage' => (string) $stage,
      'at'    => gmdate('c'),
    ];
    if (is_array($context) && !empty($context)) {
      $entry['context'] = $context;
    }

    $attempt['stages'][] = $entry;
  }

  private function persist_attempt($order, $attempt) {
    if ($this->get_option('debug') !== 'yes') return;
    if (!is_object($order) || !method_exists($order, 'get_meta')) {
      return;
    }

    $attempts = $order->get_meta('_edge_nmi_attempts', true);
    if (!is_array($attempts)) {
      $attempts = [];
    }

    $attempts[] = $attempt;
    if (count($attempts) > 20) {
      $attempts = array_slice($attempts, -20);
    }

    $order->update_meta_data('_edge_nmi_attempts', $attempts);
    $order->save_meta_data();
  }

  private function record_support_event($type, $context = [], $order = null) {
    $entry = [
      'type' => sanitize_key((string) $type),
      'at' => gmdate('c'),
    ];

    if ($order instanceof WC_Order) {
      $entry['order_id'] = $order->get_id();
    }

    if (is_array($context)) {
      if (isset($context['trace_id'])) {
        $entry['trace_id'] = sanitize_text_field((string) $context['trace_id']);
      }
      if (isset($context['idempotency_key'])) {
        $entry['idempotency_key'] = sanitize_text_field((string) $context['idempotency_key']);
      }
      if (!empty($context)) {
        $entry['context'] = $this->sanitize_nested_array($context, 12);
      }
    }

    $this->append_local_attempt_log($entry);
  }

  private function record_server_debug_event($type, $context = [], $order = null) {
    if ($this->get_option('debug') !== 'yes') return;
    $entry = [
      'type' => sanitize_key((string) $type),
      'at' => gmdate('c'),
    ];

    if ($order instanceof WC_Order) {
      $entry['order_id'] = $order->get_id();
    } elseif (is_array($context) && !empty($context['order_id'])) {
      $entry['order_id'] = absint($context['order_id']);
    }

    if (is_array($context)) {
      if (isset($context['trace_id'])) {
        $entry['trace_id'] = sanitize_text_field((string) $context['trace_id']);
      }
      if (isset($context['idempotency_key'])) {
        $entry['idempotency_key'] = sanitize_text_field((string) $context['idempotency_key']);
      }
      $entry['context'] = $this->sanitize_server_debug_context($context);
    }

    $logs = get_option('edge_nmi_server_debug_log', []);
    if (!is_array($logs)) {
      $logs = [];
    }

    $logs[] = $entry;
    if (count($logs) > 200) {
      $logs = array_slice($logs, -200);
    }

    update_option('edge_nmi_server_debug_log', $logs, false);
  }

  private function get_server_debug_log() {
    $logs = get_option('edge_nmi_server_debug_log', []);
    return is_array($logs) ? $logs : [];
  }

  private function sanitize_server_debug_context($context) {
    if (!is_array($context)) {
      return [];
    }

    $safe = [];
    $allowed_keys = [
      'trace_id',
      'idempotency_key',
      'order_id',
      'amount',
      'currency',
      'remote_ip',
      'email',
      'request',
      'response',
      'timeout',
      'http_code',
      'body_bytes',
      'error',
      'type',
    ];

    foreach ($allowed_keys as $key) {
      if (!array_key_exists($key, $context)) {
        continue;
      }

      if ($key === 'request' && is_array($context[$key])) {
        $safe[$key] = $this->sanitize_server_debug_nested_value($context[$key], 24);
        continue;
      }

      if ($key === 'response' && is_array($context[$key])) {
        $safe[$key] = $this->sanitize_server_debug_nested_value($context[$key], 24);
        continue;
      }

      $safe[$key] = sanitize_text_field(substr((string) $context[$key], 0, 500));
    }

    return $safe;
  }

  private function sanitize_server_debug_nested_value($value, $max_items = 12) {
    if (!is_array($value) || $max_items <= 0) {
      return [];
    }

    $safe = [];
    $count = 0;
    foreach ($value as $key => $item) {
      if ($count >= $max_items) {
        break;
      }

      $safe_key = sanitize_key((string) $key);
      if ($safe_key === '') {
        $safe_key = 'item_' . $count;
      }

      if (is_array($item)) {
        $safe[$safe_key] = $this->sanitize_server_debug_nested_value($item, max(0, $max_items - 1));
      } else {
        $safe[$safe_key] = sanitize_text_field(substr((string) $item, 0, 500));
      }

      $count++;
    }

    return $safe;
  }

  private function sanitize_gateway_request_debug($body) {
    if (!is_array($body)) {
      return [];
    }

    $safe = [];
    $allowed_keys = [
      'type',
      'amount',
      'currency',
      'orderid',
      'invoice_num',
      'merchant_defined_field_1',
      'merchant_defined_field_2',
      'processor_id',
      'eci',
      'cardholder_auth',
      'three_ds_version',
      'ipaddress',
      'country',
      'zip',
      'payment_token',
      'transaction_session_id',
      'cavv',
      'xid',
      'directory_server_id',
      'transactionid',
    ];

    foreach ($allowed_keys as $key) {
      if (!array_key_exists($key, $body)) {
        continue;
      }

      $value = (string) $body[$key];
      if ($key === 'payment_token' || $key === 'transaction_session_id' || $key === 'cavv' || $key === 'xid' || $key === 'directory_server_id') {
        $safe[$key] = $this->masked_value_reference($value);
        continue;
      }

      $safe[$key] = sanitize_text_field(substr($value, 0, 120));
    }

    $safe['security_key'] = !empty($body['security_key']) ? '[redacted-present]' : '[missing]';
    $safe['email'] = !empty($body['email']) ? $this->mask_email((string) $body['email']) : '';
    $safe['phone_present'] = !empty($body['phone']) ? 'yes' : 'no';
    $safe['billing_name_present'] = (!empty($body['first_name']) || !empty($body['last_name'])) ? 'yes' : 'no';
    $safe['billing_address_present'] = !empty($body['address1']) ? 'yes' : 'no';
    $safe['submitted_fields'] = implode(',', array_map('sanitize_key', array_keys($body)));

    return $safe;
  }

  private function sanitize_gateway_response_debug($result) {
    if (!is_array($result)) {
      return [];
    }

    $safe = [];
    $allowed_keys = [
      'response',
      'responsetext',
      'response_code',
      'transactionid',
      'authcode',
      'orderid',
      'invoice_num',
      'avsresponse',
      'cvvresponse',
      'processor_response_code',
      'processor_response_text',
      'cardholder_auth',
      'cavv_result',
      'eci',
      'three_ds_version',
      'type',
    ];

    foreach ($allowed_keys as $key) {
      if (!array_key_exists($key, $result)) {
        continue;
      }

      $safe[$key] = sanitize_text_field(substr((string) $result[$key], 0, 240));
    }

    return $safe;
  }

  private function masked_value_reference($value) {
    $value = (string) $value;
    if ($value === '') {
      return '[missing]';
    }

    return [
      'present' => 'yes',
      'length' => strlen($value),
      'ref' => substr(hash('sha256', $value), 0, 12),
    ];
  }

  private function append_local_attempt_log($entry) {
    if (!is_array($entry)) {
      return;
    }

    $logs = get_option('edge_nmi_local_attempt_log', []);
    if (!is_array($logs)) {
      $logs = [];
    }

    $logs[] = $entry;
    if (count($logs) > 200) {
      $logs = array_slice($logs, -200);
    }

    update_option('edge_nmi_local_attempt_log', $logs, false);
  }

  private function append_order_signal($order, $type, $context = []) {
    if (!$order instanceof WC_Order) {
      return;
    }

    $signals = $order->get_meta('_edge_nmi_signals', true);
    if (!is_array($signals)) {
      $signals = [];
    }

    $signals[] = [
      'type' => sanitize_key((string) $type),
      'at' => gmdate('c'),
      'context' => is_array($context) ? $this->sanitize_nested_array($context, 12) : [],
    ];

    if (count($signals) > 25) {
      $signals = array_slice($signals, -25);
    }

    $order->update_meta_data('_edge_nmi_signals', $signals);
    // A browser callback can hold a snapshot read while checkout is still
    // creating the order. Saving that whole object can persist incomplete
    // totals or other payment properties over checkout's later writes.
    $order->save_meta_data();
  }

  private function sanitize_beacon_context($payload) {
    $allowed = [];
    $keys = ['trace_id', 'stage', 'message', 'context'];

    foreach ($keys as $key) {
      if (!isset($payload[$key])) {
        continue;
      }

      if ($key === 'context' && is_array($payload[$key])) {
        $allowed['context'] = $this->sanitize_nested_array($payload[$key], 8);
        continue;
      }

      $allowed[$key] = sanitize_text_field((string) $payload[$key]);
    }

    return $allowed;
  }

  private function sanitize_nested_array($value, $max_items = 8) {
    if (!is_array($value) || $max_items <= 0) {
      return [];
    }

    $sanitized = [];
    $count = 0;
    foreach ($value as $key => $item) {
      if ($count >= $max_items) {
        break;
      }

      $safe_key = sanitize_key((string) $key);
      if ($safe_key === '') {
        $safe_key = 'item_' . $count;
      }

      if (is_array($item)) {
        $sanitized[$safe_key] = $this->sanitize_nested_array($item, max(0, $max_items - 1));
      } else {
        $sanitized[$safe_key] = sanitize_text_field(substr((string) $item, 0, 500));
      }

      $count++;
    }

    return $sanitized;
  }

  private function get_remote_ip_address() {
    if (class_exists('WC_Geolocation') && method_exists('WC_Geolocation', 'get_ip_address')) {
      return sanitize_text_field((string) WC_Geolocation::get_ip_address());
    }

    return isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '';
  }

  private function mask_email($email) {
    $email = is_string($email) ? trim($email) : '';
    if ($email === '' || strpos($email, '@') === false) {
      return '';
    }

    list($local, $domain) = explode('@', $email, 2);
    $local = strlen($local) > 2 ? substr($local, 0, 2) . '***' : substr($local, 0, 1) . '***';
    return $local . '@' . $domain;
  }

  private function build_diagnostics_summary($logs, $review_orders) {
    $summary = [
      'review_orders' => is_array($review_orders) ? count($review_orders) : 0,
      'recent_failures' => 0,
      'three_ds_sale_context_matches' => 0,
      'three_ds_sale_context_mismatches' => 0,
      'three_ds_sale_context_unavailable' => 0,
    ];

    if (!is_array($logs)) {
      return $summary;
    }

    foreach ($logs as $entry) {
      $type = (string) ($entry['type'] ?? '');
      if ($type === 'payment_failed') {
        $summary['recent_failures']++;
      } elseif ($type === 'three_ds_sale_context_compared') {
        $match = (string) ($entry['context']['overall_match'] ?? 'unavailable');
        if ($match === 'yes') {
          $summary['three_ds_sale_context_matches']++;
        } elseif ($match === 'no') {
          $summary['three_ds_sale_context_mismatches']++;
        } else {
          $summary['three_ds_sale_context_unavailable']++;
        }
      }
    }

    return $summary;
  }

  private function filter_failed_payment_events($logs) {
    if (!is_array($logs)) {
      return [];
    }

    return array_values(array_filter($logs, function ($entry) {
      return (string) ($entry['type'] ?? '') === 'payment_failed';
    }));
  }

  private function append_webhook_history($entry) {
    if (!is_array($entry)) {
      return;
    }

    $logs = get_option('edge_nmi_webhook_history', []);
    if (!is_array($logs)) {
      $logs = [];
    }

    $logs[] = [
      'at' => isset($entry['at']) ? sanitize_text_field((string) $entry['at']) : gmdate('c'),
      'trace_id' => isset($entry['trace_id']) ? sanitize_text_field((string) $entry['trace_id']) : '',
      'result' => isset($entry['result']) ? sanitize_key((string) $entry['result']) : 'unknown',
      'order_id' => isset($entry['order_id']) ? absint($entry['order_id']) : 0,
      'context' => isset($entry['context']) && is_array($entry['context'])
        ? $this->sanitize_nested_array($entry['context'], 12)
        : [],
    ];

    if (count($logs) > 150) {
      $logs = array_slice($logs, -150);
    }

    update_option('edge_nmi_webhook_history', $logs, false);
  }

  private function get_webhook_history() {
    $logs = get_option('edge_nmi_webhook_history', []);
    return is_array($logs) ? $logs : [];
  }

  private function find_order_for_support_event($trace_id, $context = []) {
    $trace_id = sanitize_text_field((string) $trace_id);
    if ($trace_id === '') {
      return null;
    }

    $candidate_order_id = 0;
    if (is_array($context)) {
      $candidate_order_id = absint($context['order_id'] ?? 0);
      if ($candidate_order_id <= 0 && !empty($context['context']) && is_array($context['context'])) {
        $candidate_order_id = absint($context['context']['order_id'] ?? 0);
      }
    }

    if ($candidate_order_id > 0) {
      $order = wc_get_order($candidate_order_id);
      if ($order instanceof WC_Order && $order->get_payment_method() === $this->id
        && (string) $order->get_meta('_edge_nmi_last_trace_id', true) === $trace_id) {
        return $order;
      }
    }

    if (!function_exists('wc_get_orders')) {
      return null;
    }

    $orders = wc_get_orders([
      'limit' => 1,
      'payment_method' => $this->id,
      'return' => 'objects',
      // meta_query is HPOS-only; meta_key/meta_value also work on the
      // legacy order datastore. Verify the result before attaching events.
      'meta_key' => '_edge_nmi_last_trace_id',
      'meta_value' => $trace_id,
    ]);

    $order = is_array($orders) && !empty($orders[0]) ? $orders[0] : null;
    return $order instanceof WC_Order && $order->get_payment_method() === $this->id
      && (string) $order->get_meta('_edge_nmi_last_trace_id', true) === $trace_id
      ? $order : null;
  }

  private function collect_order_trace_ids($order) {
    $trace_ids = [];
    if (!$order instanceof WC_Order) {
      return [];
    }

    $last_trace_id = (string) $order->get_meta('_edge_nmi_last_trace_id', true);
    if ($last_trace_id !== '') {
      $trace_ids[$last_trace_id] = true;
    }

    $attempts = $order->get_meta('_edge_nmi_attempts', true);
    if (is_array($attempts)) {
      foreach ($attempts as $attempt) {
        if (!is_array($attempt)) {
          continue;
        }
        $attempt_trace_id = (string) ($attempt['trace_id'] ?? '');
        if ($attempt_trace_id !== '') {
          $trace_ids[$attempt_trace_id] = true;
        }
      }
    }

    $signals = $order->get_meta('_edge_nmi_signals', true);
    if (is_array($signals)) {
      foreach ($signals as $signal) {
        if (!is_array($signal)) {
          continue;
        }
        $signal_trace_id = (string) ($signal['context']['trace_id'] ?? '');
        if ($signal_trace_id !== '') {
          $trace_ids[$signal_trace_id] = true;
        }
      }
    }

    return array_keys($trace_ids);
  }

  private function get_recent_support_events_for_order($order, $limit = 20) {
    if (!$order instanceof WC_Order) {
      return [];
    }

    $order_id = $order->get_id();
    $trace_ids = $this->collect_order_trace_ids($order);
    $logs = get_option('edge_nmi_local_attempt_log', []);
    if (!is_array($logs)) {
      return [];
    }

    $filtered = array_values(array_filter($logs, function ($entry) use ($order_id, $trace_ids) {
      if (!is_array($entry)) {
        return false;
      }

      if ((int) ($entry['order_id'] ?? 0) === $order_id) {
        return true;
      }

      $entry_trace_id = (string) ($entry['trace_id'] ?? '');
      return $entry_trace_id !== '' && in_array($entry_trace_id, $trace_ids, true);
    }));

    if (count($filtered) > $limit) {
      $filtered = array_slice($filtered, -1 * absint($limit));
    }

    return array_reverse($filtered);
  }

  private function get_recent_server_debug_events_for_order($order, $limit = 20) {
    if (!$order instanceof WC_Order) {
      return [];
    }

    $order_id = $order->get_id();
    $trace_ids = $this->collect_order_trace_ids($order);
    $logs = $this->get_server_debug_log();

    $filtered = array_values(array_filter($logs, function ($entry) use ($order_id, $trace_ids) {
      if (!is_array($entry)) {
        return false;
      }

      if ((int) ($entry['order_id'] ?? 0) === $order_id) {
        return true;
      }

      $entry_trace_id = (string) ($entry['trace_id'] ?? '');
      return $entry_trace_id !== '' && in_array($entry_trace_id, $trace_ids, true);
    }));

    if (count($filtered) > $limit) {
      $filtered = array_slice($filtered, -1 * absint($limit));
    }

    return array_reverse($filtered);
  }

  private function get_recent_webhook_history_for_order($order, $limit = 20) {
    if (!$order instanceof WC_Order) {
      return [];
    }

    $order_id = $order->get_id();
    $trace_ids = $this->collect_order_trace_ids($order);
    $logs = $this->get_webhook_history();

    $filtered = array_values(array_filter($logs, function ($entry) use ($order_id, $trace_ids) {
      if (!is_array($entry)) {
        return false;
      }

      if ((int) ($entry['order_id'] ?? 0) === $order_id) {
        return true;
      }

      $entry_trace_id = (string) ($entry['trace_id'] ?? '');
      return $entry_trace_id !== '' && in_array($entry_trace_id, $trace_ids, true);
    }));

    if (count($filtered) > $limit) {
      $filtered = array_slice($filtered, -1 * absint($limit));
    }

    return array_reverse($filtered);
  }

  private function get_recent_order_notes_data($order, $limit = 10) {
    if (!$order instanceof WC_Order || !function_exists('wc_get_order_notes')) {
      return [];
    }

    $notes = wc_get_order_notes([
      'order_id' => $order->get_id(),
      'limit' => absint($limit),
      'orderby' => 'date_created',
      'order' => 'DESC',
    ]);

    if (!is_array($notes)) {
      return [];
    }

    return array_map(function ($note) {
      return [
        'date_created' => is_object($note) && method_exists($note, 'get_date_created') && $note->get_date_created()
          ? $note->get_date_created()->date('c')
          : '',
        'content' => is_object($note) && method_exists($note, 'get_content')
          ? sanitize_textarea_field((string) $note->get_content())
          : '',
        'added_by_user' => is_object($note) && method_exists($note, 'get_added_by_user')
          ? (bool) $note->get_added_by_user()
          : false,
      ];
    }, $notes);
  }

  private function build_order_support_snapshot($order) {
    if (!$order instanceof WC_Order) {
      return [];
    }

    return [
      'order_id' => $order->get_id(),
      'status' => $order->get_status(),
      'last_result' => (string) $order->get_meta('_edge_nmi_last_result', true),
      'last_trace_id' => (string) $order->get_meta('_edge_nmi_last_trace_id', true),
      'payment_source' => (string) $order->get_meta('_edge_nmi_payment_source', true),
      'wallet_type' => (string) $order->get_meta('_edge_nmi_wallet_type', true),
      'stock_check_required' => (string) $order->get_meta('_edge_nmi_stock_check_required', true),
      'verification_checks' => $order->get_meta(Edge_NMI_Verification::META_KEY, true),
      'capture_in_flight' => (string) $order->get_meta('_edge_nmi_capture_in_flight', true),
      'followup_state' => (string) $order->get_meta('_edge_nmi_followup_state', true),
      'followup_action' => (string) $order->get_meta('_edge_nmi_followup_action', true),
      'followup_trace_id' => (string) $order->get_meta('_edge_nmi_followup_trace_id', true),
      'capture_source' => (string) $order->get_meta('_edge_nmi_capture_source', true),
      'needs_review' => (string) $order->get_meta('_edge_nmi_needs_review', true),
      'last_webhook_at' => (string) $order->get_meta('_edge_nmi_last_webhook_at', true),
      'original_transaction_id' => $this->get_order_transaction_id($order),
      'total_refunded' => wc_format_decimal($order->get_total_refunded(), 2),
      'last_refund_amount' => (string) $order->get_meta('_edge_nmi_last_refund_amount', true),
      'last_refund_transaction_id' => (string) $order->get_meta('_edge_nmi_last_refund_transaction_id', true),
      'last_refund_at' => (string) $order->get_meta('_edge_nmi_last_refund_at', true),
      'last_void_transaction_id' => (string) $order->get_meta('_edge_nmi_last_void_transaction_id', true),
      'signals' => array_reverse((array) $order->get_meta('_edge_nmi_signals', true)),
      'attempts' => array_reverse((array) $order->get_meta('_edge_nmi_attempts', true)),
      'recent_support_events' => $this->get_recent_support_events_for_order($order, 20),
      'server_debug_events' => $this->get_recent_server_debug_events_for_order($order, 20),
      'webhook_history' => $this->get_recent_webhook_history_for_order($order, 20),
      'recent_order_notes' => $this->get_recent_order_notes_data($order, 10),
      'trace_ids' => $this->collect_order_trace_ids($order),
    ];
  }

  private function build_order_support_bundle($order) {
    if (!$order instanceof WC_Order) {
      return [];
    }

    return [
      'generated_at' => gmdate('c'),
      'site_url' => function_exists('home_url') ? home_url('/') : '',
      'wordpress_version' => function_exists('get_bloginfo') ? get_bloginfo('version') : '',
      'woocommerce_version' => defined('WC_VERSION') ? WC_VERSION : '',
      'php_version' => PHP_VERSION,
      'gateway_settings' => [
        'enabled' => $this->get_option('enabled', 'no'),
        'test_mode' => $this->get_option('test_mode', 'yes'),
        'debug' => $this->get_option('debug', 'no'),
        'three_ds_enabled' => $this->get_option('three_ds_enabled', 'no'),
        'apple_pay_enabled' => $this->get_option('apple_pay_enabled', 'no'),
        'google_pay_enabled' => $this->get_option('google_pay_enabled', 'no'),
        'kount_enabled' => $this->get_option('kount_enabled', 'no'),
        'transaction_type' => $this->get_option('transaction_type', 'sale'),
        'stock_check_mode' => $this->get_option('stock_check_mode', 'no'),
        'auth_timeout_seconds' => $this->get_option('auth_timeout_seconds', '45'),
        'three_ds_handoff_timeout_ms' => $this->get_option('three_ds_handoff_timeout_ms', '30000'),
        'three_ds_challenge_timeout_ms' => $this->get_option('three_ds_challenge_timeout_ms', '300000'),
      ],
      'order' => [
        'order_id' => $order->get_id(),
        'status' => $order->get_status(),
        'created_at' => $order->get_date_created() ? $order->get_date_created()->date('c') : '',
        'modified_at' => $order->get_date_modified() ? $order->get_date_modified()->date('c') : '',
        'total' => $order->get_total(),
        'currency' => $order->get_currency(),
        'customer_ip_address' => $order->get_customer_ip_address(),
        'payment_method' => $order->get_payment_method(),
      ],
      'support_snapshot' => $this->build_order_support_snapshot($order),
    ];
  }

  private function build_support_bundle() {
    $all_logs = get_option('edge_nmi_local_attempt_log', []);
    if (!is_array($all_logs)) {
      $all_logs = [];
    }
    $webhook_history = $this->get_webhook_history();
    $server_debug_log = $this->get_server_debug_log();

    $review_orders = [];
    $recent_orders = [];
    if (function_exists('wc_get_orders')) {
      $review_orders = wc_get_orders([
        'limit' => 20,
        'payment_method' => $this->id,
        'return' => 'objects',
        'meta_key' => '_edge_nmi_needs_review',
        'meta_value' => 'yes',
      ]);

      $recent_orders = wc_get_orders([
        'limit' => 20,
        'payment_method' => $this->id,
        'return' => 'objects',
        'orderby' => 'date',
        'order' => 'DESC',
      ]);
    }

    $orders = [];
    $seen_order_ids = [];
    foreach (array_merge(is_array($review_orders) ? $review_orders : [], is_array($recent_orders) ? $recent_orders : []) as $order) {
      if (!$order instanceof WC_Order) {
        continue;
      }

      $order_id = $order->get_id();
      if (isset($seen_order_ids[$order_id])) {
        continue;
      }
      $seen_order_ids[$order_id] = true;

      $orders[] = [
        'order_id' => $order_id,
        'status' => $order->get_status(),
        'created_at' => $order->get_date_created() ? $order->get_date_created()->date('c') : '',
        'total' => $order->get_total(),
        'currency' => $order->get_currency(),
        'last_result' => (string) $order->get_meta('_edge_nmi_last_result', true),
        'last_trace_id' => (string) $order->get_meta('_edge_nmi_last_trace_id', true),
        'last_webhook_at' => (string) $order->get_meta('_edge_nmi_last_webhook_at', true),
        'payment_source' => (string) $order->get_meta('_edge_nmi_payment_source', true),
        'wallet_type' => (string) $order->get_meta('_edge_nmi_wallet_type', true),
        'stock_check_required' => (string) $order->get_meta('_edge_nmi_stock_check_required', true),
        'capture_in_flight' => (string) $order->get_meta('_edge_nmi_capture_in_flight', true),
        'followup_state' => (string) $order->get_meta('_edge_nmi_followup_state', true),
        'followup_action' => (string) $order->get_meta('_edge_nmi_followup_action', true),
        'needs_review' => (string) $order->get_meta('_edge_nmi_needs_review', true),
        'signals' => $this->sanitize_nested_array((array) $order->get_meta('_edge_nmi_signals', true), 25),
        'attempts' => $this->sanitize_nested_array((array) $order->get_meta('_edge_nmi_attempts', true), 20),
      ];
    }

    return [
      'generated_at' => gmdate('c'),
      'site_url' => function_exists('home_url') ? home_url('/') : '',
      'wordpress_version' => function_exists('get_bloginfo') ? get_bloginfo('version') : '',
      'woocommerce_version' => defined('WC_VERSION') ? WC_VERSION : '',
      'php_version' => PHP_VERSION,
      'gateway_settings' => [
        'enabled' => $this->get_option('enabled', 'no'),
        'test_mode' => $this->get_option('test_mode', 'yes'),
        'debug' => $this->get_option('debug', 'no'),
        'three_ds_enabled' => $this->get_option('three_ds_enabled', 'no'),
        'apple_pay_enabled' => $this->get_option('apple_pay_enabled', 'no'),
        'google_pay_enabled' => $this->get_option('google_pay_enabled', 'no'),
        'kount_enabled' => $this->get_option('kount_enabled', 'no'),
        'transaction_type' => $this->get_option('transaction_type', 'sale'),
        'stock_check_mode' => $this->get_option('stock_check_mode', 'no'),
        'auth_timeout_seconds' => $this->get_option('auth_timeout_seconds', '45'),
        'three_ds_handoff_timeout_ms' => $this->get_option('three_ds_handoff_timeout_ms', '30000'),
        'three_ds_challenge_timeout_ms' => $this->get_option('three_ds_challenge_timeout_ms', '300000'),
      ],
      'diagnostics_summary' => $this->build_diagnostics_summary($all_logs, $review_orders),
      'recent_logs' => array_slice($all_logs, -200),
      'server_debug_log' => array_slice($server_debug_log, -200),
      'webhook_history' => array_slice($webhook_history, -150),
      'orders' => $orders,
    ];
  }

  private function log_event($level, $message, $context = []) {
    if ($this->get_option('debug') !== 'yes') {
      return;
    }

    if (!function_exists('wc_get_logger')) {
      return;
    }

    $logger = wc_get_logger();
    $logger->log($level, $message . ' ' . wp_json_encode($context), ['source' => $this->id]);
  }

  private function add_admin_order_message($message) {
    if (class_exists('WC_Admin_Meta_Boxes') && method_exists('WC_Admin_Meta_Boxes', 'add_message')) {
      WC_Admin_Meta_Boxes::add_message($message);
    }
  }

  private function add_admin_order_error($message) {
    if (class_exists('WC_Admin_Meta_Boxes') && method_exists('WC_Admin_Meta_Boxes', 'add_error')) {
      WC_Admin_Meta_Boxes::add_error($message);
    }
  }

  private function read_webhook_payload($raw) {
    $payload = [];
    $content_type = isset($_SERVER['CONTENT_TYPE']) ? strtolower((string) wp_unslash($_SERVER['CONTENT_TYPE'])) : '';

    if ($raw !== '' && strpos($content_type, 'application/json') !== false) {
      $decoded = json_decode($raw, true);
      if (is_array($decoded)) {
        $payload = $decoded;
      }
    } elseif ($raw !== '') {
      parse_str($raw, $form_payload);
      if (is_array($form_payload)) {
        $payload = $form_payload;
      }
    }

    if (!empty($_POST)) {
      $payload = array_merge($payload, wc_clean(wp_unslash($_POST)));
    }

    if (isset($payload['event_body'])) {
      $event_body = $payload['event_body'];

      if (is_string($event_body)) {
        $decoded_event_body = json_decode($event_body, true);
        if (is_array($decoded_event_body)) {
          $event_body = $decoded_event_body;
        }
      }

      if (is_array($event_body)) {
        $payload = array_merge($payload, $event_body);

        if (isset($event_body['data']) && is_array($event_body['data'])) {
          $payload = array_merge($payload, $event_body['data']);
        }

        $field_sets = [];
        if (isset($event_body['merchant_defined_fields']) && is_array($event_body['merchant_defined_fields'])) {
          $field_sets[] = $event_body['merchant_defined_fields'];
        }
        if (isset($event_body['data']['merchant_defined_fields']) && is_array($event_body['data']['merchant_defined_fields'])) {
          $field_sets[] = $event_body['data']['merchant_defined_fields'];
        }
        foreach ($field_sets as $fields) {
          foreach ($fields as $field_name => $field_value) {
            $canonical_name = is_numeric((string) $field_name)
              ? 'merchant_defined_field_' . (int) $field_name
              : (string) $field_name;
            if (is_scalar($field_value)) {
              $payload[$canonical_name] = (string) $field_value;
              continue;
            }

            if (is_array($field_value)) {
              $name = isset($field_value['name'])
                ? (string) $field_value['name']
                : (isset($field_value['id']) && is_numeric((string) $field_value['id'])
                  ? 'merchant_defined_field_' . (int) $field_value['id']
                  : $canonical_name);
              $value = isset($field_value['value']) && is_scalar($field_value['value'])
                ? (string) $field_value['value']
                : '';
              if ($name !== '') {
                $payload[$name] = $value;
              }
            }
          }
        }

        foreach ([$event_body, $event_body['data'] ?? []] as $context) {
          if (!is_array($context) || empty($context['action']) || !is_array($context['action'])) {
            continue;
          }
          $action = $context['action'];
          if (isset($action['amount']) && is_scalar($action['amount'])) {
            $payload['action_amount'] = (string) $action['amount'];
            if (!isset($payload['amount'])) {
              $payload['amount'] = (string) $action['amount'];
            }
          }
          if (isset($action['action_type']) && is_scalar($action['action_type'])) {
            $payload['action_type'] = sanitize_text_field((string) $action['action_type']);
          }
        }
      }
    }

    if (isset($payload['merchant_defined_fields']) && is_array($payload['merchant_defined_fields'])) {
      foreach ($payload['merchant_defined_fields'] as $field_name => $field_value) {
        $canonical_name = is_numeric((string) $field_name)
          ? 'merchant_defined_field_' . (int) $field_name
          : (string) $field_name;
        if (is_scalar($field_value)) {
          $payload[$canonical_name] = (string) $field_value;
        } elseif (is_array($field_value)) {
          $name = isset($field_value['name'])
            ? (string) $field_value['name']
            : (isset($field_value['id']) && is_numeric((string) $field_value['id'])
              ? 'merchant_defined_field_' . (int) $field_value['id']
              : $canonical_name);
          if (isset($field_value['value']) && is_scalar($field_value['value']) && $name !== '') {
            $payload[$name] = (string) $field_value['value'];
          }
        }
      }
    }

    if (isset($payload['action']) && is_array($payload['action'])) {
      if (isset($payload['action']['amount']) && is_scalar($payload['action']['amount'])) {
        $payload['action_amount'] = (string) $payload['action']['amount'];
        if (!isset($payload['amount'])) {
          $payload['amount'] = (string) $payload['action']['amount'];
        }
      }
      if (isset($payload['action']['action_type']) && is_scalar($payload['action']['action_type'])) {
        $payload['action_type'] = sanitize_text_field((string) $payload['action']['action_type']);
      }
    }

    return is_array($payload) ? $payload : [];
  }

  private function verify_webhook_signature($raw, $payload) {
    $this->last_webhook_signature_failure = '';
    $secret = (string) $this->get_option('webhook_secret', '');
    if ($secret === '') {
      $this->last_webhook_signature_failure = 'webhook_secret_missing';
      return false;
    }

    $webhook_signature = $this->get_header_value('webhook-signature');
    if ($webhook_signature !== '') {
      if (preg_match('/(?:^|,)\s*t=([^,]+)\s*,\s*s=([^,]+)\s*(?:,|$)/', $webhook_signature, $matches)) {
        $nonce = trim((string) $matches[1]);
        $provided = trim((string) $matches[2]);
        $computed = hash_hmac('sha256', $nonce . '.' . (string) $raw, $secret);
        if (!hash_equals($computed, $provided)) {
          $this->last_webhook_signature_failure = 'webhook_signature_hmac_mismatch';
          return false;
        }
        return true;
      }

      $this->last_webhook_signature_failure = 'webhook_signature_header_unrecognized';
      return false;
    }

    $this->last_webhook_signature_failure = 'signature_missing';
    return false;
  }

  private function get_header_value($key) {
    if (function_exists('getallheaders')) {
      $headers = getallheaders();
      if (is_array($headers)) {
        foreach ($headers as $h_key => $h_value) {
          if (strtolower((string) $h_key) === strtolower($key)) {
            return is_string($h_value) ? trim($h_value) : '';
          }
        }
      }
    }

    $server_key = 'HTTP_' . strtoupper(str_replace('-', '_', $key));
    if (isset($_SERVER[$server_key])) {
      return trim((string) wp_unslash($_SERVER[$server_key]));
    }

    return '';
  }

  private function find_order_for_webhook($payload) {
    $order_id = 0;
    if (isset($payload['orderid'])) {
      $order_id = absint($payload['orderid']);
    } elseif (isset($payload['order_id'])) {
      $order_id = absint($payload['order_id']);
    }
    if ($order_id > 0) {
      $order = wc_get_order($order_id);
      if ($order && $order->get_payment_method() === $this->id && $this->webhook_payload_matches_order($order, $payload, true)) {
        return $order;
      }
    }

    $trace_id = isset($payload['merchant_defined_field_1']) ? sanitize_text_field((string) $payload['merchant_defined_field_1']) : '';
    if ($trace_id !== '' && function_exists('wc_get_orders')) {
      $orders = wc_get_orders([
        'limit' => 1,
        'payment_method' => $this->id,
        'meta_key' => '_edge_nmi_last_trace_id',
        'meta_value' => $trace_id,
        'return' => 'objects',
      ]);
      if (is_array($orders) && !empty($orders[0]) && $this->webhook_payload_matches_order($orders[0], $payload)) {
        return $orders[0];
      }

      // Follow-up transactions use their own trace (merchant field 1), not
      // the checkout trace. Search that ledger too so events with a new NMI
      // transaction ID can still be bound to the pending capture/refund.
      $orders = wc_get_orders([
        'limit' => 1,
        'payment_method' => $this->id,
        'meta_key' => '_edge_nmi_followup_trace_id',
        'meta_value' => $trace_id,
        'return' => 'objects',
      ]);
      if (is_array($orders) && !empty($orders[0]) && $this->webhook_payload_matches_order($orders[0], $payload)) {
        return $orders[0];
      }
    }

    $idempotency_key = isset($payload['merchant_defined_field_2']) ? sanitize_text_field((string) $payload['merchant_defined_field_2']) : '';
    if ($idempotency_key !== '' && function_exists('wc_get_orders')) {
      $orders = wc_get_orders([
        'limit' => 1,
        'payment_method' => $this->id,
        'meta_key' => '_edge_nmi_last_idempotency_key',
        'meta_value' => $idempotency_key,
        'return' => 'objects',
      ]);
      if (is_array($orders) && !empty($orders[0]) && $this->webhook_payload_matches_order($orders[0], $payload)) {
        return $orders[0];
      }
    }

    $invoice_num = isset($payload['invoice_num']) ? trim((string) $payload['invoice_num']) : '';
    if ($invoice_num !== '') {
      $invoice_order = $this->find_order_by_order_number($invoice_num);
      if ($invoice_order && $this->webhook_payload_matches_order($invoice_order, $payload)) {
        return $invoice_order;
      }
    }

    $transaction_id = '';
    if (isset($payload['transactionid'])) {
      $transaction_id = trim((string) $payload['transactionid']);
    } elseif (isset($payload['transaction_id'])) {
      $transaction_id = trim((string) $payload['transaction_id']);
    }
    if ($transaction_id !== '' && function_exists('wc_get_orders')) {
      $orders = wc_get_orders([
        'limit' => 1,
        'payment_method' => $this->id,
        'transaction_id' => $transaction_id,
        'return' => 'objects',
      ]);
      if (is_array($orders) && !empty($orders[0]) && $this->webhook_payload_matches_order($orders[0], $payload)) {
        return $orders[0];
      }

      $orders = wc_get_orders([
        'limit' => 1,
        'payment_method' => $this->id,
        'meta_key' => '_edge_nmi_last_transaction_id',
        'meta_value' => $transaction_id,
        'return' => 'objects',
      ]);
      if (is_array($orders) && !empty($orders[0]) && $this->webhook_payload_matches_order($orders[0], $payload)) {
        return $orders[0];
      }
    }

    return null;
  }

  private function webhook_payload_matches_order($order, $payload, $allow_direct_order_id = false) {
    if (!$order instanceof WC_Order || !is_array($payload)) {
      return false;
    }

    $idempotency_key = isset($payload['merchant_defined_field_2'])
      ? sanitize_text_field((string) $payload['merchant_defined_field_2'])
      : '';
    $stored_idempotency_key = (string) $order->get_meta('_edge_nmi_last_idempotency_key', true);

    // A known receipt is still subject to the existing order-key check.
    if ($idempotency_key !== '' && ($stored_idempotency_key === '' || !hash_equals($stored_idempotency_key, $idempotency_key))) {
      return false;
    }
    $recorded_refund = $this->get_recorded_refund_for_webhook($order, $payload);
    if ($recorded_refund) {
      return $this->recorded_refund_payload_matches($recorded_refund, $payload);
    }

    if ($idempotency_key !== '') {
      $event_type = isset($payload['event_type']) ? strtolower((string) $payload['event_type']) : '';
      $action = '';
      if (preg_match('/^transaction\\.(capture|refund|void)\\./', $event_type, $matches)) {
        $action = $matches[1];
      }
      if (in_array($action, ['capture', 'refund'], true)) {
        return $this->webhook_payload_action_amount_currency_match_order($order, $payload);
      }
      if ($action === 'void') {
        $currency_payload = array_diff_key($payload, array_flip(['action_amount', 'amount', 'requested_amount', 'transaction_amount', 'order_amount', 'total']));
        return $this->webhook_payload_amount_currency_match_order($order, $currency_payload);
      }

      $transaction_id = isset($payload['transactionid'])
        ? trim((string) $payload['transactionid'])
        : (isset($payload['transaction_id']) ? trim((string) $payload['transaction_id']) : '');
      $known_transaction_id = trim((string) $order->get_transaction_id());
      $known_last_transaction_id = trim((string) $order->get_meta('_edge_nmi_last_transaction_id', true));
      if ($transaction_id !== '' && ($known_transaction_id !== '' || $known_last_transaction_id !== '')
        && $transaction_id !== $known_transaction_id && $transaction_id !== $known_last_transaction_id) {
        return false;
      }

      return $this->webhook_payload_amount_currency_match_order($order, $payload);
    }

    $transaction_id = '';
    if (isset($payload['transactionid'])) {
      $transaction_id = sanitize_text_field((string) $payload['transactionid']);
    } elseif (isset($payload['transaction_id'])) {
      $transaction_id = sanitize_text_field((string) $payload['transaction_id']);
    }

    if ($this->webhook_correlates_checkout_attempt($order, $payload, 'sale')
      || $this->webhook_correlates_checkout_attempt($order, $payload, 'auth')) {
      return true;
    }

    if ($this->webhook_correlates_pending_followup($order, $payload, isset($payload['event_type']) ? strtolower((string) $payload['event_type']) : '')) {
      return $this->webhook_payload_action_amount_currency_match_order($order, $payload);
    }

    if ($transaction_id !== '' && $transaction_id === (string) $order->get_transaction_id()) {
      if ($this->webhook_event_has_action_amount($payload)) {
        return $this->webhook_payload_action_amount_currency_match_order($order, $payload);
      }
      return $this->webhook_payload_amount_currency_match_order($order, $payload);
    }

    if ($transaction_id !== '' && $transaction_id === (string) $order->get_meta('_edge_nmi_last_transaction_id', true)) {
      if ($this->webhook_event_has_action_amount($payload)) {
        return $this->webhook_payload_action_amount_currency_match_order($order, $payload);
      }
      return $this->webhook_payload_amount_currency_match_order($order, $payload);
    }

    if ($allow_direct_order_id) {
      $payload_order_id = isset($payload['orderid'])
        ? absint($payload['orderid'])
        : (isset($payload['order_id']) ? absint($payload['order_id']) : 0);
      if ($payload_order_id === (int) $order->get_id()) {
        // Order ID alone must not let a different known transaction mutate
        // this order. New auth attempts with no stored transaction may still
        // be matched by their signed order ID and matching amount/currency.
        $known_transaction_id = trim((string) $order->get_transaction_id());
        $known_last_transaction_id = trim((string) $order->get_meta('_edge_nmi_last_transaction_id', true));
        if ($transaction_id !== '' && $transaction_id !== $known_transaction_id && $transaction_id !== $known_last_transaction_id
          && ($known_transaction_id !== '' || $known_last_transaction_id !== '')
          && !$this->webhook_correlates_pending_followup($order, $payload, isset($payload['event_type']) ? strtolower((string) $payload['event_type']) : '')) {
          return false;
        }
        if ($this->webhook_event_has_action_amount($payload)) {
          return $this->webhook_payload_action_amount_currency_match_order($order, $payload);
        }
        return $this->webhook_payload_amount_currency_match_order($order, $payload);
      }
    }

    return false;
  }

  private function get_recorded_refund_for_webhook($order, $payload) {
    if ((string) ($payload['event_type'] ?? '') !== 'transaction.refund.success') return [];
    $transaction_id = (string) ($payload['transactionid'] ?? $payload['transaction_id'] ?? '');
    $recorded_refunds = $order->get_meta('_edge_nmi_recorded_refunds', true);
    $record = is_array($recorded_refunds) ? ($recorded_refunds[$transaction_id] ?? []) : [];
    return is_array($record) && isset($record['amount'], $record['currency'], $record['trace_id']) ? $record : [];
  }

  private function recorded_refund_payload_matches($record, $payload) {
    // As with other signed transaction IDs, amount/currency are consistency
    // checks when supplied. An earlier refund has its own amount and trace.
    $amount = $this->webhook_reported_action_amount($payload);
    if ($amount !== '' && wc_format_decimal(abs((float) $amount), 2) !== $record['amount']) return false;
    foreach (['action_amount', 'amount', 'requested_amount', 'transaction_amount', 'order_amount', 'total'] as $key) {
      if (array_key_exists($key, $payload) && $amount === '') return false;
    }
    foreach (['currency', 'currency_code'] as $key) {
      if (array_key_exists($key, $payload) && strtoupper(trim((string) $payload[$key])) !== $record['currency']) return false;
    }
    $trace = (string) ($payload['merchant_defined_field_1'] ?? $payload['trace_id'] ?? '');
    return $trace === '' || hash_equals($record['trace_id'], $trace);
  }

  private function webhook_event_has_action_amount($payload) {
    $event_type = isset($payload['event_type']) ? strtolower((string) $payload['event_type']) : '';
    return (bool) preg_match('/^transaction\\.(capture|refund)\\./', $event_type);
  }

  private function webhook_payload_action_amount_currency_match_order($order, $payload) {
    $event_type = isset($payload['event_type']) ? strtolower((string) $payload['event_type']) : '';
    $event_action = '';
    if (preg_match('/^transaction\\.(capture|refund)\\./', $event_type, $matches)) {
      $event_action = $matches[1];
    }
    $expected_action = (string) $order->get_meta('_edge_nmi_followup_action', true);
    $expected_amount = (string) $order->get_meta('_edge_nmi_followup_amount', true);
    // A prior capture amount must not be reused to validate a later refund
    // webhook (or vice versa). Only bind amounts to the matching gateway action.
    if ($event_action !== '' && ($event_action === $expected_action || $expected_action === '') && $expected_amount !== '') {
      foreach (['action_amount', 'amount', 'requested_amount', 'transaction_amount', 'order_amount', 'total'] as $key) {
        if (array_key_exists($key, $payload)) {
          $reported_amount = wc_format_decimal(trim((string) $payload[$key]), 2);
          // NMI reports refunds as negative ledger entries; the linked refund
          // request and WooCommerce refund object use a positive magnitude.
          // Normalize only refunds. A negative capture must remain invalid.
          if ($event_action === 'refund' && $reported_amount !== '') {
            $reported_amount = wc_format_decimal(abs((float) $reported_amount), 2);
          }
          if ($reported_amount === '' || $reported_amount !== wc_format_decimal($expected_amount, 2)) {
            return false;
          }
          break;
        }
      }
    }

    if ($event_action === 'capture') {
      $reported_amount = $this->webhook_reported_action_amount($payload);
      $authorized_amount = (string) $order->get_meta('_edge_nmi_authorized_amount', true);
      // An explicitly requested capture is bound to its own amount above. NMI
      // may allow a higher capture on supported merchant/processor settings.
      $capture_limit = $expected_action === 'capture' && $expected_amount !== '' ? $expected_amount : $authorized_amount;
      if ($reported_amount !== '' && ((float) $reported_amount <= 0
        || ($capture_limit !== '' && (int) round((float) $reported_amount * 100) > (int) round((float) $capture_limit * 100)))) {
        return false;
      }
    }

    // The action amount is distinct from the sale/auth amount. Validate it
    // against the recorded request above, then use the common currency check.
    $amount_keys = ['action_amount', 'amount', 'requested_amount', 'transaction_amount', 'order_amount', 'total'];
    return $this->webhook_payload_amount_currency_match_order($order, array_diff_key($payload, array_flip($amount_keys)));
  }

  private function webhook_reported_action_amount($payload) {
    foreach (['action_amount', 'amount', 'requested_amount', 'transaction_amount', 'order_amount', 'total'] as $key) {
      if (array_key_exists($key, $payload)) {
        return wc_format_decimal(trim((string) $payload[$key]), 2);
      }
    }
    return '';
  }

  private function webhook_payload_amount_currency_match_order($order, $payload) {
    foreach (['action_amount', 'amount', 'requested_amount', 'transaction_amount', 'order_amount', 'total'] as $key) {
      if (array_key_exists($key, $payload)) {
        $payload_amount = wc_format_decimal(trim((string) $payload[$key]), 2);
        $expected_amount = (string) $order->get_meta('_edge_nmi_last_submitted_amount', true);
        if ($expected_amount === '') {
          $expected_amount = (string) $order->get_meta('_edge_nmi_authorized_amount', true);
        }
        if ($expected_amount === '') {
          $expected_amount = (string) $order->get_meta('_edge_nmi_captured_amount', true);
        }
        if ($expected_amount === '') {
          $expected_amount = (string) $order->get_total();
        }
        if ($payload_amount === '' || $payload_amount !== wc_format_decimal($expected_amount, 2)) {
          return false;
        }
        break;
      }
    }

    foreach (['currency', 'currency_code'] as $key) {
      if (array_key_exists($key, $payload)) {
        $payload_currency = strtoupper(trim(sanitize_text_field((string) $payload[$key])));
        $expected_currency = (string) $order->get_meta('_edge_nmi_last_submitted_currency', true);
        if ($expected_currency === '') {
          $expected_currency = (string) $order->get_meta('_edge_nmi_authorized_currency', true);
        }
        if ($expected_currency === '') {
          $expected_currency = (string) $order->get_meta('_edge_nmi_captured_currency', true);
        }
        if ($expected_currency === '') {
          $expected_currency = (string) $order->get_currency();
        }
        if ($payload_currency === '' || $payload_currency !== strtoupper($expected_currency)) {
          return false;
        }
        break;
      }
    }

    // Amount and currency are consistency checks when NMI supplies them, not
    // required identifiers. The caller has already matched this signed webhook
    // by idempotency key, transaction ID, or direct order ID.
    return true;
  }

  private function find_order_by_order_number($order_number) {
    if ($order_number === '' || !function_exists('wc_get_orders')) {
      return null;
    }

    $orders = wc_get_orders([
      'limit' => 20,
      'payment_method' => $this->id,
      'return' => 'objects',
    ]);

    if (!is_array($orders)) {
      return null;
    }

    foreach ($orders as $order) {
      if (!$order instanceof WC_Order) {
        continue;
      }

      if ((string) $order->get_order_number() === (string) $order_number) {
        return $order;
      }
    }

    return null;
  }

  private function apply_webhook_reconciliation($order, $payload, $trace_id) {
    $event_type = isset($payload['event_type']) ? strtolower((string) $payload['event_type']) : '';
    if (!preg_match(self::WEBHOOK_EVENT_PATTERN, $event_type)) {
      return 'ignored_event_type';
    }
    $recorded_refund = $this->get_recorded_refund_for_webhook($order, $payload);
    if ($recorded_refund && $this->recorded_refund_payload_matches($recorded_refund, $payload)) {
      // Acknowledge a completed receipt without resolving a newer action or
      // clearing another reason for review. No financial operation is created.
      $order->add_order_note('Webhook reconciliation: NMI refund success matches the WooCommerce-recorded refund. Reference: ' . $trace_id);
      return 'refund_already_recorded';
    }
    $confirmed_checkout = $this->webhook_correlates_checkout_attempt($order, $payload, 'sale')
      || $this->webhook_correlates_checkout_attempt($order, $payload, 'auth');
    $gateway_details = isset($payload['gateway']) && is_array($payload['gateway']) ? $payload['gateway'] : [];
    $text = isset($payload['responsetext'])
      ? (string) $payload['responsetext']
      : (isset($payload['message'])
        ? (string) $payload['message']
        : (isset($gateway_details['response_text']) ? (string) $gateway_details['response_text'] : 'Webhook update received.'));
    $trans_id = isset($payload['transactionid'])
      ? (string) $payload['transactionid']
      : (isset($payload['transaction_id']) ? (string) $payload['transaction_id'] : '');

    if ($this->has_unresolved_followup($order)
      && !$this->webhook_correlates_pending_followup($order, $payload, $event_type)) {
      $order->add_order_note('Webhook did not match the currently unresolved gateway action. Existing transaction state retained; verify in NMI before retrying. ' . $this->with_trace($text, $trace_id));
      $order->update_meta_data('_edge_nmi_needs_review', 'yes');
      $order->save();
      return 'unmatched_followup_event_needs_review';
    }

    if (($confirmed_checkout || $this->webhook_correlates_pending_followup($order, $payload, $event_type))
      && preg_match('/^transaction\.(sale|auth|capture|void|refund)\.(success|failure)$/', $event_type, $event)) {
      $order->update_meta_data('_edge_nmi_confirmed_result', [
        'trace_id' => (string) $order->get_meta($confirmed_checkout ? '_edge_nmi_last_trace_id' : '_edge_nmi_followup_trace_id', true),
        'action' => $event[1], 'outcome' => $event[2], 'transaction_id' => $trans_id,
      ]);
    }

    if ($trans_id !== '' && strpos($event_type, '.void.') === false && strpos($event_type, '.refund.') === false) {
      $order->update_meta_data('_edge_nmi_last_transaction_id', sanitize_text_field($trans_id));
    }

    // NMI transaction lifecycle events must be handled by transaction type
    // before generic response/condition fields. For example, a successful auth
    // commonly has response=1 and condition=pending, but it is not captured.
    if ($event_type === 'transaction.auth.success') {
      if ($order->is_paid()) {
        $order->add_order_note('Webhook reconciliation: late authorization success received after payment completion; paid state retained. ' . $this->with_trace($text, $trace_id));
        $order->save();
        return 'authorized_paid_state_retained';
      }

      if ($trans_id !== '' && trim((string) $order->get_transaction_id()) === '') {
        $order->set_transaction_id(sanitize_text_field($trans_id));
      }

      if (!$order->has_status('on-hold')) {
        $order->update_status('on-hold', 'Webhook reconciliation: authorization approved; capture required. ' . $this->with_trace($text, $trace_id));
      } elseif ((string) $order->get_meta('_edge_nmi_last_result', true) !== 'approved_auth') {
        $order->add_order_note('Webhook reconciliation: authorization approved; capture required. ' . $this->with_trace($text, $trace_id));
      }

      $order->update_meta_data('_edge_nmi_last_result', 'approved_auth');
      $order->update_meta_data('_edge_nmi_authorized_amount', wc_format_decimal($order->get_meta('_edge_nmi_last_submitted_amount', true) ?: $order->get_total(), 2));
      $order->update_meta_data('_edge_nmi_authorized_currency', strtoupper((string) ($order->get_meta('_edge_nmi_last_submitted_currency', true) ?: $order->get_currency())));
      $order->update_meta_data('_edge_nmi_capture_in_flight', 'no');
      $order->update_meta_data('_edge_nmi_needs_review', 'no');
      $order->save();
      return 'authorized';
    }

    if ($event_type === 'transaction.auth.failure') {
      // A contradictory/late failure must not erase a previously approved
      // authorization. It may still be live at the gateway, so preserve the
      // hold and block a second sale until an operator reconciles it.
      if ((string) $order->get_meta('_edge_nmi_last_result', true) === 'approved_auth') {
        $order->add_order_note('Webhook mismatch: authorization failure received after authorization approval. Existing authorization state retained; verify in NMI before retrying. ' . $this->with_trace($text, $trace_id));
        $order->update_meta_data('_edge_nmi_needs_review', 'yes');
        $order->save();
        return 'auth_failure_after_approval_needs_review';
      }

      if ($this->has_unresolved_payment_result($order)
        && !$this->webhook_correlates_checkout_attempt($order, $payload, 'auth')) {
        $order->add_order_note('Webhook mismatch: authorization failure received while the payment outcome is unresolved. Existing state retained; verify in NMI before retrying. ' . $this->with_trace($text, $trace_id));
        $order->update_meta_data('_edge_nmi_needs_review', 'yes');
        $order->save();
        return 'auth_failure_during_unresolved_attempt_needs_review';
      }

      if ($order->is_paid()) {
        $order->add_order_note('Webhook mismatch: authorization failure received after paid state. Needs review. ' . $this->with_trace($text, $trace_id));
        $order->update_meta_data('_edge_nmi_needs_review', 'yes');
        $order->save();
        return 'mismatch_needs_review';
      }

      if (!$order->has_status('failed')) {
        $order->update_status('failed', 'Webhook reconciliation: authorization failed. ' . $this->with_trace($text, $trace_id));
      }
      $order->update_meta_data('_edge_nmi_last_result', 'declined_or_failed');
      $order->update_meta_data('_edge_nmi_capture_in_flight', 'no');
      $order->update_meta_data('_edge_nmi_needs_review', 'no');
      $order->save();
      return 'failed';
    }

    if ($event_type === 'transaction.auth.unknown') {
      if (!$order->is_paid() && (string) $order->get_meta('_edge_nmi_last_result', true) !== 'approved_auth' && !$order->has_status('pending')) {
        $order->update_status('pending', 'Webhook reconciliation: authorization outcome unknown. Needs review. ' . $this->with_trace($text, $trace_id));
      } else {
        $order->add_order_note('Webhook reconciliation: authorization outcome unknown. Needs review. ' . $this->with_trace($text, $trace_id));
      }
      if ((string) $order->get_meta('_edge_nmi_last_result', true) !== 'approved_auth') {
        $order->update_meta_data('_edge_nmi_last_result', 'auth_unknown');
      }
      $order->update_meta_data('_edge_nmi_capture_in_flight', 'no');
      $order->update_meta_data('_edge_nmi_needs_review', 'yes');
      $order->save();
      return 'auth_unknown_needs_review';
    }

    if ($event_type === 'transaction.capture.success') {
      $was_paid = $order->is_paid();
      if (!$was_paid) {
        $order->payment_complete($trans_id);
      }

        $order->add_order_note('Webhook reconciliation: authorization captured. ' . $this->with_trace($text, $trace_id));

      if (!$was_paid) {
        $order->update_meta_data('_edge_nmi_last_result', 'approved_sale');
      }
      $order->update_meta_data('_edge_nmi_capture_in_flight', 'no');
      $order->update_meta_data('_edge_nmi_followup_state', 'resolved');
      $captured_amount = (string) $order->get_meta('_edge_nmi_captured_amount', true);
      $captured_amount_source = (string) $order->get_meta('_edge_nmi_captured_amount_source', true);
      $reported_capture_amount = $this->webhook_reported_action_amount($payload);
      if ($captured_amount === '' || ($captured_amount_source === 'generic_webhook' && $reported_capture_amount !== '')) {
        $captured_amount = $reported_capture_amount;
      }
      if ($captured_amount === '') {
        $followup_action = (string) $order->get_meta('_edge_nmi_followup_action', true);
        if ($followup_action === 'capture') {
          $captured_amount = (string) $order->get_meta('_edge_nmi_followup_amount', true);
        }
      }
      if ($captured_amount === '') {
        $captured_amount = (string) $order->get_meta('_edge_nmi_authorized_amount', true) ?: (string) $order->get_total();
      }
      $order->update_meta_data('_edge_nmi_captured_amount', wc_format_decimal($captured_amount, 2));
      $order->update_meta_data('_edge_nmi_captured_amount_source', 'capture_webhook');
      $order->update_meta_data('_edge_nmi_captured_currency', strtoupper((string) ($order->get_meta('_edge_nmi_authorized_currency', true) ?: $order->get_currency())));
      if ((string) $order->get_meta('_edge_nmi_capture_source', true) === '') {
        $order->update_meta_data('_edge_nmi_capture_source', 'webhook');
      }
      $order->update_meta_data('_edge_nmi_stock_check_required', 'no');
      if (!$was_paid) {
        $order->update_meta_data('_edge_nmi_needs_review', 'no');
      }
      $order->save();
      return 'paid';
    }

    if (in_array($event_type, ['transaction.capture.failure', 'transaction.capture.unknown'], true)) {
      $is_unknown_capture = ($event_type === 'transaction.capture.unknown');
      $capture_label = $is_unknown_capture ? 'outcome unknown' : 'failed';

      if ($order->is_paid()) {
        $order->add_order_note('Webhook mismatch: capture ' . $capture_label . ' received after paid state. Needs review. ' . $this->with_trace($text, $trace_id));
        $order->update_meta_data('_edge_nmi_needs_review', 'yes');
        $order->save();
        return 'mismatch_needs_review';
      }

      if (!$order->has_status('on-hold')) {
        $order->update_status('on-hold', 'Webhook reconciliation: capture ' . $capture_label . '; authorization retained. Needs review. ' . $this->with_trace($text, $trace_id));
      } else {
        $order->add_order_note('Webhook reconciliation: capture ' . $capture_label . '; authorization retained. Needs review. ' . $this->with_trace($text, $trace_id));
      }
      $prior_result = (string) $order->get_meta('_edge_nmi_last_result', true);
      if ($is_unknown_capture) {
        $order->update_meta_data('_edge_nmi_last_result', 'capture_unknown');
      } elseif ($prior_result !== 'approved_auth') {
        $order->update_meta_data('_edge_nmi_last_result', 'capture_failed');
      }
      $order->update_meta_data('_edge_nmi_capture_in_flight', 'no');
      $order->update_meta_data('_edge_nmi_followup_state', $is_unknown_capture ? 'outcome_unknown' : 'resolved');
      $order->update_meta_data('_edge_nmi_needs_review', 'yes');
      $order->save();
      return $is_unknown_capture ? 'capture_unknown_needs_review' : 'capture_failed_needs_review';
    }

    if ($event_type === 'transaction.void.success') {
      $followup_state = (string) $order->get_meta('_edge_nmi_followup_state', true);
      $followup_result = (string) $order->get_meta('_edge_nmi_last_result', true);
      $matching_pending_void = in_array(
        $followup_state,
        ['in_flight', 'approved_pending_local_commit'],
        true
      )
        && (string) $order->get_meta('_edge_nmi_followup_action', true) === 'void'
        && $this->webhook_correlates_pending_followup($order, $payload, $event_type);
      // The gateway may deliver its signed void-success webhook after
      // process_refund() has committed the approved response and marked the
      // follow-up resolved, or an earlier duplicate webhook incorrectly
      // flagged that same completed attempt for review. Accept the event only
      // when the recorded action, trace, and successful void result all match;
      // unrelated late voids on paid orders still require manual reconciliation.
      $matching_completed_void = in_array($followup_state, ['resolved', 'manual_review'], true)
        && $followup_result === 'voided'
        && (string) $order->get_meta('_edge_nmi_followup_action', true) === 'void'
        && $this->webhook_correlates_pending_followup($order, $payload, $event_type);
      $matching_void_attempt = $matching_pending_void || $matching_completed_void;

      if ($order->is_paid() && !$order->has_status('refunded') && !$matching_void_attempt) {
        // A void can refer to an earlier authorization or a different
        // transaction attempt. Never demote a paid WooCommerce order from a
        // webhook alone; retain fulfillment state and require reconciliation.
        $order->add_order_note('Webhook mismatch: gateway void success received after payment completion. Paid status retained; verify the transaction in NMI. ' . $this->with_trace($text, $trace_id));
        if ($trans_id !== '') {
          $order->update_meta_data('_edge_nmi_last_void_transaction_id', sanitize_text_field($trans_id));
        }
        $order->update_meta_data('_edge_nmi_followup_state', 'manual_review');
        $order->update_meta_data('_edge_nmi_needs_review', 'yes');
        $order->save();
        return 'paid_state_retained_void_needs_review';
      }

      if ($order->has_status('refunded')) {
        $order->add_order_note('Webhook reconciliation: gateway void confirmed; WooCommerce refunded status retained. ' . $this->with_trace($text, $trace_id));
      } elseif (!$matching_void_attempt && !$order->has_status('cancelled')) {
        $order->update_status('cancelled', 'Webhook reconciliation: authorization voided. ' . $this->with_trace($text, $trace_id));
      } elseif (!$matching_void_attempt && (string) $order->get_meta('_edge_nmi_last_result', true) !== 'voided') {
        $order->add_order_note('Webhook reconciliation: authorization voided. ' . $this->with_trace($text, $trace_id));
      }
      $order->update_meta_data('_edge_nmi_last_result', 'voided');
      if ($trans_id !== '') {
        $order->update_meta_data('_edge_nmi_last_void_transaction_id', sanitize_text_field($trans_id));
      }
      $order->update_meta_data('_edge_nmi_last_void_at', gmdate('c'));
      $order->update_meta_data('_edge_nmi_followup_state', 'resolved');
      $order->update_meta_data('_edge_nmi_stock_check_required', 'no');
      $order->update_meta_data('_edge_nmi_capture_in_flight', 'no');
      $order->update_meta_data('_edge_nmi_needs_review', 'no');
      $order->save();
      return 'voided';
    }

    if (in_array($event_type, ['transaction.void.failure', 'transaction.void.unknown'], true)) {
      $is_unknown_void = ($event_type === 'transaction.void.unknown');
      $void_label = $is_unknown_void ? 'outcome unknown' : 'failed';

      if (!$order->is_paid() && !$order->has_status('on-hold') && !$order->has_status('cancelled')) {
        $order->update_status('on-hold', 'Webhook reconciliation: void ' . $void_label . '; authorization may still be active. Needs review. ' . $this->with_trace($text, $trace_id));
      } else {
        $order->add_order_note('Webhook reconciliation: void ' . $void_label . '; authorization may still be active. Needs review. ' . $this->with_trace($text, $trace_id));
      }
      $order->update_meta_data('_edge_nmi_last_result', $is_unknown_void ? 'void_unknown' : 'void_failed');
      $order->update_meta_data('_edge_nmi_capture_in_flight', 'no');
      $order->update_meta_data('_edge_nmi_followup_state', $is_unknown_void ? 'outcome_unknown' : 'resolved');
      $order->update_meta_data('_edge_nmi_needs_review', 'yes');
      $order->save();
      return $is_unknown_void ? 'void_unknown_needs_review' : 'void_failed_needs_review';
    }

    if (in_array($event_type, ['transaction.refund.success', 'transaction.refund.failure', 'transaction.refund.unknown'], true)) {
      // NMI refund events may be out-of-band or may duplicate a Woo-initiated
      // refund. Do not create a second financial operation or mark the Woo
      // order refunded without a bound refund amount/reference. Preserve paid
      // state and surface the event for an operator to reconcile.
      $refund_result = substr($event_type, strlen('transaction.refund.'));
      $recorded_refund_id = (string) $order->get_meta('_edge_nmi_last_refund_transaction_id', true);
      if ($refund_result === 'success' && $trans_id !== '' && $trans_id === $recorded_refund_id) {
        $order->add_order_note('Webhook reconciliation: NMI refund success matches the WooCommerce-recorded refund. ' . $this->with_trace($text, $trace_id));
        $order->update_meta_data('_edge_nmi_followup_state', 'resolved');
        $order->save();
        return 'refund_already_recorded';
      }
      $order->add_order_note('Webhook reconciliation: NMI refund ' . $refund_result . ' event received. Verify the gateway amount and record the WooCommerce refund if needed. ' . $this->with_trace($text, $trace_id));
      if ($trans_id !== '') {
        $order->update_meta_data('_edge_nmi_last_refund_webhook_transaction_id', sanitize_text_field($trans_id));
      }
      $order->update_meta_data('_edge_nmi_followup_state', $refund_result === 'unknown' ? 'outcome_unknown' : ($refund_result === 'success' ? 'manual_review' : 'resolved'));
      $order->update_meta_data('_edge_nmi_needs_review', 'yes');
      $order->save();
      return 'refund_event_needs_review';
    }

    $is_paid = $event_type === 'transaction.sale.success';
    $is_failed = $event_type === 'transaction.sale.failure';
    $is_pending = $event_type === 'transaction.sale.unknown';

    if ($is_paid) {
      $was_paid = $order->is_paid();
      if (!$was_paid) {
        $order->payment_complete($trans_id);
      }

        $order->add_order_note('Webhook reconciliation: payment captured. ' . $this->with_trace($text, $trace_id));

      if (!$was_paid) {
        $order->update_meta_data('_edge_nmi_last_result', 'approved_sale');
      }
      // Do not let a delayed generic sale-success event overwrite a lower
      // partial-capture ledger already established by a capture event/action.
      if ((string) $order->get_meta('_edge_nmi_captured_amount', true) === '') {
        $order->update_meta_data('_edge_nmi_captured_amount', wc_format_decimal($order->get_meta('_edge_nmi_last_submitted_amount', true) ?: $order->get_total(), 2));
        $order->update_meta_data('_edge_nmi_captured_currency', strtoupper((string) ($order->get_meta('_edge_nmi_last_submitted_currency', true) ?: $order->get_currency())));
        $order->update_meta_data('_edge_nmi_captured_amount_source', 'generic_webhook');
      }
      if (!$was_paid) {
        $order->update_meta_data('_edge_nmi_needs_review', 'no');
      }
      $order->save();
      return 'paid';
    }

    if ($is_failed) {
      if ($order->is_paid()) {
        $order->add_order_note('Webhook mismatch: gateway marked payment failed after paid state. Needs review. ' . $this->with_trace($text, $trace_id));
        $order->update_meta_data('_edge_nmi_needs_review', 'yes');
        $order->save();
        return 'mismatch_needs_review';
      }

      if ($this->has_unresolved_payment_result($order)
        && !$this->webhook_correlates_checkout_attempt($order, $payload, 'sale')) {
        $order->add_order_note('Webhook mismatch: failure event received while the payment outcome is unresolved. Existing state retained; verify in NMI before retrying. ' . $this->with_trace($text, $trace_id));
        $order->update_meta_data('_edge_nmi_needs_review', 'yes');
        $order->save();
        return 'failure_during_unresolved_attempt_needs_review';
      }

      $order->update_status('failed', 'Webhook reconciliation: payment failed. ' . $this->with_trace($text, $trace_id));
      $order->update_meta_data('_edge_nmi_last_result', 'declined_or_failed');
      $order->update_meta_data('_edge_nmi_needs_review', 'no');
      $order->save();
      return 'failed';
    }

    if ($is_pending) {
      if ($order->is_paid()) {
        $order->add_order_note('Webhook mismatch: pending/unknown payment event received after payment completion. Paid status retained; verify the transaction in NMI. ' . $this->with_trace($text, $trace_id));
        $order->update_meta_data('_edge_nmi_needs_review', 'yes');
        $order->save();
        return 'paid_state_retained_pending_needs_review';
      }

      // A generic pending notification may arrive after an authorization
      // approval. Do not erase the state required by admin capture/void
      // controls, and do not treat an unconfirmed sale as a clean retry.
      $previous_result = (string) $order->get_meta('_edge_nmi_last_result', true);
      if ($previous_result === 'approved_auth') {
        if (!$order->has_status('on-hold')) {
          $order->update_status('on-hold', 'Webhook reconciliation: pending event received after authorization approval; authorization state retained. ' . $this->with_trace($text, $trace_id));
        } else {
          $order->add_order_note('Webhook reconciliation: pending event received after authorization approval; authorization state retained. ' . $this->with_trace($text, $trace_id));
        }
        $order->update_meta_data('_edge_nmi_needs_review', 'yes');
        $order->save();
        return 'authorized_pending_state_retained';
      }

      if (!$order->has_status('pending')) {
        $order->update_status('pending', 'Webhook reconciliation: awaiting final payment state. ' . $this->with_trace($text, $trace_id));
      } else {
        $order->add_order_note('Webhook reconciliation: awaiting final payment state. ' . $this->with_trace($text, $trace_id));
      }
      $order->update_meta_data('_edge_nmi_last_result', 'outcome_unknown');
      $order->update_meta_data('_edge_nmi_needs_review', 'yes');
      $order->save();
      return 'pending';
    }

    if ($order->is_paid()) {
      $order->add_order_note('Webhook reconciliation: unclassified payload received after payment completion; paid state retained. ' . $this->with_trace($text, $trace_id));
      $order->save();
      return 'unclassified_paid_state_retained';
    }

    $order->add_order_note('Webhook reconciliation: unclassified webhook payload. Needs review. ' . $this->with_trace($text, $trace_id));
    $order->update_meta_data('_edge_nmi_needs_review', 'yes');
    $order->save();
    return 'unclassified';
  }
}
