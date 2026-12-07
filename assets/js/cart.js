/**
 * File:    assets/js/cart.js
 * Purpose: Cart drawer open/close, server cart fetch on open, badge updates,
 *          and delivery nudge bar. v3.2.13 — UI layer only (read-only cart).
 *          Quantity controls and item removal come in v3.2.14.
 *
 * Config object (wp_localize_script → ddCartData):
 *   threshold    — free delivery threshold in RWF (default 10000)
 *   delivery_fee — flat delivery fee below threshold (default 1500)
 *   ajax_url     — admin-ajax.php URL
 *   nonce        — dish_dash_frontend nonce
 *   checkout_url — URL to checkout page
 *   currency     — currency symbol/code (default 'RWF')
 *
 * DOM IDs targeted:
 *   #ddCartOverlay, #ddCartDrawer, #ddCartClose
 *   #ddCartItems, #ddCartNudge, #ddNudgeFill, #ddNudgeRemaining
 *   #ddCartSubtotal, #ddCartCheckout
 *   #ddCartBtn, #ddCartBtnCount     — floating button (desktop)
 *   #ddBottomCartBtn, #ddBottomBadge — bottom nav (mobile)
 *   #ddCartTopBtn, #ddCartCount      — header cart button
 *
 * Tracking events fired:
 *   cart_open — on every panel open
 *   GA4 (window.gtag, v3.13.0): begin_checkout, add_payment_info, purchase —
 *   guarded by window.ddTrack() (tracking.js, v3.18.39), no-ops when gtag isn't
 *   loaded (dd_ga4_measurement_id empty)
 *
 * Public API:
 *   window.DDCart.open()    — open the drawer
 *   window.DDCart.close()   — close the drawer
 *   window.DDCart.refresh() — re-fetch cart and re-render
 *
 * Dependents:
 *   modules/template/class-dd-template-module.php (enqueues this)
 *
 * v3.18.32: dd_cart_update/dd_cart_remove/dd_cart_get retry once on a
 * stale-nonce failure via ajaxWithRetry() (wraps ajax(), fetches a fresh
 * nonce through the existing dd_get_fresh_nonce endpoint). Deliberately
 * NOT applied to dd_place_order/dd_momo_claim_paid, which still call
 * ajax() directly — see investigation-ajax-retry-coverage.md.
 *
 * v3.18.33: dd_momo_claim_paid now also goes through ajaxWithRetry()
 * (extended with an optional onError param so its existing visible-error
 * status hint still fires on a final failure) — confirmed idempotent
 * (claimed_pending → claimed only) and nonce-checked before any write.
 * dd_place_order still deliberately excluded: place_order() has no
 * idempotency key, and its $is_online branch can return success:false
 * AFTER a real order row was already inserted (create_wc_order() failing
 * post-insert) — a blind retry there risks a duplicate order. See
 * investigation-ajax-retry-coverage.md / RELEASE.md v3.18.33.
 *
 * v3.18.35: dd_place_order now sends a client-generated idempotency_key
 * (crypto.randomUUID(), var checkoutIdempotencyKey) — one per checkout
 * attempt, minted on #ddCartCheckout click, cleared in closeCart() and on
 * a successful dd_place_order response, NOT cleared on cart qty/remove
 * changes. Lets place_order() (server-side) return the already-created
 * order on a duplicate/retried request instead of inserting a second one.
 * Still no client-side retry on dd_place_order itself — this only removes
 * the blocker noted in v3.18.33 for a future release. See
 * investigation-order-idempotency.md.
 *
 * Last modified: v3.2.13
 */
