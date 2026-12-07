<?php
/**
 * File:    modules/tracking/class-dd-ga4-server.php
 * Class:   DD_GA4_Server (static, instantiated nowhere — init() wires hooks)
 * Purpose: Server-side GA4 events via the Measurement Protocol (v3.18.63):
 *            - purchase              (order marked paid: PesaPal, MoMo, IremboPay)
 *            - reservation_completed (deposit marked Paid, or no-deposit Confirmed)
 *          This is the plugin's own GA4 route — there is deliberately NO GA4 tag
 *          in GTM. The browser still sends `purchase` for cash-on-delivery orders
 *          at placement (cart.js); every other payment method is server-only, and
 *          both use transaction_id = order number so GA4 dedupes any overlap.
 *
 * Settings (per site, wp_options — never hardcoded, never in the repo):
 *   dd_ga4_measurement_id  G-XXXXXXXXXX (shared with the browser tag)
 *   dd_ga4_api_secret      Measurement Protocol API secret (Dish Dash → Settings)
 *   dd_ga4_branch          optional branch label; defaults to the host's first label
 *   dd_ga4_debug           '1' adds debug_mode so events appear in GA4 DebugView
 *
 * Hooks listened to (fired by other modules; no cross-module method calls):
 *   dish_dash_order_paid                (order_id)
 *   dish_dash_reservation_deposit_paid  (reservation_id)
 *   dish_dash_reservation_status_changed(id, old, new)
 *
 * Idempotency: a claim column (orders.ga_purchase_sent_at,
 * reservations.ga_conversion_sent_at) is set with `UPDATE ... WHERE col IS NULL`
 * and only the caller that affects 1 row sends. A failed send releases the claim
 * and schedules up to 3 retries.
 *
 * Sends run from a single WP-Cron event (never inline) so a slow GA endpoint can
 * never delay a customer's payment poll or an admin's click.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class DD_GA4_Server {

    const ENDPOINT     = 'https://www.google-analytics.com/mp/collect';
    const MAX_ATTEMPTS = 3;

    public static function init(): void {
        add_action( 'dish_dash_order_paid',                 [ __CLASS__, 'schedule_purchase' ],               10, 1 );
        add_action( 'dish_dash_reservation_deposit_paid',   [ __CLASS__, 'schedule_reservation' ],            10, 1 );
        add_action( 'dish_dash_reservation_status_changed', [ __CLASS__, 'on_reservation_status_changed' ],   10, 3 );
        add_action( 'dd_ga4_send_purchase',                 [ __CLASS__, 'send_purchase' ],                   10, 2 );
        add_action( 'dd_ga4_send_reservation',              [ __CLASS__, 'send_reservation' ],                10, 2 );
    }

    // ── Settings helpers ────────────────────────────────────────────────

    public static function measurement_id(): string {
        return trim( (string) get_option( 'dd_ga4_measurement_id', '' ) );
    }

    private static function api_secret(): string {
        return trim( (string) get_option( 'dd_ga4_api_secret', '' ) );
    }

    /** True when server-side sending is possible on this site. */
    public static function is_configured(): bool {
        return '' !== self::measurement_id() && '' !== self::api_secret();
    }

    /** Branch label sent on every event (browser + server). */
    public static function branch(): string {
        $custom = sanitize_key( (string) get_option( 'dd_ga4_branch', '' ) );
        if ( '' !== $custom ) {
            return $custom;
        }
        $host  = (string) wp_parse_url( home_url(), PHP_URL_HOST );
        $first = explode( '.', preg_replace( '/^www\./', '', $host ) )[0] ?? '';
        return sanitize_key( $first ) ?: 'default';
    }

    // ── Scheduling (never send inline) ──────────────────────────────────

    public static function schedule_purchase( $order_id ): void {
        if ( ! self::is_configured() ) return;
        $order_id = (int) $order_id;
        if ( $order_id < 1 ) return;
        wp_schedule_single_event( time(), 'dd_ga4_send_purchase', [ $order_id, 0 ] );
    }

    public static function schedule_reservation( $reservation_id ): void {
        if ( ! self::is_configured() ) return;
        $reservation_id = (int) $reservation_id;
        if ( $reservation_id < 1 ) return;
        wp_schedule_single_event( time(), 'dd_ga4_send_reservation', [ $reservation_id, 0 ] );
    }

    public static function on_reservation_status_changed( $id, $old_status, $new_status ): void {
        if ( 'confirmed' === $new_status ) {
            self::schedule_reservation( $id );
        }
    }

    // ── purchase ────────────────────────────────────────────────────────

    public static function send_purchase( $order_id, $attempt = 0 ): void {
        global $wpdb;
        $order_id = (int) $order_id;
        $attempt  = (int) $attempt;
        if ( ! self::is_configured() ) return;

        $table = $wpdb->prefix . 'dishdash_orders';
        $order = $wpdb->get_row( $wpdb->prepare(
            "SELECT id, order_number, total, delivery_fee, payment_method, is_test, ga_client_id, ga_session_id, gclid
             FROM {$table} WHERE id = %d",
            $order_id
        ) );
        if ( ! $order || (int) $order->is_test === 1 ) return;

        // Claim — only the caller that flips NULL → timestamp may send.
        $claimed = $wpdb->query( $wpdb->prepare(
            "UPDATE {$table} SET ga_purchase_sent_at = %s WHERE id = %d AND ga_purchase_sent_at IS NULL",
            current_time( 'mysql' ),
            $order_id
        ) );
        if ( 1 !== (int) $claimed ) return; // already sent, raced, or column missing

        $items = [];
        $rows  = $wpdb->get_results( $wpdb->prepare(
            "SELECT menu_item_id, item_name, quantity, line_total
             FROM {$wpdb->prefix}dishdash_order_items WHERE order_id = %d",
            $order_id
        ) );
        foreach ( (array) $rows as $r ) {
            $qty     = max( 1, (int) $r->quantity );
            $items[] = [
                'item_id'   => (string) $r->menu_item_id,
                'item_name' => (string) $r->item_name,
                'quantity'  => $qty,
                'price'     => round( (float) $r->line_total / $qty, 2 ),
            ];
        }

        $params = [
            'transaction_id' => (string) $order->order_number,
            'currency'       => 'RWF',
            'value'          => (float) $order->total,
            'shipping'       => (float) $order->delivery_fee,
            'payment_type'   => (string) $order->payment_method,
            'items'          => $items,
        ];

        $ok = self::post_event( 'purchase', $params, $order, $order_id );

        if ( $ok ) {
            error_log( 'DD_DIAG: GA4 purchase sent order_id=' . $order_id . ' tx=' . $order->order_number );
            return;
        }

        // Failure — release the claim so a retry can send, cap the attempts.
        $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET ga_purchase_sent_at = NULL WHERE id = %d", $order_id ) );
        error_log( 'DD_DIAG: GA4 purchase FAILED order_id=' . $order_id . ' attempt=' . $attempt );
        if ( $attempt + 1 < self::MAX_ATTEMPTS ) {
            wp_schedule_single_event( time() + 5 * MINUTE_IN_SECONDS * ( $attempt + 1 ), 'dd_ga4_send_purchase', [ $order_id, $attempt + 1 ] );
        }
    }

    // ── reservation_completed ───────────────────────────────────────────

    public static function send_reservation( $reservation_id, $attempt = 0 ): void {
        global $wpdb;
        $reservation_id = (int) $reservation_id;
        $attempt        = (int) $attempt;
        if ( ! self::is_configured() ) return;

        $table = $wpdb->prefix . 'dishdash_reservations';
        $res   = $wpdb->get_row( $wpdb->prepare(
            "SELECT id, booking_ref, guests, status, deposit_required, deposit_amount, deposit_status,
                    is_test, ga_client_id, ga_session_id, gclid
             FROM {$table} WHERE id = %d",
            $reservation_id
        ) );
        if ( ! $res || (int) $res->is_test === 1 ) return;

        // Same rule as the billing ledger (filter_billing_fees_for_month()):
        // a deposit booking counts when the deposit is Paid; a no-deposit
        // booking counts when it is Confirmed (a no_show/cancelled one never is).
        $deposit  = 1 === (int) $res->deposit_required;
        $eligible = $deposit
            ? ( 'paid' === $res->deposit_status )
            : ( 'confirmed' === $res->status );
        if ( ! $eligible ) return;

        $claimed = $wpdb->query( $wpdb->prepare(
            "UPDATE {$table} SET ga_conversion_sent_at = %s WHERE id = %d AND ga_conversion_sent_at IS NULL",
            current_time( 'mysql' ),
            $reservation_id
        ) );
        if ( 1 !== (int) $claimed ) return;

        $params = [
            'reservation_id'   => (string) $res->booking_ref,
            'guests'           => (int) $res->guests,
            'deposit_required' => $deposit ? 1 : 0,
        ];
        if ( $deposit && (int) $res->deposit_amount > 0 ) {
            $params['currency'] = 'RWF';
            $params['value']    = (float) $res->deposit_amount;
        }

        $ok = self::post_event( 'reservation_completed', $params, $res, $reservation_id );

        if ( $ok ) {
            error_log( 'DD_DIAG: GA4 reservation_completed sent id=' . $reservation_id );
            return;
        }

        $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET ga_conversion_sent_at = NULL WHERE id = %d", $reservation_id ) );
        error_log( 'DD_DIAG: GA4 reservation_completed FAILED id=' . $reservation_id . ' attempt=' . $attempt );
        if ( $attempt + 1 < self::MAX_ATTEMPTS ) {
            wp_schedule_single_event( time() + 5 * MINUTE_IN_SECONDS * ( $attempt + 1 ), 'dd_ga4_send_reservation', [ $reservation_id, $attempt + 1 ] );
        }
    }

    // ── Transport ───────────────────────────────────────────────────────

    /**
     * POST one event. $row carries ga_client_id / ga_session_id / gclid captured
     * in the browser; without client_id the hit would be dropped by GA4, so a
     * stable synthetic id is used as a last resort (shows as direct traffic —
     * that is the unavoidable cost of a visitor with analytics cookies blocked).
     */
    private static function post_event( string $name, array $params, object $row, int $record_id ): bool {
        $client_id = trim( (string) ( $row->ga_client_id ?? '' ) );
        if ( '' === $client_id ) {
            $client_id = 'dd_srv.' . $record_id;
        }

        $params['branch']                = self::branch();
        $params['engagement_time_msec']  = 1;
        $session_id                      = trim( (string) ( $row->ga_session_id ?? '' ) );
        if ( '' !== $session_id ) {
            $params['session_id'] = (int) $session_id;
        }
        $gclid = trim( (string) ( $row->gclid ?? '' ) );
        if ( '' !== $gclid ) {
            $params['gclid'] = $gclid;
        }
        if ( '1' === (string) get_option( 'dd_ga4_debug', '0' ) ) {
            $params['debug_mode'] = 1;
        }

        $url = add_query_arg( [
            'measurement_id' => self::measurement_id(),
            'api_secret'     => self::api_secret(),
        ], self::ENDPOINT );

        $response = wp_remote_post( $url, [
            'timeout' => 10,
            'headers' => [ 'Content-Type' => 'application/json' ],
            'body'    => wp_json_encode( [
                'client_id' => $client_id,
                'events'    => [ [ 'name' => $name, 'params' => $params ] ],
            ] ),
        ] );

        if ( is_wp_error( $response ) ) {
            // Never log the URL: it contains the API secret.
            error_log( 'DD_DIAG: GA4 MP transport error: ' . $response->get_error_message() );
            return false;
        }
        $code = (int) wp_remote_retrieve_response_code( $response );
        return $code >= 200 && $code < 300;
    }
}
