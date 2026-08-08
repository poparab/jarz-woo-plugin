<?php
/**
 * Plugin Name:       Jarz WooCommerce Integration
 * Plugin URI:        https://orderjarz.com
 * Description:       Customer map pin at checkout, real fulfilment order statuses, and the ERPNext order-tracking link. Companion to the ERPNext app jarz_woocommerce_integration.
 * Version:           1.0.0
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            Jarz
 * Text Domain:       jarz-woo
 * Domain Path:       /languages
 * WC requires at least: 7.8
 * WC tested up to:   9.4
 *
 * WHAT THIS PLUGIN IS
 * -------------------
 * The WordPress half of three features whose other half lives in the ERPNext app
 * `jarz_woocommerce_integration`. The contract between the two halves is a small
 * set of order meta keys and one custom order status; everything else is local.
 *
 *   E1  Map pin picker at checkout and on the My Account address form.
 *       Writes `_jarz_lat` / `_jarz_lng` order meta -- exactly the keys
 *       `services/geo_passthrough.extract_order_pin()` reads on the ERPNext side.
 *
 *   E2  Two real fulfilment statuses -- `wc-out-for-delivery` and
 *       `wc-delivery-failed` -- so My Account shows the customer what is actually
 *       happening instead of a permanent "Processing".
 *
 *   E3  The tracking link. ERPNext mints an opaque token and serves the public
 *       page; it pushes `_jarz_tracking_url` / `_jarz_tracking_token` onto the
 *       order. WordPress *stores and displays a URL and nothing else*: it never
 *       polls ERPNext and holds no live state. Every live update happens in the
 *       customer's browser, talking straight to ERPNext. There is deliberately no
 *       WooCommerce <-> ERPNext live traffic here to build or to break.
 *
 * TWO RULES THAT ARE NOT NEGOTIABLE
 * ---------------------------------
 * 1. **The pin never blocks a sale.** Egyptian addresses are landmark-based free
 *    text ("behind the Shell station, blue building, 3rd floor"), and the pin is
 *    an enhancement on top of that, not a replacement for it. No validation hook,
 *    no required field, no error notice, and a failed nonce is a silent skip --
 *    never a rejected checkout.
 * 2. **No paid map API.** MapLibre GL JS + OpenStreetMap raster tiles, not the
 *    Google Maps JavaScript API, which bills per map load and would charge us for
 *    every checkout view whether or not anyone drops a pin.
 *
 * @package Jarz_Woo
 */

defined( 'ABSPATH' ) || exit;

define( 'JARZ_WOO_VERSION', '1.0.0' );
define( 'JARZ_WOO_PLUGIN_FILE', __FILE__ );
define( 'JARZ_WOO_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'JARZ_WOO_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

/*
 * ---------------------------------------------------------------------------
 * The wire contract with ERPNext. Change nothing here without changing
 * `jarz_woocommerce_integration/services/geo_passthrough.py` (pin) and
 * `.../services/tracking_link.py` (tracking) in the same breath.
 * ---------------------------------------------------------------------------
 *
 * The leading underscore makes these "protected" meta in WordPress, so they stay
 * out of the editable custom-fields box in wp-admin. Protected meta on *orders*
 * is still readable and writable through the WC REST v3 API -- the ORDDD
 * `_orddd_*` keys that ERPNext already round-trips prove it. (Products are
 * different: there, underscore meta is filtered out of REST responses.)
 */
define( 'JARZ_WOO_META_LAT', '_jarz_lat' );
define( 'JARZ_WOO_META_LNG', '_jarz_lng' );

/**
 * Belt-and-braces "lat,lng" copy. ERPNext reads `_jarz_location` as a fallback
 * when the split pair is missing, so a half-written pin still survives.
 */
define( 'JARZ_WOO_META_LOCATION', '_jarz_location' );

/**
 * Browser-reported GPS accuracy radius, in metres.
 *
 * Deliberately NOT `_jarz_geo_accuracy`: ERPNext ignores this value on purpose.
 * COURIER_CONTRACTS.md section 3 requires accuracy to be re-written (to 0) every
 * time the coordinates move, because a radius measured for the previous point
 * does not describe the new one -- so a customer pin is stored with accuracy 0,
 * meaning "not reported". This key exists for support staff staring at an order
 * in wp-admin, not as a data feed. The odd name is the signpost.
 */
define( 'JARZ_WOO_META_ACCURACY', '_jarz_pin_accuracy_m' );

/** Written by ERPNext on the outbound order push. WordPress only ever reads them. */
define( 'JARZ_WOO_META_TRACKING_URL', '_jarz_tracking_url' );
define( 'JARZ_WOO_META_TRACKING_TOKEN', '_jarz_tracking_token' );

/** User meta, so a returning customer keeps the pin they already dropped. */
define( 'JARZ_WOO_USER_META_LAT', 'jarz_lat' );
define( 'JARZ_WOO_USER_META_LNG', 'jarz_lng' );
define( 'JARZ_WOO_USER_META_ACCURACY', 'jarz_pin_accuracy_m' );

/** Order statuses (E2). WooCommerce stores them prefixed, reads them unprefixed. */
define( 'JARZ_WOO_STATUS_OFD', 'out-for-delivery' );
define( 'JARZ_WOO_STATUS_FAILED', 'delivery-failed' );

require_once JARZ_WOO_PLUGIN_DIR . 'includes/class-jarz-woo-i18n.php';
require_once JARZ_WOO_PLUGIN_DIR . 'includes/class-jarz-woo-geo.php';
require_once JARZ_WOO_PLUGIN_DIR . 'includes/class-jarz-woo-statuses.php';
require_once JARZ_WOO_PLUGIN_DIR . 'includes/class-jarz-woo-tracking.php';
require_once JARZ_WOO_PLUGIN_DIR . 'includes/class-jarz-woo-whatsapp.php';
require_once JARZ_WOO_PLUGIN_DIR . 'includes/class-jarz-woo-emails.php';
require_once JARZ_WOO_PLUGIN_DIR . 'includes/class-jarz-woo-admin.php';

/**
 * Declare High-Performance Order Storage compatibility.
 *
 * Everything in this plugin reads and writes orders through the CRUD API
 * (`$order->get_meta()` / `update_meta_data()` / `save()`), never `get_post_meta`
 * against an order ID, so it works on both the posts table and the HPOS tables.
 * Without this declaration WooCommerce shows the store a scary incompatibility
 * warning and can refuse to enable HPOS at all.
 */
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', JARZ_WOO_PLUGIN_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', JARZ_WOO_PLUGIN_FILE, false );
		}
	}
);

