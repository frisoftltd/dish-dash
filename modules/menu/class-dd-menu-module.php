<?php
/**
 * File:    modules/menu/class-dd-menu-module.php
 * Module:  DD_Menu_Module (extends DD_Module)
 * Purpose: Registers all frontend shortcodes and the dd_menu_load_products
 *          AJAX handler for paginated product grid loading on the menu page.
 *          Does NOT own any CSS, JS, or DB tables.
 *
 * Dependencies (this file needs):
 *   - DD_Module base class
 *   - WooCommerce: product post type, product_cat taxonomy,
 *     wc_get_product(), WC_Product
 *   - templates/menu/grid.php       (rendered by [dish_dash_menu])
 *   - templates/cart/cart.php       (rendered by [dish_dash_cart])
 *   - templates/checkout/checkout.php (rendered by [dish_dash_checkout])
 *
 * Dependents (files that need this):
 *   - dishdash-core/class-dd-loader.php (instantiates this module)
 *
 * Shortcodes registered:
 *   [dish_dash_menu], [dish_dash_cart], [dish_dash_checkout],
 *   [dish_dash_reserve]
 *   ([dish_dash_track] removed here in v3.10.30 — DD_Orders_Module is now sole owner)
 *   ([dish_dash_account] removed here in v3.10.44 — vestigial account page retired, R1)
 *
 * AJAX actions registered:
 *   dd_menu_load_products (public — paginated product grid for desktop menu page)
 *
 * Hooks fired:
 *   - dish_dash_before_menu_render(args)
 *   - apply_filters('dish_dash_menu_query_args', args)
 *
 * WP options read:
 *   dish_dash_menu_page_id, dish_dash_primary_color,
 *   dish_dash_dark_color, dish_dash_restaurant_name
 *
 * Depends on (modules): NONE — architecture rule
 *
 * Last modified: v3.1.13
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class DD_Menu_Module extends DD_Module {

    protected string $id = 'menu';

    public function init(): void {
        add_shortcode( 'dish_dash_menu',     [ $this, 'shortcode' ] );
        add_shortcode( 'dish_dash_cart',     [ $this, 'shortcode_cart' ] );
        add_shortcode( 'dish_dash_checkout', [ $this, 'shortcode_checkout' ] );
        add_shortcode( 'dish_dash_reserve',  [ $this, 'shortcode_reserve' ] );
        // [dish_dash_track] intentionally NOT registered here — DD_Orders_Module owns it (v3.10.30).
        // [dish_dash_account] registration removed in v3.10.44 (R1) — vestigial account page retired.

        // Desktop menu page: conditional asset enqueue
        add_action( 'wp_enqueue_scripts', [ $this, 'enqueue_menu_assets' ] );

        // Desktop menu page: AJAX product loader
        add_action( 'wp_ajax_dd_menu_load_products',        [ $this, 'ajax_load_products' ] );
        add_action( 'wp_ajax_nopriv_dd_menu_load_products', [ $this, 'ajax_load_products' ] );

        // Prep Time meta field — product edit screen
        add_action( 'woocommerce_product_options_general_product_data', [ $this, 'render_prep_time_field' ] );
        add_action( 'woocommerce_process_product_meta',                  [ $this, 'save_prep_time_field' ] );

        // Mobile: save favorites AJAX endpoint
        add_action( 'wp_ajax_dd_save_favorites',        [ $this, 'ajax_save_favorites' ] );
        add_action( 'wp_ajax_nopriv_dd_save_favorites', [ $this, 'ajax_save_favorites' ] );
    }

    // ─────────────────────────────────────────
    //  PREP TIME META FIELD
    // ─────────────────────────────────────────

    /**
     * Render the Prep Time input on the WooCommerce product General tab.
     * Stored as post meta under _dd_prep_time (minutes, integer).
     */
    public function render_prep_time_field(): void {
        global $post;
        $prep_time = get_post_meta( $post->ID, '_dd_prep_time', true );
        woocommerce_wp_text_input( [
            'id'          => '_dd_prep_time',
            'label'       => __( 'Prep Time (minutes)', 'dish-dash' ),
            'description' => __( 'Estimated preparation time shown on the mobile menu.', 'dish-dash' ),
            'desc_tip'    => true,
            'type'        => 'number',
            'value'       => $prep_time ? esc_attr( $prep_time ) : '',
            'custom_attributes' => [
                'min'  => '1',
                'step' => '1',
            ],
        ] );
    }

    /**
     * Save the Prep Time meta value when the product is saved.
     *
     * @param int $post_id  WooCommerce product post ID.
     */
    public function save_prep_time_field( int $post_id ): void {
        $prep_time = isset( $_POST['_dd_prep_time'] ) ? absint( $_POST['_dd_prep_time'] ) : 0;
        if ( $prep_time > 0 ) {
            update_post_meta( $post_id, '_dd_prep_time', $prep_time );
        } else {
            delete_post_meta( $post_id, '_dd_prep_time' );
        }
    }

    // ─────────────────────────────────────────
    //  MOBILE: SAVE FAVORITES AJAX
    // ─────────────────────────────────────────

    /**
     * AJAX handler for dd_save_favorites.
     * Persists the user's favorited product IDs to user meta (logged-in)
     * or a session transient (guest).
     * Accepts: nonce, favorites (JSON array of product IDs).
     */
    public function ajax_save_favorites(): void {
        $nonce = isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : '';
        if ( ! wp_verify_nonce( $nonce, 'dd_mobile_nonce' ) ) {
            wp_send_json_error( [ 'message' => 'Security check failed' ], 403 );
        }

        $raw_favorites = isset( $_POST['favorites'] ) ? wp_unslash( $_POST['favorites'] ) : '[]';
        $favorites     = json_decode( $raw_favorites, true );

        if ( ! is_array( $favorites ) ) {
            wp_send_json_error( [ 'message' => 'Invalid favorites data' ], 400 );
        }

        // Sanitize: only allow positive integers
        $favorites = array_values( array_filter( array_map( 'absint', $favorites ) ) );

        if ( is_user_logged_in() ) {
            // Persist to user meta for logged-in users
            update_user_meta( get_current_user_id(), 'dd_favorites', $favorites );
        } else {
            // Persist to a session transient for guests (keyed by session cookie)
            $session_key = 'dd_fav_' . md5( $_COOKIE['dd_session'] ?? wp_generate_uuid4() );
            set_transient( $session_key, $favorites, DAY_IN_SECONDS );
        }

        wp_send_json_success( [ 'favorites' => $favorites ] );
    }

    // ─────────────────────────────────────────
    //  DESKTOP MENU PAGE — ASSET ENQUEUE
    // ─────────────────────────────────────────

    public function enqueue_menu_assets(): void {
        if ( ! $this->is_menu_page() ) {
            return;
        }

        wp_enqueue_style(
            'dd-menu-page',
            DD_ASSETS_URL . 'css/menu-page.css',
            [],
            DD_VERSION
        );

        // 'dd-tracking' dependency (v3.18.39): menu-page.js calls window.ddTrack(),
        // defined in tracking.js — WP's enqueue system doesn't guarantee load order
        // between scripts with no declared dependency relationship, even when both
        // are enqueued on the same page (tracking.js is enqueued unconditionally by
        // DD_Tracking_Module::enqueue_assets(), a completely separate hook callback).
        wp_enqueue_script(
            'dd-menu-page',
            DD_ASSETS_URL . 'js/menu-page.js',
            [ 'dd-tracking', 'dd-hours' ],
            DD_VERSION,
            true
        );

        wp_localize_script( 'dd-menu-page', 'DDMenu', [
            'ajaxUrl' => admin_url( 'admin-ajax.php' ),
            'nonce'   => wp_create_nonce( 'dd_menu_nonce' ),
        ] );
    }

    private function is_menu_page(): bool {
        if ( ! is_page() ) return false;
        // Primary: stored page ID (most reliable)
        $page_id = get_option( 'dish_dash_menu_page_id' );
        if ( $page_id && is_page( (int) $page_id ) ) return true;
        // Fallback: page slug matches common menu slugs
        $slug = get_post_field( 'post_name' );
        return in_array( $slug, [ 'restaurant-menu', 'menu' ], true );
    }

    // ─────────────────────────────────────────
    //  DESKTOP MENU PAGE — AJAX PRODUCT LOADER
    // ─────────────────────────────────────────

    public function ajax_load_products(): void {
        $nonce = isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : '';
        if ( ! wp_verify_nonce( $nonce, 'dd_menu_nonce' ) ) {
            wp_send_json_error( [ 'message' => 'Security check failed' ], 403 );
        }

        $cat_slug = isset( $_POST['cat_slug'] ) ? sanitize_title( wp_unslash( $_POST['cat_slug'] ) ) : '';
        $page     = isset( $_POST['page'] ) ? max( 1, (int) $_POST['page'] ) : 1;
        $per_page = 8;

        $args = [
            'post_type'      => 'product',
            'posts_per_page' => $per_page,
            'paged'          => $page,
            'post_status'    => 'publish',
            'orderby'        => 'date',
            'order'          => 'DESC',
        ];

        if ( $cat_slug !== '' ) {
            $args['tax_query'] = [
                [
                    'taxonomy' => 'product_cat',
                    'field'    => 'slug',
                    'terms'    => $cat_slug,
                ],
            ];
        }

        $query = new WP_Query( $args );

        ob_start();
        if ( $query->have_posts() ) {
            while ( $query->have_posts() ) {
                $query->the_post();
                $product = wc_get_product( get_the_ID() );
                if ( $product ) {
                    include DD_TEMPLATES_DIR . 'partials/product-card.php';
                }
            }
            wp_reset_postdata();
        }
        $html = ob_get_clean();

        $has_more = $page < $query->max_num_pages;

        wp_send_json_success( [
            'html'     => $html,
            'has_more' => $has_more,
            'page'     => $page,
        ] );
    }

    // ─────────────────────────────────────────
    //  SHORTCODES
    // ─────────────────────────────────────────

    public function shortcode( $atts ): string {
        $atts = shortcode_atts( [
            'category'       => '',
            'columns'        => '3',
            'show_filter'    => 'yes',
            'show_search'    => 'yes',
            'items_per_page' => '-1',
        ], $atts, 'dish_dash_menu' );

        $uncategorized = get_term_by( 'slug', 'uncategorized', 'product_cat' );
        $exclude_ids   = $uncategorized ? [ $uncategorized->term_id ] : [];

        $categories = get_terms( [
            'taxonomy'   => 'product_cat',
            'hide_empty' => true,
            'exclude'    => $exclude_ids,
            'orderby'    => 'name',
        ] );

        $query_args = [
            'post_type'      => 'product',
            'posts_per_page' => (int) $atts['items_per_page'],
            'post_status'    => 'publish',
            'orderby'        => 'menu_order',
            'order'          => 'ASC',
            'tax_query'      => [[
                'taxonomy' => 'product_cat',
                'field'    => 'slug',
                'terms'    => [ 'uncategorized' ],
                'operator' => 'NOT IN',
            ]],
        ];

        if ( ! empty( $atts['category'] ) ) {
            $query_args['tax_query'][] = [
                'taxonomy' => 'product_cat',
                'field'    => 'slug',
                'terms'    => sanitize_text_field( $atts['category'] ),
            ];
        }

        $query_args = apply_filters( 'dish_dash_menu_query_args', $query_args );
        $items      = new WP_Query( $query_args );

        // Build a product → categories map for filtering and tracking
        $product_cats = [];
        if ( $items->have_posts() ) {
            foreach ( $items->posts as $post ) {
                $terms = wp_get_post_terms( $post->ID, 'product_cat', [ 'fields' => 'all' ] );
                $product_cats[ $post->ID ] = is_wp_error( $terms ) ? [] : $terms;
            }
        }

        return $this->get_template( 'menu/grid.php', [
            'items'        => $items,
            'categories'   => $categories,
            'atts'         => $atts,
            'product_cats' => $product_cats,
        ] );
    }

    public function shortcode_cart( $atts ): string {
        return $this->get_template( 'cart/cart.php' );
    }

    public function shortcode_checkout( $atts ): string {
        return $this->get_template( 'checkout/checkout.php' );
    }

    /**
     * [dish_dash_reserve] — the /reserve-table/ page.
     *
     * v3.18.64: the old inline form (#ddReserveBtn etc.) had no JS behind it
     * anywhere, so submitting did nothing. Replaced with one button carrying
     * .js-open-reservation, which opens the working booking modal
     * (reservations.js + templates/reservations/modal.php). When online
     * reservations are switched off (asked via the dd_reservations_enabled
     * filter — the reservations module answers it), shows an unavailable
     * message instead.
     */
    public function shortcode_reserve( $atts ): string {
        $dd_name   = get_option( 'dish_dash_restaurant_name', 'Khana Khazana' );
        $dd_res_on = (bool) apply_filters( 'dd_reservations_enabled', true );
        ob_start();
        ?>
        <style>
        .dd-reserve-page {
            max-width: 600px;
            margin: 32px auto;
            padding: 0 16px;
            box-sizing: border-box;
            text-align: center;
        }
        .dd-reserve-page h2 {
            font-size: 2rem;
            color: var(--dd-text, inherit);
            margin: 0 0 8px;
            line-height: 1.2;
        }
        .dd-reserve-page__copy {
            color: var(--dd-muted, inherit);
            font-size: 15px;
            margin: 0 0 24px;
            line-height: 1.6;
        }
        .dd-reserve-page__notice {
            padding: 16px 20px;
            border-radius: 12px;
            border: 1px solid var(--dd-line, rgba(0,0,0,0.1));
            color: var(--dd-text, inherit);
            font-size: 15px;
            font-weight: 600;
        }
        @media (max-width: 480px) {
            .dd-reserve-page { padding: 0 12px; margin: 20px auto; }
            .dd-reserve-page h2 { font-size: 1.6rem; }
        }
        </style>

        <div class="dd-reserve-page">
            <h2>Reserve a Table</h2>
            <?php if ( $dd_res_on ) : ?>
                <p class="dd-reserve-page__copy">Book your table at <?php echo esc_html( $dd_name ); ?> in seconds.</p>
                <a href="#reserve" class="dd-btn dd-btn--brand js-open-reservation">&#128197; Reserve a Table</a>
            <?php else : ?>
                <p class="dd-reserve-page__notice">Online reservations are currently unavailable.</p>
            <?php endif; ?>
        </div>
        <?php
        return ob_get_clean();
    }


    public function shortcode_account( $atts ): string {
        ob_start();
        if ( function_exists( 'woocommerce_account_content' ) ) {
            woocommerce_account_content();
        } else {
            echo '<p>Please log in to view your account.</p>';
        }
        return ob_get_clean();
    }
}