(function () {
    'use strict';

    /* ── CONFIG ─────────────────────────────────────────────── */
    var cfg         = window.ddCartData || {};
    var THRESHOLD   = parseInt( cfg.threshold,    10 ) || 10000;
    var AJAX_URL    = cfg.ajax_url    || '/wp-admin/admin-ajax.php';
    var NONCE       = cfg.nonce       || '';
    var CURRENCY    = cfg.currency    || 'RWF';

    // GA4 funnel tracking — window.ddTrack() lives in tracking.js (v3.18.39,
    // consolidated from three byte-identical local copies of this file). This
    // file declares 'dd-tracking' as a wp_enqueue_script dependency
    // (class-dd-template-module.php) so tracking.js is guaranteed to load
    // first.

    // Purchase-fired guard — belt-and-braces dedup across all four purchase
    // call sites (irembopay callback, pesapal polling, sync order-placement
    // confirmation, momo polling). Keyed by order number rather than a single
    // boolean since a new order can be placed in the same page session
    // without a reload.
    var trackedPurchaseOrders = new Set();

    // v3.18.63 — GA4 ecommerce helpers.
    // gaItems(): cart summary → GA4 items[] (item_id required alongside item_name;
    // price includes add-ons so SUM(price*qty) matches the cart subtotal).
    function gaItems( summary ) {
        return ( ( summary && summary.items ) || [] ).map( function ( i ) {
            var addons = ( i.addons || [] ).reduce( function ( s, a ) { return s + ( parseFloat( a.price ) || 0 ); }, 0 );
            return {
                item_id:   String( i.id ),
                item_name: String( i.name || '' ),
                price:     ( parseFloat( i.price ) || 0 ) + addons,
                quantity:  parseInt( i.qty, 10 ) || 1
            };
        } );
    }
    // Server-side purchase (Measurement Protocol) owns PesaPal / MoMo / IremboPay
    // — they are marked paid on the server, so the browser must NOT also send
    // (a closed tab would lose it; an open one would double it). Only when the
    // server route isn't configured (no API secret) do we keep the old browser
    // purchase for those methods, so enabling this never leaves a gap.
    function browserOwnsOnlinePurchase() {
        return ! ( window.ddCartData && window.ddCartData.ga4ServerPurchase );
    }

    /* ── INIT ───────────────────────────────────────────────── */
    document.addEventListener( 'DOMContentLoaded', function () {
        // Inject MoMo waiting panel as 4th drawer panel
        var drawer = document.getElementById( 'ddCartDrawer' );
        if ( drawer ) {
            var mp    = document.createElement( 'div' );
            mp.id        = 'ddPanelMomo';
            mp.className = 'dd-cart-panel dd-cart-panel--hidden';
            mp.setAttribute( 'data-panel', 'momo' );
            mp.innerHTML =
                '<div class="dd-checkout-panel__header">' +
                    '<button class="dd-checkout-panel__back" id="ddMomoBack" type="button">&#8592; Back</button>' +
                    '<span class="dd-checkout-panel__title">MTN Mobile Money</span>' +
                '</div>' +
                '<div class="dd-momo-waiting">' +
                    '<div class="dd-momo-spinner"></div>' +
                    '<p class="dd-momo-title">Check your phone</p>' +
                    '<p class="dd-momo-subtitle">A USSD prompt has been sent to your MTN number.<br>Approve the payment to complete your order.</p>' +
                    '<div class="dd-momo-order-info">' +
                        '<span id="ddMomoOrderNum"></span>' +
                        '<span id="ddMomoTotal"></span>' +
                    '</div>' +
                    '<p class="dd-momo-status" id="ddMomoStatus">Waiting for approval…</p>' +
                    '<button class="dd-momo-cancel" id="ddMomoCancel" type="button">Cancel</button>' +
                '</div>';
            drawer.appendChild( mp );
            panelMomo = mp;

            // Inject IremboPay waiting panel as 5th drawer panel
            var ip        = document.createElement( 'div' );
            ip.id         = 'ddPanelIremboPay';
            ip.className  = 'dd-cart-panel dd-cart-panel--hidden';
            ip.setAttribute( 'data-panel', 'irembopay' );
            ip.innerHTML =
                '<div class="dd-checkout-panel__header">' +
                    '<button class="dd-checkout-panel__back" id="ddIremboBack" type="button">&#8592; Back</button>' +
                    '<span class="dd-checkout-panel__title">IremboPay</span>' +
                '</div>' +
                '<div class="dd-momo-waiting">' +
                    '<div class="dd-momo-spinner"></div>' +
                    '<p class="dd-momo-title">Complete your payment</p>' +
                    '<p class="dd-momo-subtitle">The IremboPay payment window will open shortly.<br>Complete your payment to confirm your order.</p>' +
                    '<div class="dd-momo-order-info">' +
                        '<span id="ddIremboOrderNum"></span>' +
                        '<span id="ddIremboTotal"></span>' +
                    '</div>' +
                    '<p class="dd-momo-status" id="ddIremboStatus">Opening payment window…</p>' +
                    '<button class="dd-momo-cancel" id="ddIremboCancel" type="button">Cancel</button>' +
                '</div>';
            drawer.appendChild( ip );
            panelIremboPay = ip;

            // Inject PesaPal waiting panel as 6th drawer panel
            var pp         = document.createElement( 'div' );
            pp.id          = 'ddPanelPesaPal';
            pp.className   = 'dd-cart-panel dd-cart-panel--hidden';
            pp.setAttribute( 'data-panel', 'pesapal' );
            pp.innerHTML =
                '<div class="dd-checkout-panel__header">' +
                    '<span class="dd-checkout-panel__title">PesaPal</span>' +
                '</div>' +
                '<div class="dd-pesapal-waiting" style="padding:16px;">' +
                    '<p class="dd-momo-subtitle" style="margin-bottom:12px;">Complete your payment in the secure window below.<br>Do not close this panel until payment is confirmed.</p>' +
                    '<div id="ddPesaPalIframeWrap" style="width:100%;height:420px;border:1px solid #eee;border-radius:8px;overflow:hidden;margin:12px 0;">' +
                        '<iframe id="ddPesaPalIframe" src="" width="100%" height="420" frameborder="0" style="border:none;"></iframe>' +
                    '</div>' +
                    '<p class="dd-momo-status" id="ddPesaPalStatus">Waiting for payment confirmation…</p>' +
                    '<button class="dd-momo-cancel" id="ddPesaPalCancel" type="button">Cancel</button>' +
                '</div>';
            drawer.appendChild( pp );
            panelPesaPal = pp;

            // Inject Scan-&-pay MoMo QR panel (momo_manual). Order is already placed
            // (claimed_pending, R4); this screen only shows how to pay. Populated by
            // renderMomoManualPanel() at confirmation time.
            var mq        = document.createElement( 'div' );
            mq.id         = 'ddPanelMomoManual';
            mq.className  = 'dd-cart-panel dd-cart-panel--hidden';
            mq.setAttribute( 'data-panel', 'momo-manual' );
            mq.innerHTML =
                '<div class="dd-checkout-panel__header dd-momoqr__header">' +
                    '<span class="dd-checkout-panel__title">Scan and pay with MoMo</span>' +
                    '<button type="button" class="dd-momoqr__close" id="ddMomoQrClose" aria-label="Close">&times;</button>' +
                '</div>' +
                '<div class="dd-momoqr">' +
                    '<p class="dd-momoqr__ordernum" id="ddMomoQrOrderNum"></p>' +
                    '<p class="dd-momoqr__instruction" id="ddMomoQrInstruction"></p>' +
                    '<div class="dd-momoqr__code" id="ddMomoQrCode"></div>' +
                    '<a class="dd-momoqr__dial" id="ddMomoQrDial" href="#" hidden>Dial to pay now</a>' +
                    '<div class="dd-momoqr__details">' +
                        '<button type="button" class="dd-momoqr__row" id="ddMomoQrMerchantRow" data-copy="" hidden>' +
                            '<span class="dd-momoqr__label">Merchant code</span>' +
                            '<span class="dd-momoqr__value" id="ddMomoQrMerchant"></span>' +
                        '</button>' +
                        '<button type="button" class="dd-momoqr__row" id="ddMomoQrAmountRow" data-copy="">' +
                            '<span class="dd-momoqr__label">Amount (RWF)</span>' +
                            '<span class="dd-momoqr__value" id="ddMomoQrAmount"></span>' +
                        '</button>' +
                        '<button type="button" class="dd-momoqr__row" id="ddMomoQrRefRow" data-copy="">' +
                            '<span class="dd-momoqr__label">Order reference</span>' +
                            '<span class="dd-momoqr__value" id="ddMomoQrRef"></span>' +
                        '</button>' +
                    '</div>' +
                    '<p class="dd-momoqr__note" id="ddMomoQrCopyHint">Tap any detail above to copy.</p>' +
                    '<label for="ddMomoQrProof" style="display:block;font-size:12px;color:#6b7280;margin:12px 0 6px;">Attach payment screenshot (optional)</label>' +
                    '<input type="file" id="ddMomoQrProof" accept="image/*" style="display:block;width:100%;font-size:13px;margin-bottom:12px;">' +
                    '<button class="dd-momoqr__claim" id="ddMomoQrClaim" type="button">I have paid — notify restaurant</button>' +
                    '<p class="dd-momoqr__recorded" id="ddMomoQrRecorded" hidden>Payment recorded — you can close this.</p>' +
                '</div>';
            drawer.appendChild( mq );
            panelMomoManual = mq;

            // Tap-to-copy on each detail row (iOS fallback + reconciliation).
            var mqDetails = mq.querySelector( '.dd-momoqr__details' );
            if ( mqDetails ) {
                mqDetails.addEventListener( 'click', function ( e ) {
                    var row = e.target.closest ? e.target.closest( '.dd-momoqr__row' ) : null;
                    if ( ! row ) return;
                    copyText( row.getAttribute( 'data-copy' ) || '', row );
                } );
            }

            // X → explicit dismissal (the only thing that closes this sticky panel,
            // besides recording the claim). closeCart() resets to the cart panel.
            var mqClose = document.getElementById( 'ddMomoQrClose' );
            if ( mqClose ) {
                mqClose.addEventListener( 'click', function () {
                    closeCart();
                } );
            }

            // "I have paid — notify restaurant": claim always, WhatsApp if handoff on.
            var mqClaim = document.getElementById( 'ddMomoQrClaim' );
            if ( mqClaim ) {
                mqClaim.addEventListener( 'click', function () {
                    if ( mqClaim.disabled ) return;   // guard against double-tap
                    mqClaim.disabled    = true;
                    mqClaim.textContent = 'Recording…';

                    // WhatsApp handoff (opt-in) — open in-gesture so it isn't popup-blocked.
                    // Reuses THIS order's restaurant ticket (R3 whatsapp_url). App-switch is
                    // fine: the panel is sticky and is still here when the customer returns.
                    var handoffOn = !!( window.ddCartData && window.ddCartData.whatsappHandoff );
                    if ( handoffOn && momoManualWhatsappUrl ) {
                        var a = document.createElement( 'a' );
                        a.href   = momoManualWhatsappUrl;
                        a.target = '_blank';
                        a.rel    = 'noopener noreferrer';
                        document.body.appendChild( a );
                        a.click();
                        document.body.removeChild( a );
                    }

                    // Optional proof screenshot, if the customer attached one (v3.18.4,
                    // mirrors reservations.js's claimDeposit()). ajax()'s FormData
                    // .append() accepts a File value directly — no separate fetch needed.
                    var proofInput = document.getElementById( 'ddMomoQrProof' );
                    var proofFile  = ( proofInput && proofInput.files && proofInput.files[ 0 ] ) ? proofInput.files[ 0 ] : null;
                    var claimData  = { order_id: momoManualOrderId };
                    if ( proofFile ) claimData.momo_proof = proofFile;

                    // Claim (always) — flip claimed_pending → claimed. Server is idempotent,
                    // and nonce-checked before any write, so one stale-nonce retry
                    // (v3.18.33, see investigation-ajax-retry-coverage.md) is safe here.
                    ajaxWithRetry( 'dd_momo_claim_paid', claimData, function () {
                        markMomoClaimed();
                    }, function ( message ) {
                        // Allow a retry (claim is idempotent; WhatsApp already opened).
                        mqClaim.disabled    = false;
                        mqClaim.textContent = 'I have paid — notify restaurant';
                        var hint = document.getElementById( 'ddMomoQrCopyHint' );
                        if ( hint ) hint.textContent = message || 'Could not record. Please try again.';
                    } );
                } );
            }
        }

        fetchCart( false ); // silent fetch on load to update badges only
        bindEvents();

        // iOS fix: bind touchend directly on close button
        // (click delegation unreliable on position:fixed inside iOS Safari)
        var closeBtn = document.getElementById( 'ddCartClose' );
        if ( closeBtn ) {
            closeBtn.addEventListener( 'touchend', function ( e ) {
                e.preventDefault();
                e.stopPropagation();
                closeCart();
            }, { passive: false } );
        }

        // iOS fix: bind touchend on overlay
        var overlay = document.getElementById( 'ddCartOverlay' );
        if ( overlay ) {
            overlay.addEventListener( 'touchend', function ( e ) {
                if ( momoManualLocked ) return; // sticky QR panel: outside tap must not close
                e.preventDefault();
                closeCart();
            }, { passive: false } );
        }
    } );

    /* ── EVENT BINDING ──────────────────────────────────────── */
    function bindEvents() {

        var cartOpenTime = null;

        document.addEventListener( 'click', function ( e ) {

            // Open triggers — event delegation works for late-rendered elements
            if ( e.target.closest( '#ddCartBtn, #ddBottomCartBtn, #ddCartTopBtn' ) ) {
                cartOpenTime = Date.now();
                openCart();
                return;
            }

            // Close triggers.
            // Overlay (outside-click) is suppressed while the sticky QR panel is up,
            // so a customer leaving to pay in MoMo and tapping back doesn't lose it.
            if ( e.target.closest( '.dd-cart-drawer-overlay' ) ) {
                if ( momoManualLocked ) return;
                closeCart();
                return;
            }
            // The drawer's own close control stays an explicit dismissal (always works).
            if ( e.target.closest( '#ddCartClose' ) ) {
                closeCart();
                return;
            }

            // Disabled checkout: button[disabled] handles this natively
        } );

        // Keyboard close (suppressed while the sticky QR panel is up)
        document.addEventListener( 'keydown', function ( e ) {
            if ( e.key === 'Escape' && ! momoManualLocked ) closeCart();
        } );

        // Qty increase
        document.addEventListener( 'click', function ( e ) {
            var btn = e.target.closest( '.dd-cart-plus' );
            if ( ! btn ) return;
            var key = btn.dataset.key;
            var qtyEl = btn.closest( '.dd-cart-stepper' ).querySelector( '.dd-cart-stepper__qty' );
            var newQty = parseInt( qtyEl.textContent, 10 ) + 1;
            qtyEl.textContent = newQty;
            ajaxWithRetry( 'dd_cart_update', { key: key, qty: newQty }, function ( data ) {
                updateBadges( data.count );
                updateNudge( data.total );
                updateFooter( data );
                if ( data.items ) {
                    data.items.forEach( function ( item ) {
                        var itemEl = document.querySelector( '.dd-cart-drawer__item[data-key="' + item.key + '"]' );
                        if ( itemEl ) {
                            var priceEl = itemEl.querySelector( '.dd-cart-drawer__item-price' );
                            if ( priceEl ) priceEl.textContent = formatPrice( item.price * item.qty );
                        }
                    } );
                }
                if ( window.DDTrack ) window.DDTrack.cartQuantityChange( key, newQty - 1, newQty );
            } );
        } );

        // Qty decrease
        document.addEventListener( 'click', function ( e ) {
            var btn = e.target.closest( '.dd-cart-minus' );
            if ( ! btn ) return;
            var key = btn.dataset.key;
            var qtyEl = btn.closest( '.dd-cart-stepper' ).querySelector( '.dd-cart-stepper__qty' );
            var newQty = Math.max( 1, parseInt( qtyEl.textContent, 10 ) - 1 );
            qtyEl.textContent = newQty;
            ajaxWithRetry( 'dd_cart_update', { key: key, qty: newQty }, function ( data ) {
                updateBadges( data.count );
                updateNudge( data.total );
                updateFooter( data );
                if ( data.items ) {
                    data.items.forEach( function ( item ) {
                        var itemEl = document.querySelector( '.dd-cart-drawer__item[data-key="' + item.key + '"]' );
                        if ( itemEl ) {
                            var priceEl = itemEl.querySelector( '.dd-cart-drawer__item-price' );
                            if ( priceEl ) priceEl.textContent = formatPrice( item.price * item.qty );
                        }
                    } );
                }
                if ( window.DDTrack ) window.DDTrack.cartQuantityChange( key, newQty + 1, newQty );
            } );
        } );

        // Remove item
        document.addEventListener( 'click', function ( e ) {
            var btn = e.target.closest( '.dd-cart-remove' );
            if ( ! btn ) return;
            var key = btn.dataset.key;
            var item = btn.closest( '.dd-cart-drawer__item' );
            if ( item ) item.style.opacity = '0.4';
            ajaxWithRetry( 'dd_cart_remove', { key: key }, function ( data ) {
                updateBadges( data.count );
                updateNudge( data.total );
                updateFooter( data );
                fetchCart( true );
                // Track removal — find product id from item element before it fades
                var productId = item ? ( item.dataset.id || null ) : null;
                if ( window.DDTrack ) window.DDTrack.removeFromCart( productId, 1 );
            } );
        } );

        // MoMo cancel / back — stop polling and return to checkout panel
        document.addEventListener( 'click', function ( e ) {
            if ( e.target && ( e.target.id === 'ddMomoCancel' || e.target.id === 'ddMomoBack' ) ) {
                if ( momoPollingTimer ) clearInterval( momoPollingTimer );
                var statusEl = document.getElementById( 'ddMomoStatus' );
                if ( statusEl ) {
                    statusEl.textContent = 'Waiting for approval…';
                    statusEl.style.color = '';
                }
                showPanel( panelCheckout );
            }
            if ( e.target && ( e.target.id === 'ddIremboCancel' || e.target.id === 'ddIremboBack' ) ) {
                var iremboStatusEl = document.getElementById( 'ddIremboStatus' );
                if ( iremboStatusEl ) {
                    iremboStatusEl.textContent = 'Opening payment window…';
                    iremboStatusEl.style.color = '';
                }
                showPanel( panelCheckout );
            }
        } );

        // Show/hide MoMo phone field when payment method changes
        document.addEventListener( 'change', function ( e ) {
            if ( e.target && e.target.name === 'payment_method' ) {
                var wrap = document.getElementById( 'ddMomoPhoneWrap' );
                if ( wrap ) wrap.style.display = e.target.value === 'mtn_momo' ? 'block' : 'none';
            }
        } );

        // Fire cart_abandon on page leave if cart is open and has items
        window.addEventListener( 'beforeunload', function () {
            var drawer = document.getElementById( 'ddCartDrawer' );
            if ( ! drawer || ! drawer.classList.contains( 'dd-cart-drawer--open' ) ) return;
            var badge = document.getElementById( 'ddBottomBadge' );
            var count = badge ? ( parseInt( badge.textContent, 10 ) || 0 ) : 0;
            if ( count === 0 ) return;
            var subtotalEl = document.getElementById( 'ddCartSubtotal' );
            var total = subtotalEl ? subtotalEl.textContent : '0';
            var timeOpen = cartOpenTime ? Math.round( ( Date.now() - cartOpenTime ) / 1000 ) : 0;
            if ( window.DDTrack ) window.DDTrack.cartAbandon( count, total, timeOpen );
        } );
    }

    /* ── OPEN ───────────────────────────────────────────────── */
    function openCart() {
        var overlay = document.getElementById( 'ddCartOverlay' );
        var drawer  = document.getElementById( 'ddCartDrawer' );
        if ( ! drawer ) return;

        drawer.classList.add( 'dd-cart-drawer--open' );
        if ( overlay ) overlay.classList.add( 'dd-cart-drawer-overlay--visible' );
        document.body.classList.add( 'dd-cart-open' );

        // Re-fetch on every open so panel always reflects server cart
        fetchCart( true );

        // Track with item count from badges
        var badge = document.getElementById( 'ddBottomBadge' );
        var count = badge ? ( parseInt( badge.textContent, 10 ) || 0 ) : 0;
        if ( window.DDTrack ) window.DDTrack.cartOpen( count );
    }

    /* ── CLOSE ──────────────────────────────────────────────── */
    function closeCart() {
        var overlay = document.getElementById( 'ddCartOverlay' );
        var drawer  = document.getElementById( 'ddCartDrawer' );
        if ( drawer ) {
            drawer.classList.remove( 'dd-cart-drawer--open' );
            drawer.classList.remove( 'open' );
        }
        if ( overlay ) {
            overlay.classList.remove( 'dd-cart-drawer-overlay--visible' );
            overlay.classList.remove( 'open' );
        }
        document.body.classList.remove( 'dd-cart-open' );
        // Always reset to cart panel — next open starts fresh
        showPanel( panelCart );
        // A closed-and-reopened drawer is a new checkout attempt — next checkout
        // click mints a fresh idempotency key (v3.18.35).
        checkoutIdempotencyKey = null;
    }

    /* ── FETCH CART FROM SERVER ─────────────────────────────── */
    function fetchCart( renderPanel ) {
        ajaxWithRetry( 'dd_cart_get', {}, function ( data ) {
            updateBadges( data.count );
            // Store for checkout panel to read
            window.ddCartSummary = data;
            if ( renderPanel ) {
                renderItems( data.items );
                updateNudge( data.total );
                updateFooter( data );
            }
        } );
    }

    /* ── RENDER ITEMS ───────────────────────────────────────── */
    function renderItems( items ) {
        var container = document.getElementById( 'ddCartItems' );
        if ( ! container ) return;

        if ( ! items || items.length === 0 ) {
            container.innerHTML =
                '<p class="dd-cart-drawer__empty">' +
                    'Your cart is empty &mdash; add something delicious &#x1F37D;' +
                '</p>';
            return;
        }

        container.innerHTML = items.map( function ( item ) {
            var addonTotal = ( item.addons || [] ).reduce( function ( s, a ) { return s + a.price; }, 0 );
            var lineTotal  = formatPrice( ( item.price + addonTotal ) * item.qty );
            var key        = escHtml( item.key || item.id );

            return '<div class="dd-cart-drawer__item" data-key="' + key + '">' +
                ( item.image
                    ? '<img class="dd-cart-drawer__item-img" src="' + escHtml( item.image ) + '" alt="' + escHtml( item.name ) + '" loading="lazy">'
                    : '<div class="dd-cart-drawer__item-img dd-cart-drawer__item-img--placeholder">&#127869;</div>' ) +
                '<div class="dd-cart-drawer__item-info">' +
                    '<span class="dd-cart-drawer__item-name">' + escHtml( item.name ) + '</span>' +
                    ( item.spice
                        ? '<span class="dd-cart-drawer__item-meta">Spice: ' + escHtml( item.spice ) + '</span>'
                        : '' ) +
                    '<div class="dd-cart-stepper">' +
                        '<button class="dd-cart-stepper__btn dd-cart-minus" data-key="' + key + '" aria-label="Decrease">&#8722;</button>' +
                        '<span class="dd-cart-stepper__qty">' + parseInt( item.qty, 10 ) + '</span>' +
                        '<button class="dd-cart-stepper__btn dd-cart-plus" data-key="' + key + '" aria-label="Increase">&#43;</button>' +
                    '</div>' +
                '</div>' +
                '<div class="dd-cart-drawer__item-right">' +
                    '<span class="dd-cart-drawer__item-price">' + lineTotal + '</span>' +
                    '<button class="dd-cart-remove" data-key="' + key + '" aria-label="Remove item">&#10005;</button>' +
                '</div>' +
            '</div>';
        } ).join( '' );
    }

    /* ── NUDGE BAR ──────────────────────────────────────────── */
    function updateNudge( total ) {
        var nudge     = document.getElementById( 'ddCartNudge' );
        var fill      = document.getElementById( 'ddNudgeFill' );
        var remaining = document.getElementById( 'ddNudgeRemaining' );
        if ( ! nudge ) return;

        total = parseFloat( total ) || 0;

        if ( total <= 0 ) {
            nudge.style.display = 'none';
            return;
        }

        nudge.style.display = '';

        if ( total >= THRESHOLD ) {
            nudge.innerHTML =
                '<p class="dd-nudge__label dd-nudge__label--success">' +
                    '&#x2705; You unlocked FREE delivery!' +
                '</p>';
            return;
        }

        // Partially filled
        var pct = Math.min( Math.round( ( total / THRESHOLD ) * 100 ), 99 );
        if ( fill )      fill.style.width         = pct + '%';
        if ( fill )      fill.parentNode.setAttribute( 'aria-valuenow', pct );
        if ( remaining ) remaining.textContent     = formatNumber( THRESHOLD - total );
    }

    /* ── FOOTER ─────────────────────────────────────────────── */
    function updateFooter( data ) {
        var subtotalEl = document.getElementById( 'ddCartSubtotal' );
        var checkoutEl = document.getElementById( 'ddCartCheckout' );
        var hasItems   = data.items && data.items.length > 0;

        if ( subtotalEl ) {
            subtotalEl.textContent = formatPrice( data.subtotal || 0 );
        }

        if ( checkoutEl ) {
            checkoutEl.classList.toggle( 'dd-cart-drawer__checkout--disabled', ! hasItems );
            checkoutEl.setAttribute( 'aria-disabled', hasItems ? 'false' : 'true' );
            checkoutEl.disabled = ! hasItems;
            if ( hasItems ) {
                checkoutEl.removeAttribute( 'tabindex' );
            } else {
                checkoutEl.setAttribute( 'tabindex', '-1' );
            }
        }
    }

    /* ── BADGES ─────────────────────────────────────────────── */
    function updateBadges( count ) {
        count = parseInt( count, 10 ) || 0;

        // All badge element IDs to keep in sync
        var badgeIds = [
            'ddCartBtnCount',  // floating button
            'ddBottomBadge',   // mobile bottom nav
            'ddCartCount',     // header cart button
        ];

        badgeIds.forEach( function ( id ) {
            var el = document.getElementById( id );
            if ( ! el ) return;
            el.textContent    = count;
            el.style.display  = count > 0 ? '' : 'none';
        } );

        // Also update any .dd-cart-badge elements (generic class used in header)
        document.querySelectorAll( '.dd-cart-badge' ).forEach( function ( el ) {
            // Skip elements that already have a specific ID handled above
            if ( el.id && badgeIds.indexOf( el.id ) !== -1 ) return;
            el.textContent   = count;
            el.style.display = count > 0 ? '' : 'none';
        } );
    }

    /* ── TRACKING ───────────────────────────────────────────── */
    function trackEvent( type, meta ) {
        if ( window.DDTrack && typeof window.DDTrack.event === 'function' ) {
            window.DDTrack.event( type, null, null, meta || {} );
            return;
        }
        // Fallback direct AJAX
        var body = new FormData();
        body.append( 'action',     'dd_track_event' );
        body.append( 'nonce',      NONCE );
        body.append( 'event_type', type );
        body.append( 'meta',       JSON.stringify( meta || {} ) );
        fetch( AJAX_URL, { method: 'POST', body: body } ).catch( function () {} );
    }

    /* ── AJAX HELPER ────────────────────────────────────────── */
    function ajax( action, data, onSuccess, onError ) {
        var body = new FormData();
        body.append( 'action', action );
        body.append( 'nonce',  NONCE );
        Object.keys( data ).forEach( function ( k ) { body.append( k, data[ k ] ); } );

        fetch( AJAX_URL, { method: 'POST', body: body } )
            .then( function ( r )   { return r.json(); } )
            .then( function ( res ) {
                if ( res.success ) {
                    onSuccess( res.data );
                } else if ( typeof onError === 'function' ) {
                    onError( ( res.data && res.data.message ) ? res.data.message : 'Something went wrong.' );
                }
            } )
            .catch( function () {
                if ( typeof onError === 'function' ) {
                    onError( 'Network error. Please try again.' );
                }
            } );
    }

    // isRetry caps this at one retry per call — each ajaxWithRetry() call
    // starts its own fresh chain, so this can never compound into a retry
    // storm. Deliberately a separate wrapper, not folded into ajax() above:
    // ajax() is also used by dd_place_order, which is explicitly excluded
    // (v3.18.33, see investigation-ajax-retry-coverage.md — place_order()
    // has no idempotency key and one branch can return success:false AFTER
    // a real order row was already inserted, so a blind retry risks a
    // duplicate order) — only call sites confirmed safe opt into this.
    //
    // onError is optional and fires only on the FINAL failure (after the
    // one retry attempt, or if fetching a fresh nonce itself fails) — it
    // preserves whatever visible-error UX a call site already had (e.g.
    // dd_momo_claim_paid's status hint) instead of going silent. Omitting
    // it keeps the original dd_cart_update/remove/get behavior: totally
    // silent on a final failure, unchanged from v3.18.32.
    function ajaxWithRetry( action, data, onSuccess, onError, isRetry ) {
        ajax( action, data, onSuccess, function ( message ) {
            if ( isRetry ) {
                if ( typeof onError === 'function' ) onError( message );
                return;
            }

            // success:false — most commonly an expired nonce (see
            // investigation-ajax-retry-coverage.md). Fetch a fresh one and
            // retry exactly once before giving up.
            fetchFreshNonce( function ( freshNonce ) {
                if ( ! freshNonce ) {
                    if ( typeof onError === 'function' ) onError( message );
                    return;
                }
                NONCE = freshNonce;
                ajaxWithRetry( action, data, onSuccess, onError, true );
            } );
        } );
    }

    /* ── FRESH NONCE ────────────────────────────────────────── */
    // Fetch a replacement dish_dash_frontend nonce (dd_get_fresh_nonce,
    // added v3.18.26 — intentionally unauthenticated). Used to recover from
    // a single expired-nonce failure on a call that can't just fail
    // silently (currently: PesaPal status polling) without a full page
    // reload — see investigation-nonce-cache-audit.md.
    function fetchFreshNonce( onDone ) {
        var fd = new FormData();
        fd.append( 'action', 'dd_get_fresh_nonce' );
        fetch( AJAX_URL, { method: 'POST', body: fd } )
            .then( function ( r ) { return r.json(); } )
            .then( function ( res ) {
                onDone( res && res.success && res.data && res.data.nonce ? res.data.nonce : null );
            } )
            .catch( function () { onDone( null ); } );
    }

    /* ── FORMAT HELPERS ─────────────────────────────────────── */
    function formatPrice( value ) {
        return Math.round( value ).toLocaleString( 'en-US' ) + ' RWF';
    }

    function formatMoney( amount ) {
        return parseFloat( amount || 0 ).toLocaleString( 'en-US' ) + ' RWF';
    }

    function formatNumber( value ) {
        return parseFloat( value ).toLocaleString( 'en-RW', { maximumFractionDigits: 0 } );
    }

    function escHtml( str ) {
        var div = document.createElement( 'div' );
        div.textContent = String( str || '' );
        return div.innerHTML;
    }

    /* ── PANEL NAVIGATION ───────────────────────────────────── */
    var panelCart         = document.getElementById( 'ddPanelCart' );
    var panelCheckout     = document.getElementById( 'ddPanelCheckout' );
    var panelConfirmation = document.getElementById( 'ddPanelConfirmation' );
    var panelMomo         = null; // injected into DOM at DOMContentLoaded
    var panelIremboPay    = null; // injected into DOM at DOMContentLoaded
    var panelPesaPal      = null; // injected into DOM at DOMContentLoaded
    var panelMomoManual   = null; // injected into DOM at DOMContentLoaded (Scan-&-pay QR)

    var currentOrderId     = null;
    var currentOrderNumber = null;
    var currentReferenceId = null;
    // v3.18.38 — captured alongside the three above at MoMo-initiation time
    // (data.total, same source/value the other three purchase-tracking call
    // sites already use), so showMomoConfirmation() has a real total to
    // report — see the ddTrack('purchase', ...) call in showMomoConfirmation()
    // below. startMomoPolling()/showMomoConfirmation() are top-level functions,
    // not nested inside the dd_place_order success closure like the other
    // payment branches' polling code, so they never had access to that
    // closure's `data` — this is the one variable that closure had that
    // wasn't already being threaded through (order id/number/reference id
    // all already were).
    var currentOrderTotal  = null;

    // Idempotency key for the in-progress checkout attempt (v3.18.35) — generated
    // once when the checkout panel opens (#ddCartCheckout click, below), sent on
    // every dd_place_order request for this attempt so a duplicate/retried request
    // (double-click, near-simultaneous duplicate tap, or a future nonce-retry)
    // can't create a second order server-side. Deliberately NOT reset on cart
    // qty/remove changes — a key from a modified-but-unsubmitted cart is still
    // safe to reuse, since the dedupe check only matters once an insert has
    // actually happened with it. See investigation-order-idempotency.md.
    var checkoutIdempotencyKey = null;

    // Scan-&-pay (momo_manual) panel state.
    var momoManualOrderId     = 0;
    var momoManualWhatsappUrl = '';
    var momoManualLocked      = false; // true while the QR panel is shown → sticky (no outside-click / Escape close)

    function showPanel( panelEl ) {
        // Sticky lock is true only while the Scan-&-pay QR panel is the visible one.
        momoManualLocked = ( panelEl !== null && panelEl === panelMomoManual );
        [ panelCart, panelCheckout, panelConfirmation, panelMomo, panelIremboPay, panelPesaPal, panelMomoManual ].forEach( function ( p ) {
            if ( p ) p.classList.add( 'dd-cart-panel--hidden' );
        } );
        if ( panelEl ) panelEl.classList.remove( 'dd-cart-panel--hidden' );
    }

    /* ── SCAN & PAY (momo_manual) QR ────────────────────────────
       Renders a per-order MTN MoMo USSD QR + copyable details. The
       order is already placed up front (claimed_pending, R4); this
       screen only shows the customer how to pay. */
    function makeQrDataUrl( text ) {
        if ( typeof qrcode === 'undefined' ) return '';
        try {
            var qr = qrcode( 0, 'M' );       // 0 = auto-size, M = error correction
            qr.addData( text );
            qr.make();
            return qr.createDataURL( 6, 8 ); // cellSize 6px, quiet-zone margin 8
        } catch ( e ) {
            return '';
        }
    }

    function legacyCopy( text ) {
        try {
            var ta = document.createElement( 'textarea' );
            ta.value = text;
            ta.setAttribute( 'readonly', '' );
            ta.style.position = 'absolute';
            ta.style.left     = '-9999px';
            document.body.appendChild( ta );
            ta.select();
            document.execCommand( 'copy' );
            document.body.removeChild( ta );
        } catch ( e ) {}
    }

    function copyText( text, rowEl ) {
        if ( ! text ) return;
        function feedback() {
            if ( ! rowEl ) return;
            rowEl.classList.add( 'is-copied' );
            setTimeout( function () { rowEl.classList.remove( 'is-copied' ); }, 1200 );
        }
        if ( navigator.clipboard && navigator.clipboard.writeText ) {
            navigator.clipboard.writeText( text ).then( feedback, function () { legacyCopy( text ); feedback(); } );
        } else {
            legacyCopy( text );
            feedback();
        }
    }

    function markMomoClaimed() {
        var claimBtn = document.getElementById( 'ddMomoQrClaim' );
        var recorded = document.getElementById( 'ddMomoQrRecorded' );
        if ( claimBtn ) { claimBtn.disabled = true; claimBtn.hidden = true; }
        if ( recorded ) recorded.hidden = false;
    }

    function renderMomoManualPanel( data ) {
        var merchant = ( window.ddCartData && window.ddCartData.momoMerchantCode )
            ? String( window.ddCartData.momoMerchantCode ) : '';
        var amount   = Math.round( Number( data.total ) || 0 ); // integer RWF, no decimals/commas
        var ref      = data.order_number || '';

        // Stash this order's identifiers for the claim button.
        momoManualOrderId     = data.order_id || 0;
        momoManualWhatsappUrl = data.whatsapp_url || '';

        // Reset the claim UI (the panel is reused across orders in one session).
        var claimBtn   = document.getElementById( 'ddMomoQrClaim' );
        var recorded   = document.getElementById( 'ddMomoQrRecorded' );
        var proofReset = document.getElementById( 'ddMomoQrProof' );
        if ( claimBtn ) {
            claimBtn.disabled    = false;
            claimBtn.hidden      = false;
            claimBtn.textContent = 'I have paid — notify restaurant';
        }
        if ( recorded ) recorded.hidden = true;
        if ( proofReset ) proofReset.value = ''; // don't carry a prior order's file into this one

        var orderNumEl = document.getElementById( 'ddMomoQrOrderNum' );
        var instrEl    = document.getElementById( 'ddMomoQrInstruction' );
        var codeEl     = document.getElementById( 'ddMomoQrCode' );
        var dialEl     = document.getElementById( 'ddMomoQrDial' );
        var merchEl    = document.getElementById( 'ddMomoQrMerchant' );
        var amtEl      = document.getElementById( 'ddMomoQrAmount' );
        var refEl      = document.getElementById( 'ddMomoQrRef' );
        var merchRow   = document.getElementById( 'ddMomoQrMerchantRow' );
        var amtRow     = document.getElementById( 'ddMomoQrAmountRow' );
        var refRow     = document.getElementById( 'ddMomoQrRefRow' );

        if ( orderNumEl ) orderNumEl.textContent = ref ? ( 'Order #' + ref ) : '';

        // Amount + reference are ALWAYS shown and copyable. The reference is NOT
        // encoded in the QR (the USSD string has no field for it) — display only.
        if ( amtEl )  amtEl.textContent = formatPrice( amount );
        if ( amtRow ) amtRow.setAttribute( 'data-copy', String( amount ) );
        if ( refEl )  refEl.textContent = ref;
        if ( refRow ) refRow.setAttribute( 'data-copy', ref );

        if ( merchant ) {
            // USSD payment string with the amount pre-filled; # encoded as %23 for tel:.
            var payload = 'tel:*182*8*1*' + merchant + '*' + amount + '%23';
            var url     = makeQrDataUrl( payload );

            if ( codeEl ) {
                codeEl.innerHTML = url
                    ? '<img src="' + url + '" alt="Scan to pay with MoMo" class="dd-momoqr__img">'
                    : '';
                codeEl.style.display = url ? '' : 'none';
            }
            if ( dialEl ) {
                dialEl.href   = payload;
                dialEl.hidden = false;
            }
            if ( merchEl )  merchEl.textContent = merchant;
            if ( merchRow ) { merchRow.setAttribute( 'data-copy', merchant ); merchRow.hidden = false; }
            if ( instrEl )  instrEl.textContent =
                'Scan the code to pay, or dial *182*8*1*' + merchant + '*' + amount + '# on your phone.';
        } else {
            // No merchant code configured — graceful fallback: no QR, no dial link,
            // just the copyable amount + reference and a plain instruction.
            if ( codeEl )  { codeEl.innerHTML = ''; codeEl.style.display = 'none'; }
            if ( dialEl )  dialEl.hidden = true;
            if ( merchRow ) merchRow.hidden = true;
            if ( instrEl )  instrEl.textContent =
                'Pay via MTN MoMo, then share your order reference with the restaurant.';
        }
    }

    /* ── PHONE PICKER (intl-tel-input, v3.10.33) ────────────────
       Attaches the country-code picker to the WhatsApp field. E.164
       is read via iti.getNumber() at submit; if the picker never
       initialized (or utils.js hasn't loaded yet) we fall back to the
       raw trimmed field value — today's exact behavior. */
    var itiWhatsapp = null;

    function initPhonePicker() {
        if ( itiWhatsapp ) return; // once
        if ( typeof window.intlTelInput !== 'function' ) return;
        var input = document.getElementById( 'ddFieldWhatsapp' );
        if ( ! input ) return;
        var vendor = ( window.ddIntlTel && window.ddIntlTel.utilsUrl ) || '';
        itiWhatsapp = window.intlTelInput( input, {
            initialCountry:   'rw',
            countryOrder:     [ 'rw', 'ke', 'ug', 'tz', 'bi' ],
            nationalMode:     false,
            separateDialCode: true,
            // Attach the fullscreen country popup to <body> so its position:fixed
            // overlay escapes the cart drawer's transform + overflow:hidden (which
            // would otherwise trap/clip it inside the 420px drawer on mobile).
            dropdownContainer: document.body,
            loadUtils:        vendor ? function () { return import( vendor ); } : undefined,
        } );

        // Soft validation hint — updates as the user types / on blur.
        input.addEventListener( 'input', updateWhatsappHint );
        input.addEventListener( 'blur',  updateWhatsappHint );
    }

    // Soft hint: show a warning only when the picker has definitively judged the
    // number invalid (isValidNumber() === false). Returns null while utils.js is
    // still loading — treated as "not yet invalid", so no warning and no block.
    function updateWhatsappHint() {
        var el = document.getElementById( 'ddErrorWhatsapp' );
        if ( ! el ) return;
        var input = document.getElementById( 'ddFieldWhatsapp' );
        var val   = input ? input.value.trim() : '';
        if ( val && itiWhatsapp && itiWhatsapp.isValidNumber() === false ) {
            el.textContent = 'Please enter a valid phone number.';
        } else {
            el.textContent = '';
        }
    }

    // Read E.164 from the picker, or the raw trimmed value as fallback.
    function readPhone( inputEl, iti ) {
        var raw = inputEl ? inputEl.value.trim() : '';
        if ( iti && typeof iti.getNumber === 'function' ) {
            var e164 = iti.getNumber();
            if ( e164 ) return e164;
        }
        return raw;
    }

    // Proceed to checkout
    var checkoutBtn = document.getElementById( 'ddCartCheckout' );
    if ( checkoutBtn ) {
        checkoutBtn.addEventListener( 'click', function () {
            // Generate the idempotency key for this checkout attempt, once — only
            // if one isn't already held from an in-progress attempt (e.g. Back to
            // the cart panel and forward into checkout again, without closing the
            // drawer or changing the cart, must reuse the same key, not mint a
            // new one). Cleared in closeCart() and on a successful dd_place_order
            // response below.
            if ( ! checkoutIdempotencyKey && window.crypto && typeof window.crypto.randomUUID === 'function' ) {
                checkoutIdempotencyKey = window.crypto.randomUUID();
            }

            var summary   = window.ddCartSummary || {};
            var count     = summary.count    || 0;
            var sub       = summary.subtotal || 0;

            // Tracking
            if ( window.DDTrack && typeof window.DDTrack.checkoutStart === 'function' ) {
                window.DDTrack.checkoutStart( count, sub );
            }

            // Populate summary strip
            var strip = document.getElementById( 'ddCheckoutSummaryStrip' );
            if ( strip && summary.items ) {
                strip.innerHTML = summary.items
                    .map( function ( i ) { return '<div>' + escHtml( i.qty + '× ' + i.name ) + '</div>'; } )
                    .join( '' );
            }

            // Render payment gateway options from WooCommerce
            var gatewayContainer = document.getElementById( 'ddPaymentOptions' );
            if ( gatewayContainer && window.ddCartData.paymentGateways && window.ddCartData.paymentGateways.length ) {
                gatewayContainer.innerHTML = window.ddCartData.paymentGateways.map( function ( gw, i ) {
                    var iconUrl = gw.iconUrl || '';
                    return '<label class="dd-payment-option">' +
                        '<input type="radio" name="payment_method" value="' + escHtml( gw.id ) + '"' + ( i === 0 ? ' checked' : '' ) + '>' +
                        '<span class="dd-payment-option__card">' +
                        '<span class="dd-payment-option__icon">' +
                            ( iconUrl
                                ? '<img src="' + iconUrl + '" alt="' + escHtml( gw.title ) + '" class="dd-payment-option__logo">'
                                : gw.icon ) +
                        '</span>' +
                        '<span class="dd-payment-option__text">' + escHtml( gw.title ) + '</span>' +
                        '</span></label>';
                } ).join( '' );
            }

            // MoMo phone field — inject once, reset visibility on each panel open
            var existingMomoWrap = document.getElementById( 'ddMomoPhoneWrap' );
            if ( ! existingMomoWrap && gatewayContainer ) {
                var momoWrap       = document.createElement( 'div' );
                momoWrap.id        = 'ddMomoPhoneWrap';
                momoWrap.style.display    = 'none';
                momoWrap.style.marginTop  = '12px';
                momoWrap.innerHTML =
                    '<label class="dd-cform-label">MTN MoMo Number <span style="color:#e53935">*</span></label>' +
                    '<input type="tel" id="ddMomoPhone" placeholder="e.g. 0788 123 456" ' +
                        'style="width:100%;padding:12px;border:1.5px solid #ddd;border-radius:8px;' +
                               'font-size:16px;box-sizing:border-box;touch-action:manipulation;" />' +
                    '<span id="ddErrorMomoPhone" class="dd-cform-error"></span>' +
                    '<p style="font-size:12px;color:#888;margin-top:4px;">You will receive a USSD prompt on this number.</p>';
                gatewayContainer.parentNode.insertBefore( momoWrap, gatewayContainer.nextSibling );
            } else if ( existingMomoWrap ) {
                existingMomoWrap.style.display = 'none'; // reset; corrected by initial-visibility check below
            }

            // Set initial visibility — change event does not fire for the pre-checked option
            var initialChecked = gatewayContainer
                ? gatewayContainer.querySelector( 'input[name="payment_method"]:checked' )
                : null;
            var momoPhoneWrap = document.getElementById( 'ddMomoPhoneWrap' );
            if ( momoPhoneWrap ) {
                momoPhoneWrap.style.display = ( initialChecked && initialChecked.value === 'mtn_momo' ) ? 'block' : 'none';
            }

            // Delivery fee display — explicit parseFloat prevents string concatenation
            var threshold  = parseFloat( ( window.ddCartData && window.ddCartData.freeDeliveryThreshold ) || 10000 );
            var fee        = parseFloat( ( window.ddCartData && window.ddCartData.deliveryFee ) || 1500 );
            var subF       = parseFloat( summary.subtotal || 0 );
            var isFree     = subF >= threshold;
            var grandTotal = subF + ( isFree ? 0 : fee );

            var totalEl = document.getElementById( 'ddCheckoutTotal' );
            var feeEl   = document.getElementById( 'ddCheckoutDeliveryFee' );
            if ( totalEl ) totalEl.textContent = formatMoney( grandTotal );
            if ( feeEl )   feeEl.textContent   = isFree ? 'FREE' : formatMoney( fee );

            // ETA
            var eta   = ( window.ddCartData && window.ddCartData.deliveryEta ) || '30\u201345 minutes';
            var etaEl = document.getElementById( 'ddCheckoutEta' );
            if ( etaEl ) etaEl.textContent = '\uD83D\uDEF5 Estimated delivery: ' + eta;

            showPanel( panelCheckout );
            window.ddTrack( 'begin_checkout', { currency: 'RWF', value: grandTotal, items: gaItems( summary ) } );

            // Attach the country-code picker now that the field is visible.
            initPhonePicker();

            // Scroll hint — reset to top so fade is visible
            var body = document.querySelector( '.dd-checkout-panel__body' );
            if ( body ) body.scrollTop = 0;
        } );
    }

    // Back button
    var backBtn = document.getElementById( 'ddCheckoutBack' );
    if ( backBtn ) {
        backBtn.addEventListener( 'click', function () {
            showPanel( panelCart );
        } );
    }

    // Place order
    var placeOrderBtn = document.getElementById( 'ddPlaceOrder' );
    if ( placeOrderBtn ) {
        placeOrderBtn.addEventListener( 'click', function () {
            var nameEl = document.getElementById( 'ddFieldName' );
            var waEl   = document.getElementById( 'ddFieldWhatsapp' );
            var addrEl = document.getElementById( 'ddFieldAddress' );
            var pmEl   = document.querySelector( 'input[name="payment_method"]:checked' );

            // Clear previous errors
            [ 'ddErrorName', 'ddErrorWhatsapp', 'ddErrorAddress', 'ddErrorMomoPhone' ].forEach( function ( id ) {
                var el = document.getElementById( id );
                if ( el ) el.textContent = '';
            } );
            var existingGenErr = document.querySelector( '.dd-cform-error--general' );
            if ( existingGenErr ) existingGenErr.remove();

            var name    = nameEl ? nameEl.value.trim() : '';
            var wa      = readPhone( waEl, itiWhatsapp );
            var addr    = addrEl ? addrEl.value.trim()  : '';
            var payment = pmEl   ? pmEl.value           : 'pay_on_delivery';

            var valid = true;
            if ( ! name ) {
                var e1 = document.getElementById( 'ddErrorName' );
                if ( e1 ) e1.textContent = 'Please enter your full name.';
                valid = false;
            }
            if ( ! wa ) {
                var e2 = document.getElementById( 'ddErrorWhatsapp' );
                if ( e2 ) e2.textContent = 'Please enter your WhatsApp number.';
                valid = false;
            } else if ( itiWhatsapp && itiWhatsapp.isValidNumber() === false ) {
                // Hard-block ONLY when the picker loaded and judged it invalid.
                // isValidNumber() === null (utils not loaded) or itiWhatsapp
                // undefined (picker never inited) both skip this → fail-open.
                var e2b = document.getElementById( 'ddErrorWhatsapp' );
                if ( e2b ) e2b.textContent = 'Please enter a valid phone number.';
                valid = false;
            }
            if ( ! addr ) {
                var e3 = document.getElementById( 'ddErrorAddress' );
                if ( e3 ) e3.textContent = 'Please enter your delivery address.';
                valid = false;
            }
            // Read and validate MoMo phone when MoMo is selected
            var momoPhone = '';
            if ( payment === 'mtn_momo' ) {
                var momoPhoneEl = document.getElementById( 'ddMomoPhone' );
                momoPhone = momoPhoneEl ? momoPhoneEl.value.trim() : '';
                if ( ! momoPhone ) {
                    var e4 = document.getElementById( 'ddErrorMomoPhone' );
                    if ( e4 ) e4.textContent = 'Please enter your MTN MoMo number.';
                    valid = false;
                }
            }

            if ( ! valid ) return;

            // Loading state
            placeOrderBtn.disabled    = true;
            placeOrderBtn.textContent = 'Placing order\u2026';

            var gaIds = ( typeof window.ddGaIds === 'function' ) ? window.ddGaIds() : { ga_client_id: '', ga_session_id: '', gclid: '' };

            ajax( 'dd_place_order', {
                customer_name:    name,
                whatsapp:         wa,
                delivery_address: addr,
                payment_method:   payment,
                momo_phone:       momoPhone,
                idempotency_key:  checkoutIdempotencyKey || '',
                // v3.18.63 — GA4 client_id/session_id/gclid for the server-sent purchase.
                ga_client_id:     gaIds.ga_client_id,
                ga_session_id:    gaIds.ga_session_id,
                gclid:            gaIds.gclid,
            }, function ( data ) {
                // Cleared here, not per-branch below — ANY successful dd_place_order
                // response (regardless of which payment branch's shape it takes)
                // means this checkout attempt is done being submitted. A payment
                // that later fails inside the MoMo/IremboPay/PesaPal panel doesn't
                // call dd_place_order again — it polls/confirms against the order
                // already created, so a fresh key for a genuinely NEW order is
                // correct here, not a reuse.
                checkoutIdempotencyKey = null;

                // Online gateway — redirect to payment page
                // MoMo — show waiting panel, begin polling
                if ( data.momo ) {
                    currentOrderId     = data.order_id;
                    currentOrderNumber = data.order_number;
                    currentReferenceId = data.reference_id;
                    currentOrderTotal  = data.total;
                    var momoNumEl = document.getElementById( 'ddMomoOrderNum' );
                    var momoTotEl = document.getElementById( 'ddMomoTotal' );
                    if ( momoNumEl ) momoNumEl.textContent = 'Order ' + data.order_number;
                    if ( momoTotEl ) momoTotEl.textContent = formatPrice( data.total );
                    placeOrderBtn.disabled    = false;
                    placeOrderBtn.textContent = 'Place Order →';
                    showPanel( panelMomo );
                    window.ddTrack( 'add_payment_info', { currency: 'RWF', value: data.total, payment_type: 'mtn_momo' } );
                    startMomoPolling( data.order_id, data.reference_id );
                    return;
                }

                if ( data.irembopay ) {
                    currentOrderId     = data.order_id;
                    currentOrderNumber = data.order_number;
                    var iremboNumEl = document.getElementById( 'ddIremboOrderNum' );
                    var iremboTotEl = document.getElementById( 'ddIremboTotal' );
                    if ( iremboNumEl ) iremboNumEl.textContent = 'Order ' + data.order_number;
                    if ( iremboTotEl ) iremboTotEl.textContent = formatPrice( data.total );
                    placeOrderBtn.disabled    = false;
                    placeOrderBtn.textContent = 'Place Order →';
                    showPanel( panelIremboPay );
                    window.ddTrack( 'add_payment_info', { currency: 'RWF', value: data.total, payment_type: 'irembopay' } );
                    if ( window.IremboPay && data.invoice_number && data.public_key ) {
                        window.IremboPay.initiate( {
                            paymentAccountPublicKey: data.public_key,
                            invoiceNumber:           data.invoice_number,
                            locale:                  'en',
                            callback: function ( response ) {
                                if ( response && response.status === 'PAID' ) {
                                    var numEl3 = document.getElementById( 'ddConfirmOrderNum' );
                                    var etaEl3 = document.getElementById( 'ddConfirmEta' );
                                    if ( numEl3 ) numEl3.textContent = 'Order #' + currentOrderNumber;
                                    if ( etaEl3 ) etaEl3.textContent = '🛵 Estimated delivery: ' + ( ( window.ddCartData && window.ddCartData.deliveryEta ) || '30–45 minutes' );
                                    updateBadges( 0 );
                                    window.ddCartSummary = null;
                                    showPanel( panelConfirmation );
                                    if ( browserOwnsOnlinePurchase() && ! trackedPurchaseOrders.has( currentOrderNumber ) ) {
                                        trackedPurchaseOrders.add( currentOrderNumber );
                                        window.ddTrack( 'purchase', { transaction_id: currentOrderNumber, currency: 'RWF', value: data.total } );
                                    }
                                } else {
                                    var iremboStatusEl2 = document.getElementById( 'ddIremboStatus' );
                                    if ( iremboStatusEl2 ) {
                                        iremboStatusEl2.textContent = 'Payment was not completed. Please try again.';
                                        iremboStatusEl2.style.color = '#e53935';
                                    }
                                }
                            }
                        } );
                    }
                    return;
                }

                if ( data.pesapal ) {
                    showPanel( panelPesaPal );
                    window.ddTrack( 'add_payment_info', { currency: 'RWF', value: data.total, payment_type: 'pesapal' } );
                    var pesapalIframe = document.getElementById( 'ddPesaPalIframe' );
                    if ( pesapalIframe ) pesapalIframe.src = data.redirect_url;

                    var pesapalStatusEl  = document.getElementById( 'ddPesaPalStatus' );
                    var pesapalCancelBtn = document.getElementById( 'ddPesaPalCancel' );

                    // In-flight guard — prevents two overlapping polling ticks (a
                    // fetch that outlives the 5s interval) from both resolving
                    // paid:true and double-firing the purchase event below.
                    var pesapalCheckInFlight = false;

                    // FAILED/REVERSED grace window (v3.18.61, widened to 10 min
                    // in v3.18.62) — PesaPal can allow an immediate retry on the
                    // SAME tracking id after a FAILED report (confirmed live,
                    // DD-00262: FAILED then COMPLETED ~2 minutes later on a
                    // customer retry). Stopping the poll the instant FAILED/
                    // REVERSED arrives would strand that retry — the drawer
                    // would say "payment failed" forever even though the order
                    // later got paid and promoted server-side (now by the
                    // self-healing reconcile sweep too, not just the IPN).
                    var pesapalFailedSince   = null;
                    var PESAPAL_FAILED_GRACE_MS = 10 * 60 * 1000;

                    // success:false (most commonly an expired nonce — see
                    // investigation-nonce-cache-audit.md) fetches a replacement
                    // via dd_get_fresh_nonce (added v3.18.26) and retries exactly
                    // once per tick. Genuine network-level failures are left as
                    // before: silent on the first attempt, next 5s tick retries.
                    // Matches dd_momo_check_status's existing pattern for
                    // surfacing trouble — same status element, same textContent/
                    // color convention — rather than a new UI (toast etc).
                    function checkPesapalStatus( nonceToUse, isRetry ) {
                        if ( pesapalCheckInFlight ) return;
                        pesapalCheckInFlight = true;
                        fetch( AJAX_URL, {
                            method:  'POST',
                            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                            body:    new URLSearchParams( {
                                action:             'dd_pesapal_check_status',
                                order_tracking_id:  data.order_tracking_id,
                                nonce:              nonceToUse,
                            } ).toString(),
                        } )
                        .then( function ( r ) { return r.json(); } )
                        .then( function ( res ) {
                            if ( ! res || ! res.success ) {
                                if ( isRetry ) {
                                    if ( pesapalStatusEl ) {
                                        pesapalStatusEl.textContent = 'Having trouble checking your payment status. Retrying…';
                                        pesapalStatusEl.style.color = '';
                                    }
                                    return;
                                }
                                fetchFreshNonce( function ( freshNonce ) {
                                    if ( ! freshNonce ) {
                                        if ( pesapalStatusEl ) {
                                            pesapalStatusEl.textContent = 'Having trouble checking your payment status. Retrying…';
                                            pesapalStatusEl.style.color = '';
                                        }
                                        return;
                                    }
                                    NONCE = freshNonce;
                                    checkPesapalStatus( freshNonce, true );
                                } );
                                return;
                            }

                            // res.data is the payload — read fields directly
                            // (res.data.order_number, res.data.status).
                            var pd = res.data;

                            if ( pesapalStatusEl && pesapalStatusEl.textContent.indexOf( 'trouble' ) !== -1 ) {
                                pesapalStatusEl.textContent = 'Waiting for approval…';
                                pesapalStatusEl.style.color = '';
                            }

                            if ( pd.paid ) {
                                clearInterval( pesapalPollingTimer );
                                currentOrderNumber = pd.order_number;
                                var numEl4 = document.getElementById( 'ddConfirmOrderNum' );
                                var etaEl4 = document.getElementById( 'ddConfirmEta' );
                                if ( numEl4 ) numEl4.textContent = 'Order #' + currentOrderNumber;
                                if ( etaEl4 ) etaEl4.textContent = '🛵 Estimated delivery: ' + ( ( window.ddCartData && window.ddCartData.deliveryEta ) || '30–45 minutes' );
                                // "I have paid" WhatsApp handoff. Reveal only when the
                                // server returned a URL (admin number set); href is a
                                // pre-encoded wa.me — assign AS-IS (never esc/encode it).
                                var paidWaBtn = document.getElementById( 'ddConfirmPaidWhatsapp' );
                                if ( paidWaBtn ) {
                                    if ( pd.whatsapp_paid_url ) {
                                        paidWaBtn.setAttribute( 'href', pd.whatsapp_paid_url );
                                        paidWaBtn.textContent = 'I have paid with ' + ( pd.payment_method || 'PesaPal' );
                                        paidWaBtn.hidden = false;
                                    } else {
                                        paidWaBtn.setAttribute( 'href', '#' );
                                        paidWaBtn.hidden = true;
                                    }
                                }
                                updateBadges( 0 );
                                window.ddCartSummary = null;
                                showPanel( panelConfirmation );
                                if ( browserOwnsOnlinePurchase() && ! trackedPurchaseOrders.has( currentOrderNumber ) ) {
                                    trackedPurchaseOrders.add( currentOrderNumber );
                                    window.ddTrack( 'purchase', { transaction_id: currentOrderNumber, currency: 'RWF', value: data.total } );
                                }
                            } else if ( pd.status === 'FAILED' || pd.status === 'REVERSED' ) {
                                // Not immediately terminal client-side — PesaPal can
                                // still allow a retry on this same tracking id for a
                                // few minutes (see PESAPAL_FAILED_GRACE_MS above).
                                // INVALID / PENDING mean "not finalized yet" — keep
                                // polling (do nothing here).
                                if ( ! pesapalFailedSince ) {
                                    pesapalFailedSince = Date.now();
                                }
                                if ( Date.now() - pesapalFailedSince > PESAPAL_FAILED_GRACE_MS ) {
                                    clearInterval( pesapalPollingTimer );
                                    if ( pesapalStatusEl ) {
                                        pesapalStatusEl.textContent = 'Payment failed. Please try again.';
                                        pesapalStatusEl.style.color = '#e53935';
                                    }
                                } else if ( pesapalStatusEl ) {
                                    pesapalStatusEl.textContent = 'Payment failed. You can retry in the PesaPal window.';
                                    pesapalStatusEl.style.color = '#e53935';
                                }
                            }
                        } )
                        .catch( function () {
                            if ( isRetry && pesapalStatusEl ) {
                                pesapalStatusEl.textContent = 'Having trouble checking your payment status. Retrying…';
                                pesapalStatusEl.style.color = '';
                            }
                            // First-attempt network error: stay silent, exactly as
                            // before — next 5s tick retries naturally.
                        } )
                        .finally( function () {
                            pesapalCheckInFlight = false;
                        } );
                    }

                    var pesapalPollingTimer = setInterval( function() {
                        checkPesapalStatus( NONCE, false );
                    }, 5000 );

                    if ( pesapalCancelBtn ) {
                        pesapalCancelBtn.addEventListener( 'click', function() {
                            clearInterval( pesapalPollingTimer );
                            var iframe = document.getElementById( 'ddPesaPalIframe' );
                            if ( iframe ) iframe.src = '';
                            showPanel( panelCheckout );
                        } );
                    }
                    return;
                }

                if ( data.redirect && data.payment_url ) {
                    window.location.href = data.payment_url;
                    return; // stop — no confirmation panel for online payments
                }

                if ( payment === 'momo_manual' ) {
                    // Scan & pay: show the per-order MoMo QR screen instead of the
                    // generic confirmation. Order is already placed (claimed_pending, R4).
                    renderMomoManualPanel( data );
                    showPanel( panelMomoManual );
                    window.ddTrack( 'add_payment_info', { currency: 'RWF', value: data.total, payment_type: 'momo_manual' } );
                } else {
                // Populate confirmation panel
                var numEl2 = document.getElementById( 'ddConfirmOrderNum' );
                var etaEl2 = document.getElementById( 'ddConfirmEta' );
                if ( numEl2 ) numEl2.textContent = 'Order #' + data.order_number;
                if ( etaEl2 ) etaEl2.textContent = '\uD83D\uDEF5 Estimated delivery: ' + ( data.eta || '30\u201345 minutes' );

                // Opt-in WhatsApp handoff button \u2014 tap only, never auto-opened.
                // Reveal it only when the setting is on AND the server returned a
                // restaurant ticket URL (data.whatsapp_url, already rawurlencoded).
                // If the URL is empty (no restaurant number configured), stay hidden.
                var waBtn = document.getElementById( 'ddConfirmWhatsapp' );
                if ( waBtn ) {
                    var handoffOn = !!( window.ddCartData && window.ddCartData.whatsappHandoff );
                    if ( handoffOn && data.whatsapp_url ) {
                        waBtn.href   = data.whatsapp_url;
                        waBtn.hidden = false;
                    } else {
                        waBtn.href   = '#';
                        waBtn.hidden = true;
                    }
                }

                showPanel( panelConfirmation );
                // Cash on delivery (offline gateways): the browser sends purchase
                // at placement — no payment event ever happens server-side for
                // these. transaction_id = order number, same as server events.
                if ( ! trackedPurchaseOrders.has( data.order_number ) ) {
                    trackedPurchaseOrders.add( data.order_number );
                    window.ddTrack( 'purchase', { transaction_id: data.order_number, currency: 'RWF', value: data.total, items: gaItems( window.ddCartSummary ) } );
                }
                }
                updateBadges( 0 );

                // Set customer ID cookie — used by birthday WhatsApp trigger (2 min later)
                if ( data.customer_id ) {
                    document.cookie = 'dd_customer_id=' + data.customer_id
                        + '; path=/; max-age=7200; SameSite=Lax';
                }

                window.ddCartSummary = null;

                // Track order event
                if ( window.DDTrack && typeof window.DDTrack.event === 'function' ) {
                    window.DDTrack.event( 'order', null, null, {
                        order_id:       data.order_id,
                        total:          data.total,
                        payment_method: payment,
                    } );
                }

                // Reset button for next use
                placeOrderBtn.disabled    = false;
                placeOrderBtn.textContent = 'Place Order \u2192';
            }, function ( message ) {
                // Error — re-enable button and show message above it
                placeOrderBtn.disabled    = false;
                placeOrderBtn.textContent = 'Place Order \u2192';
                var errP = document.createElement( 'p' );
                errP.className   = 'dd-cform-error dd-cform-error--general';
                errP.textContent = message;
                var footer = placeOrderBtn.closest( '.dd-checkout-panel__footer' );
                if ( footer ) footer.insertBefore( errP, placeOrderBtn );
            } );
        } );
    }

    // Confirm done → close drawer and return to cart panel
    var confirmCloseBtn = document.getElementById( 'ddConfirmClose' );
    if ( confirmCloseBtn ) {
        confirmCloseBtn.addEventListener( 'click', function () {
            // Reset the handoff buttons so neither carries a stale URL into a later order.
            var waBtn = document.getElementById( 'ddConfirmWhatsapp' );
            if ( waBtn ) { waBtn.hidden = true; waBtn.href = '#'; }
            var paidWaBtn = document.getElementById( 'ddConfirmPaidWhatsapp' );
            if ( paidWaBtn ) { paidWaBtn.hidden = true; paidWaBtn.setAttribute( 'href', '#' ); }
            closeCart();
            showPanel( panelCart );
        } );
    }

    /* ── MOMO POLLING ───────────────────────────────────────── */
    var momoPollingTimer  = null;
    var momoAttempts      = 0;
    var momoMaxAttempts   = 24; // 24 × 5s = 2 min timeout
    // In-flight guard — prevents two overlapping polling ticks (a fetch that
    // outlives the 5s interval) from both resolving paid:true and double-firing
    // the purchase event in showMomoConfirmation().
    var momoCheckInFlight = false;

    function startMomoPolling( orderId, referenceId ) {
        momoAttempts      = 0;
        momoCheckInFlight = false; // fresh guard state for a new order in the same session
        if ( momoPollingTimer ) clearInterval( momoPollingTimer );
        momoPollingTimer = setInterval( function () {
            if ( momoCheckInFlight ) return;
            momoAttempts++;
            if ( momoAttempts > momoMaxAttempts ) {
                clearInterval( momoPollingTimer );
                var statusEl = document.getElementById( 'ddMomoStatus' );
                if ( statusEl ) {
                    statusEl.textContent = 'Payment timed out. Please try again.';
                    statusEl.style.color = '#e53935';
                }
                return;
            }
            momoCheckInFlight = true;
            fetch( AJAX_URL, {
                method:  'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body:    new URLSearchParams( {
                    action:       'dd_momo_check_status',
                    reference_id: referenceId,
                    nonce:        NONCE,
                } ).toString(),
            } )
            .then( function ( r ) { return r.json(); } )
            .then( function ( res ) {
                if ( ! res.success ) return;
                if ( res.data.paid ) {
                    clearInterval( momoPollingTimer );
                    if ( res.data.order_number ) currentOrderNumber = res.data.order_number;
                    showMomoConfirmation();
                } else if ( res.data.status === 'FAILED' || res.data.status === 'REJECTED' ) {
                    clearInterval( momoPollingTimer );
                    var statusEl = document.getElementById( 'ddMomoStatus' );
                    if ( statusEl ) {
                        statusEl.textContent = 'Payment failed or rejected. Please try again.';
                        statusEl.style.color = '#e53935';
                    }
                }
            } )
            .catch( function () {} ) // silent retry on next interval
            .finally( function () {
                momoCheckInFlight = false;
            } );
        }, 5000 );
    }

    function showMomoConfirmation() {
        var numEl = document.getElementById( 'ddConfirmOrderNum' );
        var etaEl = document.getElementById( 'ddConfirmEta' );
        var eta   = ( window.ddCartData && window.ddCartData.deliveryEta ) || '30–45 minutes';
        if ( numEl ) numEl.textContent = 'Order #' + currentOrderNumber;
        if ( etaEl ) etaEl.textContent = '🛵 Estimated delivery: ' + eta;
        updateBadges( 0 );
        window.ddCartSummary = null;
        showPanel( panelConfirmation );
        if ( browserOwnsOnlinePurchase() && ! trackedPurchaseOrders.has( currentOrderNumber ) ) {
            trackedPurchaseOrders.add( currentOrderNumber );
            // v3.18.38 — value was missing here (every MoMo order recorded
            // zero revenue in GA4). currentOrderTotal is data.total captured
            // at MoMo-initiation time (same source/value the other three
            // purchase call sites already use) — see the var declaration above.
            window.ddTrack( 'purchase', { transaction_id: currentOrderNumber, currency: 'RWF', value: currentOrderTotal } );
        }
    }

    /* ── PUBLIC API ─────────────────────────────────────────── */
    window.DDCart = {
        open:    openCart,
        close:   closeCart,
        refresh: function () { fetchCart( true ); },
        sync:    function () { fetchCart( false ); },
    };

})();