/**
 * Boot, but only if WooCommerce is actually present.
 *
 * `plugins_loaded` at priority 20 puts us after WooCommerce itself, so
 * `class_exists( 'WooCommerce' )` is a meaningful test rather than a race.
 */
add_action(
	'plugins_loaded',
	static function () {
		load_plugin_textdomain( 'jarz-woo', false, dirname( plugin_basename( JARZ_WOO_PLUGIN_FILE ) ) . '/languages' );

		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action(
				'admin_notices',
				static function () {
					if ( ! current_user_can( 'activate_plugins' ) ) {
						return;
					}
					echo '<div class="notice notice-warning"><p>';
					echo esc_html__( 'Jarz WooCommerce Integration needs WooCommerce to be active. Nothing is loaded until then.', 'jarz-woo' );
					echo '</p></div>';
				}
			);
			return;
		}

		Jarz_Woo_Geo::instance()->hooks();
		Jarz_Woo_Statuses::instance()->hooks();
		Jarz_Woo_Tracking::instance()->hooks();
		Jarz_Woo_Emails::instance()->hooks();
		Jarz_Woo_Admin::instance()->hooks();
	},
	20
);

/*
 * The order statuses must be registered on `init`, and early: WooCommerce and
 * anything reading `wc_get_order_statuses()` runs after it. This is registered
 * from the main file rather than inside the `plugins_loaded` guard above, because
 * `init` fires after `plugins_loaded` and the guard has already run by then --
 * the class itself re-checks that WooCommerce exists.
 */
add_action( 'init', array( 'Jarz_Woo_Statuses', 'register_post_statuses' ), 9 );

/**
 * Public helper: the WhatsApp deeplink carrying an order's tracking URL.
 *
 * Global function on purpose -- this is what a theme, a snippet or a staff-facing
 * page will actually call, and it is the delivery channel that matters in Egypt.
 *
 * @param int|WC_Order $order   Order or order ID.
 * @param string       $phone   Optional override recipient, E.164 digits.
 * @param string       $message Optional override message body.
 * @return string Empty string when the order has no tracking URL yet.
 */
function jarz_woo_whatsapp_url( $order, $phone = '', $message = '' ) {
	return Jarz_Woo_WhatsApp::url( $order, $phone, $message );
}

/**
 * Public helper: an order's tracking URL, or '' when ERPNext has not sent one.
 *
 * @param int|WC_Order $order Order or order ID.
 * @return string
 */
function jarz_woo_tracking_url( $order ) {
	return Jarz_Woo_Tracking::get_tracking_url( $order );
}
