/**
 * File:    assets/js/tracking.js
 * Purpose: Silent user behaviour tracker — sends events to the server
 *          for product views, category views, searches, cart actions,
 *          and page views. Works on both the homepage and menu page.
 *          Completely non-blocking; all requests use fetch with keepalive.
 *
 * DOM elements required:
 *   - None (purely AJAX-driven, no DOM mutations)
 *
 * Localized data needed (wp_localize_script):
 *   - window.DDTrackConfig  (ajaxUrl, nonce, sessionId)
 *     Localized by DD_Tracking_Module::enqueue_assets()
 *
 * AJAX endpoints called:
 *   - admin-ajax.php?action=dd_track_event
 *     (event_type, product_id, category_id, meta JSON)
 *
 * Custom events fired:   None
 * Custom events listened: None
 *
 * Public API (window.DDTrack):
 *   DDTrack.event(type, productId, categoryId, meta)
 *
 * Public API (window.ddTrack) — v3.18.39, unrelated to window.DDTrack above
 * (separate mechanism, similar name — do not confuse the two):
 *   ddTrack(event, params) — GA4 gtag() wrapper, no-ops when gtag isn't
 *   loaded. Consolidated here from three byte-identical local copies
 *   (cart.js/frontend.js/menu-page.js) — see
 *   investigation-ajax-retry-coverage.md's Release B–F notes. Defined before
 *   the DDTrackConfig guard below (not inside window.DDTrack's own IIFE
 *   logic) so it's always available even in the hypothetical case that
 *   guard trips — the three original local copies had no such dependency
 *   either, and callers in the other files need this unconditionally.
 *
 * Dependents:
 *   - modules/tracking/class-dd-tracking-module.php (enqueues this)
 *   - assets/js/menu-page.js (reads window.DDTrackConfig for category events;
 *     also calls window.ddTrack())
 *   - assets/js/frontend.js  (calls DDTrack.event for homepage interactions;
 *     also calls window.ddTrack())
 *   - assets/js/cart.js (calls window.ddTrack() — declares 'dd-tracking' as
 *     a wp_enqueue_script dependency so this file is guaranteed loaded first)
 *
 * Last modified: v3.18.39
 */
