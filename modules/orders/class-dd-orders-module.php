<?php
/**
 * File:    modules/orders/class-dd-orders-module.php
 * Module:  DD_Orders_Module (extends DD_Module)
 * Purpose: Full order lifecycle management — placing orders, status
 *          transitions, email notifications, REST API routes, WooCommerce
 *          payment bridge (links WC order IDs to Dish Dash orders),
 *          and the Orders admin page. Also owns the Kitchen screen
 *          (v3.18.54) — a separate, standalone chrome-free admin page for
 *          tablets, see admin/pages/kitchen.php.
 *
 * Dependencies (this file needs):
 *   - DD_Module base class
 *   - DD_Ajax::register() for AJAX handlers
 *   - $wpdb global (dishdash_orders, dishdash_order_items tables)
 *   - dishdash-core/class-dd-helpers.php (dd_generate_order_number, dd_price)
 *   - WooCommerce: woocommerce_order_status_* hooks (payment bridge)
 *
 * Dependents (files that need this):
 *   - dishdash-core/class-dd-loader.php (instantiates this module)
 *   - assets/js/cart.js (calls dd_place_order, dd_get_order)
 *   - admin/pages/orders.php (loaded via render_orders())
 *
 * Hooks registered:
 *   - rest_api_init, admin_menu, admin_enqueue_scripts
 *   - woocommerce_order_status_completed → wc_payment_completed()
 *   - woocommerce_order_status_cancelled → wc_payment_cancelled()
 *   - cron_schedules → register_pesapal_cron_interval() (adds 'dd_one_minute')
 *   - dd_pesapal_reconcile_sweep → run_pesapal_reconcile_sweep() (1-min WP-Cron,
 *     v3.18.46 — unpaid-PesaPal-order reconciliation safety net; sped up to
 *     60s + overlap lock in v3.18.47, meant to be driven by a real server
 *     cron hitting wp-cron.php every minute rather than site traffic;
 *     v3.18.62 — self-healing: 72h window, tiered recheck frequency via
 *     last_reconciled_at, cancelled-but-paid handling, sweep heartbeat +
 *     PesaPal auth watchdog)
 *   - dd_email_retry_sweep → DD_Notifications::process_email_retry_queue()
 *     (v3.18.62, same 1-min 'dd_one_minute' schedule as the PesaPal sweep —
 *     order-email delivery guarantee, see class-dd-notifications.php)
 *   - admin_init → maybe_render_kitchen_screen() (v3.18.54 — intercepts
 *     ?page=dish-dash-kitchen before wp-admin chrome prints, same escape
 *     hatch pattern DD_Admin::maybe_serve_invoice() uses for the invoice page)
 *
 * WP-CLI: `wp dishdash pesapal recheck-failed` (v3.18.61, see
 *   modules/orders/class-dd-orders-cli.php / DD_PesaPal_CLI) — one-off
 *   historical recovery for failed PesaPal orders outside the reconcile
 *   sweep's window (48h as of v3.18.61, 72h as of v3.18.62).
 *
 * AJAX actions registered:
 *   dd_place_order (public), dd_get_order (public),
 *   dd_update_status (admin only)
 *   (dd_cancel_order removed in v3.10.29 — write-path IDOR, zero callers)
 *   dd_kitchen_feed, dd_mark_kitchen_notified (admin only, v3.18.54 —
 *     kitchen screen poll feed + manual Notify Kitchen button)
 *
 * REST routes: GET/PUT /dish-dash/v1/orders[/{id}[/status]] (admin only)
 *
 * Hooks fired:
 *   dish_dash_order_placed, dish_dash_order_status_changed,
 *   dish_dash_order_delivered
 *
 * DB tables owned:
 *   {prefix}dishdash_orders, {prefix}dishdash_order_items
 *   (v3.18.35: dishdash_orders.idempotency_key, VARCHAR(36) NULL, UNIQUE —
 *   see install.php and place_order()'s dedupe check)
 *   (v3.18.36: the dd_momo_pending_* transient (mtn_momo flow) also carries
 *   an idempotency_key now — see ajax_place_order()'s mtn_momo branch and
 *   ajax_momo_check_status())
 *
 * Depends on (modules): NONE — architecture rule
 *
 * Last modified: v3.1.13
 */
?>