(function () {
    'use strict';

    // GA4 gtag() wrapper — see docblock above. Placed first, before the
    // DDTrackConfig guard below, so it's defined unconditionally.
    // v3.18.63: stamps `branch` (DDTrackConfig.branch, from the plugin's branch
    // setting / hostname) on EVERY event so one GA4 property can split
    // Nyarutarama from Kiyovu.
    window.ddTrack = function ( event, params ) {
        if ( ! window.gtag ) return;
        params = params || {};
        var c = window.DDTrackConfig || {};
        if ( c.branch && ! params.branch ) { params.branch = c.branch; }
        gtag( 'event', event, params );
    };

    // ── GA4 identifiers for server-side purchase (v3.18.63) ─────────────
    // The server-sent Measurement Protocol purchase needs the visitor's
    // client_id + session_id (and gclid for Ads) or GA4 would report it as
    // direct traffic. Read synchronously from GA's own first-party cookies.
    function readCookie( name ) {
        var parts = document.cookie ? document.cookie.split( '; ' ) : [];
        for ( var i = 0; i < parts.length; i++ ) {
            var eq = parts[i].indexOf( '=' );
            if ( eq > 0 && parts[i].slice( 0, eq ) === name ) {
                try { return decodeURIComponent( parts[i].slice( eq + 1 ) ); } catch ( e ) { return parts[i].slice( eq + 1 ); }
            }
        }
        return '';
    }
    // gclid: persist from the landing URL for 90 days (the ad click may be
    // several pages before checkout).
    ( function () {
        try {
            var q = new URLSearchParams( window.location.search ).get( 'gclid' );
            if ( q && /^[0-9A-Za-z._-]{10,255}$/.test( q ) ) {
                document.cookie = 'dd_gclid=' + encodeURIComponent( q ) + '; path=/; max-age=' + ( 90 * 86400 ) + '; SameSite=Lax';
            }
        } catch ( e ) {}
    } )();
    window.ddGaIds = function () {
        var out = { ga_client_id: '', ga_session_id: '', gclid: '' };
        try {
            // _ga = GA1.<n>.<random>.<timestamp>  → client_id = last two parts
            var ga = readCookie( '_ga' ).split( '.' );
            if ( ga.length >= 4 ) { out.ga_client_id = ga.slice( -2 ).join( '.' ); }
            // _ga_<ID> = GS1.1.<session_id>.<n>... (GS2.1.s<session_id>$o... on newer tags)
            var id = ( window.DDTrackConfig && window.DDTrackConfig.ga4Id ) || '';
            if ( id ) {
                var sc = readCookie( '_ga_' + id.replace( /^G-/, '' ) );
                var sm = sc.match( /^GS1\.\d+\.(\d+)/ ) || sc.match( /^GS2\.\d+\.s(\d+)/ );
                if ( sm ) { out.ga_session_id = sm[1]; }
            }
            var g = readCookie( 'dd_gclid' );
            if ( ! g ) { var aw = readCookie( '_gcl_aw' ).split( '.' ); if ( aw.length >= 3 ) { g = aw.slice( 2 ).join( '.' ); } }
            out.gclid = g || '';
        } catch ( e ) {}
        return out;
    };

    // ── phone_click / whatsapp_click (v3.18.63) ─────────────────────────
    // ONE delegated listener so links built dynamically (cart confirmation,
    // reservation panel, notifications) are covered without wiring each one.
    document.addEventListener( 'click', function ( e ) {
        var a = e.target && e.target.closest ? e.target.closest( 'a[href]' ) : null;
        if ( ! a ) return;
        var href = a.getAttribute( 'href' ) || '';
        var kind = '';
        if ( /^tel:/i.test( href ) ) { kind = 'phone_click'; }
        else if ( /^(https?:)?\/\/(wa\.me|api\.whatsapp\.com|web\.whatsapp\.com)\//i.test( href ) || /^whatsapp:/i.test( href ) ) { kind = 'whatsapp_click'; }
        if ( ! kind ) return;
        // No link_url: tel:/wa.me hrefs contain phone numbers (and wa.me a
        // prefilled message) — personal data GA4 must not receive.
        window.ddTrack( kind, { link_text: ( a.textContent || '' ).replace( /\+?\d[\d\s-]{6,}\d/g, '' ).replace( /\s+/g, ' ' ).trim().slice( 0, 60 ) } );
    }, true );

    var cfg = window.DDTrackConfig || {};
    if ( ! cfg.ajaxUrl ) return; // safety guard

    /* ── FIRE EVENT ─────────────────────────────────────────────────────── */
    function fire( eventType, productId, categoryId, meta ) {
        var body = new URLSearchParams({
            action:      'dd_track_event',
            nonce:       cfg.nonce   || '',
            session_id:  cfg.sessionId || '',
            event_type:  eventType   || '',
            product_id:  productId   || '',
            category_id: categoryId  || '',
            meta:        meta ? JSON.stringify( meta ) : '',
        });

        // fire-and-forget — no callback, no error handling
        // tracking should never affect UX
        fetch( cfg.ajaxUrl, {
            method:  'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body:    body.toString(),
            keepalive: true, // survives page navigation
        }).catch(function(){});
    }

    /* ── PRODUCT VIEW (Intersection Observer) ───────────────────────────── */
    // Fires when a product card becomes 50% visible in viewport.
    // Works on both homepage featured row and menu page list.
    function setupProductViews() {
        if ( ! window.IntersectionObserver ) return;

        var observer = new IntersectionObserver( function( entries ) {
            entries.forEach( function( entry ) {
                if ( ! entry.isIntersecting ) return;

                var card        = entry.target;
                var productId   = card.dataset.id   || card.dataset.productId  || '';
                var categoryId  = card.dataset.catId || '';

                if ( productId ) {
                    fire( 'view_product', productId, categoryId || null, null );
                }

                // Stop observing after first view — don't double-count
                observer.unobserve( card );
            });
        }, { threshold: 0.5 });

        // Observe all dish cards on the page
        document.querySelectorAll('.dd-dish-card, .dd-menu-item').forEach( function( card ) {
            observer.observe( card );
        });

        // Re-observe when new cards appear (e.g. after Load More)
        if ( window.MutationObserver ) {
            var mutObs = new MutationObserver( function( mutations ) {
                mutations.forEach( function( mutation ) {
                    mutation.addedNodes.forEach( function( node ) {
                        if ( node.nodeType !== 1 ) return;
                        // Observe the node itself if it's a card
                        if ( node.matches && node.matches('.dd-dish-card, .dd-menu-item') ) {
                            observer.observe( node );
                        }
                        // Observe any cards inside the added node
                        node.querySelectorAll && node.querySelectorAll('.dd-dish-card, .dd-menu-item').forEach( function(c) {
                            observer.observe(c);
                        });
                    });
                });
            });

            mutObs.observe( document.body, { childList: true, subtree: true });
        }
    }

    /* ── CATEGORY CLICK ─────────────────────────────────────────────────── */
    // Fires when user clicks a category pill/tab.
    // Works on homepage category circles and menu page filter pills.
    function setupCategoryTracking() {
        document.addEventListener( 'click', function( e ) {
            // Homepage category cards
            var catCard = e.target.closest('.dd-cat-card');
            if ( catCard ) {
                var slug = catCard.dataset.slug || '';
                // Get term ID from data attribute if available
                var catId = catCard.dataset.termId || null;
                fire( 'view_category', null, catId, { slug: slug, name: catCard.dataset.name || '' });
                return;
            }

            // Menu page category pills
            var pill = e.target.closest('.dd-menu-filter-btn');
            if ( pill ) {
                var catSlug = pill.dataset.slug || '';
                var termId  = pill.dataset.termId || null;
                fire( 'view_category', null, termId, { slug: catSlug });
                return;
            }

            // Selected category tabs
            var tab = e.target.closest('.dd-selcat__tab');
            if ( tab ) {
                fire( 'view_category', null, null, { slug: tab.dataset.slug || '' });
                return;
            }
        });
    }

    /* ── SEARCH ─────────────────────────────────────────────────────────── */
    // Search is tracked ONLY on Enter key or suggestion click — NOT on keystroke.
    // This prevents partial queries ("bi", "ch") from polluting recent searches.
    // Tracking is fired from frontend.js via window.DDTrack.search(query).
    function setupSearchTracking() {
        document.addEventListener( 'keydown', function( e ) {
            if ( e.key !== 'Enter' ) return;
            var el = e.target;
            var isSearchInput = (
                el.id === 'ddSearch'     ||
                el.id === 'ddMobileSearch' ||
                el.id === 'ddMenuSearch' ||
                el.classList.contains('dd-search-input')
            );
            if ( ! isSearchInput ) return;
            var q = el.value.trim();
            if ( q && q.length >= 5 ) {
                fire( 'search', null, null, { query: q } );
            }
        } );
    }

    /* ── ADD TO CART ────────────────────────────────────────────────────── */
    // Fires when user clicks any Add to Cart button.
    // Works everywhere — homepage, menu page, category rows.
    function setupAddToCartTracking() {
        document.addEventListener( 'click', function( e ) {
            var btn = e.target.closest('.dd-add-btn, .dd-menu-add-btn');
            if ( ! btn ) return;

            var productId  = btn.dataset.id || btn.dataset.productId || '';
            var card       = btn.closest('.dd-dish-card, .dd-menu-item');
            var categoryId = card ? ( card.dataset.catId || null ) : null;

            if ( productId ) {
                fire( 'add_to_cart', productId, categoryId, { qty: 1 });
            }
        });
    }

    /* ── PAGE VIEW ──────────────────────────────────────────────────────── */
    // Fires once on page load. Provides url (required) and referrer (optional)
    // so the meta column matches the page_view schema defined in event-schemas.php.
    function setupPageView() {
        fire( 'page_view', null, null, {
            url:      window.location.href,
            referrer: document.referrer || null,
        });
    }

    /* ── INIT ───────────────────────────────────────────────────────────── */
    function init() {
        setupPageView();
        setupProductViews();
        setupCategoryTracking();
        setupSearchTracking();
        setupAddToCartTracking();
    }

    if ( document.readyState === 'loading' ) {
        document.addEventListener( 'DOMContentLoaded', init );
    } else {
        init();
    }

    // Expose for manual tracking from other scripts
    window.DDTrack = {
        event:              fire,
        viewProduct:        function(id, catId)     { fire('view_product',  id,   catId, null); },
        viewCategory:       function(catId, slug)   { fire('view_category', null, catId, { slug: slug }); },
        addToCart:          function(id, catId)     { fire('add_to_cart',   id,   catId, { qty: 1 }); },
        search:             function(query)         { fire('search', null, null, { query: query }); },
        order:              function(orderId, total){ fire('order',  null, null, { order_id: orderId, total: total }); },
        pageView:           function()              { fire('page_view', null, null, { url: window.location.href, referrer: document.referrer || null }); },
        // Phase 3B checkout events
        checkoutStart:      function(itemCount, subtotal) {
            fire('checkout_start', null, null, { item_count: itemCount, subtotal: subtotal });
        },
        // Phase 3A cart events
        cartOpen:           function(itemCount)     { fire('cart_open', null, null, { item_count: itemCount, trigger: 'button' }); },
        removeFromCart:     function(productId, qty){ fire('remove_from_cart', productId, null, { qty: qty }); },
        cartQuantityChange: function(productId, oldQty, newQty) {
            fire('cart_quantity_change', productId, null, {
                old_qty:   oldQty,
                new_qty:   newQty,
                direction: newQty > oldQty ? 'up' : 'down',
            });
        },
        cartAbandon:        function(itemCount, total, timeOpen) {
            fire('cart_abandon', null, null, {
                item_count:        itemCount,
                total:             total,
                time_open_seconds: timeOpen,
            });
        },
    };

})();