<?php
/**
 * Dish Dash – Orders Module
 *
 * Handles order placement, status management,
 * WooCommerce bridge, and email notifications.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once plugin_dir_path( __FILE__ ) . 'class-dd-notifications.php';
require_once plugin_dir_path( __FILE__ ) . 'class-dd-customer-manager.php';
require_once plugin_dir_path( __FILE__ ) . 'class-dd-customer-profile.php';

class DD_Orders_Module extends DD_Module {

    protected string $id = 'orders';

    /** Gateway IDs that do NOT require online payment redirect */
    private const OFFLINE_GATEWAYS = [ 'cod', 'bacs', 'cheque' ];

    public function init(): void {
        DD_Customer_Manager::register_hooks();

        // REST API endpoints
        add_action( 'rest_api_init', [ $this, 'register_routes' ] );

        // AJAX handlers
        DD_Ajax::register( 'dd_place_order',       [ $this, 'ajax_place_order' ] );
        DD_Ajax::register( 'dd_get_order',         [ $this, 'ajax_get_order' ] );
        // dd_cancel_order deregistered in v3.10.29 — orphaned, guest-reachable,
        // no capability/ownership check (write-path IDOR). Admin cancellation
        // uses the separately-gated dd_update_status. Method kept as dead code.
        DD_Ajax::register( 'dd_update_status',     [ $this, 'ajax_update_status' ], false );
        DD_Ajax::register( 'dd_momo_check_status',   [ $this, 'ajax_momo_check_status' ],   true );
        DD_Ajax::register( 'dd_momo_claim_paid',     [ $this, 'ajax_momo_claim_paid' ],     true );
        DD_Ajax::register( 'dd_confirm_momo_payment', [ $this, 'ajax_confirm_momo_payment' ], false );
        DD_Ajax::register( 'dd_irembopay_confirm',   [ $this, 'ajax_irembopay_confirm' ],   true );
        DD_Ajax::register( 'dd_pesapal_check_status', [ $this, 'ajax_pesapal_check_status' ], true );
        DD_Ajax::register( 'dd_toggle_test',         [ $this, 'ajax_toggle_test' ],         false );
        DD_Ajax::register( 'dd_poll_notifications', [ $this, 'ajax_poll_notifications' ], false );

        // Kitchen screen (v3.18.54) — admin-only, same dd_manage_orders +
        // dish_dash_admin nonce gate as dd_update_status. dd_kitchen_feed is
        // the full-list/delta poll; dd_mark_kitchen_notified is the manual
        // "Notify Kitchen" button's AJAX call (replaces the old LS_KITCHEN
        // localStorage write — see admin/pages/orders.php).
        DD_Ajax::register( 'dd_kitchen_feed',           [ $this, 'ajax_kitchen_feed' ],           false );
        DD_Ajax::register( 'dd_mark_kitchen_notified',  [ $this, 'ajax_mark_kitchen_notified' ],  false );

        // Kitchen screen admin submenu — registered by this module directly
        // (not DD_Admin), per the architecture rule that each module owns its
        // own submenu. render_kitchen() is a stub: the real page is served
        // earlier, on admin_init, as a standalone chrome-free document (see
        // maybe_render_kitchen_screen() below) — this callback only runs if
        // that early intercept didn't fire for some reason.
        add_action( 'admin_menu', [ $this, 'register_kitchen_menu' ] );
        add_action( 'admin_init', [ $this, 'maybe_render_kitchen_screen' ] );
        add_action( 'wp_ajax_dd_mark_notifications_read', [ $this, 'ajax_mark_notifications_read' ] );
        add_action( 'wp_ajax_dd_kitchen_queue',           [ $this, 'ajax_kitchen_queue' ] );
        add_action( 'wp_ajax_dd_mark_month_paid',         [ $this, 'ajax_mark_month_paid' ] );

        // WooCommerce bridge — sync payment status
        add_action( 'woocommerce_order_status_completed', [ $this, 'wc_payment_completed' ] );
        add_action( 'woocommerce_order_status_cancelled', [ $this, 'wc_payment_cancelled' ] );

        // Online gateway notifications — fires after Pesapal/DPO payment confirmed
        add_action( 'woocommerce_payment_complete', [ 'DD_Notifications', 'on_payment_complete' ] );

        // PesaPal server-to-server IPN — authoritative order creation.
        // PesaPal posts to callback_url = home_url('/wc-api/wc_pesapal_gateway/'),
        // which WooCommerce routes to this action. The client-side status poll
        // (dd_pesapal_check_status) remains as a fast-path but is no longer
        // load-bearing; both share one idempotent creation routine.
        add_action( 'woocommerce_api_wc_pesapal_gateway', [ $this, 'handle_pesapal_ipn' ] );

        // PesaPal reconciliation sweep (v3.18.46) — safety net for when the IPN
        // reaches /wc-api/wc_pesapal_gateway/ but the order never gets promoted
        // (confirmed live on nyarutarama: DD-00231/00232 paid at PesaPal, IPN hit
        // 200 four times, order stayed unpaid — transient failure mid-request,
        // no retry existed until now). Re-checks unpaid PesaPal orders against
        // PesaPal's own API and promotes/fails them accordingly — same
        // idempotent paths the IPN and client poll already use.
        // v3.18.47: sped up from 5 minutes to 1 minute (driven by a real server
        // cron hitting wp-cron.php every minute, not site traffic). Existing
        // installs are migrated off the old 'dd_five_minutes' schedule below so
        // they don't need reactivation to pick up the faster interval.
        add_filter( 'cron_schedules', [ $this, 'register_pesapal_cron_interval' ] );
        add_action( 'dd_pesapal_reconcile_sweep', [ $this, 'run_pesapal_reconcile_sweep' ] );
        $scheduled = wp_get_scheduled_event( 'dd_pesapal_reconcile_sweep' );
        if ( ! $scheduled || 'dd_one_minute' !== $scheduled->schedule ) {
            wp_clear_scheduled_hook( 'dd_pesapal_reconcile_sweep' );
            wp_schedule_event( time(), 'dd_one_minute', 'dd_pesapal_reconcile_sweep' );
        }

        // Order-email delivery guarantee (v3.18.62) — processes
        // DD_Notifications' retry queue on the same 1-minute schedule the
        // PesaPal sweep already registers above, so a queued retry (1/5/15/
        // 30/60 min backoff) is never delayed by more than this cadence.
        add_action( 'dd_email_retry_sweep', [ 'DD_Notifications', 'process_email_retry_queue' ] );
        $email_scheduled = wp_get_scheduled_event( 'dd_email_retry_sweep' );
        if ( ! $email_scheduled || 'dd_one_minute' !== $email_scheduled->schedule ) {
            wp_clear_scheduled_hook( 'dd_email_retry_sweep' );
            wp_schedule_event( time(), 'dd_one_minute', 'dd_email_retry_sweep' );
        }

        // WP-CLI — one-off historical recovery for failed PesaPal orders
        // outside the reconcile sweep's 72h window (v3.18.61, window widened
        // in v3.18.62).
        if ( defined( 'WP_CLI' ) && WP_CLI ) {
            require_once DD_PLUGIN_DIR . 'modules/orders/class-dd-orders-cli.php';
            WP_CLI::add_command( 'dishdash pesapal', 'DD_PesaPal_CLI' );
        }

        // Branded thank-you page for online gateway orders
        add_action( 'woocommerce_thankyou', [ $this, 'on_order_received_page' ] );

        // Birthday WhatsApp — fired by WP-Cron 2 min after first order
        add_action( 'dd_send_birthday_whatsapp', [ $this, 'send_birthday_whatsapp' ], 10, 3 );

        // Admin assets
        add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_admin_assets' ] );

        // Shortcodes
        add_shortcode( 'dish_dash_track',   [ $this, 'shortcode_track' ] );
        // [dish_dash_account] registration removed in v3.10.44 (R1) — vestigial account page retired.
    }

    // ─────────────────────────────────────────
    //  BIRTHDAY WHATSAPP (WP-CRON)
    // ─────────────────────────────────────────

    /**
     * Fired by WP-Cron 2 minutes after first order.
     * Generates birthday token + stores wa.me URL as transient.
     * Never fires twice — guarded by dd_birthday_asked flag.
     */
    public function send_birthday_whatsapp(
        int    $customer_id,
        string $whatsapp,
        string $name
    ): void {
        global $wpdb;

        // Guard — never send twice
        $asked = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT dd_birthday_asked FROM {$wpdb->prefix}dishdash_customers WHERE id = %d",
            $customer_id
        ) );
        if ( $asked ) return;

        $phone = DD_Customer_Manager::normalize_phone( $whatsapp );
        if ( ! $phone ) return;

        // Generate token
        $token        = DD_Customer_Manager::generate_birthday_token( $customer_id );
        $birthday_url = home_url( '/birthday/?c=' . $token );
        $first_name   = explode( ' ', trim( $name ) )[0] ?: $name;

        // Build message
        $restaurant = get_option( 'dish_dash_restaurant_name', 'Khana Khazana' );
        $msg = implode( "\n", [
            '🎁 One more thing, ' . $first_name . '!',
            'We\'d love to surprise you on your birthday.',
            'Share it here (10 sec):',
            '👉 ' . $birthday_url,
            '— ' . $restaurant . ' 🍽',
        ] );

        $wa_url = 'https://wa.me/' . $phone . '?text=' . rawurlencode( $msg );

        // Store as transient — JS picks it up on next page load via cookie
        set_transient(
            'dd_birthday_wa_' . $customer_id,
            $wa_url,
            2 * HOUR_IN_SECONDS
        );

        // Mark asked — prevents repeat
        DD_Customer_Manager::mark_birthday_asked( $customer_id );
    }

    // ─────────────────────────────────────────
    //  ONLINE GATEWAY HELPERS
    // ─────────────────────────────────────────

    /**
     * Create a WooCommerce order from DD cart data.
     * Used for online payment gateways only.
     *
     * @param array  $data         Validated order data (customer_name, whatsapp, delivery_address, payment_method)
     * @param array  $cart_items   Items from DD_Cart::summary()['items']
     * @param float  $delivery_fee Calculated delivery fee
     * @return WC_Order|WP_Error
     */
    private function create_wc_order( array $data, array $cart_items, float $delivery_fee ) {
        $order = wc_create_order();
        if ( is_wp_error( $order ) ) return $order;

        // Add items
        foreach ( $cart_items as $item ) {
            $product = wc_get_product( $item['id'] );
            if ( ! $product ) continue;
            $order->add_product( $product, (int) $item['qty'] );
        }

        // Set addresses
        $name_parts = explode( ' ', trim( $data['customer_name'] ), 2 );
        $address = [
            'first_name' => $name_parts[0] ?? $data['customer_name'],
            'last_name'  => $name_parts[1] ?? '',
            'phone'      => $data['whatsapp'],
            'address_1'  => $data['delivery_address'],
            'country'    => 'RW',
        ];
        $order->set_address( $address, 'billing' );
        $order->set_address( $address, 'shipping' );

        // Set payment method
        $order->set_payment_method( $data['payment_method'] );

        // Add delivery fee as shipping line
        if ( $delivery_fee > 0 ) {
            $shipping = new WC_Order_Item_Shipping();
            $shipping->set_name( 'Delivery' );
            $shipping->set_total( $delivery_fee );
            $order->add_item( $shipping );
        }

        // Calculate and save
        $order->calculate_totals();
        $order->set_status( 'pending' );
        $order->save();

        // Internal tracking only — NOT shown to customer, NOT deducted from total
        $order->update_meta_data( '_dd_platform_fee', absint( get_option( 'dd_per_order_fee', 750 ) ) );
        $order->save_meta_data();

        return $order;
    }

    /**
     * Fires on WC order-received (thank-you) page.
     * Retrieves stored wa.me URL and injects auto-redirect JS.
     * Also marks DD order as paid.
     *
     * @param int $wc_order_id
     */
    public function on_order_received_page( int $wc_order_id ): void {
        $wc_order = wc_get_order( $wc_order_id );
        if ( ! $wc_order ) return;

        // Only handle orders placed through DishDash
        $dd_order_number = $wc_order->get_meta( '_dd_order_number' );
        $dd_order_id     = $wc_order->get_meta( '_dd_order_id' );
        if ( ! $dd_order_number ) return;

        // Update DD order status to processing
        global $wpdb;
        $old_dd_status = $wpdb->get_var( $wpdb->prepare(
            "SELECT status FROM {$wpdb->prefix}dishdash_orders WHERE id = %d",
            (int) $dd_order_id
        ) );
        $wpdb->update(
            $wpdb->prefix . 'dishdash_orders',
            [
                'status'         => 'processing',
                'payment_status' => 'paid',
            ],
            [ 'id' => (int) $dd_order_id ],
            [ '%s', '%s' ],
            [ '%d' ]
        );
        if ( $old_dd_status ) {
            self::recalculate_fee_for_status_change( (int) $dd_order_id, $old_dd_status, 'processing' );
        }

        // Get wa.me URL from transient
        $whatsapp_url = get_transient( 'dd_whatsapp_' . $wc_order_id );
        if ( $whatsapp_url ) {
            delete_transient( 'dd_whatsapp_' . $wc_order_id );
        }

        $eta = get_option( 'dd_delivery_eta', '30–45 minutes' );
        ?>
        <style>
            /* Hide default WC thank-you content */
            .woocommerce-order { display: none !important; }
        </style>
        <div class="dd-payment-confirmed">
            <div class="dd-confirm-panel">
                <div class="dd-confirm-panel__icon">&#9989;</div>
                <h2 class="dd-confirm-panel__title"><?php esc_html_e( 'Payment Confirmed!', 'dish-dash' ); ?></h2>
                <p class="dd-confirm-panel__order-num">Order #<?php echo esc_html( $dd_order_number ); ?></p>
                <p class="dd-confirm-panel__eta">&#128757; <?php esc_html_e( 'Estimated delivery:', 'dish-dash' ); ?> <?php echo esc_html( $eta ); ?></p>
                <a href="<?php echo esc_url( home_url( '/' ) ); ?>" class="dd-confirm-panel__close">
                    <?php esc_html_e( 'Back to Menu', 'dish-dash' ); ?>
                </a>
            </div>
        </div>
        <?php if ( $whatsapp_url ) : ?>
        <script>
            setTimeout( function() {
                window.location.href = <?php echo wp_json_encode( $whatsapp_url ); ?>;
            }, 800 );
        </script>
        <?php endif;
    }

    // ─────────────────────────────────────────
    //  REST API ROUTES
    // ─────────────────────────────────────────
    public function register_routes(): void {
        register_rest_route( 'dish-dash/v1', '/orders', [
            'methods'             => 'GET',
            'callback'            => [ $this, 'rest_get_orders' ],
            'permission_callback' => [ $this, 'admin_permission' ],
        ] );

        register_rest_route( 'dish-dash/v1', '/orders/(?P<id>\d+)', [
            'methods'             => 'GET',
            'callback'            => [ $this, 'rest_get_order' ],
            'permission_callback' => [ $this, 'order_permission' ],
        ] );

        register_rest_route( 'dish-dash/v1', '/orders/(?P<id>\d+)/status', [
            'methods'             => 'PUT',
            'callback'            => [ $this, 'rest_update_status' ],
            'permission_callback' => [ $this, 'admin_permission' ],
        ] );
    }

    // ─────────────────────────────────────────
    //  PLACE ORDER (main method)
    // ─────────────────────────────────────────
    /**
     * Persist the browser's GA4 identifiers on the order row (v3.18.63).
     * Deliberately a separate UPDATE (not part of the INSERT) with errors
     * suppressed: on an upgraded site the columns only exist after the
     * auto-migration guard runs, and a missing column must never fail an order.
     */
    private function store_ga_attribution( int $order_id, array $data ): void {
        $fields = [
            'ga_client_id'  => substr( preg_replace( '/[^0-9A-Za-z._\-]/', '', (string) ( $data['ga_client_id']  ?? '' ) ), 0, 64 ),
            'ga_session_id' => substr( preg_replace( '/\D/', '',                (string) ( $data['ga_session_id'] ?? '' ) ), 0, 32 ),
            'gclid'         => substr( preg_replace( '/[^0-9A-Za-z._\-]/', '', (string) ( $data['gclid']         ?? '' ) ), 0, 255 ),
        ];
        $fields = array_filter( $fields, 'strlen' );
        if ( ! $fields || $order_id < 1 ) {
            return;
        }
        global $wpdb;
        $prev = $wpdb->suppress_errors( true );
        $wpdb->update(
            $wpdb->prefix . 'dishdash_orders',
            $fields,
            [ 'id' => $order_id ],
            array_fill( 0, count( $fields ), '%s' ),
            [ '%d' ]
        );
        $wpdb->suppress_errors( $prev );
    }

    public function place_order( array $data ): array|WP_Error {
        global $wpdb;

        // Idempotency check (v3.18.35) — a client-generated key (crypto.randomUUID(),
        // sent once per checkout attempt from cart.js's #ddCartCheckout handler) that
        // lets a retried/duplicated request (double-click, near-simultaneous duplicate
        // tap — a future release may also retry this endpoint on a stale nonce) return
        // the ALREADY-CREATED order instead of inserting a second one. Shared by every
        // place_order() caller — IremboPay/PesaPal/generic-online/offline-COD (all v3.18.35)
        // and, since v3.18.36, mtn_momo's own caller too (ajax_momo_check_status(), which
        // reads the key back out of the dd_momo_pending_* transient it was stored in at
        // MoMo-initiation time — see investigation-momo-poll-duplicate-order.md). Column is
        // nullable+unique; has_idempotency_key_column() gates this cleanly during the
        // window between deploy and the auto-migration guard actually adding the column
        // on an upgraded (not fresh-install) site — see investigation-order-idempotency.md.
        $idempotency_key = isset( $data['idempotency_key'] ) ? substr( sanitize_text_field( $data['idempotency_key'] ), 0, 36 ) : '';
        if ( $idempotency_key && $this->has_idempotency_key_column() ) {
            $existing = $this->find_order_by_idempotency_key( $idempotency_key );
            if ( $existing ) {
                return $existing;
            }
        }

        // Validate required fields
        $required = [ 'customer_name', 'customer_phone', 'order_type', 'items' ];
        foreach ( $required as $field ) {
            if ( empty( $data[ $field ] ) ) {
                return new WP_Error( 'missing_field', sprintf( __( 'Missing required field: %s', 'dish-dash' ), $field ) );
            }
        }

        if ( empty( $data['items'] ) || ! is_array( $data['items'] ) ) {
            return new WP_Error( 'empty_cart', __( 'Your cart is empty.', 'dish-dash' ) );
        }

        // Calculate totals
        $totals = $this->calculate_totals( $data['items'], $data['delivery_fee'] ?? 0 );

        // Check minimum order
        $min_order = (float) DD_Settings::get( 'min_order', 0 );
        if ( $min_order > 0 && $totals['subtotal'] < $min_order ) {
            return new WP_Error(
                'min_order',
                sprintf( __( 'Minimum order is %s', 'dish-dash' ), dd_price( $min_order ) )
            );
        }

        // Generate order number
        $order_number = dd_generate_order_number();

        // Snapshot platform fee at order time — stored for month-end invoicing
        $fees_enabled    = get_option( 'dd_fees_enabled', '1' ) === '1';
        $dd_platform_fee = $fees_enabled ? absint( get_option( 'dd_per_order_fee', 750 ) ) : 0;

        // Build order row
        $order_data = [
            'order_number'        => $order_number,
            'branch_id'           => absint( $data['branch_id'] ?? 1 ),
            'customer_id'         => get_current_user_id() ?: null,
            'customer_name'       => sanitize_text_field( $data['customer_name'] ),
            'customer_phone'      => sanitize_text_field( $data['customer_phone'] ),
            'customer_email'      => sanitize_email( $data['customer_email'] ),
            'order_type'          => dd_valid_order_type( $data['order_type'] ),
            'status'              => 'pending',
            'subtotal'            => $totals['subtotal'],
            'delivery_fee'        => $totals['delivery_fee'],
            'discount'            => $totals['discount'],
            'tip'                 => (float) ( $data['tip'] ?? 0 ),
            'tax'                 => $totals['tax'],
            'total'               => $totals['total'],
            'payment_method'      => sanitize_text_field( $data['payment_method'] ?? 'cod' ),
            'payment_status'      => 'unpaid',
            'delivery_address'    => isset( $data['delivery_address'] ) ? wp_json_encode( $data['delivery_address'] ) : null,
            'special_instructions' => sanitize_textarea_field( $data['special_instructions'] ?? '' ),
            'scheduled_at'        => ! empty( $data['scheduled_at'] ) ? sanitize_text_field( $data['scheduled_at'] ) : null,
            'platform_fee'        => $dd_platform_fee,
        ];

        if ( $idempotency_key && $this->has_idempotency_key_column() ) {
            $order_data['idempotency_key'] = $idempotency_key;
        }

        // Insert order
        $inserted = $wpdb->insert(
            $wpdb->prefix . 'dishdash_orders',
            $order_data,
            array_fill( 0, count( $order_data ), '%s' )
        );

        if ( ! $inserted ) {
            // Race: a near-simultaneous duplicate request carrying the same
            // idempotency key won the insert between our lookup above and this
            // insert — the UNIQUE KEY on idempotency_key rejects ours. $wpdb
            // doesn't throw here (WordPress reports insert failures via a false
            // return + $wpdb->last_error, not an exception); detect this SPECIFIC
            // failure (both "Duplicate entry" and our column name, so an
            // unrelated insert failure — e.g. a truncation/other constraint
            // error — still falls through to the generic error below unchanged)
            // and treat it exactly like the dedupe hit above: look up and return
            // the winning request's row instead of surfacing a raw DB error.
            if (
                $idempotency_key && $this->has_idempotency_key_column() &&
                false !== stripos( (string) $wpdb->last_error, 'Duplicate entry' ) &&
                false !== stripos( (string) $wpdb->last_error, 'idempotency_key' )
            ) {
                $existing = $this->find_order_by_idempotency_key( $idempotency_key );
                if ( $existing ) {
                    return $existing;
                }
            }
            return new WP_Error( 'db_error', __( 'Failed to place order. Please try again.', 'dish-dash' ) );
        }

        $order_id = $wpdb->insert_id;

        // Stamp platform fee — column declared in install.php, added by auto-migration guard
        $wpdb->update(
            $wpdb->prefix . 'dishdash_orders',
            [ 'platform_fee' => $dd_platform_fee ],
            [ 'id'           => $order_id ],
            [ '%d' ],
            [ '%d' ]
        );

        // Insert order items
        $this->insert_order_items( $order_id, $data['items'] );

        // GA4 attribution (v3.18.63) — client_id/session_id/gclid captured in the
        // browser at checkout, for the server-side Measurement Protocol purchase.
        $this->store_ga_attribution( (int) $order_id, $data );

        // Pass platform_fee in hook payload so listeners can read it
        $order_data['platform_fee'] = $dd_platform_fee;

        // Fire action hook
        do_action( 'dish_dash_order_placed', $order_id, $order_data );

        // Customer email confirmation (no-ops when customer_email is empty)
        $this->send_order_confirmation( $order_id );
        // Restaurant notification now handled by DD_Notifications::on_order_created()
        // called from ajax_place_order() — not here, to avoid double-firing

        return [
            'order_id'     => $order_id,
            'order_number' => $order_number,
            'total'        => $totals['total'],
            'track_url'    => dd_track_url( $order_number ),
        ];
    }

    /**
     * Look up an existing order by idempotency key, in the EXACT same shape
     * place_order() returns for a fresh insert (order_id/order_number/total/
     * track_url) — so every calling branch's existing response-building code
     * in ajax_place_order() (IremboPay/PesaPal/generic-online/offline-COD)
     * works completely unmodified on a dedupe hit, first-success or otherwise.
     * Returns null if no row matches (a genuinely new key).
     */
    private function find_order_by_idempotency_key( string $idempotency_key ): ?array {
        global $wpdb;
        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT id, order_number, total FROM {$wpdb->prefix}dishdash_orders WHERE idempotency_key = %s LIMIT 1",
            $idempotency_key
        ) );

        if ( ! $row ) {
            return null;
        }

        return [
            'order_id'     => (int) $row->id,
            'order_number' => $row->order_number,
            'total'        => (float) $row->total,
            'track_url'    => dd_track_url( $row->order_number ),
        ];
    }

    /**
     * Whether idempotency_key exists on wp_dishdash_orders yet. Mirrors
     * has_pesapal_tracking_column() exactly (same static-memoized SHOW COLUMNS
     * check) — gates place_order()'s idempotency check/insert during the
     * window between a deploy and the auto-migration guard (dish-dash.php)
     * actually running dbDelta() on an upgraded (not fresh-install) site.
     */
    private function has_idempotency_key_column(): bool {
        static $exists = null;
        if ( null !== $exists ) {
            return $exists;
        }
        global $wpdb;
        $col    = $wpdb->get_var( $wpdb->prepare(
            "SHOW COLUMNS FROM {$wpdb->prefix}dishdash_orders LIKE %s",
            'idempotency_key'
        ) );
        $exists = ! empty( $col );
        return $exists;
    }

    /**
     * Fold a cart line's separate `spice` label into its variation JSON for the
     * ORDER layer only (never the cart line — that keeps spice separate so it never
     * collides with the v3.11.5 price-side variation rebuild). Adding a "Spice Level"
     * pair means every existing reader (kitchen/admin WhatsApp, email, modal) shows
     * it with no reader change and no schema change. Our variation is always JSON or
     * empty; a non-empty non-JSON value is preserved untouched (no spice appended).
     */
    private static function merge_spice_into_variation( string $variation, string $spice ): string {
        $spice = trim( $spice );
        if ( '' === $spice ) {
            return $variation;
        }
        $data    = [];
        $trimmed = trim( $variation );
        if ( '' !== $trimmed && '{}' !== $trimmed ) {
            $decoded = json_decode( stripslashes( $trimmed ), true );
            if ( is_array( $decoded ) ) {
                $data = $decoded;
            } else {
                // Unexpected plain-text variation — leave it as-is rather than lose it.
                return $variation;
            }
        }
        $data['Spice Level'] = $spice;
        return wp_json_encode( $data );
    }

    // ─────────────────────────────────────────
    //  INSERT ORDER ITEMS
    // ─────────────────────────────────────────
    private function insert_order_items( int $order_id, array $items ): void {
        global $wpdb;

        foreach ( $items as $item ) {
            $menu_item_id = absint( $item['id'] ?? 0 );
            $qty          = absint( $item['qty'] ?? 1 );
            $price        = (float) ( $item['price'] ?? 0 );
            $addons       = $item['addons'] ?? [];
            $addon_total  = array_sum( array_column( $addons, 'price' ) );
            $line_total   = ( $price + $addon_total ) * $qty;

            $wpdb->insert(
                $wpdb->prefix . 'dishdash_order_items',
                [
                    'order_id'     => $order_id,
                    'menu_item_id' => $menu_item_id,
                    'item_name'    => sanitize_text_field( $item['name'] ?? '' ),
                    'quantity'     => $qty,
                    'unit_price'   => $price,
                    'addons'       => ! empty( $addons ) ? wp_json_encode( $addons ) : null,
                    'variation'    => sanitize_text_field( self::merge_spice_into_variation( $item['variation'] ?? '', $item['spice'] ?? '' ) ),
                    'special_note' => sanitize_textarea_field( $item['note'] ?? '' ),
                    'line_total'   => $line_total,
                ],
                [ '%d', '%d', '%s', '%d', '%f', '%s', '%s', '%s', '%f' ]
            );
        }
    }

    // ─────────────────────────────────────────
    //  CALCULATE TOTALS
    // ─────────────────────────────────────────
    public function calculate_totals( array $items, float $delivery_fee = 0 ): array {
        $subtotal = 0;

        foreach ( $items as $item ) {
            $price       = (float) ( $item['price'] ?? 0 );
            $qty         = absint( $item['qty'] ?? 1 );
            $addon_total = array_sum( array_column( $item['addons'] ?? [], 'price' ) );
            $subtotal   += ( $price + $addon_total ) * $qty;
        }

        $tax_rate = (float) DD_Settings::get( 'tax_rate', 0 ) / 100;
        $tax      = round( $subtotal * $tax_rate, 2 );
        $total    = $subtotal + $delivery_fee + $tax;

        return [
            'subtotal'     => round( $subtotal, 2 ),
            'delivery_fee' => round( $delivery_fee, 2 ),
            'discount'     => 0,
            'tax'          => $tax,
            'total'        => round( $total, 2 ),
        ];
    }

    // ─────────────────────────────────────────
    //  GET ORDER
    // ─────────────────────────────────────────
    public function get_order( int $order_id ): ?object {
        global $wpdb;
        return $wpdb->get_row(
            $wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}dishdash_orders WHERE id = %d",
                $order_id
            )
        );
    }

    /**
     * Stamp dd_customer_id on an order from a DD_Customer_Manager::upsert()
     * result (v3.15.5, Release B Stage 2). upsert()'s 'customer_id' is already
     * the real wp_dishdash_customers.id — never the WP user ID (that's the
     * SEPARATE, untouched `customer_id` column) — so this is a direct copy,
     * not a resolution. No-op if the customer couldn't be resolved (phone
     * didn't normalize) — dd_customer_id just stays NULL, same as an orphan
     * from the Stage 2 backfill.
     */
    private function set_order_dd_customer_id( int $order_id, array $customer_result ): void {
        if ( $order_id < 1 || empty( $customer_result['customer_id'] ) ) {
            return;
        }
        global $wpdb;
        $wpdb->update(
            $wpdb->prefix . 'dishdash_orders',
            [ 'dd_customer_id' => (int) $customer_result['customer_id'] ],
            [ 'id' => $order_id ],
            [ '%d' ],
            [ '%d' ]
        );
    }

    public function get_order_items( int $order_id ): array {
        global $wpdb;
        return $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}dishdash_order_items WHERE order_id = %d",
                $order_id
            )
        );
    }

    public function get_orders( array $args = [] ): array {
        global $wpdb;

        $where  = '1=1';
        $values = [];

        if ( ! empty( $args['status'] ) ) {
            $where   .= ' AND status = %s';
            $values[] = $args['status'];
        }

        if ( ! empty( $args['branch_id'] ) ) {
            $where   .= ' AND branch_id = %d';
            $values[] = $args['branch_id'];
        }

        if ( ! empty( $args['customer_id'] ) ) {
            $where   .= ' AND customer_id = %d';
            $values[] = $args['customer_id'];
        }

        $limit  = absint( $args['limit'] ?? 20 );
        $offset = absint( $args['offset'] ?? 0 );

        $sql = "SELECT * FROM {$wpdb->prefix}dishdash_orders WHERE {$where} ORDER BY created_at DESC LIMIT %d OFFSET %d";

        $values[] = $limit;
        $values[] = $offset;

        return $wpdb->get_results( $wpdb->prepare( $sql, $values ) );
    }

    // ─────────────────────────────────────────
    //  UPDATE ORDER STATUS
    // ─────────────────────────────────────────
    public function update_status( int $order_id, string $new_status, bool $send_email = true ): bool {
        global $wpdb;

        $order = $this->get_order( $order_id );
        if ( ! $order ) return false;

        $old_status = $order->status;

        // Validate transition
        $allowed = dd_order_status_transitions()[ $old_status ] ?? [];
        if ( ! in_array( $new_status, $allowed, true ) ) {
            return false;
        }

        $now = current_time( 'mysql' );

        $timestamp_col = null;
        switch ( $new_status ) {
            case 'confirmed': $timestamp_col = 'confirmed_at'; break;
            case 'preparing': $timestamp_col = 'preparing_at'; break;
            case 'ready':     $timestamp_col = 'ready_at';     break;
            case 'delivered': $timestamp_col = 'delivered_at'; break;
            case 'cancelled': $timestamp_col = 'cancelled_at'; break;
        }

        $update_data   = [ 'status' => $new_status ];
        $update_format = [ '%s' ];

        if ( $timestamp_col ) {
            $update_data[ $timestamp_col ] = $now;
            $update_format[]               = '%s';
        }

        $updated = $wpdb->update(
            $wpdb->prefix . 'dishdash_orders',
            $update_data,
            [ 'id' => $order_id ],
            $update_format,
            [ '%d' ]
        );

        if ( $updated ) {
            do_action( 'dish_dash_order_status_changed', $order_id, $old_status, $new_status );

            if ( 'delivered' === $new_status ) {
                do_action( 'dish_dash_order_delivered', $order_id );
            }

            // Notify customer of status change — skippable (v3.18.56) for
            // callers that change many orders in one request (bulk actions),
            // where one email per row firing automatically would surprise
            // staff who only meant to tidy up records, not notify customers.
            if ( $send_email ) {
                $this->send_status_update( $order_id, $new_status );
            }

            self::recalculate_fee_for_status_change( $order_id, $old_status, $new_status );
        }

        return (bool) $updated;
    }

    // ─────────────────────────────────────────
    //  FEE RECALCULATION
    // ─────────────────────────────────────────
    /**
     * Recalculate platform_fee when an order status changes, and log the
     * billing ledger event on delivery.
     *
     * Fee policy:
     *  - Cancel: zero the fee
     *  - Revert from delivered: zero the fee
     *  - Re-deliver after revert (fee currently 0): restore from dd_per_order_fee
     *  - All other transitions: no-op
     *
     * Idempotent: if fee is already at the target value, skips the DB write.
     * WC post meta _dd_platform_fee is mirrored for orders with wc_order_id set.
     *
     * Ledger policy (v3.18.2 — decoupled from the fee-restore branch above,
     * see investigation-ledger-missing-orders.md): fires unconditionally on
     * every transition TO delivered, matching assign_reservation_fee_if_zero()'s
     * pattern on the reservation side. Previously only fired inside the
     * platform_fee===0 branch, which — since platform_fee is stamped non-zero
     * on every order at creation (place_order(), v3.4.91) — essentially never
     * matches on a normal first delivery, so normal deliveries were silently
     * never logged; only the periodic backfill script was populating the
     * ledger's order rows. UNIQUE KEY(source_type, source_id) + INSERT IGNORE
     * in DD_Billing_Ledger_Module::log() remains the sole duplicate guard for
     * a reopen-then-redeliver cycle re-entering this method a second time.
     *
     * @param int    $order_id   dishdash_orders.id
     * @param string $old_status Status before transition
     * @param string $new_status Status after transition
     */
    public static function recalculate_fee_for_status_change( int $order_id, string $old_status, string $new_status ): void {
        global $wpdb;

        if ( $order_id <= 0 || $old_status === $new_status ) {
            return;
        }

        $table = $wpdb->prefix . 'dishdash_orders';

        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT platform_fee, wc_order_id, branch_id, is_test FROM {$table} WHERE id = %d",
            $order_id
        ) );

        if ( ! $row ) {
            return;
        }

        $current_fee = (int) $row->platform_fee;
        $wc_order_id = $row->wc_order_id ? (int) $row->wc_order_id : 0;

        $target_fee = null;

        if ( $new_status === 'cancelled' ) {
            $target_fee = 0;
        } elseif ( $old_status === 'delivered' && $new_status !== 'delivered' ) {
            $target_fee = 0;
        } elseif ( $new_status === 'delivered' && $old_status !== 'delivered' && $current_fee === 0 ) {
            $fees_enabled = get_option( 'dd_fees_enabled', '1' ) === '1';
            $target_fee   = $fees_enabled ? (int) get_option( 'dd_per_order_fee', 750 ) : 0;
        }

        if ( $target_fee !== null && $current_fee !== $target_fee ) {
            $wpdb->update(
                $table,
                [ 'platform_fee' => $target_fee ],
                [ 'id'           => $order_id ],
                [ '%d' ],
                [ '%d' ]
            );

            if ( $wc_order_id > 0 && function_exists( 'wc_get_order' ) ) {
                $wc_order = wc_get_order( $wc_order_id );
                if ( $wc_order ) {
                    $wc_order->update_meta_data( '_dd_platform_fee', $target_fee );
                    $wc_order->save();
                }
            }
        }

        // Billing ledger — fires on every transition TO delivered, using the
        // order's effective fee: $target_fee if this transition just changed
        // it (the revert/redeliver case above), otherwise $current_fee (the
        // normal case — already correct since order creation).
        if ( $new_status === 'delivered' && $old_status !== 'delivered' ) {
            $billed_fee = $target_fee !== null ? $target_fee : $current_fee;
            if ( $billed_fee > 0 ) {
                do_action( 'dd_log_billing_event', [
                    'source_type' => 'order',
                    'source_id'   => $order_id,
                    'branch_id'   => (int) $row->branch_id,
                    'is_test'     => (int) $row->is_test,
                    'amount'      => $billed_fee,
                ] );
            }
        }
    }

    // ─────────────────────────────────────────
    //  WOOCOMMERCE BRIDGE
    // ─────────────────────────────────────────
    public function wc_payment_completed( int $wc_order_id ): void {
        global $wpdb;
        $wpdb->update(
            $wpdb->prefix . 'dishdash_orders',
            [ 'payment_status' => 'paid' ],
            [ 'wc_order_id'    => $wc_order_id ],
            [ '%s' ],
            [ '%d' ]
        );
    }

    public function wc_payment_cancelled( int $wc_order_id ): void {
        global $wpdb;
        $dd_row = $wpdb->get_row( $wpdb->prepare(
            "SELECT id, status FROM {$wpdb->prefix}dishdash_orders WHERE wc_order_id = %d",
            $wc_order_id
        ) );
        $wpdb->update(
            $wpdb->prefix . 'dishdash_orders',
            [ 'payment_status' => 'unpaid', 'status' => 'cancelled' ],
            [ 'wc_order_id'    => $wc_order_id ],
            [ '%s', '%s' ],
            [ '%d' ]
        );
        if ( $dd_row ) {
            self::recalculate_fee_for_status_change( (int) $dd_row->id, $dd_row->status, 'cancelled' );
        }
    }

    // ─────────────────────────────────────────
    //  EMAIL NOTIFICATIONS
    // ─────────────────────────────────────────
    private function send_order_confirmation( int $order_id ): void {
        $order = $this->get_order( $order_id );
        if ( ! $order ) return;

        $items   = $this->get_order_items( $order_id );
        $subject = sprintf( __( 'Order Confirmed — %s', 'dish-dash' ), $order->order_number );

        $message = $this->get_email_template( 'order-confirmation', [
            'order' => $order,
            'items' => $items,
        ] );

        wp_mail(
            $order->customer_email,
            $subject,
            $message,
            [ 'Content-Type: text/html; charset=UTF-8' ]
        );
    }

    private function notify_restaurant( int $order_id ): void {
        $order   = $this->get_order( $order_id );
        if ( ! $order ) return;

        $items   = $this->get_order_items( $order_id );
        $to      = get_option( 'admin_email' );
        $subject = sprintf( __( 'New Order Received — %s', 'dish-dash' ), $order->order_number );

        $message = $this->get_email_template( 'new-order-admin', [
            'order' => $order,
            'items' => $items,
        ] );

        wp_mail( $to, $subject, $message, [ 'Content-Type: text/html; charset=UTF-8' ] );
    }

    private function send_status_update( int $order_id, string $status ): void {
        $order = $this->get_order( $order_id );
        if ( ! $order || empty( $order->customer_email ) ) return;

        $subject = sprintf(
            __( 'Your Order %s is now %s', 'dish-dash' ),
            $order->order_number,
            dd_order_status_label( $status )
        );

        $message = $this->get_email_template( 'order-status-update', [
            'order'  => $order,
            'status' => $status,
        ] );

        wp_mail(
            $order->customer_email,
            $subject,
            $message,
            [ 'Content-Type: text/html; charset=UTF-8' ]
        );
    }

    private function get_email_template( string $template, array $vars = [] ): string {
        return $this->get_template( "emails/{$template}.php", $vars );
    }

    // ─────────────────────────────────────────
    //  AJAX HANDLERS
    // ─────────────────────────────────────────
    public function ajax_place_order(): void {
        DD_Ajax::verify_nonce();

        // ─── 1. Read & validate form fields ───────────────────────────
        $customer_name    = sanitize_text_field( $_POST['customer_name']    ?? '' );
        $whatsapp         = sanitize_text_field( $_POST['whatsapp']         ?? '' );
        $delivery_address = sanitize_text_field( $_POST['delivery_address'] ?? '' );
        $payment_method   = sanitize_text_field( $_POST['payment_method']   ?? 'pay_on_delivery' );
        // v3.18.35 — client-generated (crypto.randomUUID(), cart.js's #ddCartCheckout
        // handler) idempotency key, threaded into every place_order() call below.
        // mtn_momo doesn't call place_order() directly from here (see the mtn_momo
        // branch below) — it stores this same key in the dd_momo_pending_* transient
        // instead, for ajax_momo_check_status() to read back out and pass through
        // once payment confirms (v3.18.36, see investigation-momo-poll-duplicate-order.md).
        // No whitelist to extend for this field — every POST key here is read
        // individually, same as the four above.
        $idempotency_key  = sanitize_text_field( $_POST['idempotency_key']  ?? '' );
        // v3.18.63 — GA4 identifiers captured by cart.js at checkout; sanitized
        // again inside store_ga_attribution(). Threaded into every place_order()
        // call and the MTN/PesaPal pending transients below.
        $ga_attr = [
            'ga_client_id'  => sanitize_text_field( wp_unslash( $_POST['ga_client_id']  ?? '' ) ),
            'ga_session_id' => sanitize_text_field( wp_unslash( $_POST['ga_session_id'] ?? '' ) ),
            'gclid'         => sanitize_text_field( wp_unslash( $_POST['gclid']         ?? '' ) ),
        ];

        if ( ! $customer_name ) {
            wp_send_json_error( [ 'message' => __( 'Please enter your full name.', 'dish-dash' ) ] );
            return;
        }
        if ( ! $whatsapp ) {
            wp_send_json_error( [ 'message' => __( 'Please enter your WhatsApp number.', 'dish-dash' ) ] );
            return;
        }
        if ( ! $delivery_address ) {
            wp_send_json_error( [ 'message' => __( 'Please enter your delivery address.', 'dish-dash' ) ] );
            return;
        }

        // ─── 2. Get cart from server (never trust client items) ────────
        $cart    = new DD_Cart();
        $summary = $cart->summary();

        if ( empty( $summary['items'] ) ) {
            wp_send_json_error( [ 'message' => __( 'Your cart is empty.', 'dish-dash' ) ] );
            return;
        }

        // ─── 3. Calculate delivery fee server-side ─────────────────────
        $threshold    = (float) get_option( 'dd_free_delivery_threshold', 10000 );
        $delivery_fee = $summary['subtotal'] >= $threshold
            ? 0.0
            : (float) get_option( 'dd_delivery_fee', 1500 );

        // ─── 4. Branch: MoMo / online / offline gateway ───────────────
        // Manual MoMo (scan & pay) is placed UP FRONT like COD. Treat it as an
        // offline (no-redirect) flow so it NEVER enters the online branch or the
        // Collections/PesaPal "Option B" transient-then-confirm path. It does not
        // touch DD_MoMo, dd_momo_check_status, or any transient payload.
        $is_online = ! in_array( $payment_method, self::OFFLINE_GATEWAYS, true )
                     && 'momo_manual' !== $payment_method;

        // ─── 4a. MTN MoMo — in-drawer, no WC redirect ─────────────────
        if ( 'mtn_momo' === $payment_method ) {
            $momo = new DD_MoMo();
            if ( ! $momo->is_configured() ) {
                wp_send_json_error( [ 'message' => 'MTN MoMo is not configured. Please contact the restaurant.' ] );
                return;
            }

            $phone = sanitize_text_field( $_POST['momo_phone'] ?? '' );
            if ( ! $phone ) {
                wp_send_json_error( [ 'message' => 'Please enter your MTN MoMo number.' ] );
                return;
            }

            // Calculate total without creating order yet
            $totals = $this->calculate_totals( $summary['items'], $delivery_fee );
            $total  = $totals['total'];

            // Send USSD prompt — use a temp reference key based on phone + time
            $temp_key    = md5( $phone . $whatsapp . microtime() );
            $momo_result = $momo->request_to_pay( $phone, (float) $total, $temp_key );

            if ( ! $momo_result['success'] ) {
                wp_send_json_error( [ 'message' => $momo_result['error'] ?? 'MoMo payment initiation failed.' ] );
                return;
            }

            // Store full order data in transient — order is NOT created in DB yet.
            // idempotency_key (v3.18.36) is normally the same client-generated
            // key already present in $idempotency_key above (cart.js's
            // checkoutIdempotencyKey — sent unconditionally on every
            // dd_place_order request since v3.18.35, mtn_momo included, even
            // though this branch didn't use it until now). Falls back to a
            // server-generated one only if the client didn't send one (old
            // cached page, crypto.randomUUID() unavailable), so
            // ajax_momo_check_status() below always has a real key to hand to
            // place_order()'s existing dedupe mechanism (v3.18.35) — reused
            // exactly as-is, no second mechanism. See
            // investigation-momo-poll-duplicate-order.md.
            $momo_idempotency_key = $idempotency_key ?: wp_generate_uuid4();
            set_transient( 'dd_momo_pending_' . $momo_result['reference_id'], [
                'customer_name'    => $customer_name,
                'customer_phone'   => $whatsapp,
                'delivery_address' => $delivery_address,
                'items'            => $summary['items'],
                'delivery_fee'     => $delivery_fee,
                'total'            => $total,
                'idempotency_key'  => $momo_idempotency_key,
            ] + $ga_attr, 30 * MINUTE_IN_SECONDS );

            wp_send_json_success( [
                'momo'         => true,
                'order_id'     => 0,
                'order_number' => '—',
                'reference_id' => $momo_result['reference_id'],
                'total'        => $total,
            ] );
            return;
        }

        // ─── 4b. IremboPay — in-drawer, no WC redirect ───────────────
        if ( 'irembopay' === $payment_method ) {
            if ( ! class_exists( 'IremboPay_API' ) ) {
                wp_send_json_error( [ 'message' => 'IremboPay plugin is not active.' ] );
                return;
            }

            $irembopay_settings = get_option( 'woocommerce_irembopay_settings', [] );
            $secret_key         = $irembopay_settings['secret_key']           ?? '';
            $public_key         = $irembopay_settings['public_key']           ?? '';
            $payment_identifier = $irembopay_settings['payment_identifier']   ?? '';
            $product_code       = $irembopay_settings['product_code']         ?? '';
            $expiry_hours       = (int) ( $irembopay_settings['invoice_expiry_hours'] ?? 24 );

            if ( empty( $secret_key ) || empty( $public_key ) ) {
                wp_send_json_error( [ 'message' => 'IremboPay is not configured. Please contact the restaurant.' ] );
                return;
            }

            // Create DD order first
            $result = $this->place_order( [
                'customer_name'    => $customer_name,
                'customer_phone'   => $whatsapp,
                'customer_email'   => '',
                'order_type'       => 'delivery',
                'items'            => $summary['items'],
                'delivery_fee'     => $delivery_fee,
                'payment_method'   => 'irembopay',
                'delivery_address' => $delivery_address,
                'idempotency_key'  => $idempotency_key,
            ] + $ga_attr );

            if ( is_wp_error( $result ) ) {
                wp_send_json_error( [ 'message' => $result->get_error_message() ] );
                return;
            }

            $order_id     = $result['order_id'];
            $order_number = $result['order_number'];
            $total        = $result['total'];

            // Build invoice line items from cart
            $invoice_items = [];
            foreach ( $summary['items'] as $item ) {
                $addon_total = array_sum( array_column( $item['addons'] ?? [], 'price' ) );
                $unit_amount = (int) round( (float) $item['price'] + $addon_total );
                $line        = [
                    'unitAmount' => $unit_amount,
                    'quantity'   => (int) ( $item['qty'] ?? 1 ),
                ];
                if ( ! empty( $product_code ) ) {
                    $line['code'] = $product_code;
                }
                $invoice_items[] = $line;
            }

            // Add delivery fee as a line item if applicable
            if ( $delivery_fee > 0 ) {
                $fee_line = [ 'unitAmount' => (int) round( $delivery_fee ), 'quantity' => 1 ];
                if ( ! empty( $product_code ) ) {
                    $fee_line['code'] = $product_code;
                }
                $invoice_items[] = $fee_line;
            }

            $expiry_at = ( new DateTime( 'now', new DateTimeZone( wp_timezone_string() ) ) )
                ->modify( "+{$expiry_hours} hours" )
                ->format( DateTime::ATOM );

            $invoice_data = [
                'transactionId'            => sprintf( 'DD-%d-%s', $order_id, wp_generate_password( 8, false ) ),
                'paymentAccountIdentifier' => $payment_identifier,
                'customer'                 => [
                    'phoneNumber' => $whatsapp,
                    'name'        => $customer_name,
                ],
                'paymentItems' => $invoice_items,
                'description'  => 'Dish Dash order #' . $order_number,
                'language'     => 'EN',
                'expiryAt'     => $expiry_at,
            ];

            $api      = new IremboPay_API( $secret_key );
            $response = $api->create_invoice( $invoice_data );

            if ( empty( $response['success'] ) || empty( $response['data']['invoiceNumber'] ) ) {
                wp_send_json_error( [ 'message' => 'IremboPay invoice creation failed: ' . ( $response['message'] ?? 'Unknown error' ) ] );
                return;
            }

            $invoice_number = $response['data']['invoiceNumber'];
            set_transient( 'dd_irembopay_invoice_' . $order_id, $invoice_number, 2 * HOUR_IN_SECONDS );

            $cart->clear();
            $customer_result = DD_Customer_Manager::upsert( $whatsapp, $customer_name, $delivery_address, (float) $total );
            $this->set_order_dd_customer_id( $order_id, $customer_result );

            wp_send_json_success( [
                'irembopay'      => true,
                'order_id'       => $order_id,
                'order_number'   => $order_number,
                'total'          => $total,
                'invoice_number' => $invoice_number,
                'public_key'     => $public_key,
            ] );
            return;
        }

        // ─── 4d. PesaPal — in-drawer iframe, no WC redirect ──────────────
        if ( 'pesapal' === $payment_method ) {
            $pesapal = new DD_PesaPal();
            if ( ! $pesapal->is_configured() ) {
                wp_send_json_error( [ 'message' => 'PesaPal is not configured. Please contact the restaurant.' ] );
                return;
            }

            // Calculate total without creating order yet (Option B)
            $totals = $this->calculate_totals( $summary['items'], $delivery_fee );
            $total  = $totals['total'];
            $ref    = 'DD-' . strtoupper( substr( md5( $whatsapp . microtime() ), 0, 12 ) );

            $result = $pesapal->submit_order(
                (float) $total,
                get_woocommerce_currency(),
                $ref,
                'Food order from ' . get_option( 'dish_dash_restaurant_name', 'Restaurant' ),
                $whatsapp,
                $customer_name
            );

            if ( ! $result['success'] ) {
                wp_send_json_error( [ 'message' => $result['error'] ] );
                return;
            }

            $tracking_id = $result['order_tracking_id'];

            // Persist the order row NOW (durable), before the customer is redirected
            // to PesaPal, so a later IPN/poll can PROMOTE it to paid even if the
            // transient has expired. It starts pending_payment/unpaid — excluded from
            // active orders, revenue, and dashboard notifications until promotion.
            //
            // This REQUIRES the pesapal_tracking_id column: the promote path finds
            // the row by it, and the UNIQUE index guards against a duplicate row. If
            // the migration has not run yet, we skip the up-front persist and fall
            // back to the transient-only create path (previous v3.11.0 behaviour) —
            // otherwise the fallback create would produce a second, duplicate row.
            if ( $this->has_pesapal_tracking_column() ) {
                $order = $this->place_order( [
                    'customer_name'    => $customer_name,
                    'customer_phone'   => $whatsapp,
                    'customer_email'   => '',
                    'order_type'       => 'delivery',
                    'items'            => $summary['items'],
                    'delivery_fee'     => $delivery_fee,
                    'payment_method'   => 'pesapal',
                    'delivery_address' => $delivery_address,
                    'idempotency_key'  => $idempotency_key,
                ] + $ga_attr );

                if ( is_wp_error( $order ) ) {
                    wp_send_json_error( [ 'message' => $order->get_error_message() ] );
                    return;
                }

                global $wpdb;
                $wpdb->update(
                    $wpdb->prefix . 'dishdash_orders',
                    [ 'status' => 'pending_payment', 'payment_status' => 'unpaid', 'pesapal_tracking_id' => $tracking_id ],
                    [ 'id' => (int) $order['order_id'] ],
                    [ '%s', '%s', '%s' ],
                    [ '%d' ]
                );
                error_log( 'DD_DIAG: CHECKOUT persisted order_id=' . $order['order_id'] . ' tracking=' . $tracking_id . ' status=pending_payment' );
            } else {
                error_log( 'DD_DIAG: CHECKOUT persist SKIPPED (no pesapal_tracking_id column) tracking=' . $tracking_id . ' — transient-only fallback' );
            }

            // Retain the full cart data in a transient too. The order row is now the
            // source of truth, but the transient still backs the fallback
            // create-from-transient path if the row is ever missing at IPN/poll time.
            $dd_diag_pp_set = set_transient( 'dd_pesapal_pending_' . $result['order_tracking_id'], [
                'customer_name'    => $customer_name,
                'customer_phone'   => $whatsapp,
                'delivery_address' => $delivery_address,
                'items'            => $summary['items'],
                'delivery_fee'     => $delivery_fee,
                'total'            => $total,
            ] + $ga_attr, 2 * HOUR_IN_SECONDS );
            error_log( 'DD_DIAG: CHECKOUT set_transient key=dd_pesapal_pending_' . $result['order_tracking_id'] . ' set_transient_returned=' . ( $dd_diag_pp_set ? 'true' : 'false' ) );

            wp_send_json_success( [
                'pesapal'           => true,
                'redirect_url'      => $result['redirect_url'],
                'order_tracking_id' => $result['order_tracking_id'],
                'total'             => $total,
            ] );
            return;
        }

        if ( $is_online ) {
            // --- ONLINE GATEWAY FLOW ---
            // Create DD order first (status: pending_payment)
            $result = $this->place_order( [
                'customer_name'    => $customer_name,
                'customer_phone'   => $whatsapp,
                'customer_email'   => '',
                'order_type'       => 'delivery',
                'delivery_address' => $delivery_address,
                'payment_method'   => $payment_method,
                'delivery_fee'     => $delivery_fee,
                'items'            => $summary['items'],
                'idempotency_key'  => $idempotency_key,
            ] + $ga_attr );

            if ( is_wp_error( $result ) ) {
                wp_send_json_error( [ 'message' => $result->get_error_message() ] );
                return;
            }

            // Create WC order and link to DD order
            $wc_order = $this->create_wc_order(
                [
                    'customer_name'    => $customer_name,
                    'whatsapp'         => $whatsapp,
                    'delivery_address' => $delivery_address,
                    'payment_method'   => $payment_method,
                ],
                $summary['items'],
                $delivery_fee
            );

            if ( is_wp_error( $wc_order ) ) {
                wp_send_json_error( [ 'message' => 'Could not create payment order. Please try again.' ] );
                return;
            }

            // Link WC order to DD order
            global $wpdb;
            $wpdb->update(
                $wpdb->prefix . 'dishdash_orders',
                [ 'wc_order_id' => $wc_order->get_id() ],
                [ 'id'          => $result['order_id'] ],
                [ '%d' ], [ '%d' ]
            );

            // Store DD order number on WC order for retrieval on thank-you page
            $wc_order->update_meta_data( '_dd_order_number', $result['order_number'] );
            $wc_order->update_meta_data( '_dd_order_id',     $result['order_id'] );
            $wc_order->save();

            // Clear cart
            $cart->clear();

            // Return payment URL — JS will redirect
            wp_send_json_success( [
                'redirect'     => true,
                'payment_url'  => $wc_order->get_checkout_payment_url(),
                'order_number' => $result['order_number'],
            ] );
            return;
        }

        // ─── OFFLINE GATEWAY FLOW ──────────────────────────────────────
        // ─── 4. Place order ────────────────────────────────────────────
        $result = $this->place_order( [
            'customer_name'    => $customer_name,
            'customer_phone'   => $whatsapp,
            'customer_email'   => '',
            'order_type'       => 'delivery',
            'items'            => $summary['items'],
            'delivery_fee'     => $delivery_fee,
            'payment_method'   => $payment_method,
            'delivery_address' => $delivery_address,
            'idempotency_key'  => $idempotency_key,
        ] + $ga_attr );

        if ( is_wp_error( $result ) ) {
            wp_send_json_error( [ 'message' => $result->get_error_message() ] );
            return;
        }

        // Manual MoMo (scan & pay): stamp the claim-pending state up front.
        // payment_status is a free-text VARCHAR — no schema change. The customer
        // will confirm real receipt in a later release (R6 "I have paid").
        if ( 'momo_manual' === $payment_method ) {
            global $wpdb;
            $wpdb->update(
                $wpdb->prefix . 'dishdash_orders',
                [ 'payment_status' => 'claimed_pending' ],
                [ 'id'             => $result['order_id'] ],
                [ '%s' ],
                [ '%d' ]
            );
        }

        // ─── 5. Clear cart ─────────────────────────────────────────────
        $cart->clear();

        // ─── 6. Fire notifications ─────────────────────────────────────
        $notification_data = [
            'order_number'     => $result['order_number'],
            'customer_name'    => $customer_name,
            'customer_phone'   => $whatsapp,
            'delivery_address' => $delivery_address,
            'payment_method'   => $payment_method,
            'subtotal'         => $summary['subtotal'],
            'delivery_fee'     => $delivery_fee,
            'total'            => $result['total'],
            'items'            => array_values( array_map( function ( $item ) {
                return [
                    'name'         => $item['name'],
                    'qty'          => (int) ( $item['qty'] ?? 1 ),
                    'price'        => (float) $item['price'],
                    // Fold the separate spice field into the variation so the readers
                    // show "Spice Level: …" alongside any real variation.
                    'variation'    => self::merge_spice_into_variation( $item['variation'] ?? '', $item['spice'] ?? '' ),
                    // Cart items store the note under 'note'; normalize to 'special_note'
                    // so the notification readers see the same key on both order paths.
                    'special_note' => $item['note'] ?? '',
                ];
            }, $summary['items'] ) ),
        ];

        $notification_urls = DD_Notifications::on_order_created( $notification_data );

        // ─── 7. Customer upsert + birthday flow ───────────────────────
        $customer_result = DD_Customer_Manager::upsert(
            $whatsapp,
            $customer_name,
            $delivery_address,
            (float) $result['total']
        );
        $this->set_order_dd_customer_id( (int) $result['order_id'], $customer_result );

        // Schedule birthday WhatsApp — first order only, never repeats
        if (
            $customer_result['is_first_order'] &&
            $customer_result['customer_id'] > 0
        ) {
            wp_schedule_single_event(
                time() + 120,
                'dd_send_birthday_whatsapp',
                [
                    $customer_result['customer_id'],
                    $whatsapp,
                    $customer_name,
                ]
            );
        }

        // ─── 8. Respond ────────────────────────────────────────────────
        wp_send_json_success( array_merge( $result, [
            'eta'                   => get_option( 'dd_delivery_eta', '30–45 minutes' ),
            'whatsapp_url'          => $notification_urls['admin_url'],
            'whatsapp_customer_url' => $notification_urls['customer_url'],
            'customer_id'           => $customer_result['customer_id'] ?? 0,
        ] ) );
    }

    public function ajax_get_order(): void {
        DD_Ajax::verify_nonce();
        $order_id = absint( $_POST['order_id'] ?? 0 );
        $order    = $this->get_order( $order_id );

        if ( ! $order ) {
            $this->json_error( __( 'Order not found.', 'dish-dash' ) );
        }

        // Ownership gate — staff may read any order; a customer may read only their own.
        // Mirrors order_permission() below: dishdash_orders.customer_id stores the WP user ID.
        if ( ! current_user_can( 'dd_manage_orders' ) ) {
            $uid = get_current_user_id();
            if ( ! $uid || (int) $order->customer_id !== $uid ) {
                $this->json_error( __( 'You are not authorized to view this order.', 'dish-dash' ) );
            }
        }

        // Attach pre-decoded variation display lines per item so the modal renders
        // them directly (single source of truth = DD_Notifications::variation_lines(),
        // which stripslashes() the escaped column value before json_decode). Additive —
        // no existing field is changed.
        $items = $this->get_order_items( $order_id );
        foreach ( $items as $item ) {
            $item->variation_lines = DD_Notifications::variation_lines( $item->variation ?? '' );
            // Pre-clean (stripslashes) + HTML-escape the free-text note here so the modal
            // renders it directly and safely (orders.php's JS esc() only escapes quotes).
            $item->special_note = esc_html( DD_Notifications::clean_note( $item->special_note ?? '' ) );
        }

        // Resolve the MoMo proof screenshot (if any) to a displayable URL for the
        // order-detail modal (v3.18.4) — the row itself only stores the attachment
        // ID. Mirrors DD_Reservations_Module::ajax_get_reservation()'s
        // deposit_proof_url resolution exactly.
        $order->momo_proof_url = $order->momo_proof_attachment_id
            ? ( wp_get_attachment_image_url( (int) $order->momo_proof_attachment_id, 'medium' ) ?: '' )
            : '';

        $this->json_success( [
            'order' => $order,
            'items' => $items,
        ] );
    }

    public function ajax_momo_check_status(): void {
        DD_Ajax::verify_nonce();

        global $wpdb;

        $reference_id = sanitize_text_field( $_POST['reference_id'] ?? '' );

        if ( ! $reference_id ) {
            wp_send_json_error( [ 'message' => 'Invalid request.' ] );
            return;
        }

        // Verify pending transient exists for this reference
        if ( ! get_transient( 'dd_momo_pending_' . $reference_id ) ) {
            wp_send_json_error( [ 'message' => 'Payment session expired.' ] );
            return;
        }

        $momo   = new DD_MoMo();
        $status = $momo->get_status( $reference_id );

        if ( $status === 'SUCCESSFUL' ) {
            // Retrieve stored order data
            $pending = get_transient( 'dd_momo_pending_' . $reference_id );
            if ( ! $pending ) {
                wp_send_json_error( [ 'message' => 'Order data expired. Please contact the restaurant.' ] );
                return;
            }

            // v3.18.36: delete BEFORE calling place_order(), not after — closes
            // the duplicate-order race window at its source. A near-simultaneous
            // second poll tick whose get_transient() above ran after this delete
            // simply finds nothing and returns the "Order data expired" error a
            // few lines up, instead of proceeding to create a second order.
            // delete_transient() on an already-deleted/being-deleted option is a
            // harmless no-op (no error), safe to call from a losing tick too.
            // See investigation-momo-poll-duplicate-order.md.
            delete_transient( 'dd_momo_pending_' . $reference_id );

            // Now create the order in DB. idempotency_key (v3.18.36, stored in
            // the transient at MoMo-initiation time above) is the real backstop
            // for the narrower remaining race — two ticks whose get_transient()
            // calls both ran before either reached the delete_transient() above.
            // Both would then call place_order() with the SAME key;
            // place_order()'s existing v3.18.35 dedupe mechanism (pre-insert
            // lookup + DB-constraint-error race detection) handles that exactly
            // as it already does for the other four branches — reused as-is,
            // no second mechanism here.
            $result = $this->place_order( [
                'customer_name'    => $pending['customer_name'],
                'customer_phone'   => $pending['customer_phone'],
                'customer_email'   => '',
                'order_type'       => 'delivery',
                'items'            => $pending['items'],
                'delivery_fee'     => $pending['delivery_fee'],
                'payment_method'   => 'mtn_momo',
                'delivery_address' => $pending['delivery_address'],
                'idempotency_key'  => $pending['idempotency_key'] ?? '',
                'ga_client_id'     => $pending['ga_client_id']  ?? '',
                'ga_session_id'    => $pending['ga_session_id'] ?? '',
                'gclid'            => $pending['gclid']         ?? '',
            ] );

            if ( is_wp_error( $result ) ) {
                wp_send_json_error( [ 'message' => $result->get_error_message() ] );
                return;
            }

            $order_id     = $result['order_id'];
            $order_number = $result['order_number'];

            // Mark as paid immediately
            $wpdb->update(
                $wpdb->prefix . 'dishdash_orders',
                [ 'status' => 'pending', 'payment_status' => 'paid' ],
                [ 'id'     => $order_id ],
                [ '%s', '%s' ],
                [ '%d' ]
            );
            // v3.18.63 — GA4 server-side purchase listener (idempotent on its own).
            do_action( 'dish_dash_order_paid', (int) $order_id );

            $customer_result = DD_Customer_Manager::upsert( $pending['customer_phone'], $pending['customer_name'], $pending['delivery_address'], (float) $pending['total'] );
            $this->set_order_dd_customer_id( (int) $order_id, $customer_result );

            wp_send_json_success( [
                'paid'         => true,
                'status'       => 'SUCCESSFUL',
                'order_number' => $order_number,
                'order_id'     => $order_id,
            ] );
            return;
        }

        if ( in_array( $status, [ 'FAILED', 'REJECTED', 'TIMEOUT' ], true ) ) {
            // No order was created — just clean up the transient
            delete_transient( 'dd_momo_pending_' . $reference_id );
            wp_send_json_success( [ 'paid' => false, 'status' => $status ] );
            return;
        }

        // Still PENDING
        wp_send_json_success( [ 'paid' => false, 'status' => 'PENDING' ] );
    }

    /**
     * Customer taps "I have paid" on the Scan-&-pay (momo_manual) screen.
     * Flips payment_status claimed_pending → claimed. This is a customer
     * ATTESTATION, not a verified settlement — the restaurant reconciles against
     * their MoMo statement using the order reference (or, as of v3.18.4, an
     * optional attached screenshot — see maybe_upload_momo_proof() below).
     * Never sets 'paid' — only ajax_confirm_momo_payment() (staff, deliberate)
     * does that.
     *
     * Guard: the order must exist and be a momo_manual order. Idempotent — only
     * flips from claimed_pending, so a double-tap or replay is a harmless no-op.
     */
    public function ajax_momo_claim_paid(): void {
        DD_Ajax::verify_nonce();

        $order_id = absint( $_POST['order_id'] ?? 0 );
        if ( ! $order_id ) {
            wp_send_json_error( [ 'message' => 'Invalid request.' ] );
            return;
        }

        global $wpdb;
        $order = $wpdb->get_row( $wpdb->prepare(
            "SELECT id, payment_method, payment_status
             FROM {$wpdb->prefix}dishdash_orders WHERE id = %d LIMIT 1",
            $order_id
        ) );

        if ( ! $order ) {
            wp_send_json_error( [ 'message' => 'Order not found.' ] );
            return;
        }

        if ( $order->payment_method !== 'momo_manual' ) {
            wp_send_json_error( [ 'message' => 'This order cannot be claimed.' ] );
            return;
        }

        // Optional payment-proof screenshot (v3.18.4, mirrors the reservations
        // deposit-proof pattern exactly). Never blocks the claim — an upload
        // failure just means no proof gets stored; the claim itself still
        // succeeds exactly as it did before this existed.
        $attachment_id = $this->maybe_upload_momo_proof();

        $update_fields  = [];
        $update_formats = [];

        // Only advance from the up-front claimed_pending state.
        if ( $order->payment_status === 'claimed_pending' ) {
            $update_fields['payment_status'] = 'claimed';
            $update_formats[]                = '%s';
        }

        if ( $attachment_id ) {
            $update_fields['momo_proof_attachment_id'] = $attachment_id;
            $update_formats[]                           = '%d';
        }

        if ( $update_fields ) {
            $wpdb->update(
                $wpdb->prefix . 'dishdash_orders',
                $update_fields,
                [ 'id' => $order_id ],
                $update_formats,
                [ '%d' ]
            );
        }

        wp_send_json_success( [ 'claimed' => true, 'order_id' => $order_id ] );
    }

    /**
     * Handle an optional payment-proof screenshot on the momo_manual "I have
     * paid" claim (v3.18.4). Mirrors
     * DD_Reservations_Module::maybe_upload_deposit_proof() exactly — same
     * media_handle_upload() call, same image-only allow-list, same soft-fail
     * contract (returns 0 on any failure, never throws/blocks the caller).
     */
    private function maybe_upload_momo_proof(): int {
        if ( empty( $_FILES['momo_proof']['tmp_name'] ) || ! is_uploaded_file( $_FILES['momo_proof']['tmp_name'] ) ) {
            return 0;
        }

        $filetype = wp_check_filetype_and_ext( $_FILES['momo_proof']['tmp_name'], $_FILES['momo_proof']['name'] );
        $allowed  = [ 'image/jpeg', 'image/png', 'image/webp', 'image/gif' ];
        if ( empty( $filetype['type'] ) || ! in_array( $filetype['type'], $allowed, true ) ) {
            return 0;
        }

        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';
        require_once ABSPATH . 'wp-admin/includes/media.php';

        $attachment_id = media_handle_upload( 'momo_proof', 0 );
        if ( is_wp_error( $attachment_id ) ) {
            error_log( 'DD order MoMo payment proof upload failed: ' . $attachment_id->get_error_message() );
            return 0;
        }

        return (int) $attachment_id;
    }

    /**
     * Staff-facing "Confirm Payment" action (v3.18.4) — the deliberate
     * counterpart to the customer's unverified claim above. Promotes
     * payment_status to 'paid' for a momo_manual order, same capability as
     * every other order-status action (dd_manage_orders — day-to-day
     * fulfillment, not a financial-reconciliation action like Mark Paid on
     * the Billing page, so NOT gated behind dd_is_platform_admin()). This is
     * the ONLY place a momo_manual order's payment_status ever becomes
     * 'paid' — proof upload alone (ajax_momo_claim_paid() above) never does
     * this. Once 'paid', the order satisfies v3.16.0's stale-deliver guard
     * (payment_method='cod' OR payment_status='paid') exactly like a COD or
     * gateway-verified order — that guard's own logic is untouched here.
     *
     * Idempotent — only advances from claimed_pending/claimed, matching
     * DD_Reservations_Module::ajax_mark_deposit_paid()'s exact idempotency
     * shape (re-confirming an already-paid order is a harmless no-op).
     */
    public function ajax_confirm_momo_payment(): void {
        DD_Ajax::verify_nonce( 'nonce', 'dish_dash_admin' );

        if ( ! current_user_can( 'dd_manage_orders' ) ) {
            wp_send_json_error( [ 'message' => 'Permission denied.' ], 403 );
            return;
        }

        $order_id = absint( $_POST['order_id'] ?? 0 );
        if ( ! $order_id ) {
            wp_send_json_error( [ 'message' => 'Invalid request.' ] );
            return;
        }

        global $wpdb;
        $order = $wpdb->get_row( $wpdb->prepare(
            "SELECT id, payment_method, payment_status
             FROM {$wpdb->prefix}dishdash_orders WHERE id = %d LIMIT 1",
            $order_id
        ) );

        if ( ! $order ) {
            wp_send_json_error( [ 'message' => 'Order not found.' ] );
            return;
        }

        if ( $order->payment_method !== 'momo_manual' ) {
            wp_send_json_error( [ 'message' => 'This order has no payment to confirm.' ] );
            return;
        }

        if ( in_array( $order->payment_status, [ 'claimed_pending', 'claimed' ], true ) ) {
            $wpdb->update(
                $wpdb->prefix . 'dishdash_orders',
                [ 'payment_status' => 'paid' ],
                [ 'id'             => $order_id ],
                [ '%s' ],
                [ '%d' ]
            );
            // v3.18.63 — GA4 server-side purchase (once; transition-guarded above).
            do_action( 'dish_dash_order_paid', (int) $order_id );
        }

        wp_send_json_success( [ 'payment_status' => 'paid', 'order_id' => $order_id ] );
    }

    public function ajax_pesapal_check_status(): void {
        DD_Ajax::verify_nonce();

        $order_tracking_id = sanitize_text_field( $_POST['order_tracking_id'] ?? '' );
        if ( ! $order_tracking_id ) {
            wp_send_json_error( [ 'message' => 'Invalid request.' ] );
            return;
        }

        // Persist-at-submit means the order row already exists for this tracking id.
        // The poll's job is to PROMOTE it to paid once PesaPal confirms — never to
        // create a second one. If it is already paid, return it immediately.
        $existing = $this->find_pesapal_order( $order_tracking_id );
        error_log( 'DD_DIAG: POLL entry tracking=' . $order_tracking_id . ' EXISTING_ORDER=' . ( $existing ? 'true' : 'false' ) . ' payment_status=' . ( $existing ? $existing->payment_status : 'n/a' ) );
        if ( $existing && 'paid' === $existing->payment_status ) {
            $extra = $this->pesapal_paid_response_fields( (int) $existing->id );
            wp_send_json_success( [
                'paid'              => true,
                'status'            => 'COMPLETED',
                'order_number'      => $existing->order_number,
                'order_id'          => (int) $existing->id,
                'whatsapp_paid_url' => $extra['whatsapp_paid_url'],
                'payment_method'    => $extra['payment_method'],
            ] );
            return;
        }

        // Verify the real status server-side (authoritative numeric status_code).
        $pesapal = new DD_PesaPal();
        $status  = $pesapal->get_transaction_status( $order_tracking_id );
        error_log( 'DD_DIAG: POLL get_transaction_status tracking=' . $order_tracking_id . ' status=' . $status );

        if ( $status === 'COMPLETED' ) {
            if ( $existing ) {
                // Promote the durable row unpaid → paid (idempotent; fires
                // on_order_created exactly once via the unpaid→paid transition).
                error_log( 'DD_DIAG: POLL PROMOTING tracking=' . $order_tracking_id . ' order_id=' . $existing->id );
                $result = $this->promote_pesapal_order( $existing, $order_tracking_id );
            } else {
                // Fallback: no row (should not happen with persist-at-submit) —
                // create from the transient if it is still around.
                $pending = get_transient( 'dd_pesapal_pending_' . $order_tracking_id );
                error_log( 'DD_DIAG: POLL get_transient key=dd_pesapal_pending_' . $order_tracking_id . ' FOUND=' . ( $pending ? 'true' : 'false' ) );
                if ( ! $pending ) {
                    error_log( 'DD_DIAG: TRANSIENT MISSING at POLL tracking=' . $order_tracking_id );
                    wp_send_json_error( [ 'message' => 'Payment session expired. Please try again.' ] );
                    return;
                }
                error_log( 'DD_DIAG: POLL ATTEMPTING CREATE (fallback) tracking=' . $order_tracking_id );
                $result = $this->create_pesapal_order_from_pending( $order_tracking_id, $pending );
            }

            if ( is_wp_error( $result ) ) {
                error_log( 'DD_DIAG: POLL CREATE/PROMOTE failed tracking=' . $order_tracking_id . ' error=' . $result->get_error_message() );
                wp_send_json_error( [ 'message' => $result->get_error_message() ] );
                return;
            }

            error_log( 'DD_DIAG: POLL CREATE/PROMOTE ok tracking=' . $order_tracking_id . ' order_id=' . $result['order_id'] );
            $extra = $this->pesapal_paid_response_fields( (int) $result['order_id'] );
            wp_send_json_success( [
                'paid'              => true,
                'status'            => 'COMPLETED',
                'order_number'      => $result['order_number'],
                'order_id'          => $result['order_id'],
                'whatsapp_paid_url' => $extra['whatsapp_paid_url'],
                'payment_method'    => $extra['payment_method'],
            ] );
            return;
        }

        // FAILED / REVERSED are terminal for the payment attempt: report it, but do
        // NOT delete the transient and do NOT touch the row here — a late genuine
        // COMPLETED can still reconcile, and the IPN owns row state changes.
        // INVALID / PENDING / UNKNOWN → not terminal: keep polling.
        if ( in_array( $status, [ 'FAILED', 'REVERSED' ], true ) ) {
            wp_send_json_success( [ 'paid' => false, 'status' => $status ] );
            return;
        }

        wp_send_json_success( [ 'paid' => false, 'status' => 'PENDING' ] );
    }

    /**
     * PesaPal server-to-server IPN handler (GET, ipn_notification_type='GET').
     *
     * Fired by WooCommerce for the /wc-api/wc_pesapal_gateway/ callback URL that
     * PesaPal calls on payment completion. Runs unauthenticated (server-to-server)
     * — trust is established by re-verifying the status against PesaPal's API
     * (get_transaction_status), never by trusting the request payload.
     *
     * This is the AUTHORITATIVE order-creation path; the client poll is a fast-path
     * backup. Both funnel through create_pesapal_order_from_pending(), which is
     * idempotent, so poll + IPN (+ PesaPal retries) never produce a duplicate.
     *
     * PesaPal keeps retrying until it receives HTTP 200, so we answer 200 for every
     * handled outcome (created / already-created / terminal / pending) and reserve
     * non-200 for "please retry" (missing id → 400, transient creation failure → 500).
     */
    public function handle_pesapal_ipn(): void {
        // PesaPal sends OrderTrackingId (GET). Accept POST too, defensively.
        $tracking_id = sanitize_text_field(
            $_REQUEST['OrderTrackingId'] ?? ( $_REQUEST['orderTrackingId'] ?? '' )
        );
        $merchant_ref = sanitize_text_field(
            $_REQUEST['OrderMerchantReference'] ?? ( $_REQUEST['orderMerchantReference'] ?? '' )
        );

        // Diagnostic only (v3.18.46) — logs the User-Agent so a real test
        // payment can confirm whether is_browser_pesapal_request()'s heuristic
        // actually tells the customer's browser apart from PesaPal's
        // server-to-server IPN caller at this URL (both hit the identical
        // callback_url — see is_browser_pesapal_request() docblock).
        error_log( 'DD_DIAG: IPN request UA=' . ( $_SERVER['HTTP_USER_AGENT'] ?? '(none)' ) );

        // Reservation deposit IPNs share this callback URL (DD_PesaPal::submit_order()
        // hardcodes one callback_url for every caller) but are fully owned by the
        // reservations module's own handler, also registered on this action — this
        // is a plain `return`, not an exit, so WordPress still invokes that handler.
        if ( $merchant_ref && str_starts_with( $merchant_ref, 'RES-' ) ) {
            return;
        }

        error_log( 'DD_DIAG: IPN entry OrderTrackingId=' . $tracking_id . ' OrderMerchantReference=' . $merchant_ref );

        if ( ! $tracking_id ) {
            $this->pesapal_ipn_respond( 400, '', '' );
            return;
        }

        // Persist-at-submit means a row normally already exists for this tracking id.
        // The IPN's job is to PROMOTE it to paid once PesaPal confirms, not create it.
        $existing = $this->find_pesapal_order( $tracking_id );
        error_log( 'DD_DIAG: IPN find_pesapal_order tracking=' . $tracking_id . ' EXISTING_ORDER=' . ( $existing ? 'true' : 'false' ) . ' payment_status=' . ( $existing ? $existing->payment_status : 'n/a' ) );

        if ( $existing ) {
            // Already paid → idempotent no-op.
            if ( 'paid' === $existing->payment_status ) {
                error_log( 'DD_DIAG: IPN already paid tracking=' . $tracking_id . ' order_id=' . $existing->id );
                $this->pesapal_ipn_respond( 200, $tracking_id, $merchant_ref );
                return;
            }

            // Verify the real status server-side. Never trust the IPN payload.
            $pesapal = new DD_PesaPal();
            $status  = $pesapal->get_transaction_status( $tracking_id );
            error_log( 'DD_DIAG: IPN get_transaction_status tracking=' . $tracking_id . ' status=' . $status );

            if ( 'COMPLETED' === $status ) {
                error_log( 'DD_DIAG: IPN PROMOTING tracking=' . $tracking_id . ' order_id=' . $existing->id );
                $this->promote_pesapal_order( $existing, $tracking_id );
            } elseif ( in_array( $status, [ 'FAILED', 'REVERSED' ], true ) ) {
                // Reflect it on the row (unpaid → failed/reversed) but do NOT
                // delete the transient — let it expire so a late genuine
                // COMPLETED can still reconcile. FAILED is NOT terminal — the
                // customer can retry on the same tracking id (confirmed live,
                // DD-00262: FAILED then COMPLETED ~2 minutes later on retry) —
                // so it is stored as its own 'failed' status, distinct from a
                // genuine 'reversed', so promote_pesapal_order() can keep
                // accepting 'failed' while still never promoting a reversal.
                $new_payment_status = ( 'REVERSED' === $status ) ? 'reversed' : 'failed';
                error_log( 'DD_DIAG: IPN payment ' . $status . ' → mark ' . $new_payment_status . ' tracking=' . $tracking_id . ' order_id=' . $existing->id );
                global $wpdb;
                $wpdb->update(
                    $wpdb->prefix . 'dishdash_orders',
                    [ 'payment_status' => $new_payment_status ],
                    [ 'id' => (int) $existing->id, 'payment_status' => 'unpaid' ],
                    [ '%s' ],
                    [ '%d', '%s' ]
                );
            }
            // PENDING / INVALID / UNKNOWN → leave as pending_payment; PesaPal re-notifies.
            $this->pesapal_ipn_respond( 200, $tracking_id, $merchant_ref );
            return;
        }

        // ── FALLBACK: no row (should not happen with persist-at-submit) ──────────
        // Recreate from the transient if we still have it.
        $pending = get_transient( 'dd_pesapal_pending_' . $tracking_id );
        error_log( 'DD_DIAG: IPN get_transient key=dd_pesapal_pending_' . $tracking_id . ' FOUND=' . ( $pending ? 'true' : 'false' ) );
        if ( ! $pending ) {
            // No order and no pending data — flag for manual reconciliation and
            // acknowledge so PesaPal stops retrying.
            error_log( 'DD_DIAG: TRANSIENT MISSING at IPN tracking=' . $tracking_id );
            error_log( 'DD PesaPal IPN: reconcile-needed — no order and no pending transient for tracking id ' . $tracking_id );
            $this->pesapal_ipn_respond( 200, $tracking_id, $merchant_ref );
            return;
        }

        // Verify the real status server-side. Never trust the IPN payload for this.
        $pesapal = new DD_PesaPal();
        $status  = $pesapal->get_transaction_status( $tracking_id );
        error_log( 'DD_DIAG: IPN (fallback) get_transaction_status tracking=' . $tracking_id . ' status=' . $status );

        if ( $status === 'COMPLETED' ) {
            error_log( 'DD_DIAG: IPN ATTEMPTING CREATE (fallback) tracking=' . $tracking_id );
            $result = $this->create_pesapal_order_from_pending( $tracking_id, $pending );
            if ( is_wp_error( $result ) ) {
                // Transient failure (lock contention / DB error). Answer non-200 so
                // PesaPal retries; a later attempt will find the order and 200.
                error_log( 'DD_DIAG: IPN CREATE failed tracking=' . $tracking_id . ' error=' . $result->get_error_message() );
                error_log( 'DD PesaPal IPN: creation failed for ' . $tracking_id . ' — ' . $result->get_error_message() );
                $this->pesapal_ipn_respond( 500, $tracking_id, $merchant_ref );
                return;
            }
            error_log( 'DD_DIAG: IPN CREATE ok (fallback) tracking=' . $tracking_id . ' order_id=' . $result['order_id'] );
            $this->pesapal_ipn_respond( 200, $tracking_id, $merchant_ref );
            return;
        }

        // Non-completed with no row yet — acknowledge; PesaPal will re-notify.
        // No delete_transient here (INVALID is not terminal in the early window).
        $this->pesapal_ipn_respond( 200, $tracking_id, $merchant_ref );
    }

    /**
     * Emit the PesaPal IPN acknowledgement with the given HTTP status.
     *
     * DD_PesaPal::submit_order() hardcodes callback_url to the exact same URL
     * registered as the IPN's notification URL (get_or_register_ipn()), so
     * this one action fires for TWO different callers that are otherwise
     * indistinguishable by their request params: PesaPal's own
     * server-to-server IPN (which needs the JSON acknowledgement below — it
     * only reads the HTTP status, but the body shape is the documented
     * convention) and the customer's own browser, which PesaPal redirects
     * here inside the in-drawer payment iframe (assets/js/cart.js,
     * #ddPesaPalIframe) right after they finish paying. Before v3.18.46 every
     * browser landing here showed raw IPN JSON inside that iframe — confirmed
     * live on nyarutarama. For a 200 (every "handled" outcome), a detected
     * browser now gets a small HTML thank-you message instead of JSON; a
     * detected non-browser (the real IPN caller) is unaffected. A 400/500 is
     * reserved for PesaPal's own retry logic and is never the browser's
     * landing outcome, so it always stays JSON.
     */
    private function pesapal_ipn_respond( int $http_status, string $tracking_id, string $merchant_ref ): void {
        if ( 200 === $http_status && $this->is_browser_pesapal_request() ) {
            status_header( 200 );
            nocache_headers();
            header( 'Content-Type: text/html; charset=utf-8' );
            echo '<!DOCTYPE html><html><head><meta charset="utf-8"><title>Payment received</title>'
               . '<style>body{font-family:-apple-system,"Segoe UI",Arial,sans-serif;display:flex;'
               . 'align-items:center;justify-content:center;height:100vh;margin:0;background:#fafafa;color:#111}'
               . '.dd-pp-ty{text-align:center;padding:24px}'
               . '.dd-pp-ty h1{font-size:18px;margin:0 0 8px}'
               . '.dd-pp-ty p{font-size:14px;color:#666;margin:0}</style></head>'
               . '<body><div class="dd-pp-ty"><h1>Payment received</h1>'
               . '<p>You can close this window — your order is confirming now.</p></div></body></html>';
            exit;
        }

        status_header( $http_status );
        nocache_headers();
        header( 'Content-Type: application/json; charset=utf-8' );
        echo wp_json_encode( [
            'orderNotificationType'  => 'IPNCHANGE',
            'orderTrackingId'        => $tracking_id,
            'orderMerchantReference' => $merchant_ref,
            'status'                 => $http_status,
        ] );
        exit;
    }

    /**
     * Heuristic: is this GET to the shared PesaPal callback/IPN URL coming
     * from the customer's own browser (the in-drawer iframe redirect after
     * paying) rather than PesaPal's server-to-server IPN caller? Both hit the
     * identical URL with identical query params (see pesapal_ipn_respond()
     * docblock), so there is no reliable application-level signal — this
     * falls back to checking for a real-browser User-Agent string, which a
     * server-to-server HTTP client would not normally send. Logged via the
     * 'DD_DIAG: IPN request UA=' line in handle_pesapal_ipn() so a real test
     * payment can confirm this holds for PesaPal's actual IPN caller.
     */
    private function is_browser_pesapal_request(): bool {
        $ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
        return (bool) preg_match( '/Mozilla|Chrome|Safari|Firefox|Edg\//i', $ua );
    }

    /**
     * Promote a persisted PesaPal order row to paid exactly once.
     *
     * The row is created up front at checkout (pending_payment/unpaid). When PesaPal
     * confirms payment, either the IPN, the client poll, the reconcile sweep, the
     * admin "Recheck Payment" button, or the recheck-failed WP-CLI command calls
     * this. 'failed' is also promotable (not just 'unpaid') — confirmed live on
     * nyarutarama (DD-00262): PesaPal reported FAILED, then the customer retried
     * the SAME tracking id and PesaPal reported COMPLETED ~2 minutes later, but
     * the old unpaid-only WHERE clause silently refused to promote it. 'reversed'
     * is deliberately excluded — a reversal is terminal and must never be
     * promoted (see the IPN/sweep writers, which store 'reversed' as its own
     * distinct payment_status rather than lumping it in with 'failed').
     *
     * v3.18.62 — a 'cancelled' order (staff acted while PesaPal was still
     * resolving the payment) is NEVER silently reopened: every caller now selects
     * `status` alongside `payment_status`/`pesapal_tracking_id`, and a cancelled
     * row is routed to promote_cancelled_but_paid_order() instead of the normal
     * unpaid/failed→pending transition below — payment_status still moves to
     * 'paid' (the money really did arrive, PesaPal is the source of truth for
     * THAT fact), but `status` stays 'cancelled' and a human is alerted by email
     * to decide refund vs. restore, rather than the system guessing.
     *
     * The UPDATE's WHERE still guarantees only the first caller transitions the
     * row and fires notifications; a racing second caller sees 0 rows affected
     * and skips — guaranteeing on_order_created (or the cancelled-but-paid alert)
     * runs exactly once.
     */
    private function promote_pesapal_order( object $order, string $tracking_id ): array {
        if ( 'cancelled' === ( $order->status ?? null ) ) {
            return $this->promote_cancelled_but_paid_order( $order, $tracking_id );
        }

        global $wpdb;
        $table = $wpdb->prefix . 'dishdash_orders';

        $promoted = $wpdb->query( $wpdb->prepare(
            "UPDATE {$table} SET status = 'pending', payment_status = 'paid'
             WHERE id = %d AND payment_status IN ( 'unpaid', 'failed' )",
            (int) $order->id
        ) );

        if ( $promoted ) {
            error_log( 'DD_DIAG: PROMOTE ->paid tracking=' . $tracking_id . ' order_id=' . $order->id );
            $this->fire_pesapal_notifications( (int) $order->id );
            // v3.18.63 — GA4 server-side purchase. Fires only on the winning
            // 0→1 UPDATE, so a raced/duplicate promote never re-sends.
            do_action( 'dish_dash_order_paid', (int) $order->id );
        } else {
            // Not promotable right now — split the message so "already paid"
            // (a racing caller won, do not re-notify) is never confused with a
            // genuinely non-promotable state (e.g. 'reversed').
            $current = $wpdb->get_var( $wpdb->prepare(
                "SELECT payment_status FROM {$table} WHERE id = %d",
                (int) $order->id
            ) );
            if ( 'paid' === $current ) {
                error_log( 'DD_DIAG: PROMOTE skipped: already paid tracking=' . $tracking_id . ' order_id=' . $order->id );
            } else {
                error_log( 'DD_DIAG: PROMOTE skipped: status=' . $current . ' not promotable tracking=' . $tracking_id . ' order_id=' . $order->id );
            }
        }

        return [ 'order_id' => (int) $order->id, 'order_number' => $order->order_number ];
    }

    /**
     * A staff cancellation must never be silently reopened by a late PesaPal
     * confirmation (v3.18.62). Marks payment_status='paid' only — `status` stays
     * 'cancelled', no kitchen/customer notification fires, no WhatsApp handoff —
     * and alerts an admin by email that a human decision (refund or restore) is
     * needed. Same WHERE-affected-rows=1 idempotency guarantee as
     * promote_pesapal_order(): a racing second caller (e.g. the sweep and the
     * admin Recheck Payment button landing in the same second) sees 0 rows
     * affected and never double-alerts.
     */
    private function promote_cancelled_but_paid_order( object $order, string $tracking_id ): array {
        global $wpdb;
        $table = $wpdb->prefix . 'dishdash_orders';

        $promoted = $wpdb->query( $wpdb->prepare(
            "UPDATE {$table} SET payment_status = 'paid'
             WHERE id = %d AND payment_status IN ( 'unpaid', 'failed' ) AND status = 'cancelled'",
            (int) $order->id
        ) );

        if ( $promoted ) {
            error_log( 'DD_DIAG: PROMOTE cancelled-but-paid tracking=' . $tracking_id . ' order_id=' . $order->id );
            $this->queue_cancelled_but_paid_alert( (int) $order->id );
        } else {
            error_log( 'DD_DIAG: PROMOTE skipped: cancelled order already paid or raced tracking=' . $tracking_id . ' order_id=' . $order->id );
        }

        return [ 'order_id' => (int) $order->id, 'order_number' => $order->order_number ];
    }

    /**
     * Sends the "cancelled but paid" human-decision-needed alert (v3.18.62),
     * routed through DD_Notifications::send_mail_reliably() so a transient SMTP
     * failure here lands in the same retry queue as every other order email
     * instead of silently vanishing — this is the one case this whole feature
     * explicitly says DOES need a human, so losing the email would defeat it.
     */
    private function queue_cancelled_but_paid_alert( int $order_id ): void {
        $order = $this->get_order( $order_id );
        if ( ! $order ) {
            return;
        }

        $admin_email = get_option( 'dd_admin_email', get_option( 'admin_email' ) );
        if ( ! $admin_email ) {
            return;
        }

        $subject = sprintf( '[Action needed] %s was cancelled but paid', $order->order_number );
        $body    = sprintf(
            "%s was cancelled but the customer paid %s RWF via PesaPal.\n\n" .
            "The order has been marked as paid but is still cancelled — it was NOT automatically restored.\n\n" .
            'Please refund the customer or restore the order: %s',
            $order->order_number,
            number_format( (float) $order->total ),
            admin_url( 'admin.php?page=dish-dash-orders' )
        );

        DD_Notifications::send_mail_reliably( $admin_email, $subject, $body, [], [
            'kind'         => 'cancelled_but_paid',
            'order_id'     => $order_id,
            'order_number' => $order->order_number,
        ] );
    }

    /**
     * Build the notification payload from the durable DB order + items and fire the
     * dashboard/email/WhatsApp notifications once, then run the customer upsert
     * (mirrors the offline order path). Rebuilding from the row — not the transient
     * — means notifications still fire even if the transient has expired.
     */
    private function fire_pesapal_notifications( int $order_id ): void {
        $order = $this->get_order( $order_id );
        if ( ! $order ) {
            return;
        }
        $rows = $this->get_order_items( $order_id );

        $items = array_values( array_map( function ( $r ) {
            return [
                'name'         => $r->item_name,
                'qty'          => (int) $r->quantity,
                'price'        => (float) $r->unit_price,
                'variation'    => $r->variation ?? '',
                'special_note' => $r->special_note ?? '',
            ];
        }, $rows ) );

        $delivery_address = ! empty( $order->delivery_address )
            ? json_decode( $order->delivery_address, true )
            : '';

        DD_Notifications::on_order_created( [
            'order_number'     => $order->order_number,
            'customer_name'    => $order->customer_name,
            'customer_phone'   => $order->customer_phone,
            'delivery_address' => $delivery_address,
            'payment_method'   => 'pesapal',
            'subtotal'         => (float) $order->subtotal,
            'delivery_fee'     => (float) $order->delivery_fee,
            'total'            => (float) $order->total,
            'items'            => $items,
        ] );

        $customer_result = DD_Customer_Manager::upsert(
            $order->customer_phone,
            $order->customer_name,
            $delivery_address,
            (float) $order->total
        );
        $this->set_order_dd_customer_id( (int) $order->id, $customer_result );
    }

    /**
     * Build the extra fields attached to a COMPLETED PesaPal poll response: the
     * customer "I have paid" WhatsApp handoff URL (empty when no admin number is
     * set — the client then shows a message-only confirmation) and the
     * human-formatted payment method label. PesaPal poll only.
     */
    private function pesapal_paid_response_fields( int $order_id ): array {
        $order = $this->get_order( $order_id );
        if ( ! $order ) {
            return [ 'whatsapp_paid_url' => '', 'payment_method' => 'PesaPal' ];
        }

        $formatted_method = function_exists( 'dd_format_payment_method' )
            ? dd_format_payment_method( $order->payment_method )
            : 'PesaPal';

        $whatsapp_paid_url = DD_Notifications::build_customer_paid_whatsapp_url( [
            'id'               => (int) $order->id,
            'order_number'     => $order->order_number,
            'total'            => (float) $order->total,
            'payment_method'   => $formatted_method,
            'delivery_address' => ! empty( $order->delivery_address ) ? json_decode( $order->delivery_address, true ) : '',
            'customer_name'    => $order->customer_name,
        ] );

        return [
            'whatsapp_paid_url' => $whatsapp_paid_url,
            'payment_method'    => $formatted_method,
        ];
    }

    /**
     * Return the dishdash_orders row already created for a PesaPal tracking id,
     * or null. The pesapal_tracking_id column is the idempotency key. If the
     * column has not been added yet (migration not run), this returns null so the
     * code degrades to the pre-idempotency behaviour without erroring.
     */
    private function find_pesapal_order( string $tracking_id ): ?object {
        if ( ! $tracking_id || ! $this->has_pesapal_tracking_column() ) {
            return null;
        }
        global $wpdb;
        return $wpdb->get_row( $wpdb->prepare(
            "SELECT id, order_number, payment_status, status FROM {$wpdb->prefix}dishdash_orders
             WHERE pesapal_tracking_id = %s LIMIT 1",
            $tracking_id
        ) );
    }

    /**
     * Does dishdash_orders have the pesapal_tracking_id column yet?
     * Cached per-request. The column is added by the manual ALTER TABLE
     * documented in the release notes (dbDelta does not alter live tables).
     */
    private function has_pesapal_tracking_column(): bool {
        static $exists = null;
        if ( null !== $exists ) {
            return $exists;
        }
        global $wpdb;
        $col    = $wpdb->get_var( $wpdb->prepare(
            "SHOW COLUMNS FROM {$wpdb->prefix}dishdash_orders LIKE %s",
            'pesapal_tracking_id'
        ) );
        $exists = ! empty( $col );
        return $exists;
    }

    /**
     * Registers a 1-minute WP-Cron interval for the PesaPal reconciliation sweep.
     * WordPress ships no built-in schedule shorter than 'hourly'. Requires a
     * real server cron hitting wp-cron.php every minute — WP-Cron's default
     * pseudo-cron only fires on site traffic, which can't be relied on to
     * actually hit a 60s cadence.
     */
    public function register_pesapal_cron_interval( array $schedules ): array {
        if ( ! isset( $schedules['dd_one_minute'] ) ) {
            $schedules['dd_one_minute'] = [
                'interval' => 60,
                'display'  => __( 'Every Minute (Dish Dash)', 'dish-dash' ),
            ];
        }
        return $schedules;
    }

    /**
     * WP-Cron callback (every 1 min) — self-healing reconciliation safety net
     * (v3.18.62, extends v3.18.46/47/61). PesaPal is the source of truth: any
     * order PesaPal reports COMPLETED must end up paid in DishDash, whatever
     * local state it got stuck in, with no manual action ever needed. The IPN
     * is supposed to promote an order the moment PesaPal confirms payment, but
     * a transient failure (timeout, PesaPal auth hiccup, etc.) leaves the order
     * stuck with no further retry — confirmed live on nyarutarama
     * (DD-00231/00232: paid at PesaPal, IPN hit 200 four times, order never
     * promoted; DD-00262: IPN reported FAILED, the customer retried on the
     * same tracking id, PesaPal reported COMPLETED ~2 minutes later). FAILED
     * and INVALID are never treated as final inside the window below — a
     * customer can retry on the same PesaPal transaction, so a 'failed' row
     * keeps being re-checked, not just a still-'unpaid' one.
     *
     * Routes every candidate through the exact same idempotent
     * promote_pesapal_order() (now cancelled-aware, see its own docblock) the
     * IPN/client poll/admin "Recheck Payment"/CLI already use, so this can
     * never double-fire notifications even if it races one of them.
     *
     * Scope (v3.18.62): payment_method='pesapal', payment_status != 'paid'
     * (unpaid, failed, reversed, or anything else — REVERSED is still only
     * ever scanned, never promoted, by promote_pesapal_order()'s own WHERE),
     * has a tracking id, created within the last 72h (older stuck orders need
     * the dishdash pesapal recheck-failed WP-CLI command instead of an
     * endless sweep). Capped at 20 per run.
     *
     * Smart check frequency, via last_reconciled_at (avoids hammering
     * PesaPal's API for orders that aren't about to resolve): under 1h old →
     * every run; 1-24h old → at most every 30 min; 24-72h old → at most every
     * 3h. last_reconciled_at is stamped on every row actually checked this
     * run, success or not.
     *
     * Overlap lock: a real server cron fires this every 60s regardless of
     * how long the previous run took (PesaPal API latency, server hiccups),
     * so a ~55s transient lock guards against two runs checking the same
     * orders concurrently and double-promoting.
     *
     * Heartbeat + auth watchdog (v3.18.62): records dd_pesapal_last_sweep_at
     * on every run (even a no-op one) so render_health_notices() can tell a
     * dead server cron from "nothing to do"; runs one DD_PesaPal::check_auth()
     * per batch (only when there's a batch to check) and records
     * dd_pesapal_auth_broken / clears it, so a bad token shows a named
     * sandbox/live admin notice instead of silently stalling every order.
     */
    public function run_pesapal_reconcile_sweep(): void {
        update_option( 'dd_pesapal_last_sweep_at', current_time( 'mysql' ), false );

        if ( ! $this->has_pesapal_tracking_column() ) {
            error_log( 'DD_DIAG: RECONCILE skipped — no pesapal_tracking_id column' );
            return;
        }

        $lock_key = 'dd_pesapal_reconcile_lock';
        if ( false !== get_transient( $lock_key ) ) {
            error_log( 'DD_DIAG: RECONCILE skipped — previous sweep still running' );
            return;
        }
        set_transient( $lock_key, time(), 55 );

        try {
            global $wpdb;
            $table = $wpdb->prefix . 'dishdash_orders';

            $rows = $wpdb->get_results(
                "SELECT id, order_number, pesapal_tracking_id, status
                 FROM {$table}
                 WHERE payment_method = 'pesapal'
                   AND payment_status != 'paid'
                   AND pesapal_tracking_id IS NOT NULL
                   AND pesapal_tracking_id != ''
                   AND created_at >= DATE_SUB( NOW(), INTERVAL 72 HOUR )
                   AND (
                         created_at >= DATE_SUB( NOW(), INTERVAL 1 HOUR )
                      OR ( created_at >= DATE_SUB( NOW(), INTERVAL 24 HOUR )
                           AND ( last_reconciled_at IS NULL OR last_reconciled_at <= DATE_SUB( NOW(), INTERVAL 30 MINUTE ) ) )
                      OR ( created_at <  DATE_SUB( NOW(), INTERVAL 24 HOUR )
                           AND ( last_reconciled_at IS NULL OR last_reconciled_at <= DATE_SUB( NOW(), INTERVAL 3 HOUR ) ) )
                   )
                 ORDER BY created_at ASC
                 LIMIT 20"
            );

            if ( ! $rows ) {
                error_log( 'DD_DIAG: RECONCILE sweep found 0 due pesapal orders' );
                return;
            }

            error_log( 'DD_DIAG: RECONCILE sweep checking ' . count( $rows ) . ' pesapal order(s)' );

            $pesapal = new DD_PesaPal();

            $auth = $pesapal->check_auth();
            if ( $auth['ok'] ) {
                delete_option( 'dd_pesapal_auth_broken' );
            } else {
                update_option( 'dd_pesapal_auth_broken', [
                    'mode' => $auth['mode'],
                    'at'   => current_time( 'mysql' ),
                ], false );
                error_log( 'DD_DIAG: RECONCILE auth check failed, mode=' . $auth['mode'] . ' — skipping this run' );
                return;
            }

            foreach ( $rows as $row ) {
                $status = $pesapal->get_transaction_status( $row->pesapal_tracking_id );
                error_log( 'DD_DIAG: RECONCILE order_id=' . $row->id . ' tracking=' . $row->pesapal_tracking_id . ' status=' . $status );

                if ( 'COMPLETED' === $status ) {
                    $this->promote_pesapal_order( $row, $row->pesapal_tracking_id );
                } elseif ( in_array( $status, [ 'FAILED', 'REVERSED' ], true ) ) {
                    // Only a still-'unpaid' row transitions here — a row already
                    // 'failed' from a prior sweep/IPN pass is left alone, but
                    // still gets last_reconciled_at stamped below so the tiered
                    // backoff applies — "never final inside the window" means
                    // "keep checking," not "keep writing the same value."
                    // FAILED/REVERSED are split into distinct values for the
                    // same reason as the IPN writer: 'failed' stays promotable,
                    // 'reversed' never does.
                    $new_payment_status = ( 'REVERSED' === $status ) ? 'reversed' : 'failed';
                    $wpdb->update(
                        $table,
                        [ 'payment_status' => $new_payment_status ],
                        [ 'id' => (int) $row->id, 'payment_status' => 'unpaid' ],
                        [ '%s' ],
                        [ '%d', '%s' ]
                    );
                    error_log( 'DD_DIAG: RECONCILE order_id=' . $row->id . ' marked ' . $new_payment_status . ' (' . $status . ')' );
                }
                // PENDING / INVALID / UNKNOWN → leave as-is; next eligible run re-checks.

                $wpdb->update(
                    $table,
                    [ 'last_reconciled_at' => current_time( 'mysql' ) ],
                    [ 'id' => (int) $row->id ],
                    [ '%s' ],
                    [ '%d' ]
                );
            }
        } finally {
            delete_transient( $lock_key );
        }
    }

    /**
     * One-off historical recovery (v3.18.61) — WP-CLI only, see
     * class-dd-orders-cli.php. The reconcile sweep only ever looks at the
     * last 48h, so an order that went FAILED further back than that and was
     * never promoted (because the old unpaid-only promote WHERE clause
     * refused it) stays stuck forever unless something re-checks it once.
     * Lists every failed PesaPal order (status != 'cancelled', same guard as
     * the sweep) against PesaPal's own API and, unless $dry_run, promotes
     * any that are now COMPLETED via the same promote_pesapal_order() every
     * other caller uses.
     */
    public function recheck_failed_pesapal_orders( bool $dry_run = false ): array {
        if ( ! $this->has_pesapal_tracking_column() ) {
            return [];
        }

        global $wpdb;
        $table = $wpdb->prefix . 'dishdash_orders';

        $rows = $wpdb->get_results(
            "SELECT id, order_number, pesapal_tracking_id, status
             FROM {$table}
             WHERE payment_method = 'pesapal'
               AND payment_status = 'failed'
               AND status != 'cancelled'
               AND pesapal_tracking_id IS NOT NULL
               AND pesapal_tracking_id != ''
             ORDER BY created_at ASC"
        );

        if ( ! $rows ) {
            return [];
        }

        $pesapal = new DD_PesaPal();
        $results = [];

        foreach ( $rows as $row ) {
            $status = $pesapal->get_transaction_status( $row->pesapal_tracking_id );
            $entry  = [
                'order_id'       => (int) $row->id,
                'order_number'   => $row->order_number,
                'tracking_id'    => $row->pesapal_tracking_id,
                'pesapal_status' => $status,
                'promoted'       => false,
                'skip_reason'    => '',
            ];

            if ( 'COMPLETED' === $status && ! $dry_run ) {
                $this->promote_pesapal_order( $row, $row->pesapal_tracking_id );
                $after = $wpdb->get_var( $wpdb->prepare(
                    "SELECT payment_status FROM {$table} WHERE id = %d",
                    $row->id
                ) );
                $entry['promoted']    = ( 'paid' === $after );
                $entry['skip_reason'] = $entry['promoted'] ? '' : "status={$after} not promotable";
            }

            $results[] = $entry;
        }

        return $results;
    }

    /**
     * Idempotently create a paid PesaPal order from its pending transient payload.
     * Shared by the IPN handler and the client status poll so the two can never
     * create duplicates regardless of which arrives first.
     *
     * Guards (in order):
     *   1. If a row already exists for this tracking id → return it (no create).
     *   2. Acquire a short-lived add_option() lock (atomic INSERT on the unique
     *      option_name) — a concurrent request re-checks (1) then bails.
     *   3. place_order() → stamp status=pending / payment_status=paid /
     *      pesapal_tracking_id (the UNIQUE index is the hard backstop against a
     *      duplicate stamp; a dup-key failure is treated as already-created).
     *   4. Customer upsert + fire DD_Notifications::on_order_created() (dashboard +
     *      email/WhatsApp — NOT via woocommerce_payment_complete, since no WC order
     *      exists on this Option-B path) + delete the pending transient.
     *
     * @return array{order_id:int,order_number:string}|WP_Error
     */
    private function create_pesapal_order_from_pending( string $tracking_id, array $pending ): array|WP_Error {
        global $wpdb;
        $table = $wpdb->prefix . 'dishdash_orders';

        error_log( 'DD_DIAG: HELPER entry tracking=' . $tracking_id );

        // 1. Already created?
        $existing = $this->find_pesapal_order( $tracking_id );
        error_log( 'DD_DIAG: HELPER find_pesapal_order tracking=' . $tracking_id . ' EXISTING_ORDER=' . ( $existing ? 'true' : 'false' ) );
        if ( $existing ) {
            return [ 'order_id' => (int) $existing->id, 'order_number' => $existing->order_number ];
        }

        // 2. Acquire creation lock (atomic — add_option fails if the row exists).
        $lock_key = 'dd_pesapal_lock_' . $tracking_id;
        if ( false === add_option( $lock_key, time(), '', 'no' ) ) {
            // Someone else is mid-create. Re-check for the finished row.
            $existing = $this->find_pesapal_order( $tracking_id );
            error_log( 'DD_DIAG: HELPER lock-contended re-check tracking=' . $tracking_id . ' EXISTING_ORDER=' . ( $existing ? 'true' : 'false' ) );
            if ( $existing ) {
                return [ 'order_id' => (int) $existing->id, 'order_number' => $existing->order_number ];
            }
            return new WP_Error( 'dd_pesapal_locked', 'Order creation already in progress.' );
        }

        // From here we own the lock — always release it before returning.
        error_log( 'DD_DIAG: HELPER ATTEMPTING CREATE (place_order) tracking=' . $tracking_id );
        $result = $this->place_order( [
            'customer_name'    => $pending['customer_name'],
            'customer_phone'   => $pending['customer_phone'],
            'customer_email'   => '',
            'order_type'       => 'delivery',
            'items'            => $pending['items'],
            'delivery_fee'     => $pending['delivery_fee'],
            'payment_method'   => 'pesapal',
            'delivery_address' => $pending['delivery_address'],
            'ga_client_id'     => $pending['ga_client_id']  ?? '',
            'ga_session_id'    => $pending['ga_session_id'] ?? '',
            'gclid'            => $pending['gclid']         ?? '',
        ] );

        if ( is_wp_error( $result ) ) {
            error_log( 'DD_DIAG: HELPER place_order failed tracking=' . $tracking_id . ' error=' . $result->get_error_message() );
            delete_option( $lock_key );
            return $result;
        }

        $order_id     = (int) $result['order_id'];
        $order_number = $result['order_number'];
        error_log( 'DD_DIAG: HELPER place_order ok tracking=' . $tracking_id . ' order_id=' . $order_id );

        // 3. Stamp paid + the idempotency key. When the column exists the UNIQUE
        //    index makes a duplicate stamp fail — that failure means another path
        //    already created the canonical order, so we adopt it and drop this one.
        if ( $this->has_pesapal_tracking_column() ) {
            $stamped = $wpdb->update(
                $table,
                [ 'status' => 'pending', 'payment_status' => 'paid', 'pesapal_tracking_id' => $tracking_id ],
                [ 'id'     => $order_id ],
                [ '%s', '%s', '%s' ],
                [ '%d' ]
            );

            if ( false === $stamped ) {
                // Duplicate-key (or DB) failure: the tracking id is already stamped
                // on another row. Discard this just-created row and return the winner.
                $winner = $this->find_pesapal_order( $tracking_id );
                error_log( 'DD_DIAG: HELPER stamp failed (dup tracking_id) tracking=' . $tracking_id . ' discarded_order_id=' . $order_id . ' winner_order_id=' . ( $winner ? (int) $winner->id : 'none' ) );
                $wpdb->delete( $table, [ 'id' => $order_id ], [ '%d' ] );
                $wpdb->delete( $wpdb->prefix . 'dishdash_order_items', [ 'order_id' => $order_id ], [ '%d' ] );
                delete_option( $lock_key );
                if ( $winner ) {
                    return [ 'order_id' => (int) $winner->id, 'order_number' => $winner->order_number ];
                }
                return new WP_Error( 'dd_pesapal_stamp_failed', 'Could not finalize the PesaPal order.' );
            }
        } else {
            // Pre-migration: no idempotency column. Mark paid only (legacy behaviour).
            $wpdb->update(
                $table,
                [ 'status' => 'pending', 'payment_status' => 'paid' ],
                [ 'id'     => $order_id ],
                [ '%s', '%s' ],
                [ '%d' ]
            );
        }

        // v3.18.63 — order was created already-paid (transient fallback path).
        do_action( 'dish_dash_order_paid', (int) $order_id );

        // 4. Customer upsert.
        $customer_result = DD_Customer_Manager::upsert(
            $pending['customer_phone'],
            $pending['customer_name'],
            $pending['delivery_address'],
            (float) ( $pending['total'] ?? $result['total'] )
        );
        $this->set_order_dd_customer_id( (int) $order_id, $customer_result );

        // Fire notifications (dashboard + email/WhatsApp). Build the payload the
        // same way the offline path does (mirrors ajax_place_order's section 6).
        $totals   = $this->calculate_totals( $pending['items'], (float) ( $pending['delivery_fee'] ?? 0 ) );
        $notification_data = [
            'order_number'     => $order_number,
            'customer_name'    => $pending['customer_name'],
            'customer_phone'   => $pending['customer_phone'],
            'delivery_address' => $pending['delivery_address'],
            'payment_method'   => 'pesapal',
            'subtotal'         => $totals['subtotal'],
            'delivery_fee'     => (float) ( $pending['delivery_fee'] ?? 0 ),
            'total'            => (float) $result['total'],
            'items'            => array_values( array_map( function ( $item ) {
                return [
                    'name'         => $item['name'],
                    'qty'          => (int) ( $item['qty'] ?? 1 ),
                    'price'        => (float) $item['price'],
                    'variation'    => self::merge_spice_into_variation( $item['variation'] ?? '', $item['spice'] ?? '' ),
                    'special_note' => $item['note'] ?? '',
                ];
            }, $pending['items'] ) ),
        ];
        DD_Notifications::on_order_created( $notification_data );

        // Done — clear the pending transient and release the lock.
        error_log( 'DD_DIAG: DELETE TRANSIENT dd_pesapal_pending_' . $tracking_id . ' from=helper' );
        delete_transient( 'dd_pesapal_pending_' . $tracking_id );
        delete_option( $lock_key );

        error_log( 'DD_DIAG: HELPER create complete tracking=' . $tracking_id . ' order_id=' . $order_id );
        return [ 'order_id' => $order_id, 'order_number' => $order_number ];
    }

    public function ajax_irembopay_confirm(): void {
        DD_Ajax::verify_nonce();

        $order_id       = absint( $_POST['order_id']       ?? 0 );
        $invoice_number = sanitize_text_field( $_POST['invoice_number'] ?? '' );

        if ( ! $order_id || ! $invoice_number ) {
            wp_send_json_error( [ 'message' => 'Invalid request.' ] );
            return;
        }

        $stored = get_transient( 'dd_irembopay_invoice_' . $order_id );
        if ( $stored !== $invoice_number ) {
            wp_send_json_error( [ 'message' => 'Invoice mismatch.' ] );
            return;
        }

        global $wpdb;
        $wpdb->update(
            $wpdb->prefix . 'dishdash_orders',
            [ 'status' => 'confirmed', 'payment_status' => 'paid' ],
            [ 'id'     => $order_id ],
            [ '%s', '%s' ],
            [ '%d' ]
        );
        delete_transient( 'dd_irembopay_invoice_' . $order_id );
        do_action( 'dish_dash_order_confirmed', $order_id );
        do_action( 'dish_dash_order_paid', (int) $order_id ); // v3.18.63 — GA4 server purchase

        wp_send_json_success( [ 'confirmed' => true ] );
    }

    public function ajax_cancel_order(): void {
        DD_Ajax::verify_nonce();
        $order_id = absint( $_POST['order_id'] ?? 0 );
        $result   = $this->update_status( $order_id, 'cancelled' );

        if ( ! $result ) {
            $this->json_error( __( 'Cannot cancel this order.', 'dish-dash' ) );
        }

        $this->json_success( null, __( 'Order cancelled.', 'dish-dash' ) );
    }

    public function ajax_update_status(): void {
        DD_Ajax::verify_nonce( 'nonce', 'dish_dash_admin' );

        if ( ! current_user_can( 'dd_manage_orders' ) ) {
            $this->json_error( __( 'Permission denied.', 'dish-dash' ), 403 );
        }

        $order_id   = absint( $_POST['order_id'] ?? 0 );
        $new_status = sanitize_text_field( $_POST['status'] ?? '' );
        $result     = $this->update_status( $order_id, $new_status );

        if ( ! $result ) {
            $this->json_error( __( 'Cannot update status.', 'dish-dash' ) );
        }

        $this->json_success( [ 'status' => $new_status ], __( 'Status updated.', 'dish-dash' ) );
    }

    public function ajax_toggle_test(): void {
        DD_Ajax::verify_nonce( 'nonce', 'dish_dash_admin' );

        if ( ! current_user_can( 'dd_manage_orders' ) ) {
            $this->json_error( __( 'Permission denied.', 'dish-dash' ), 403 );
        }

        global $wpdb;
        $order_id = absint( $_POST['order_id'] ?? 0 );
        $is_test  = (int) ( $_POST['is_test'] ?? 0 );

        $wpdb->update(
            $wpdb->prefix . 'dishdash_orders',
            [ 'is_test' => $is_test ? 1 : 0 ],
            [ 'id' => $order_id ],
            [ '%d' ],
            [ '%d' ]
        );

        $this->json_success( [ 'is_test' => $is_test ] );
    }

    /**
     * Authoritative live worklist — ALL pending orders + ALL pending reservations.
     * Called every 30s by admin JS. Returns identical data for every staff member.
     */
    public function ajax_poll_notifications(): void {
        DD_Ajax::verify_nonce( 'nonce', 'dish_dash_admin' );

        if ( ! current_user_can( 'manage_options' ) ) {
            $this->json_error( 'Permission denied.', 403 );
        }

        // Dashboard notification alerts are gated by the Order Handling setting
        // (default '1' = on). When off, the bell/poll returns nothing so there is
        // no beep, browser alert, or badge. Backstops the enqueue-time JS guard in
        // case a stale/cached admin.js still polls. The Orders page, order data,
        // statuses, and the reservations admin's own system are unaffected.
        if ( get_option( 'dish_dash_order_notify_dashboard', '1' ) !== '1' ) {
            $this->json_success( [
                'pending_items' => [],
                'pending_count' => 0,
            ] );
            return;
        }

        global $wpdb;

        // ALL pending orders — actionable, restaurant-wide. Excludes momo_manual
        // (scan-&-pay) orders still sitting in the up-front claimed_pending state —
        // nothing for staff to act on until the customer taps "I have paid" (→
        // claimed) or the order is otherwise resolved. COD is unaffected (no
        // claim concept). PesaPal is unaffected too — it's inserted at
        // status='pending_payment', not 'pending', so it never matched this
        // query in the first place; only promote_pesapal_order() moves it to
        // 'pending', by which point it's genuinely actionable.
        $pending_orders = $wpdb->get_results(
            "SELECT id, order_number, customer_name, total, payment_method,
                    TIMESTAMPDIFF(SECOND, created_at, NOW()) AS seconds_ago
             FROM {$wpdb->prefix}dishdash_orders
             WHERE status = 'pending' AND is_test = 0
               AND NOT ( payment_method = 'momo_manual' AND payment_status = 'claimed_pending' )
             ORDER BY id DESC",
            ARRAY_A
        );

        // ALL pending reservations — actionable, restaurant-wide. Excludes
        // deposit-required bookings still awaiting customer payment
        // (deposit_status='pending') — same exclusion as the v3.14.3 admin-list
        // "All" tab fix. 'claimed' (MoMo self-attested) and 'paid' rows surface
        // on the next poll automatically once deposit_status changes — no
        // separate re-notify call needed, this is a live poll.
        $pending_reservations = $wpdb->get_results(
            "SELECT id, name, date, time, guests,
                    TIMESTAMPDIFF(SECOND, created_at, NOW()) AS seconds_ago
             FROM {$wpdb->prefix}dishdash_reservations
             WHERE status = 'pending'
               AND NOT ( deposit_required = 1 AND deposit_status = 'pending' )
             ORDER BY id DESC",
            ARRAY_A
        );

        // Build one unified, ordered list (newest first across both types).
        $items = [];

        foreach ( $pending_orders as $o ) {
            $order_num = ! empty( $o['order_number'] )
                ? $o['order_number']
                : 'DD-' . str_pad( $o['id'], 5, '0', STR_PAD_LEFT );
            $items[] = [
                'type'        => 'order',
                'id'          => (int) $o['id'],
                'title'       => $order_num . ' · ' . $o['customer_name'],
                'meta'        => number_format( (float) $o['total'] ) . ' RWF · ' . dd_format_payment_method( $o['payment_method'] ),
                'seconds_ago' => (int) $o['seconds_ago'],
            ];
        }

        foreach ( $pending_reservations as $r ) {
            $guests = (int) $r['guests'] . ' guest' . ( (int) $r['guests'] !== 1 ? 's' : '' );
            $time   = is_string( $r['time'] ) ? substr( $r['time'], 0, 5 ) : '';
            $items[] = [
                'type'        => 'reservation',
                'id'          => (int) $r['id'],
                'title'       => $r['name'] . ' · ' . $r['date'] . ( $time ? ' at ' . $time : '' ),
                'meta'        => $guests,
                'seconds_ago' => (int) $r['seconds_ago'],
            ];
        }

        // Sort the unified list by most-recent arrival first.
        usort( $items, function ( $a, $b ) {
            return $a['seconds_ago'] <=> $b['seconds_ago'];
        } );

        $this->json_success( [
            'pending_items' => $items,
            'pending_count' => count( $items ),
        ] );
    }

    public function ajax_kitchen_queue(): void {
        DD_Ajax::verify_nonce( 'nonce', 'dish_dash_admin' );
        if ( ! current_user_can( 'manage_options' ) ) {
            $this->json_error( 'Permission denied.', 403 );
        }

        global $wpdb;

        // v3.18.55 — widened to include 'preparing' so the dashboard's
        // Kitchen Queue card keeps showing an order once it moves past
        // 'confirmed'; this card doesn't distinguish the two stages visually,
        // it just needs to keep the order in view until it's ready.
        $orders = $wpdb->get_results(
            "SELECT id, order_number, customer_name, total, payment_method,
                    order_type, confirmed_at
             FROM {$wpdb->prefix}dishdash_orders
             WHERE status IN ('confirmed','preparing')
             AND is_test = 0
             ORDER BY confirmed_at ASC",
            ARRAY_A
        );

        $prep_time = (int) get_option( 'dd_kitchen_prep_time', 30 );

        $this->json_success( [
            'orders'    => $orders,
            'prep_time' => $prep_time,
        ] );
    }

    public function ajax_mark_notifications_read(): void {
        DD_Ajax::verify_nonce( 'nonce', 'dish_dash_admin' );

        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( 'Unauthorized' );
        }

        $ids = isset( $_POST['order_ids'] ) ? array_map( 'intval', (array) $_POST['order_ids'] ) : [];

        if ( empty( $ids ) ) {
            wp_send_json_success();
            return;
        }

        $read = get_option( 'dd_notifications_read', [] );
        $read = array_unique( array_merge( $read, $ids ) );

        if ( count( $read ) > 200 ) {
            $read = array_slice( $read, -200 );
        }

        update_option( 'dd_notifications_read', array_values( $read ), false );
        wp_send_json_success();
    }

    /**
     * AJAX: mark a billing month as paid or unpaid.
     * Expects POST: month (Y-m), paid (1|0), nonce (dish_dash_admin)
     */
    public function ajax_mark_month_paid(): void {
        check_ajax_referer( 'dish_dash_admin', 'nonce' );

        // v3.18.0 — was current_user_can('manage_options'), which dd_restaurant_owner
        // and dd_restaurant_manager also hold directly (install.php), so it never
        // actually restricted this to platform admins. dd_is_platform_admin()
        // excludes those two roles explicitly — see class-dd-helpers.php.
        if ( ! dd_is_platform_admin() ) {
            wp_send_json_error( [ 'message' => 'Access denied.' ] );
        }

        global $wpdb;

        $month = isset( $_POST['month'] ) ? sanitize_text_field( wp_unslash( $_POST['month'] ) ) : '';
        $paid  = isset( $_POST['paid'] )  ? (int) $_POST['paid'] : 0;

        if ( ! preg_match( '/^\d{4}-\d{2}$/', $month ) ) {
            wp_send_json_error( [ 'message' => 'Invalid month format.' ] );
        }

        $paid    = $paid ? 1 : 0;
        $paid_at = $paid ? current_time( 'mysql' ) : null;
        $table   = $wpdb->prefix . 'dd_billing_payments';

        // Get current amount for this month from orders table
        // Test-customer exclusion (v3.15.6): LEFT JOIN + NULL-safe WHERE, never
        // INNER, so orphan orders (no resolvable customer link) still get billed.
        // See investigation-testflag.md §1.
        $ot           = $wpdb->prefix . 'dishdash_orders';
        $ct           = $wpdb->prefix . 'dishdash_customers';
        $order_amount = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COALESCE(SUM(o.platform_fee),0) FROM `{$ot}` o
             LEFT JOIN `{$ct}` c ON c.id = o.dd_customer_id
             WHERE o.status = 'delivered' AND o.platform_fee > 0
             AND DATE_FORMAT(o.created_at, '%%Y-%%m') = %s
             AND o.is_test = 0 AND (c.is_test IS NULL OR c.is_test = 0)",
            $month
        ) );

        // Reservation fees (v3.14.8) — one combined ledger, one Paid/Unpaid
        // toggle per month covering both. Fetched via filter, not a direct
        // query into wp_dishdash_reservations, per this codebase's module
        // isolation rule (orders module never queries another module's
        // table directly) — DD_Reservations_Module answers this filter.
        $res_amount = (int) apply_filters( 'dd_billing_reservation_fees_for_month', 0, $month );

        $amount = $order_amount + $res_amount;

        // Upsert — insert or update
        $existing = $wpdb->get_var( $wpdb->prepare(
            "SELECT id FROM `{$table}` WHERE month = %s", $month
        ) );

        if ( $existing ) {
            $wpdb->update(
                $table,
                [ 'paid' => $paid, 'paid_at' => $paid_at, 'amount' => $amount ],
                [ 'month' => $month ],
                [ '%d', '%s', '%d' ],
                [ '%s' ]
            );
        } else {
            $wpdb->insert(
                $table,
                [ 'month' => $month, 'amount' => $amount, 'paid' => $paid, 'paid_at' => $paid_at ],
                [ '%s', '%d', '%d', '%s' ]
            );
        }

        wp_send_json_success( [
            'month'   => $month,
            'paid'    => $paid,
            'paid_at' => $paid_at,
            'amount'  => $amount,
        ] );
    }

    // ─────────────────────────────────────────
    //  KITCHEN SCREEN (v3.18.54)
    // ─────────────────────────────────────────

    /**
     * AJAX: full list (no `since`) or delta (`since` set) feed for the
     * kitchen screen. The returned `cursor` is always the highest
     * updated_at actually read from a row in this response (or `since`
     * unchanged if nothing qualified) — never derived from
     * current_time()/time()/a browser clock. updated_at is stamped by the
     * DB server's own clock (ON UPDATE CURRENT_TIMESTAMP), which can
     * differ from the WordPress clock on this host, so the client must
     * only ever echo back a cursor this endpoint gave it, never compute
     * its own.
     *
     * Both 'confirmed' and 'preparing' rows carry full card data (items/
     * variation/addons/notes) — v3.18.55 widened this from 'confirmed'
     * only, since a preparing card must keep showing on every kitchen
     * device, not just disappear once someone taps Start Preparing.
     * 'ready'/'cancelled' rows are removal signals only, kept cheap on
     * purpose. A client must de-duplicate by order id: the boundary row
     * at exactly `since` is re-sent every tick by design (the query is
     * >=, not >), so a repeat of the same id is expected and must be an
     * idempotent upsert, not a duplicate card.
     */
    public function ajax_kitchen_feed(): void {
        DD_Ajax::verify_nonce( 'nonce', 'dish_dash_admin' );

        if ( ! current_user_can( 'dd_manage_orders' ) ) {
            $this->json_error( 'Permission denied.', 403 );
        }

        global $wpdb;
        $table = $wpdb->prefix . 'dishdash_orders';

        $since = sanitize_text_field( wp_unslash( $_POST['since'] ?? '' ) );
        if ( ! preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $since ) ) {
            // Fixed sentinel, not a clock reading — means "everything so far".
            $since = '1970-01-01 00:00:00';
        }

        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT id, order_number, order_type, customer_name,
                    special_instructions, status, updated_at, preparing_at,
                    COALESCE(confirmed_at, created_at) AS confirmed_at
             FROM {$table}
             WHERE updated_at >= %s
               AND status IN ('confirmed','preparing','ready','cancelled')
               AND is_test = 0
             ORDER BY confirmed_at ASC",
            $since
        ) );

        // Cursor never regresses and is only ever a value actually read
        // above — the boundary row (updated_at == since) keeps it stable
        // when nothing new happened; a genuinely new row advances it.
        $cursor = $since;
        foreach ( $rows as $row ) {
            if ( $row->updated_at > $cursor ) {
                $cursor = $row->updated_at;
            }
        }

        $visible_ids = [];
        foreach ( $rows as $row ) {
            if ( in_array( $row->status, [ 'confirmed', 'preparing' ], true ) ) {
                $visible_ids[] = (int) $row->id;
            }
        }

        // Set kitchen_notified_at the first time any screen displays this
        // order — idempotent (only still-NULL rows are touched), so two
        // tablets racing each other never overwrite an earlier timestamp.
        // A 'preparing' row reaching here is always already non-NULL (it
        // can't skip 'confirmed'), so this is a no-op for those — no
        // special-casing needed.
        if ( $visible_ids ) {
            $wpdb->query( $wpdb->prepare(
                "UPDATE {$table} SET kitchen_notified_at = %s
                 WHERE id IN (" . implode( ',', array_fill( 0, count( $visible_ids ), '%d' ) ) . ")
                   AND kitchen_notified_at IS NULL",
                array_merge( [ current_time( 'mysql' ) ], $visible_ids )
            ) );
        }

        $items_by_order = $visible_ids ? $this->get_kitchen_items_for_orders( $visible_ids ) : [];
        $prep_time      = (int) get_option( 'dd_kitchen_prep_time', 30 );

        $orders = [];
        foreach ( $rows as $row ) {
            $entry = [
                'id'     => (int) $row->id,
                'status' => $row->status,
            ];
            if ( in_array( $row->status, [ 'confirmed', 'preparing' ], true ) ) {
                $entry['order_number']        = $row->order_number ?: ( 'DD-' . str_pad( $row->id, 5, '0', STR_PAD_LEFT ) );
                $entry['order_type']           = $row->order_type;
                $entry['customer_name']        = $row->customer_name;
                $entry['special_instructions'] = $row->special_instructions;
                // confirmed_at drives the late-state flag at every stage
                // (kept unchanged, per the brief); preparing_at is the
                // Preparing card's own "time since preparing" counter.
                $entry['confirmed_at']         = $row->confirmed_at;
                $entry['preparing_at']         = $row->preparing_at;
                $entry['items']                = $items_by_order[ $row->id ] ?? [];
            }
            $orders[] = $entry;
        }

        $this->json_success( [
            'cursor'    => $cursor,
            'orders'    => $orders,
            'prep_time' => $prep_time,
        ] );
    }

    /**
     * Batched item fetch for the kitchen feed — one query for every order
     * id in the current response, not N+1. Variation decoding reuses the
     * existing shared helper (DD_Notifications::variation_lines()); addon
     * decoding has no shared helper in this codebase (it's inlined twice
     * already in class-dd-notifications.php), so the same small decode is
     * duplicated here rather than editing a file outside this release's
     * scope.
     */
    private function get_kitchen_items_for_orders( array $order_ids ): array {
        global $wpdb;
        $placeholders = implode( ',', array_fill( 0, count( $order_ids ), '%d' ) );
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT order_id, item_name, quantity, variation, addons, special_note
             FROM {$wpdb->prefix}dishdash_order_items
             WHERE order_id IN ({$placeholders})
             ORDER BY id ASC",
            $order_ids
        ) );

        $by_order = [];
        foreach ( $rows as $row ) {
            $addon_lines = [];
            if ( ! empty( $row->addons ) && '{}' !== $row->addons && '[]' !== $row->addons ) {
                $decoded = json_decode( $row->addons, true );
                if ( is_array( $decoded ) ) {
                    foreach ( $decoded as $name => $value ) {
                        $addon_lines[] = $name . ': ' . $value;
                    }
                }
            }

            $by_order[ (int) $row->order_id ][] = [
                'item_name'       => $row->item_name,
                'quantity'        => (int) $row->quantity,
                'variation_lines' => DD_Notifications::variation_lines( $row->variation ?? '' ),
                'addon_lines'     => $addon_lines,
                'special_note'    => esc_html( DD_Notifications::clean_note( $row->special_note ?? '' ) ),
            ];
        }
        return $by_order;
    }

    /**
     * AJAX: the manual "Notify Kitchen" button (admin/pages/orders.php)
     * now sets kitchen_notified_at server-side instead of localStorage.
     * Idempotent — a second click, or a race with the kitchen screen
     * itself displaying the order first, is a no-op, not an overwrite.
     */
    public function ajax_mark_kitchen_notified(): void {
        DD_Ajax::verify_nonce( 'nonce', 'dish_dash_admin' );

        if ( ! current_user_can( 'dd_manage_orders' ) ) {
            $this->json_error( 'Permission denied.', 403 );
        }

        $order_id = absint( $_POST['order_id'] ?? 0 );
        if ( ! $order_id ) {
            $this->json_error( 'Invalid order.' );
        }

        global $wpdb;
        $table = $wpdb->prefix . 'dishdash_orders';

        $wpdb->query( $wpdb->prepare(
            "UPDATE {$table} SET kitchen_notified_at = %s WHERE id = %d AND kitchen_notified_at IS NULL",
            current_time( 'mysql' ), $order_id
        ) );

        $kitchen_notified_at = $wpdb->get_var( $wpdb->prepare(
            "SELECT kitchen_notified_at FROM {$table} WHERE id = %d", $order_id
        ) );

        $this->json_success( [ 'kitchen_notified_at' => $kitchen_notified_at ] );
    }

    // ─────────────────────────────────────────
    //  KITCHEN SCREEN — admin page (full-screen, chrome-free)
    // ─────────────────────────────────────────

    public function register_kitchen_menu(): void {
        add_submenu_page(
            'dish-dash',
            __( 'Kitchen', 'dish-dash' ),
            __( '🍳 Kitchen', 'dish-dash' ),
            'dd_manage_orders',
            'dish-dash-kitchen',
            [ $this, 'render_kitchen' ]
        );
    }

    public function render_kitchen(): void {
        // Unreachable in normal operation — maybe_render_kitchen_screen()
        // (admin_init) always intercepts this exact page slug and exits
        // first. Kept only as a safe fallback so a missed intercept
        // reloads the request instead of rendering a second <html>
        // document nested inside wp-admin's own chrome.
        wp_safe_redirect( admin_url( 'admin.php?page=dish-dash-kitchen' ) );
        exit;
    }

    /**
     * Renders the kitchen screen as a standalone document, before
     * WordPress prints any wp-admin chrome — same escape-hatch pattern
     * DD_Admin::maybe_serve_invoice()/dd_invoice_render_page() already use
     * for the standalone invoice page. Own capability check here, since
     * WordPress's own per-page capability gate hasn't run yet at this
     * point in the request. is_user_logged_in()+auth_redirect() is
     * explicit here (rather than relying only on the auth_redirect() that
     * already ran earlier in wp-admin/admin.php for every admin request)
     * so a logged-out tablet is deliberately redirected to login and back
     * to this exact page, not just by accident of load order.
     */
    public function maybe_render_kitchen_screen(): void {
        if ( ( $_GET['page'] ?? '' ) !== 'dish-dash-kitchen' ) {
            return;
        }

        if ( ! is_user_logged_in() ) {
            auth_redirect();
            return;
        }

        if ( ! current_user_can( 'dd_manage_orders' ) ) {
            wp_die( esc_html__( 'You do not have permission to view the kitchen screen.', 'dish-dash' ), '', [ 'response' => 403 ] );
        }

        require DD_PLUGIN_DIR . 'admin/pages/kitchen.php';
        exit;
    }

    // ─────────────────────────────────────────
    //  REST HANDLERS
    // ─────────────────────────────────────────
    public function rest_get_orders( WP_REST_Request $request ): WP_REST_Response {
        $orders = $this->get_orders( [
            'status'    => $request->get_param( 'status' ),
            'branch_id' => $request->get_param( 'branch_id' ),
            'limit'     => $request->get_param( 'limit' ) ?? 20,
        ] );
        return new WP_REST_Response( $orders, 200 );
    }

    public function rest_get_order( WP_REST_Request $request ): WP_REST_Response {
        $order = $this->get_order( (int) $request->get_param( 'id' ) );
        if ( ! $order ) {
            return new WP_REST_Response( [ 'message' => 'Not found' ], 404 );
        }
        return new WP_REST_Response( [
            'order' => $order,
            'items' => $this->get_order_items( $order->id ),
        ], 200 );
    }

    public function rest_update_status( WP_REST_Request $request ): WP_REST_Response {
        $result = $this->update_status(
            (int) $request->get_param( 'id' ),
            sanitize_text_field( $request->get_param( 'status' ) )
        );
        return new WP_REST_Response( [ 'success' => $result ], $result ? 200 : 400 );
    }

    // ─────────────────────────────────────────
    //  PERMISSIONS
    // ─────────────────────────────────────────
    public function admin_permission(): bool {
        return current_user_can( 'dd_manage_orders' );
    }

    public function order_permission( WP_REST_Request $request ): bool {
        if ( current_user_can( 'dd_manage_orders' ) ) return true;
        $order = $this->get_order( (int) $request->get_param( 'id' ) );
        return $order && (int) $order->customer_id === get_current_user_id();
    }

    // ─────────────────────────────────────────
    //  ADMIN ASSETS
    // ─────────────────────────────────────────
    public function enqueue_admin_assets( string $hook ): void {
        if ( strpos( $hook, 'dish-dash-orders' ) === false ) return;

    }

    // ─────────────────────────────────────────
    //  SHORTCODES
    // ─────────────────────────────────────────
    public function shortcode_track( $atts ): string {
        $account_url = function_exists( 'wc_get_account_url' )
            ? wc_get_account_url()
            : home_url( '/my-account/' );

        // v1 — logged-in only.
        if ( ! is_user_logged_in() ) {
            return $this->get_template( 'orders/track.php', [
                'state'       => 'guest',
                'order'       => null,
                'orders'      => [],
                'account_url' => $account_url,
            ] );
        }

        global $wpdb;
        $uid = get_current_user_id();

        // ── A specific order was requested (?order_id= or ?order=) — single-order live
        //    tracker. UNCHANGED from before R2: same fetch, same ownership gate, same poll. ──
        if ( isset( $_GET['order_id'] ) && is_numeric( $_GET['order_id'] ) ) {
            $order = $this->get_order( absint( $_GET['order_id'] ) );
            return $this->render_single_track( $order, $account_url, $uid );
        }
        if ( isset( $_GET['order'] ) && '' !== $_GET['order'] ) {
            $order_number = sanitize_text_field( wp_unslash( $_GET['order'] ) );
            $order        = $wpdb->get_row( $wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}dishdash_orders WHERE order_number = %s LIMIT 1",
                $order_number
            ) );
            return $this->render_single_track( $order, $account_url, $uid );
        }

        // ── Default (R2) — phone-anchored snapshot list of this user's ACTIVE orders. ──
        // Reuses the R4b resolution: match by WP user id OR the user's canonical E.164
        // (customers.whatsapp). Empty phone set → customer_id-only (never emits IN ()).
        $customer = DD_Customer_Manager::get_customer_for_user( $uid );
        $phones   = array_values( array_filter( [ (string) ( $customer->whatsapp ?? '' ) ] ) );
        if ( $phones ) {
            $ph    = implode( ',', array_fill( 0, count( $phones ), '%s' ) );
            $where = "( customer_id = %d OR customer_phone IN ($ph) )";
            $args  = array_merge( [ $uid ], $phones );
        } else {
            $where = "customer_id = %d";
            $args  = [ $uid ];
        }

        $orders = $wpdb->get_results( $wpdb->prepare(
            "SELECT id, order_number, status, created_at, customer_id
             FROM {$wpdb->prefix}dishdash_orders
             WHERE {$where}
               AND is_test = 0
               AND status IN ('pending','confirmed','preparing','ready')
             ORDER BY id DESC",
            $args
        ) );

        // Snapshot list — style only (no live poll on the list). Only rows the user OWNS
        // (customer_id = current user) deep-link to the single-order tracker; phone-only
        // rows (customer_id NULL / another id) render non-clickable so no one hits the
        // customer_id-only ownership gate → "Order not found". (Full fix: R4c.)
        $this->enqueue_style( 'order-tracking', 'order-tracking.css' );
        // Profile sidebar styling (R2 polish) — the track page reuses the account nav.
        $this->enqueue_style( 'profile', 'profile.css' );

        return $this->get_template( 'orders/track.php', [
            'state'           => 'list',
            'order'           => null,
            'orders'          => $orders,
            'current_user_id' => $uid,
            'account_url'     => $account_url,
        ] );
    }

    /**
     * Render the single-order live tracker for a specific requested order.
     * Behavior is identical to the pre-R2 ?order_id=/?order= path: ownership-gated
     * (staff read any, customer reads own only; a failed gate is indistinguishable
     * from "not found"), then enqueues the polling tracker on a live order.
     */
    private function render_single_track( $order, string $account_url, int $uid ): string {
        // Both the not-found and live views render inside the account sidebar layout.
        $this->enqueue_style( 'order-tracking', 'order-tracking.css' );
        $this->enqueue_style( 'profile', 'profile.css' );

        // Ownership gate — mirror ajax_get_order(). Do not leak existence.
        if ( $order && ! current_user_can( 'dd_manage_orders' ) && (int) $order->customer_id !== $uid ) {
            $order = null;
        }

        if ( ! $order ) {
            return $this->get_template( 'orders/track.php', [
                'state'       => 'notfound',
                'order'       => null,
                'orders'      => [],
                'account_url' => $account_url,
            ] );
        }

        // CSS already enqueued above; a live order additionally needs the polling JS.
        $this->enqueue_script( 'order-tracking', 'order-tracking.js', [], true );
        wp_localize_script( 'dish-dash-order-tracking', 'ddTrackConfig', [
            'ajaxUrl' => admin_url( 'admin-ajax.php' ),
            'nonce'   => wp_create_nonce( 'dish_dash_frontend' ),
        ] );

        return $this->get_template( 'orders/track.php', [
            'state'       => 'ok',
            'order'       => $order,
            'orders'      => [],
            'account_url' => $account_url,
        ] );
    }

    public function shortcode_account( $atts ): string {
        if ( ! is_user_logged_in() ) {
            return '<p>' . esc_html__( 'Please log in to view your orders.', 'dish-dash' ) . '</p>';
        }
        $orders = $this->get_orders( [ 'customer_id' => get_current_user_id(), 'limit' => 10 ] );
        return $this->get_template( 'orders/account.php', [ 'orders' => $orders ] );
    }
}
